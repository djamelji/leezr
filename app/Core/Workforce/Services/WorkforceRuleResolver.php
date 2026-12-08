<?php

namespace App\Core\Workforce\Services;

use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\ArticulationMode;
use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\EmploymentContract;
use Carbon\Carbon;

/**
 * WorkforceRuleResolver — EXPLAINABLE, NORMATIVE resolution of Workforce work-time / break rules.
 *
 * NOT a parallel engine: it reuses the existing effective-dated stores
 *   - MarketRuleSet (domain='workforce')     → legal baseline (source='law', Code du travail ref)
 *   - ConventionCollectiveRule (working_time) → applicable CC (contract or Company default)
 *   - CompanyPolicy (domain='workforce')      → per-Company configurable overrides
 * and mirrors PayrollRuleResolver's provenance/override-mode pattern.
 *
 * Resolution is NORMATIVE, not a blind override chain. Each rule declares a `nature`:
 *   - legal_min  : a legal FLOOR. More-favorable = higher. Only raised by CC/Company; a layer
 *                  proposing a lower (less favorable) value is IGNORED and flagged as a conflict.
 *   - legal_max  : a legal CEILING. More-favorable = lower. Only lowered.
 *   - fixed_legal: mandatory, not overridable (e.g. the break trigger threshold).
 *   - config     : no legal floor/ceiling — highest-priority layer with a value wins
 *                  (Company > CC > JobDomain > default), clamped to any legal bound.
 *
 * Dimensions (one Company has exactly one JobDomain; a JobDomain does NOT impose a single CC):
 *   Market(legal) → Convention Collective → Company → Contract → Individual, by date.
 * ADR-799 : the JobDomain is NOT a layer of work-time rules any more (it never configures how a company
 * organises working time ; the layer was empty — no `jobdomain_preset` policy ever existed).
 *
 * Every resolved rule returns value, source (market_law|convention|jobdomain|company|default|
 * to_complete), legal reference, mutability, status, effective_from, and the full resolution
 * chain (for the cockpit to explain the decision and surface conflicts / incomplete config).
 * Legal values are NEVER invented: an undocumented dimension yields `to_complete` (value null).
 */
class WorkforceRuleResolver
{
    public const DOMAIN = 'workforce';

    // ── Rule catalogs ────────────────────────────────────────────────────────────────────
    // nature: legal_min | legal_max | fixed_legal | config ; type: int|minutes|hours|bool|enum
    // market: ['rule' => marketRuleKey, 'path' => dotPathInValue] ; cc: ccRuleKey ; policy: CompanyPolicy key

