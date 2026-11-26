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
 * Order: employee exception > contract regime (C2.3, scope `work_model`) > position (job role) > Company assignment >
 * Company default policy > built-in mode A.
 *
 * C2.3 — the EFFECTIVE tracking mode (`tracking`) and the counting follow the CONTRACT at that date :
 *  - counting is in DAYS only when the contract's regime is listed by the Market (`time.days_counting`) — whatever the
 *    mode (a forfait in mode A counts the punched days, never hours) ; without that Market data nothing is counted in
 *    days (no coded fallback) ;
 *  - mode B on a contract counted in hours is a DECLARATION OF HOURS (hourly tracking kept) : neither a position nor a
 *    role ever exempts someone from hourly tracking ;
 *  - a mode that does not suit the contract is reported (warnings / conflicts), the contract is never changed.
 * Every level is dated (`effective_from` / `effective_to`): the policy that applied on a past day is reproducible and
 * historical punches are never reinterpreted. Floors that the specific level can never relax:
 *  - mode C needs a substitution mechanism accepted by the Market (`workforce_time` / `time.mode_c_substitutes`),
 *    otherwise the policy is « to review » and the closest compliant mode (A) applies;
 *  - mode B counts DAYS only on a contract regime the Market lists ; on any other regime it is a declaration of hours ;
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

        $workModel = ContractSituation::at($employee, $day)['values']['work_model_key'] ?? null;
        // C2.3 — a policy chosen for the contract regime (dated) ; ignored until the C2.3 schema is migrated
        $pickRegime = fn () => ($workModel && $schemaReady && \App\Core\System\SchemaGate::ready('tracking_modes'))
            ? TimePolicyAssignment::withoutGlobalScopes()->tap($active)->where('scope', 'work_model')->where('scope_key', $workModel)
                ->orderByDesc('effective_from')->orderByDesc('id')->with('policy')->first()
            : null;

        $origin = 'builtin';
        $policy = null;
        $assignment = null;
        if ($a = $pick('employee', (int) $employee->id)) {
            [$policy, $origin, $assignment] = [$a->policy, 'employee', $a];
        } elseif ($a = $pickRegime()) {
            [$policy, $origin, $assignment] = [$a->policy, 'work_model', $a];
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
        // Lot 1 — mode D (acts only, no time tracking) exists for an INDEPENDENT / CONTRACTOR only : a salaried person
        // always keeps a time tracking (the obligations of time and rest are never removed by tracking acts)
        $workerStatus = $employee->worker_status ?: 'employee';
        if ($mode === 'D' && $workerStatus === 'employee') {
            $conflicts[] = 'acts_only_for_salaried';
            $mode = 'A';
        }
        $substitution = $policy?->substitution;
        if ($mode === 'C' && (! $substitution || ! in_array($substitution, $rules['mode_c_substitutes'], true))) {
            $conflicts[] = 'mode_c_without_substitute';
            $mode = 'A';
        }

        // C2.3 — counting follows the contract (Market data) ; the mode only says how the time is captured
        $eligibility = self::daysEligibility($workModel, $rules);
        $eligibleDays = $eligibility['status'] === 'eligible';
        // C2.3.1 — a contract that DECLARES a days package whose eligibility the Market does not establish keeps its
        // regime : it is never counted in hours by default, the counting is « unknown » (calculations refused)
        $counting = $eligibleDays ? 'days' : ($eligibility['declared_days'] ? 'unknown' : 'hours');
        $tracking = match ($mode) { 'B' => $eligibility['declared_days'] || $eligibleDays ? 'days' : 'hours', 'C' => 'substitute', 'D' => 'acts', default => 'clock' };
        if ($mode === 'A' && ($eligibleDays || $eligibility['declared_days'])) {
            $warnings[] = 'clock_on_days_contract'; // punched days are counted as days ; no hourly overtime
        }
        if (! $rules['days_counting_defined']) {
            $warnings[] = 'days_counting_not_published'; // no Market data : nothing is counted in days
        }
        if ($eligibility['status'] === 'unverifiable') {
            $warnings[] = 'days_eligibility_unverifiable';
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
            'tracking' => $tracking,          // C2.3 — clock | hours | days | substitute ; Lot 1 : acts (independent only)
            // Lot 1 — acts / services tracked IN ADDITION to the time (mixed), or alone (mode D, independent)
            'acts' => $mode === 'D' || (bool) ($policy?->acts_tracking ?? false),
            'worker_status' => $workerStatus,
            'eligible_days' => $eligibleDays, // C2.3 — the contract regime is counted in days (Market data)
            // C2.3.1 — what the contract declares vs what the Market establishes (eligible | unverifiable | not_days)
            'days_eligibility' => $eligibility,
            'days_counting_review' => $rules['days_counting_review'],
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

    /**
     * C2.3.1 — a contract regime that DECLARES a days package (a structural property of the contract model : its cap
     * lives in `forfait_days`), distinguished from its eligibility, which only the Market data establishes
     * (`time.days_counting`, with its review status). Never a legal value in code : without the Market data the
     * eligibility is « unverifiable », the regime is kept and nothing is counted in hours by default.
     */
    public const DECLARED_DAYS_MODELS = ['forfait_jours'];

    public static function daysEligibility(?string $workModel, array $rules): array
    {
        $declared = $workModel !== null && in_array($workModel, self::DECLARED_DAYS_MODELS, true);
        $listed = $workModel !== null && in_array($workModel, $rules['days_counting_work_models'], true);

        return [
            'declared_days' => $declared,
            'status' => $listed ? 'eligible' : ($declared ? 'unverifiable' : 'not_days'),
            'market_defined' => (bool) $rules['days_counting_defined'],
            'review' => $listed ? $rules['days_counting_review'] : null,
        ];
    }

    /** Market data (domain `workforce_time`), with conservative generic fallbacks when the Market defines nothing. */
    public static function marketRules(string $marketKey, string $day): array
    {
        $read = function (string $key) use ($marketKey, $day) {
            return MarketRuleSet::query()->where('market_key', $marketKey)->where('domain', 'workforce_time')->where('rule_key', $key)
                ->activeAt($day)->orderByDesc('effective_from')->value('value');
        };

        $days = MarketRuleSet::query()->where('market_key', $marketKey)->where('domain', 'workforce_time')->where('rule_key', 'time.days_counting')
            ->activeAt($day)->orderByDesc('effective_from')->first();

        return [
            // No Market rule → mode C cannot be justified (the safe side).
            'mode_c_substitutes' => array_values((array) ($read('time.mode_c_substitutes')['mechanisms'] ?? [])),
            // C2.3 — no coded fallback : without Market data no regime is counted in days (reported)
            'days_counting_work_models' => array_values((array) ($days?->value['work_models'] ?? [])),
            'days_counting_defined' => $days !== null,
            'days_counting_review' => $days?->effectiveReviewStatus(),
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
