<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Audit\AuditLogger;
use App\Core\Live\LiveEvents;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\TimePolicy;
use App\Core\Workforce\TimePolicyAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-870 — writes of the time-tracking policies. Assignments are DATED and never rewritten in the past: a new
 * assignment closes the previous one of the same scope the day before; « restore the inherited policy » closes the
 * exception at a date. Each change is audited (who, when, before / after) and emitted as `time.policy_changed`.
 */
final class TimePolicyService
{
    public function upsert(Company $company, User $actor, array $data, ?TimePolicy $policy = null, ?int $expectedVersion = null): TimePolicy
    {
        $this->validate($company, $data);

        return DB::transaction(function () use ($company, $actor, $data, $policy, $expectedVersion) {
            $before = null;
            if ($policy) {
                $policy = TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $policy->id)->lockForUpdate()->firstOrFail();
                if ($expectedVersion !== null && (int) $policy->lock_version !== $expectedVersion) {
                    throw new \App\Core\Live\StaleVersionException($policy, $expectedVersion);
                }
                $before = $policy->only(['mode', 'substitution', 'channels', 'geolocation', 'validation', 'half_day_allowed', 'geo_radius_m', 'correction_delay_days', 'presence_rules']);
            }
            $values = [
                'name' => trim($data['name']), 'mode' => $data['mode'], 'substitution' => $data['mode'] === 'C' ? ($data['substitution'] ?? null) : null,
                'half_day_allowed' => (bool) ($data['half_day_allowed'] ?? true), 'validation' => $data['validation'] ?? 'manager',
                'channels' => array_values(array_unique($data['channels'] ?? ['web', 'mobile'])), 'geolocation' => $data['geolocation'] ?? 'off',
                'geo_justification' => ($data['geolocation'] ?? 'off') === 'required' ? trim((string) ($data['geo_justification'] ?? '')) : null,
                'geo_radius_m' => (int) ($data['geo_radius_m'] ?? 200), 'correction_delay_days' => $data['correction_delay_days'] ?? null,
            ];
            // Lot 1 — acts tracked in addition to the time (mixed) ; mode D tracks acts only (independent / contractor)
            if (\App\Core\System\SchemaGate::ready('acts')) {
                $values['acts_tracking'] = $data['mode'] === 'D' || (bool) ($data['acts_tracking'] ?? ($policy?->acts_tracking ?? false));
            }
            // ADR-903 — presence rules : only the known keys, null = inherit ; an absent field keeps the stored rules
            if (array_key_exists('presence_rules', $data)) {
                $rules = array_intersect_key((array) ($data['presence_rules'] ?? []), \App\Modules\Workforce\Presence\PresenceRules::KEYS);
                $values['presence_rules'] = array_filter($rules, fn ($v) => $v !== null && $v !== '') ?: null;
            }
            if ($policy) {
                $policy->forceFill($values)->save();
            } else {
                $isFirst = ! TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->exists();
                // ADR-886 — a policy created from the library for a position is NOT silently the whole company's
                // rule: only when the caller asks for it (company card) or by default for API callers.
                $asDefault = (bool) ($data['as_default'] ?? true);
                $policy = TimePolicy::withoutGlobalScopes()->create($values + ['company_id' => $company->id, 'is_default' => $isFirst && $asDefault, 'lock_version' => 0]);
            }
            $this->audit($company, $policy->wasRecentlyCreated ? 'created' : 'updated', 'time_policy', $policy->id, $before, $values);
            $this->emit($company, 'policy', $policy->id);

            return $policy;
        });
    }

    /** The Company default policy (the one that applies when nothing more specific is assigned). */
    public function makeDefault(Company $company, TimePolicy $policy): void
    {
        DB::transaction(function () use ($company, $policy) {
            TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->where('is_default', true)->update(['is_default' => false]);
            TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $policy->id)->update(['is_default' => true]);
            $this->audit($company, 'default_changed', 'time_policy', $policy->id, null, ['is_default' => true]);
            $this->emit($company, 'policy', $policy->id);
        });
    }

    public function assign(Company $company, User $actor, string $scope, ?int $scopeId, ?TimePolicy $policy, string $from, ?string $reason, ?string $scopeKey = null): ?TimePolicyAssignment
    {
        if (! in_array($scope, ['job_role', 'employee', 'work_model'], true)) {
            throw ValidationException::withMessages(['scope' => __('time_policy.bad_scope')]);
        }
        // C2.3 — a policy per contract regime : the regime must be a known work model ; it never changes a contract
        if ($scope === 'work_model' && ! \App\Core\System\SchemaGate::ready('tracking_modes')) {
            throw new \DomainException(__('time_policy.tracking_pending'));
        }
        $exists = match ($scope) {
            'job_role' => JobRole::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $scopeId)->exists(),
            'work_model' => in_array($scopeKey, \App\Core\Workforce\EmploymentContract::WORK_MODELS, true),
            default => Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $scopeId)->exists(),
        };
        $scopeId = $scope === 'work_model' ? null : $scopeId;
        if (! $exists) {
            abort(404);
        }
        if ($scope === 'employee' && $policy && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('time_policy.reason_required')]);
        }
        $day = CarbonImmutable::parse($from)->startOfDay();
        if ($day->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['effective_from' => __('time_policy.no_past')]); // history is never rewritten
        }

        return DB::transaction(function () use ($company, $actor, $scope, $scopeId, $policy, $day, $reason, $scopeKey) {
            // close what is open at that date for the same scope (the past is kept as is)
            $open = TimePolicyAssignment::withoutGlobalScopes()->where('company_id', $company->id)->where('scope', $scope)
                ->when($scope === 'work_model', fn ($q) => $q->where('scope_key', $scopeKey), fn ($q) => $q->where('scope_id', $scopeId))
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day->toDateString()))->lockForUpdate()->get();
            foreach ($open as $a) {
                if ($a->effective_from->gte($day)) {
                    $a->delete(); // a future assignment not yet in force is replaced
                } else {
                    $a->forceFill(['effective_to' => $day->subDay()->toDateString()])->save();
                }
            }
            $created = null;
            if ($policy) { // null = restore the inherited policy from that date
                $created = TimePolicyAssignment::withoutGlobalScopes()->create(['company_id' => $company->id, 'scope' => $scope, 'scope_id' => $scopeId,
                    'scope_key' => $scope === 'work_model' ? $scopeKey : null,
                    'policy_id' => $policy->id, 'effective_from' => $day->toDateString(), 'reason' => $reason, 'created_by' => $actor->id]);
            }
            $this->audit($company, $policy ? 'assigned' : 'restored', $scope, $scopeId, null, ['policy_id' => $policy?->id, 'from' => $day->toDateString(), 'reason' => $reason, 'scope_key' => $scopeKey]);
            $this->emit($company, $scope, $scopeId);

            return $created;
        });
    }

    private function validate(Company $company, array $d): void
    {
        $errors = [];
        if (trim((string) ($d['name'] ?? '')) === '') {
            $errors['name'] = __('time_policy.name_required');
        }
        if (! in_array($d['mode'] ?? null, TimePolicy::MODES, true)) {
            $errors['mode'] = __('time_policy.bad_mode');
        }
        if (($d['mode'] ?? null) === 'C' && ! in_array($d['substitution'] ?? null, TimePolicyResolver::substitutesFor($company), true)) {
            $errors['substitution'] = __('time_policy.mode_c_needs_substitute'); // refused, never silently accepted
        }
        if (array_diff($d['channels'] ?? [], TimePolicy::CHANNELS)) {
            $errors['channels'] = __('time_policy.bad_channel');
        }
        if (! in_array($d['geolocation'] ?? 'off', TimePolicy::GEO, true)) {
            $errors['geolocation'] = __('time_policy.bad_geo');
        }
        if (($d['geolocation'] ?? 'off') === 'required' && trim((string) ($d['geo_justification'] ?? '')) === '') {
            $errors['geo_justification'] = __('time_policy.geo_justification_required');
        }
        if (! in_array($d['validation'] ?? 'manager', TimePolicy::VALIDATION, true)) {
            $errors['validation'] = __('time_policy.bad_validation');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function audit(Company $company, string $action, string $type, $id, ?array $before, array $after): void
    {
        try {
            app(AuditLogger::class)->logCompany($company->id, 'workforce.time_policy.'.$action, $type, (string) $id, ['diffBefore' => $before, 'diffAfter' => $after]);
        } catch (\Throwable) {
        }
    }

    private function emit(Company $company, string $scope, $id): void
    {
        LiveEvents::record($company->id, 'time.policy_changed', 'time_policy', (int) $id, 0, ['permission' => 'workforce.view'], ['scope' => $scope]);
    }
}
