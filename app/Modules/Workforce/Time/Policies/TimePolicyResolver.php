<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimePolicy;
use App\Core\Workforce\TimePolicyAssignment;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use Carbon\CarbonImmutable;

/**
 * ADR-870 — the ONLY reader of the effective time-tracking policy (portal, clock engine, cockpit, pre-payroll).
 *
 * Order: employee exception > position (job role) > Company assignment > Company default policy > built-in mode A.
 * Every level is dated (`effective_from` / `effective_to`): the policy that applied on a past day is reproducible and
 * historical punches are never reinterpreted. Floors that the specific level can never relax:
 *  - mode C needs a substitution mechanism accepted by the Market (`workforce_time` / `time.mode_c_substitutes`),
 *    otherwise the policy is « to review » and the closest compliant mode (A) applies;
 *  - mode B counts DAYS only on a `forfait_jours` contract; on any other regime it is a declaration modality and the
 *    counting stays in hours (warning, never a silent change of regime);
 *  - channels are a SUBSET of the Company policy's channels, minus channels without a configured provider;
 *  - geolocation « required » needs a written justification, otherwise conditional applies (conflict reported).
 * Country specifics are Market DATA (MarketRuleSet), never a code branch.
 */
final class TimePolicyResolver
{
    /** Channels that need an external provider: available only when the provider is really configured. */
    public const PROVIDER_CHANNELS = ['whatsapp', 'telegram'];

    public static function at(Employee $employee, string|\DateTimeInterface|null $date = null): array
    {
        $day = CarbonImmutable::parse($date ?? now())->toDateString();
        $company = Company::query()->where('id', $employee->company_id)->first();
        $active = fn ($q) => $q->where('company_id', $employee->company_id)->whereDate('effective_from', '<=', $day)
            ->where(fn ($w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day));

        // ADR-889 — policies not migrated yet: no policy can exist, so the built-in rule applies (what was true before
        // the feature) and the result says so (`schema_pending`) instead of a 500 on every portal / clock call.
        $schemaReady = \App\Core\System\SchemaGate::ready('time_policies');
        $pick = function (string $scope, ?int $scopeId) use ($active, $schemaReady): ?TimePolicyAssignment {
            if (! $schemaReady) {
                return null;
            }

            return TimePolicyAssignment::withoutGlobalScopes()->tap($active)->where('scope', $scope)
                ->when($scopeId !== null, fn ($q) => $q->where('scope_id', $scopeId), fn ($q) => $q->whereNull('scope_id'))
                ->orderByDesc('effective_from')->orderByDesc('id')->with('policy')->first();
        };

        $companyPolicy = $pick('company', null)?->policy
            ?? ($schemaReady ? TimePolicy::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('is_default', true)->first() : null);

        $origin = 'builtin';
        $policy = null;
        $assignment = null;
        if ($a = $pick('employee', (int) $employee->id)) {
            [$policy, $origin, $assignment] = [$a->policy, 'employee', $a];
        } elseif ($employee->job_role_id && ($a = $pick('job_role', (int) $employee->job_role_id))) {
            [$policy, $origin, $assignment] = [$a->policy, 'job_role', $a];
        } elseif ($companyPolicy) {
            [$policy, $origin] = [$companyPolicy, 'company'];
        }

        $conflicts = [];
        $warnings = [];
        $market = (string) ($company?->market_key ?? '');
        $rules = self::marketRules($market, $day);

        $mode = $policy?->mode ?? 'A';
        $substitution = $policy?->substitution;
        if ($mode === 'C' && (! $substitution || ! in_array($substitution, $rules['mode_c_substitutes'], true))) {
            $conflicts[] = 'mode_c_without_substitute';
            $mode = 'A';
        }

        $workModel = ContractSituation::at($employee, $day)['values']['work_model_key'] ?? null;
        $counting = 'hours';
        if ($mode === 'B') {
            if (in_array($workModel, $rules['days_counting_work_models'], true)) {
                $counting = 'days';
            } else {
                $warnings[] = 'mode_b_counts_hours';
            }
        }

        // Channels: subset of the Company's, minus providers not configured.
        $base = $companyPolicy?->channels ?: ['web', 'mobile'];
        $channels = array_values(array_intersect($policy?->channels ?: $base, $base));
        $unavailable = [];
        foreach (self::PROVIDER_CHANNELS as $c) {
            if (in_array($c, $channels, true) && ! self::providerConfigured($c)) {
                $unavailable[] = $c;
            }
        }
        $channels = array_values(array_diff($channels, $unavailable));

        $geo = $policy?->geolocation ?? 'off';
        if ($geo === 'required' && trim((string) $policy?->geo_justification) === '') {
            $conflicts[] = 'geo_required_without_justification';
            $geo = 'conditional';
        }

        return [
            'policy_id' => $policy?->id,
            'name' => $policy?->name,
            'origin' => $origin,
            'schema_pending' => ! $schemaReady,
            'assignment' => $assignment ? ['id' => $assignment->id, 'from' => $assignment->effective_from?->toDateString(), 'to' => $assignment->effective_to?->toDateString(), 'reason' => $assignment->reason] : null,
            'mode' => $mode,
            'configured_mode' => $policy?->mode ?? 'A',
            'substitution' => $mode === 'C' ? $substitution : null,
            'counting' => $counting,
            'work_model' => $workModel,
            'half_day_allowed' => (bool) ($policy?->half_day_allowed ?? true),
            'validation' => $policy?->validation ?? 'manager',
            'channels' => $channels,
            'unavailable_channels' => $unavailable,
            'geolocation' => $geo,
            'geo_justification' => $geo === 'required' ? $policy?->geo_justification : null,
            'geo_radius_m' => (int) ($policy?->geo_radius_m ?? 200),
            'geo_retention_days' => $rules['geo_retention_days'],
            'correction_delay_days' => $policy?->correction_delay_days,
            'conflicts' => $conflicts,
            'warnings' => $warnings,
            'date' => $day,
        ];
    }

    /** Market data (domain `workforce_time`), with conservative generic fallbacks when the Market defines nothing. */
    public static function marketRules(string $marketKey, string $day): array
    {
        $read = function (string $key) use ($marketKey, $day) {
            return MarketRuleSet::query()->where('market_key', $marketKey)->where('domain', 'workforce_time')->where('rule_key', $key)
                ->activeAt($day)->orderByDesc('effective_from')->value('value');
        };

        return [
            // No Market rule → mode C cannot be justified (the safe side).
            'mode_c_substitutes' => array_values((array) ($read('time.mode_c_substitutes')['mechanisms'] ?? [])),
            'days_counting_work_models' => array_values((array) ($read('time.days_counting')['work_models'] ?? ['forfait_jours'])),
            // Shortest sensible retention when the Market says nothing.
            'geo_retention_days' => (int) ($read('time.geo_retention')['days'] ?? 30),
        ];
    }

    public static function providerConfigured(string $channel): bool
    {
        return (bool) config("workforce_channels.{$channel}.configured", false);
    }

    /** Market-accepted substitution mechanisms (for the policy editor). */
    public static function substitutesFor(Company $company): array
    {
        return self::marketRules((string) $company->market_key, now()->toDateString())['mode_c_substitutes'];
    }
}
