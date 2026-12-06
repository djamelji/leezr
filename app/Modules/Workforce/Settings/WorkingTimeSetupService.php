<?php

namespace App\Modules\Workforce\Settings;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Support\WeekStartResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-799 — the COMPANY configures how it organises working time (step « Temps de travail » of the
 * existing Workforce assistant). Five sections : A framework (market, convention CONFIRMED by the
 * company), B rhythm, C rest, D hours, E behaviour. Pure orchestration of existing engines :
 * WorkforceRuleResolver (one resolution, legal bounds) + WeekStartResolver ; the single control point
 * stays ShiftRuleValidator. Every field says honestly whether it is CONTROLLED, only CONFIGURED, or
 * LEGALLY UNVERIFIED ; no legal value is invented, nothing is applied to existing companies.
 */
final class WorkingTimeSetupService
{
    /** field => [section, store (worktime|break|organization|week_start), label key] */
    private const FIELDS = [
        'work_days_per_week' => ['rhythm', 'organization'],
        'fixed_work_days' => ['rhythm', 'organization'],
        'weekly_hours_reference' => ['rhythm', 'worktime'],
        'week_start_day' => ['rhythm', 'week_start'],
        'daily_rest_min_hours' => ['rest', 'worktime'],
        'weekly_rest_min_hours' => ['rest', 'worktime'],
        'max_consecutive_work_days' => ['rest', 'organization'],
        'weekly_rest_days' => ['rest', 'organization'],
        'consecutive_rest_days' => ['rest', 'organization'],
        'shift_target_hours' => ['hours', 'organization'],
        'target_duration_minutes' => ['hours', 'break'],
        'night_work_start' => ['hours', 'worktime'],
        'night_work_end' => ['hours', 'worktime'],
        'consecutive_days_behavior' => ['behavior', 'organization'],
        'enforcement' => ['behavior', 'break'],
        'early_resume_policy' => ['behavior', 'break'],
    ];

    public function __construct(private Company $company) {}

    public function describe(): array
    {
        $r = app(WorkforceRuleResolver::class);
        $resolved = ['worktime' => $r->resolveWorkTimeRules($this->company), 'break' => $r->resolveBreakRules($this->company),
            'organization' => $r->resolveOrganizationRules($this->company)];
        $week = WeekStartResolver::describe($this->company, true);
        $sections = ['rhythm' => [], 'rest' => [], 'hours' => [], 'behavior' => []];
        foreach (self::FIELDS as $key => [$section, $store]) {
            if ($store === 'week_start') {
                $sections[$section][] = ['key' => $key, 'value' => $this->company->week_start_day, 'effective' => $week['week_start_day'] ?? null,
                    'source' => $this->company->week_start_day === null ? 'default' : 'company', 'status' => 'configured', 'legal' => null, 'options' => [0, 1, 2, 3, 4, 5, 6]];

                continue;
            }
            $rule = $resolved[$store][$this->ruleKey($key)] ?? null;
            $legal = collect($rule['chain'] ?? [])->firstWhere('layer', 'market_law');
            $sections[$section][] = [
                'key' => $key, 'value' => $rule['value'] ?? null, 'source' => $rule['source'] ?? 'to_complete', 'mutability' => $rule['mutability'] ?? 'configurable',
                // Légal / conventionnel : valeur et référence vérifiées, jamais inventées.
                'legal' => $legal ? ['value' => $legal['value'], 'reference' => $legal['reference'] ?? null] : null,
                'conflicts' => $rule['conflicts'] ?? [],
                'status' => $this->status($key, $rule, $legal),
                'options' => $this->options($key),
            ];
        }

        return ['framework' => $this->framework(), 'sections' => $sections,
            'contracts' => $this->contractVariants(), 'not_supported' => ['rotations', 'per_site_rules', 'per_population_rhythm']];
    }