    private function breakCatalog(): array
    {
        return [
            'min_duration_minutes' => ['nature' => 'legal_min', 'type' => 'int', 'market' => ['rule' => 'break_after_hours', 'path' => 'break_min'], 'cc' => 'break_min_minutes', 'policy' => null],
            'trigger_after_minutes' => ['nature' => 'fixed_legal', 'type' => 'int', 'market' => ['rule' => 'break_after_hours', 'path' => 'amount', 'scale' => 60], 'cc' => null, 'policy' => null],
            'target_duration_minutes' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => 'break_target_minutes', 'policy' => 'break_target_minutes', 'default_from' => 'min_duration_minutes', 'clamp_min' => 'min_duration_minutes'],
            'max_duration_minutes' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => 'break_max_minutes', 'policy' => 'break_max_minutes', 'default' => null, 'clamp_min' => 'min_duration_minutes'],
            'max_count' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => null, 'policy' => 'break_max_count', 'default' => null],
            'earliest_start_after_minutes' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => null, 'policy' => 'break_earliest_after_minutes', 'default' => null],
            'latest_start_before_minutes' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => null, 'policy' => 'break_latest_before_minutes', 'default' => null],
            'included_in_worktime' => ['nature' => 'config', 'type' => 'bool', 'market' => null, 'cc' => 'break_paid', 'policy' => 'break_included_in_worktime', 'default' => false],
            'paid' => ['nature' => 'config', 'type' => 'bool', 'market' => null, 'cc' => 'break_paid', 'policy' => 'break_paid', 'default' => false],
            'splittable' => ['nature' => 'config', 'type' => 'bool', 'market' => null, 'cc' => null, 'policy' => 'break_splittable', 'default' => true],
            'enforcement' => ['nature' => 'config', 'type' => 'enum', 'enum' => ['signaled', 'required'], 'market' => null, 'cc' => null, 'policy' => 'break_enforcement', 'default' => 'signaled'],
            'early_resume_policy' => ['nature' => 'config', 'type' => 'enum', 'enum' => ['allow', 'warn', 'block', 'approve'], 'market' => null, 'cc' => null, 'policy' => 'break_early_resume_policy', 'default' => 'warn'],
        ];
    }

    private function workTimeCatalog(): array
    {
        return [
            'weekly_hours_reference' => ['nature' => 'config', 'type' => 'hours', 'market' => ['rule' => 'weekly_hours_legal', 'path' => 'amount'], 'cc' => 'weekly_hours_reference', 'policy' => 'weekly_hours_reference'],
            'daily_hours_max' => ['nature' => 'legal_max', 'type' => 'hours', 'market' => ['rule' => 'daily_hours_max', 'path' => 'amount'], 'cc' => 'daily_hours_max', 'policy' => 'daily_hours_max'],
            'weekly_hours_max' => ['nature' => 'legal_max', 'type' => 'hours', 'market' => ['rule' => 'weekly_hours_max', 'path' => 'amount'], 'cc' => 'weekly_hours_max', 'policy' => 'weekly_hours_max'],
            // ADR-799 : la société peut RENFORCER ces repos (jamais les réduire sous un minimum vérifié).
            'daily_rest_min_hours' => ['nature' => 'legal_min', 'type' => 'hours', 'market' => ['rule' => 'rest_daily_min', 'path' => 'amount'], 'cc' => 'daily_rest_min_hours', 'policy' => 'daily_rest_min_hours'],
            'weekly_rest_min_hours' => ['nature' => 'legal_min', 'type' => 'hours', 'market' => ['rule' => 'rest_weekly_min', 'path' => 'amount'], 'cc' => 'weekly_rest_min_hours', 'policy' => 'weekly_rest_min_hours'],
            'overtime_daily_threshold_hours' => ['nature' => 'config', 'type' => 'hours', 'market' => null, 'cc' => 'overtime_daily_threshold_hours', 'policy' => 'overtime_daily_threshold_hours', 'default' => null],
            'night_work_start' => ['nature' => 'config', 'type' => 'enum', 'enum' => null, 'market' => ['rule' => 'night_work_window', 'path' => 'start'], // ADR-925 : law default ; ADR-954.3 : applied even while in legal review (its review status travels with the result, never presented as validated)
                'cc' => 'night_work_start', 'policy' => 'night_work_start', 'default' => null],
            'night_work_end' => ['nature' => 'config', 'type' => 'enum', 'enum' => null, 'market' => ['rule' => 'night_work_window', 'path' => 'end'], // ADR-925 : law default ; ADR-954.3 : applied even while in legal review (its review status travels with the result, never presented as validated)
                'cc' => 'night_work_end', 'policy' => 'night_work_end', 'default' => null],
        ];
    }

    /**
     * ADR-799 — how THE COMPANY organises working time (its own policy ; never set by a JobDomain). No
     * legal value is invented : none of these has a market rule today, so the legal check of the
     * consecutive-days limit is reported as unavailable.
     */
    private function organizationCatalog(): array
    {
        return [
            'work_days_per_week' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => null, 'policy' => 'work_days_per_week', 'default' => null, 'range' => [1, 7]],
            'fixed_work_days' => ['nature' => 'config', 'type' => 'list', 'market' => null, 'cc' => null, 'policy' => 'fixed_work_days', 'default' => null],
            'shift_target_hours' => ['nature' => 'config', 'type' => 'hours', 'market' => null, 'cc' => null, 'policy' => 'shift_target_hours', 'default' => null, 'range' => [1, 24]],
            'weekly_rest_days' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => null, 'policy' => 'weekly_rest_days', 'default' => null, 'range' => [0, 7]],
            'consecutive_rest_days' => ['nature' => 'config', 'type' => 'bool', 'market' => null, 'cc' => null, 'policy' => 'consecutive_rest_days', 'default' => null],
            'max_consecutive_work_days' => ['nature' => 'config', 'type' => 'int', 'market' => null, 'cc' => 'max_consecutive_work_days', 'policy' => 'max_consecutive_work_days', 'default' => null, 'range' => [1, 13]],
            'consecutive_days_behavior' => ['nature' => 'config', 'type' => 'enum', 'enum' => ['inform', 'warn', 'block', 'approve'], 'market' => null, 'cc' => null, 'policy' => 'consecutive_days_behavior', 'default' => 'warn'],
        ];
    }

    /** @return array<string, array> keyed by rule — the company's own working-time organisation. */
    public function resolveOrganizationRules(Company $company, ?Carbon $at = null, ?EmploymentContract $contract = null): array
    {
        return $this->resolveCatalog($company, $this->organizationCatalog(), $at, $contract);
    }

    /**
     * C2.2 (ADR-907) — planning limits that are LEGAL in nature but published by no Market today : maximum worked days
     * per reference week, maximum consecutive worked days, average weekly hours over a rolling period. Read from the
     * Market (data, review status), the validated convention of the population, or a company reinforcement ; never a
     * value coded here. Kept apart from the work-time catalog so the existing screens do not list them as « to complete ».
     */
    private function planningLimitsCatalog(): array
    {
        return [
            'work_days_week_max' => ['nature' => 'legal_max', 'type' => 'int', 'market' => ['rule' => 'work_days_week_max', 'path' => 'amount'], 'cc' => 'work_days_week_max', 'policy' => null],
            'consecutive_work_days_max' => ['nature' => 'legal_max', 'type' => 'int', 'market' => ['rule' => 'consecutive_work_days_max', 'path' => 'amount'], 'cc' => 'consecutive_work_days_max', 'policy' => null],
            'weekly_hours_avg_max' => ['nature' => 'legal_max', 'type' => 'hours', 'market' => ['rule' => 'weekly_hours_avg_max', 'path' => 'amount'], 'cc' => 'weekly_hours_avg_max', 'policy' => 'weekly_hours_avg_max'],
            'weekly_hours_avg_weeks' => ['nature' => 'config', 'type' => 'int', 'market' => ['rule' => 'weekly_hours_avg_max', 'path' => 'weeks'], 'cc' => 'weekly_hours_avg_weeks', 'policy' => 'weekly_hours_avg_weeks', 'default' => null],
        ];
    }

    /** @return array<string, array> keyed by rule — C2.2 planning limits (same explainable shape as the other catalogs). */
    public function resolvePlanningLimits(Company $company, ?Carbon $at = null, ?EmploymentContract $contract = null): array
    {
        return $this->resolveCatalog($company, $this->planningLimitsCatalog(), $at, $contract);
    }

    /**
     * ADR-915 — for every catalogued rule that a convention may set : the convention rule key and the company policy key
     * that customises it (null when the company cannot). Used to tell what a convention change may update by itself.
     *
     * @return array<string, array{rule: string, policy: ?string}> keyed by convention rule key
     */
    /** ADR-921 — engine rule → company policy key (null : not configurable by a company), for every catalogue (read only) */
    public function policyMap(): array
    {
        $out = [];
        foreach ([$this->breakCatalog(), $this->workTimeCatalog(), $this->organizationCatalog(), $this->planningLimitsCatalog()] as $catalog) {
            foreach ($catalog as $key => $spec) {
                $out[$key] ??= $spec['policy'] ?? null;
            }
        }

        return $out;
    }

    public function conventionRuleMap(): array
    {
        $out = [];
        foreach ([$this->breakCatalog(), $this->workTimeCatalog(), $this->organizationCatalog(), $this->planningLimitsCatalog()] as $catalog) {
            foreach ($catalog as $key => $spec) {
                if (! empty($spec['cc'])) {
                    $out[$spec['cc']] ??= ['rule' => $key, 'policy' => $spec['policy'] ?? null];
                }
            }
        }

        return $out;
    }

    public function setOrganizationRule(Company $company, string $ruleKey, mixed $value, ?Carbon $at = null): CompanyPolicy
    {
        return $this->setRule($company, $this->organizationCatalog(), $ruleKey, $value, $at);
    }

    /** ADR-799 — what the single Workforce engine actually CONTROLS today (no false « compliant »). */
    public const CONTROLS = [
        'daily_rest_min_hours' => ['engine' => 'ShiftRuleValidator', 'when' => 'planning', 'effect' => 'block'],
        'daily_hours_max' => ['engine' => 'ShiftRuleValidator', 'when' => 'planning', 'effect' => 'block'],
        'weekly_hours_max' => ['engine' => 'ShiftRuleValidator', 'when' => 'planning', 'effect' => 'block'],
        'night_work_start' => ['engine' => 'ShiftRuleValidator', 'when' => 'planning', 'effect' => 'inform'],
        'max_consecutive_work_days' => ['engine' => 'ShiftRuleValidator', 'when' => 'planning', 'effect' => 'company_behavior'],
        'weekly_rest_min_hours' => ['engine' => 'WorkTimeComplianceChecker', 'when' => 'timesheet', 'effect' => 'report'],
        'min_duration_minutes' => ['engine' => 'clock_in', 'when' => 'clock', 'effect' => 'break_enforcement'],
    ];

    // ── Public API ─────────────────────────────────────────────────────────────────────────

    /** Resolved break spec flattened for a client (values + policy only ; no provenance). */
    public function breakRulesForClient(Company $company): array
    {
        $spec = $this->resolveBreakRules($company);

        return [
            'min_duration_minutes' => $spec['min_duration_minutes']['value'] ?? null,
            'target_duration_minutes' => $spec['target_duration_minutes']['value'] ?? null,
            'max_duration_minutes' => $spec['max_duration_minutes']['value'] ?? null,
            'enforcement' => $spec['enforcement']['value'] ?? 'signaled',
            'early_resume_policy' => $spec['early_resume_policy']['value'] ?? 'warn',
            'paid' => $spec['paid']['value'] ?? false,
            'included_in_worktime' => $spec['included_in_worktime']['value'] ?? false,
        ];
    }

    /** @return array<string, array> keyed by rule — explainable resolved break spec. */
    public function resolveBreakRules(Company $company, ?Carbon $at = null, ?EmploymentContract $contract = null): array
    {
        return $this->resolveCatalog($company, $this->breakCatalog(), $at, $contract);
    }

    /** @return array<string, array> keyed by rule — explainable resolved work-time spec. */
    public function resolveWorkTimeRules(Company $company, ?Carbon $at = null, ?EmploymentContract $contract = null): array
    {
        return $this->resolveCatalog($company, $this->workTimeCatalog(), $at, $contract);
    }

    public function breakTargetMinutes(Company $company, ?Carbon $at = null, ?EmploymentContract $contract = null): ?int
    {
        $v = $this->resolveBreakRules($company, $at, $contract)['target_duration_minutes']['value'] ?? null;

        return $v !== null ? (int) $v : null;
    }

    /** Set a configurable break-rule Company override, enforcing mutability + legal bounds. */
    public function setBreakRule(Company $company, string $ruleKey, mixed $value, ?Carbon $at = null): CompanyPolicy
    {
        return $this->setRule($company, $this->breakCatalog(), $ruleKey, $value, $at);
    }

    /** Set a configurable work-time Company override, enforcing mutability + legal bounds. */
    public function setWorkTimeRule(Company $company, string $ruleKey, mixed $value, ?Carbon $at = null): CompanyPolicy
    {
        return $this->setRule($company, $this->workTimeCatalog(), $ruleKey, $value, $at);
    }

    // ── Engine ───────────────────────────────────────────────────────────────────────────

    private function resolveCatalog(Company $company, array $catalog, ?Carbon $at, ?EmploymentContract $contract): array
    {
        $at ??= now();
        $resolved = [];
        foreach ($catalog as $key => $spec) {
            $resolved[$key] = $this->resolveRule($company, $key, $spec, $at, $contract, $resolved);
        }

        return $resolved;
    }

    /**
     * Resolve one rule across layers with normative semantics.
     * $alreadyResolved lets a rule reference a sibling (e.g. target defaults to min).
     */
    private function resolveRule(Company $company, string $key, array $spec, Carbon $at, ?EmploymentContract $contract, array $alreadyResolved): array
    {
        $chain = [];
        $subdivision = $this->subdivisionFor($company, $contract);

        // Layer 1 — Market legal baseline (C1 : the subdivision's own version first, else the national one).
        $legal = $this->readMarket($company, $spec, $at, $subdivision);
        if ($legal !== null) {
            $chain[] = ['layer' => 'market_law', 'value' => $legal['value'], 'reference' => $legal['reference'], 'review_status' => $legal['review_status'], 'scope' => $legal['scope']];
        }
        // C1 — the mode carried by the dated Market version (D46), else the behaviour coded here (legacy, to review).
        [$nature, $mode, $modeOrigin, $favourable] = $this->modeOf($spec, $legal);

        // Layer 2 — Convention collective (applicable to the contract, else Company default) : VALIDATED only.
        $cc = $this->readConvention($company, $spec, $at, $contract);
        $discarded = [];
        if ($cc !== null && ! empty($cc['discarded'])) {
            $reason = is_string($cc['discarded']) ? $cc['discarded'] : 'not_validated';
            $chain[] = ['layer' => 'convention', 'value' => $cc['value'], 'reference' => $cc['reference'], 'discarded' => $reason, 'population' => $cc['population'] ?? null];
            $discarded[] = ['layer' => 'convention', 'ignored_value' => $cc['value'], 'reason' => $reason];
            $cc = null;
        } elseif ($cc !== null) {
            $chain[] = ['layer' => 'convention', 'value' => $cc['value'], 'reference' => $cc['reference'], 'override_mode' => $cc['override_mode'], 'review_status' => 'validated', 'population' => $cc['population'] ?? null];
            if (! empty($cc['population']['pending'])) {
                // ADR-916 : the validated value keeps applying, the newer text awaits the legal review — said, never assumed
                $discarded[] = ['layer' => 'convention', 'reason' => 'superseded_pending_review', 'pending' => $cc['population']['pending']];
            }
        }

        // (ADR-799 : plus de couche JobDomain — le métier ne fixe pas l'organisation du temps de travail.)
        $jobdomain = null;

        // Layer 4 — Company configurable override.
        $companyVal = $this->readCompanyPolicy($company, $spec, $at, 'admin_manual');
        if ($companyVal !== null) {
            $chain[] = ['layer' => 'company', 'value' => $companyVal['value']];
        }

        // (Layers 5/6 — contract-specific derogations / individual — extensible; the applicable CC
        //  is already selected from the contract above. No per-contract policy store yet.)

        $res = in_array($mode, [ArticulationMode::SUPPLEMENTARY, ArticulationMode::COMPANY_PRIMACY, ArticulationMode::BRANCH_LOCKED, ArticulationMode::CONTRACT_FAVOUR], true)
            ? $this->combineMode($mode, $favourable, $spec, $chain, $legal, $cc, $companyVal)
            : $this->combine($nature, $spec, $key, $chain, $legal, $cc, $jobdomain, $companyVal, $alreadyResolved);
        $res['conflicts'] = [...($res['conflicts'] ?? []), ...$discarded];
        $res['articulation'] = ['mode' => $mode, 'origin' => $modeOrigin];
        $res['market_review_status'] = $legal['review_status'] ?? null;
        $res['review_status'] = match ($res['source']) { 'market_law' => $legal['review_status'] ?? null, 'convention' => 'validated', default => null };
        $res['scope'] = $legal['scope'] ?? null;

        return $res;
    }

    /** C1 — [nature for the historical combine, mode, origin (version|legacy), favourable direction]. */
    private function modeOf(array $spec, ?array $legal): array
    {
        $path = $spec['market']['path'] ?? null;
        $art = ($path && isset($legal['articulation'][$path])) ? $legal['articulation'][$path] : null;
        if ($art === null) {
            return [$spec['nature'], ArticulationMode::FROM_NATURE[$spec['nature']] ?? ArticulationMode::COMPANY_CONFIG, 'legacy', null];
        }
        $nature = [ArticulationMode::PUBLIC_ORDER => 'fixed_legal', ArticulationMode::FLOOR => 'legal_min', ArticulationMode::CEILING => 'legal_max', ArticulationMode::COMPANY_CONFIG => 'config'][$art['mode']] ?? $spec['nature'];

        return [$nature, $art['mode'], 'version', $art['favourable'] ?? null];
    }

    /**
     * C1 — modes that need an agreement or a direction. No company AGREEMENT store exists yet (D25, later lot) : a
     * unilateral Company setting is never an agreement, it is ignored and reported (requires_agreement).
     */
    private function combineMode(string $mode, ?string $favourable, array $spec, array $chain, ?array $legal, ?array $cc, ?array $companyVal): array
    {
        $legalVal = $legal['value'] ?? null;
        $conflicts = [];
        $pick = function ($v, $src, $ref, $from) use ($spec, $chain, &$conflicts) {
            return $this->out($v, $src, $ref, $spec['policy'] ? 'configurable' : 'mandatory', 'configured', $from, $chain, $conflicts);
        };
        $better = fn ($a, $b) => $favourable === 'lower' ? ((float) $a < (float) $b) : ((float) $a > (float) $b);

        if ($mode === ArticulationMode::SUPPLEMENTARY || $mode === ArticulationMode::COMPANY_PRIMACY) {
            if ($companyVal !== null && $companyVal['value'] !== null) {
                $conflicts[] = ['layer' => 'company', 'ignored_value' => $companyVal['value'], 'reason' => 'requires_agreement'];
            }
            if ($cc !== null && $cc['value'] !== null) {
                return $pick($cc['value'], 'convention', $cc['reference'] ?? null, $cc['effective_from'] ?? null);
            }

            return $legalVal !== null ? $pick($legalVal, 'market_law', $legal['reference'], $legal['effective_from'])
                : $this->out(null, 'to_complete', null, 'to_complete', 'to_complete', null, $chain, $conflicts);
        }

        // branch_locked : the convention value, the company may only do better ; contract_favour : better only.
        $base = $mode === ArticulationMode::BRANCH_LOCKED && $cc !== null && $cc['value'] !== null
            ? [$cc['value'], 'convention', $cc['reference'] ?? null, $cc['effective_from'] ?? null]
            : [$legalVal, $legalVal !== null ? 'market_law' : 'to_complete', $legal['reference'] ?? null, $legal['effective_from'] ?? null];
        if ($companyVal !== null && $companyVal['value'] !== null) {
            if ($base[0] === null || $better($companyVal['value'], $base[0])) {
                $base = [$companyVal['value'], 'company', null, $companyVal['effective_from'] ?? null];
            } else {
                $conflicts[] = ['layer' => 'company', 'ignored_value' => $companyVal['value'], 'reason' => 'less_favorable_than_legal'];
            }
        }

        return $base[0] === null ? $this->out(null, 'to_complete', null, 'to_complete', 'to_complete', null, $chain, $conflicts) : $pick(...$base);
    }

    /**
     * C1 — the Market subdivision of the context : the contract's work location → its establishment (D07, D53) ;
     * else the company's primary establishment ; else none (national versions only).
     */
    public function subdivisionFor(Company $company, ?EmploymentContract $contract): ?string
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('workforce_establishments')) {
            return null;
        }
        // C2 : the contract's establishment of attachment first (D07), else the establishment of its place of work
        $locId = $contract?->metadata['work_location_id'] ?? null;
        $estId = $contract?->establishment_id ?: ($locId ? \Illuminate\Support\Facades\DB::table('workforce_work_locations')->where('company_id', $company->id)->where('id', $locId)->value('establishment_id') : null);
        $q = \Illuminate\Support\Facades\DB::table('workforce_establishments')->where('company_id', $company->id)->whereNull('archived_at');

        return $estId ? (clone $q)->where('id', $estId)->value('subdivision_key') : $q->where('is_primary', true)->value('subdivision_key');
    }

    private function combine(string $nature, array $spec, string $key, array $chain, ?array $legal, ?array $cc, ?array $jobdomain, ?array $companyVal, array $alreadyResolved): array
    {
        $legalVal = $legal['value'] ?? null;
        $legalRef = $legal['reference'] ?? null;
        $legalFrom = $legal['effective_from'] ?? null;

        if ($nature === 'fixed_legal') {
            return $legalVal !== null
                ? $this->out($legalVal, 'market_law', $legalRef, 'mandatory', 'configured', $legalFrom, $chain)
                : $this->out(null, 'to_complete', null, 'to_complete', 'to_complete', null, $chain);
        }

        if ($nature === 'legal_min' || $nature === 'legal_max') {
            // Start from the legal bound, then apply only MORE-FAVORABLE layer values.
            $best = $legalVal;
            $source = $legalVal !== null ? 'market_law' : 'to_complete';
            $reference = $legalRef;
            $from = $legalFrom;
            $conflicts = [];

            foreach ([['convention', $cc], ['jobdomain', $jobdomain], ['company', $companyVal]] as [$layerName, $layer]) {
                if ($layer === null || $layer['value'] === null) {
                    continue;
                }
                $v = $layer['value'];
                if ($best === null) {
                    $best = $v;
                    $source = $layerName;
                    $reference = $layer['reference'] ?? null;
                    $from = $layer['effective_from'] ?? $from;

                    continue;
                }
                $moreFavorable = $nature === 'legal_min' ? ($v > $best) : ($v < $best);
                if ($moreFavorable) {
                    $best = $v;
                    $source = $layerName;
                    $reference = $layer['reference'] ?? null;
                    $from = $layer['effective_from'] ?? $from;
                } else {
                    // Less favorable than the legal/established bound → ignored + flagged.
                    $conflicts[] = ['layer' => $layerName, 'ignored_value' => $v, 'reason' => 'less_favorable_than_legal'];
                }
            }

            if ($best === null) {
                return $this->out(null, 'to_complete', null, 'to_complete', 'to_complete', null, $chain, $conflicts);
            }
            // legal_min with only the legal layer = mandatory floor; a configurable Company override
            // that is more favorable keeps it adjustable upward. Mutability reflects whether a
            // Company policy key exists for this rule.
            $mutability = $spec['policy'] ? 'configurable' : 'mandatory';

            return $this->out($best, $source, $reference, $mutability, 'configured', $from, $chain, $conflicts);
        }

        // nature === 'config' : highest-priority layer with a value wins (company > jobdomain > cc).
        foreach ([['company', $companyVal], ['jobdomain', $jobdomain], ['convention', $cc]] as [$layerName, $layer]) {
            if ($layer !== null && $layer['value'] !== null) {
                $value = $this->clamp($spec, $layer['value'], $alreadyResolved);

                return $this->out($value, $layerName, $layer['reference'] ?? null, 'configurable', 'configured', $layer['effective_from'] ?? null, $chain);
            }
        }

        // A config rule that has a legal baseline uses it as the (editable) default value.
        if ($legalVal !== null) {
            return $this->out($legalVal, 'market_law', $legalRef, 'configurable', 'default', $legalFrom, $chain);
        }

        // No layer set it → default (sibling-derived, explicit default, or to_complete).
        if (array_key_exists('default_from', $spec)) {
            $def = $alreadyResolved[$spec['default_from']]['value'] ?? null;
            if ($def !== null) {
                return $this->out($def, 'default', null, 'configurable', 'default', null, $chain);
            }
        }
        if (array_key_exists('default', $spec)) {
            $def = $spec['default'];

            return $this->out($def, $def === null ? 'to_complete' : 'default', null, 'configurable', $def === null ? 'to_complete' : 'default', null, $chain);
        }

        return $this->out(null, 'to_complete', null, 'configurable', 'to_complete', null, $chain);
    }

    private function clamp(array $spec, mixed $value, array $alreadyResolved): mixed
    {
        if (isset($spec['clamp_min']) && is_numeric($value)) {
            $min = $alreadyResolved[$spec['clamp_min']]['value'] ?? null;
            if ($min !== null && (int) $value < (int) $min) {
                return (int) $min; // never below the legal floor
            }
        }

        return $value;
    }

    // ── Layer readers ──────────────────────────────────────────────────────────────────────

    private function readMarket(Company $company, array $spec, Carbon $at, ?string $subdivision = null): ?array
    {
        if (empty($spec['market']) || ! $company->market_key) {
            return null;
        }
        $rule = MarketRuleSet::applicable($company->market_key, self::DOMAIN, $spec['market']['rule'], $at, $subdivision);
        if (! $rule) {
            return null;
        }
        $raw = is_array($rule->value) ? ($rule->value[$spec['market']['path']] ?? null) : null;
        if ($raw === null) {
            return null;
        }
        $value = isset($spec['market']['scale']) ? (int) $raw * $spec['market']['scale'] : $raw;

        return ['value' => $value, 'reference' => $rule->reference, 'effective_from' => $rule->effective_from?->toDateString(),
            'review_status' => $rule->effectiveReviewStatus(), 'articulation' => $rule->articulation, 'scope' => $rule->scope ?? MarketRuleSet::NATIONAL];
    }

    /**
     * C2.1 — the applicable convention (ApplicableConvention : justified contract exception → establishment → company),
     * then the variant of the provision whose POPULATION matches the employee (ConventionPopulation) ; a conflict or an
     * unverifiable population applies nothing. C1 : the selected variant applies only once validated.
     */
    private function readConvention(Company $company, array $spec, Carbon $at, ?EmploymentContract $contract): ?array
    {
        if (empty($spec['cc'])) {
            return null;
        }
        $applicable = \App\Core\Workforce\Conventions\ApplicableConvention::resolve($company, $contract);
        if (! $applicable['id']) {
            return null;
        }
        $rules = ConventionCollectiveRule::where('convention_collective_id', $applicable['id'])
            ->domain(self::DOMAIN)
            ->forRule($spec['cc'])
            ->activeAt($at)
            ->get();
        $rules = \App\Core\Workforce\Conventions\ConventionPopulation::inScope($rules, $company, $contract); // ADR-927 : sub-sector
        if ($rules->isEmpty()) {
            return null;
        }
        // ADR-916 : a pending (unvalidated) new version keeps the former validated one applying, flagged — never a silent loss
        $sel = \App\Core\Workforce\Conventions\ConventionPopulation::selectApplicable($rules, \App\Core\Workforce\Conventions\ConventionPopulation::profile($contract, $company));
        $population = ['verdict' => $sel['verdict'], 'candidates' => $sel['candidates'], 'convention' => $applicable, 'pending' => $sel['pending']];
        $rule = $sel['rule'];
        if (! $rule) {
            return $sel['verdict'] === 'none' ? null
                : ['value' => null, 'reference' => null, 'override_mode' => null, 'effective_from' => null, 'discarded' => 'population_'.$sel['verdict'], 'population' => $population];
        }
        $value = is_array($rule->value) ? ($rule->value['amount'] ?? reset($rule->value)) : $rule->value;

        return ['value' => $value, 'reference' => $rule->reference, 'override_mode' => $rule->override_mode, 'effective_from' => $rule->effective_from?->toDateString(),
            'discarded' => $rule->isApplicable() ? false : 'not_validated', 'population' => $population]; // C1 : validated only
    }

    private function readCompanyPolicy(Company $company, array $spec, Carbon $at, string $source): ?array
    {
        if (empty($spec['policy'])) {
            return null;
        }
        $p = CompanyPolicy::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->domain(self::DOMAIN)
            ->forKey($spec['policy'])
            ->where('source', $source)
            ->activeAt($at)
            ->orderByDesc('effective_from')
            ->first();
        if (! $p || $p->value === null) {
            return null;
        }

        return ['value' => $p->value, 'effective_from' => $p->effective_from?->toDateString()];
    }

    private function out(mixed $value, string $source, ?string $reference, string $mutability, string $status, ?string $from, array $chain, array $conflicts = []): array
    {
        return [
            'value' => $value,
            'source' => $source,
            'reference' => $reference,
            'mutability' => $mutability,
            'status' => $status,
            'effective_from' => $from,
            'chain' => $chain,
            'conflicts' => $conflicts,
        ];
    }

    // ADR-914 phase A (FA-31) — a Company never reads an internal rule key : the rule is named by its label
    // (planning_compliance.rules.*), or generically when no label exists.
    private function ruleLabel(string $ruleKey): string
    {
        $key = "planning_compliance.rules.{$ruleKey}";
        $label = __($key);

        return $label !== $key ? $label : __('workforce_errors.this_rule');
    }

    // ── Setters (guarded) ────────────────────────────────────────────────────────────────

    private function setRule(Company $company, array $catalog, string $ruleKey, mixed $value, ?Carbon $at): CompanyPolicy
    {
        $at ??= now();
        if (! isset($catalog[$ruleKey])) {
            throw new \DomainException(__('workforce_errors.unknown_rule', ['p1' => $this->ruleLabel($ruleKey)]));
        }
        $spec = $catalog[$ruleKey];
        $resolved = $this->resolveCatalog($company, $catalog, $at, null);

        if (($resolved[$ruleKey]['mutability'] ?? null) === 'mandatory' || empty($spec['policy'])) {
            throw new \DomainException(__('workforce_errors.rule_is_mandatory_legal_and_cannot_be', ['p1' => $this->ruleLabel($ruleKey)]));
        }
        // C1 — the mode of the dated Market version governs what a unilateral Company setting may do.
        [$nature, $mode, , $favourable] = $this->modeOf($spec, $this->readMarket($company, $spec, $at));
        if ($value !== null && $mode === ArticulationMode::PUBLIC_ORDER) {
            throw new \DomainException(__('workforce_errors.rule_is_mandatory_legal_and_cannot_be', ['p1' => $this->ruleLabel($ruleKey)]));
        }
        if ($value !== null && in_array($mode, [ArticulationMode::SUPPLEMENTARY, ArticulationMode::COMPANY_PRIMACY], true)) {
            throw new \DomainException(__('workforce_errors.can_only_be_changed_by_a_collective', ['p1' => $this->ruleLabel($ruleKey)]));
        }
        if ($value !== null && in_array($mode, ArticulationMode::NEED_DIRECTION, true)) {
            $nature = $favourable === 'lower' ? 'legal_max' : 'legal_min';
        }
        $spec['nature'] = $nature;
        // ADR-799 : une valeur moins favorable qu'un minimum / maximum LÉGAL VÉRIFIÉ est refusée (jamais
        // présentée comme conforme) ; sans référence légale vérifiée, elle est acceptée mais signalée.
        if ($value !== null && in_array($spec['nature'], ['legal_min', 'legal_max'], true)) {
            $legal = $this->readMarket($company, $spec, $at);
            if ($legal !== null && $legal['value'] !== null && ($legal['reference'] ?? null)) {
                $worse = $spec['nature'] === 'legal_min' ? ((float) $value < (float) $legal['value']) : ((float) $value > (float) $legal['value']);
                if ($worse) {
                    throw new \DomainException(__('workforce_errors.is_less_favorable_than_the_applicable_legal', ['p1' => $this->ruleLabel($ruleKey), 'p2' => $value, 'p3' => $legal['value'], 'p4' => $legal['reference']]));
                }
            }
        }
        if ($value !== null && isset($spec['range']) && ((float) $value < $spec['range'][0] || (float) $value > $spec['range'][1])) {
            throw new \DomainException(__('workforce_errors.must_be_between_and', ['p1' => $this->ruleLabel($ruleKey), 'p2' => $spec['range'][0], 'p3' => $spec['range'][1]]));
        }
        if ($value !== null && ($spec['type'] ?? null) === 'enum' && ! empty($spec['enum']) && ! in_array($value, $spec['enum'], true)) {
            throw new \DomainException("'{$ruleKey}' must be one of ".implode(', ', $spec['enum']).'.');
        }
        // legal floor / ceiling bounds.
        if ($value !== null && isset($spec['clamp_min'])) {
            $min = $resolved[$spec['clamp_min']]['value'] ?? null;
            if ($min !== null && (int) $value < (int) $min) {
                throw new \DomainException(__('workforce_errors.cannot_be_below_the_legal_minimum', ['p1' => $this->ruleLabel($ruleKey), 'p2' => $value, 'p3' => $min]));
            }
        }

        return app(\App\Core\Policies\CompanyPolicyResolver::class)
            ->set($company->id, self::DOMAIN, $spec['policy'], $value, 'admin_manual', $at);
    }
}