    /**
     * A : market + the conventions the TRADE proposes for the company's activity (ADR-938 : managed candidates, each with
     * its evidence) vs the one the company CONFIRMED. No unfiltered list of the market : another convention is found by an
     * explicit search and needs a justification.
     */
    public function framework(): array
    {
        $market = $this->company->market_key;
        $discovery = app(\App\Modules\Workforce\Conventions\ConventionDiscovery::class)->forCompany($this->company);
        $engine = app(\App\Modules\Workforce\Conventions\ConventionCandidates::class);
        $present = fn ($cc) => $cc ? $engine->present($cc) + ['verified' => $cc->verified_at !== null, 'version' => $cc->version_label,
            'effective_from' => $cc->effective_from?->toDateString(), 'source' => $cc->legal_source_url,
            // C1 : a convention rule counts as verified (and applies) only once validated by the legal reviewer
            'verified_rules' => $cc->rules()->get()->filter(fn ($r) => $r->isApplicable())->count(), 'rules' => $cc->rules()->count()] : null;
        $legalRules = \App\Core\Markets\MarketRuleSet::query()->where('market_key', (string) $market)->where('domain', 'workforce')->get(); // national versions (C1 scope guard)
        $current = $this->company->defaultConventionCollective ?? null;
        $candidateIds = array_column($discovery['candidates'], 'id');
        $proposals = collect($discovery['candidates'])->map(fn ($c) => $present(ConventionCollective::find($c['id'])) + ['match' => $c['match'], 'explanation' => $c['explanation']]);
        if ($current && ! in_array($current->id, $candidateIds, true)) {
            $proposals->push($present($current) + ['match' => 'confirmed_outside_proposals', 'explanation' => null]);
        }

        return [
            'market' => $market,
            'legal_check' => $legalRules->whereNotNull('reference')->isNotEmpty() ? 'available' : 'unavailable',
            'legal_rules' => $legalRules->map(fn ($l) => ['key' => $l->rule_key, 'reference' => $l->reference, 'review_status' => $l->effectiveReviewStatus()])->values()->all(),
            'activity_code' => $discovery['activity_code'], 'basis' => $discovery['basis'], 'ambiguous' => $discovery['ambiguous'],
            'suggested' => $proposals->filter(fn ($c) => in_array($c['id'], $candidateIds, true))->values()->all(),
            'candidates' => array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'idcc', 'name', 'match', 'explanation', 'legal_status', 'rules_validated', 'rules_to_review'])), $discovery['candidates']),
            'single_match' => $discovery['single_match'],
            // ADR-938 : the choice list = the trade's proposals (+ the confirmed one) ; « another convention » = explicit search
            'available' => $proposals->values()->all(),
            'current' => $present($current),
            'current_still_proposed' => $current === null || in_array($current->id, $candidateIds, true),
            'justification' => $this->company->convention_justification,
            'confirmed' => $this->company->convention_confirmed_at !== null,
            'confirmed_at' => $this->company->convention_confirmed_at?->toIso8601String(),
            // A convention recorded without confirmation (legacy) is NOT applied (ADR-938) ; flagged so the company confirms.
            'unconfirmed_legacy' => $this->company->default_convention_collective_id !== null && $this->company->convention_confirmed_at === null,
        ];
    }

    /** ADR-938 — « Autre convention » : the official catalogue of the market (in force), searched by IDCC or name. */
    public function searchConventions(string $q): array
    {
        $q = trim($q);
        $engine = app(\App\Modules\Workforce\Conventions\ConventionCandidates::class);

        return ConventionCollective::query()->forMarket((string) $this->company->market_key)
            ->where(fn ($w) => $w->where('idcc', ltrim($q, '0') ?: $q)->orWhere('idcc', $q)->orWhere('short_name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%')->orWhere('full_name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%'))
            ->where(fn ($w) => $w->whereNull('effective_until')->orWhereDate('effective_until', '>=', now()))
            ->orderByRaw('CAST(idcc AS UNSIGNED)')->limit(20)->get()
            ->filter(fn ($cc) => \App\Modules\Workforce\Conventions\Sources\ConventionIdcc::isConvention((string) $cc->idcc))
            ->map(fn ($cc) => $engine->present($cc))->values()->all();
    }

    /**
     * The company confirms its applicable convention (or that none applies). Never deduced from the JobDomain. ADR-938 :
     * any real convention of the market in force may be confirmed ; one the trade does not propose needs a justification.
     * The evidence seen at confirmation is kept with it.
     */
    public function confirmConvention(?int $conventionId, ?int $actorId, ?string $justification = null, bool $strict = true): array
    {
        $basis = null;
        if ($conventionId !== null) {
            $cc = ConventionCollective::query()->forMarket((string) $this->company->market_key)
                ->where(fn ($w) => $w->whereNull('effective_until')->orWhereDate('effective_until', '>=', now()))->findOrFail($conventionId);
            abort_unless(\App\Modules\Workforce\Conventions\Sources\ConventionIdcc::isConvention((string) $cc->idcc), 422);
            $proposal = collect(app(\App\Modules\Workforce\Conventions\ConventionDiscovery::class)->forCompany($this->company)['candidates'])->firstWhere('id', $cc->id);
            // the signup (CompanyConventionSetup) offers the lookup's proposals and has no justification field : a choice outside
            // them is recorded « to justify », never refused there ; every later choice in the settings is strict
            if ($strict && $proposal === null && mb_strlen(trim((string) $justification)) < 10) {
                throw \Illuminate\Validation\ValidationException::withMessages(['justification' => [__('conventions.other_needs_justification')]]);
            }
            $basis = $proposal ? ['origin' => 'proposal', 'match' => $proposal['match'], 'evidence' => array_map(fn ($e) => array_intersect_key($e, array_flip(['type', 'code', 'article', 'share'])), $proposal['evidence'] ?? [])]
                : ['origin' => mb_strlen(trim((string) $justification)) >= 10 ? 'other' : 'other_unjustified'];
            $basis['activity_code'] = \App\Company\Fields\ReadModels\CompanyLegalIdentity::for($this->company)['naf_code'] ?? $this->company->naf_code;
            $basis['at'] = now()->toIso8601String();
        }
        // ADR-938 : a choice outside the proposals without justification (signup) is RECORDED, never confirmed — so never
        // applied (ApplicableConvention) until the company confirms it in its settings with a justification
        $toJustify = ($basis['origin'] ?? null) === 'other_unjustified';
        $this->company->forceFill(['default_convention_collective_id' => $conventionId, 'convention_confirmed_at' => $toJustify ? null : now(), 'convention_confirmed_by' => $toJustify ? null : $actorId,
            'convention_justification' => $conventionId !== null ? (trim((string) $justification) ?: null) : null, 'convention_basis' => $basis])->save();
        app(AuditLogger::class)->logCompany($this->company->id, 'workforce.convention_confirmed', 'company', (string) $this->company->id,
            ['actorId' => $actorId, 'metadata' => ['convention_collective_id' => $conventionId, 'origin' => $basis['origin'] ?? 'none', 'confirmed' => ! $toJustify]]);

        return $this->framework();
    }

    /** All-or-nothing save : every value goes through the resolver's own guards (legal bounds, ranges). */
    /** ADR-848 : named saveValues (was `save`, read as an Eloquent save by the controller invariant). */
    public function saveValues(array $values, ?int $actorId): array
    {
        $errors = [];
        DB::transaction(function () use ($values, &$errors) {
            $r = app(WorkforceRuleResolver::class);
            foreach ($values as $key => $value) {
                if (! isset(self::FIELDS[$key])) {
                    $errors[$key] = __('working_time.unknown');

                    continue;
                }
                try {
                    match (self::FIELDS[$key][1]) {
                        'worktime' => $r->setWorkTimeRule($this->company, $key, $value),
                        'break' => $r->setBreakRule($this->company, $key, $value),
                        'organization' => $r->setOrganizationRule($this->company, $key, $value),
                        'week_start' => $this->company->forceFill(['week_start_day' => $value === null ? null : (int) $value])->save(),
                    };
                } catch (\DomainException $e) {
                    $m = $e->getMessage();
                    $errors[$key] = match (true) {
                        str_contains($m, 'less favorable') => __('working_time.less_favorable'),
                        str_contains($m, 'must be between') => __('working_time.out_of_range'),
                        str_contains($m, 'must be one of') => __('working_time.not_allowed'),
                        str_contains($m, 'mandatory') => __('working_time.mandatory'),
                        default => $m,
                    };
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors); // annule tout
            }
        });
        app(AuditLogger::class)->logCompany($this->company->id, 'workforce.working_time_configured', 'company', (string) $this->company->id,
            ['actorId' => $actorId, 'metadata' => ['keys' => array_keys($values)]]);

        return $this->describe();
    }

    private function ruleKey(string $field): string
    {
        return $field;
    }

    /** controlled (by the single engine) · configured (kept, not controlled yet) · legal_unverified. */
    private function status(string $key, ?array $rule, ?array $legal): string
    {
        if (isset(WorkforceRuleResolver::CONTROLS[$key])) {
            if (in_array($key, ['daily_rest_min_hours', 'daily_hours_max', 'weekly_hours_max', 'weekly_rest_min_hours'], true) && ! $legal) {
                return 'legal_unverified';
            }

            return ($rule['value'] ?? null) === null ? 'not_set' : 'controlled';
        }

        return 'configured';
    }

    private function options(string $key): ?array
    {
        return match ($key) {
            'work_days_per_week' => [4, 5, 6],
            'fixed_work_days' => [0, 1, 2, 3, 4, 5, 6],
            'consecutive_days_behavior' => ['inform', 'warn', 'block', 'approve'],
            'enforcement' => ['signaled', 'required'],
            'early_resume_policy' => ['allow', 'warn', 'block', 'approve'],
            default => null,
        };
    }

    /** B : contracts whose rhythm differs from the company reference (the contract prevails for its holder). */
    private function contractVariants(): array
    {
        $ref = app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->company)['weekly_hours_reference']['value'] ?? null;
        $contracts = EmploymentContract::withoutGlobalScopes()->where('company_id', $this->company->id)->where('is_current', true)->whereIn('status', ['active', 'signed'])->get(['weekly_hours', 'convention_collective_id']);

        return ['current' => $contracts->count(),
            'different_weekly_hours' => $ref === null ? 0 : $contracts->filter(fn ($c) => $c->weekly_hours !== null && (float) $c->weekly_hours !== (float) $ref)->count(),
            'own_convention' => $contracts->whereNotNull('convention_collective_id')->filter(fn ($c) => (int) $c->convention_collective_id !== (int) $this->company->default_convention_collective_id)->count()];
    }
}
