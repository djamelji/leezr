<?php

namespace App\Modules\Workforce\Contract;

use App\Company\RBAC\CompanyRole;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * C2 (ADR-907) — THE reader of the regulatory context of an employee at a date. It never decides anything new : it
 * reads the dated contractual situation (ContractSituation, signed amendments whose date is reached included), the
 * company's confirmed convention, the establishment and its subdivision, and the rules the EXISTING engine resolves
 * (value, source, review status). Five notions are kept apart and none is deduced from another : the company's trade
 * (JobDomain, no regulatory effect), the position (JobRole), the convention, the contractual regime and the access
 * role (RBAC, no regulatory effect). An empty value of an older contract is PROPOSED, never imposed.
 */
final class RegulatoryContext
{
    public function __construct(private readonly WorkforceRuleResolver $rules) {}

    public function at(Employee $employee, string $date): array
    {
        $day = CarbonImmutable::parse($date)->toDateString();
        $company = Company::query()->findOrFail($employee->company_id);
        $situation = ContractSituation::at($employee, $day, includeSigned: true);
        $warnings = [];

        $out = [
            'date' => $day,
            'trade' => $this->trade($company),
            'access' => $this->access($employee),
            'contract' => null, 'regime' => null, 'classification' => null, 'establishment' => null, 'convention' => null,
            'position' => null, 'rules' => [], 'market' => ['key' => $company->market_key ?? null, 'subdivision' => null],
        ];
        if ($situation === null) {
            $out['warnings'] = ['no_contract'];

            return $out;
        }
        /** @var EmploymentContract $contract */
        $contract = $situation['contract'];
        $v = $situation['values'];
        $o = $situation['origins'];
        $origin = fn (string $f) => $this->origin($o[$f] ?? null, (int) $company->id);

        $out['contract'] = ['id' => $contract->id, 'type' => $contract->contract_type, 'status' => $contract->status,
            'start_date' => $v['start_date'], 'end_date' => $v['end_date']];
        $out['position'] = ['job_role_id' => $v['job_role_id'], 'title' => $v['job_role_id'] ? JobRole::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($v['job_role_id'])->value('title') : null,
            'origin' => $origin('job_role_id')];

        // the dated contract the engine reads (never saved)
        $dated = $contract->replicate();
        $dated->id = $contract->id;
        $dated->convention_collective_id = $v['convention_collective_id'];
        $dated->weekly_hours = $v['weekly_hours'];
        $dated->work_model_key = $v['work_model_key'];
        $dated->metadata = array_merge($contract->metadata ?? [], ['work_location_id' => $v['work_location_id']]);

        // establishment of attachment : explicit, else deduced (place, then primary) — proposed only
        $estId = $v['establishment_id'];
        $estStatus = $estId ? 'confirmed' : null;
        if (! $estId) {
            $fromPlace = $v['work_location_id'] ? DB::table('workforce_work_locations')->where('company_id', $company->id)->where('id', $v['work_location_id'])->value('establishment_id') : null;
            $estId = $fromPlace ?: Establishment::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('archived_at')->where('is_primary', true)->value('id');
            $estStatus = $estId ? ($fromPlace ? 'proposed_from_place' : 'proposed_primary') : 'none';
            // ADR-954.4 (A) — a Company with ONE establishment : the person belongs to it (the engines already read it,
            // WorkforceRuleResolver::subdivisionFor) — said as deduced, not a task ; several establishments stay a question
            if ($estId && ! $fromPlace && Establishment::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('archived_at')->count() === 1) {
                $estStatus = 'deduced_single';
            } else {
                $warnings[] = $estId ? 'establishment_to_confirm' : 'no_establishment';
            }
        }
        $est = $estId ? Establishment::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($estId)->first() : null;
        $dated->establishment_id = $estId;
        $out['establishment'] = ['id' => $est?->id, 'name' => $est?->name, 'legal_identifier' => $est?->legal_identifier,
            'subdivision' => $est?->subdivision_key, 'timezone' => $est?->timezone, 'status' => $estStatus,
            'origin' => $v['establishment_id'] ? $origin('establishment_id') : null];
        $out['market']['subdivision'] = $this->rules->subdivisionFor($company, $dated);

        // C2.1 — the convention resolved exactly as the engines do (ApplicableConvention on the contract AS IT STANDS at the
        // date : justified contract exception → establishment → company) ; never the JobDomain, never the position
        $engineContract = \App\Modules\Workforce\Contract\Amendments\DatedContract::at($employee, $day);
        $applicable = \App\Core\Workforce\Conventions\ApplicableConvention::resolve($company, $engineContract);
        $cc = $applicable['id'] ? ConventionCollective::query()->find($applicable['id']) : null;
        $ccOrigin = ['kind' => $applicable['origin'], 'reason' => $applicable['reason'], 'activity' => $applicable['activity']]
            + (str_starts_with($applicable['origin'], 'contract') ? (array) $origin('convention_collective_id') : []);
        $ccOrigin['kind'] = $applicable['origin'];
        $profile = \App\Core\Workforce\Conventions\ConventionPopulation::profile($engineContract);
        $provisions = $cc ? $this->provisions($cc->id, $day, $profile) : [];
        $out['convention'] = ['id' => $cc?->id, 'idcc' => $cc?->idcc, 'name' => $cc?->short_name ?? $cc?->full_name, 'origin' => $ccOrigin,
            'catalogue_verified' => $cc?->verified_at !== null,
            'rules' => ['validated' => collect($provisions)->where('outcome', 'applied')->count(), 'not_validated' => collect($provisions)->where('outcome', 'not_validated')->count()]];
        $out['population'] = $profile;
        $out['provisions'] = $provisions;
        // ADR-950.2 — the sub-sector named as published (« Transport de déménagement »), never its slug, in the provision labels
        $out['scope_labels'] = $cc ? \App\Core\Workforce\ConventionCollectiveRule::where('convention_collective_id', $cc->id)->whereNotNull('annex')->pluck('annex')
            ->unique()->mapWithKeys(fn ($a) => [\App\Modules\Workforce\Conventions\Extraction\ArticleContext::slugOf((string) $a) => (string) $a])->all() : [];
        if ($applicable['origin'] === 'company_unconfirmed') {
            $warnings[] = 'convention_unconfirmed';
        }
        if ($applicable['origin'] === 'contract_unjustified') {
            $warnings[] = 'convention_exception_unjustified';
        }

        // rules resolved by the existing engine at the date (value, source, review status) — nothing invented
        $resolved = $this->rules->resolveWorkTimeRules($company, Carbon::parse($day), $engineContract); // C2.1 : the very contract the engines read
        foreach (['weekly_hours_reference', 'weekly_hours_max', 'daily_hours_max'] as $k) {
            if (isset($resolved[$k])) {
                $r = $resolved[$k];
                $out['rules'][$k] = ['value' => $r['value'], 'source' => $r['source'], 'reference' => $r['reference'], 'review_status' => $r['review_status'] ?? null, 'status' => $r['status']];
            }
        }

        // ADR-954 (S) — ONE honest coverage state for the frame (replaces the fixed « no legal check » line) : the national
        // rules the engines read are « indicative » until validated ; the convention's provisions are « pending » while none
        // is validated. Never « compliant ».
        // the CONVENTION's validated rules at the date (not the ones that happen to apply to this person)
        $ccRules = $cc ? \App\Core\Workforce\ConventionCollectiveRule::where('convention_collective_id', $cc->id)->activeAt($day)->get() : collect();
        $ccValidated = $ccRules->filter(fn ($r) => $r->isApplicable())->count();
        $out['convention']['validated_rules'] = $ccValidated;
        $marketStatuses = collect($out['rules'] ?? [])->pluck('review_status')->filter();
        $out['coverage'] = [
            'market' => $marketStatuses->isEmpty() ? 'none' : ($marketStatuses->every(fn ($st) => $st === \App\Core\Rules\RuleReviewStatus::VALIDATED) ? 'validated' : 'indicative'),
            'convention' => ! $cc ? 'none' : ($ccValidated === 0 ? 'pending' : ($ccValidated < $ccRules->count() ? 'partial' : 'active')),
        ];

        // regime : the work model + (hourly) base full / part time, or the package
        $reference = isset($out['rules']['weekly_hours_reference']['value']) && is_numeric($out['rules']['weekly_hours_reference']['value']) ? (float) $out['rules']['weekly_hours_reference']['value'] : null;
        $basis = $v['time_basis'];
        $basisStatus = 'confirmed';
        if ($v['work_model_key'] === 'horaire' && $basis === null) {
            $basisStatus = 'to_complete';
            if ($reference !== null && $v['weekly_hours'] !== null) {
                // ADR-954.2 (A) — the contract's hours against the resolved reference DEDUCE the regime (what the counting
                // engine already does, TimeCountingEngine) : information, not a task ; HR may still record it explicitly
                $basis = $v['weekly_hours'] < $reference ? 'part_time' : 'full_time';
                $basisStatus = 'deduced';
            } else {
                $warnings[] = 'regime_to_confirm'; // hours unknown : the only case left to complete
            }
        }
        if ($v['work_model_key'] === 'forfait_jours' && $v['forfait_days'] === null) {
            $warnings[] = 'forfait_days_missing';
        }
        $out['regime'] = [
            'work_model_key' => $v['work_model_key'], 'time_basis' => $v['work_model_key'] === 'horaire' ? $basis : null,
            'time_basis_status' => $v['work_model_key'] === 'horaire' ? $basisStatus : null,
            'weekly_hours' => $v['weekly_hours'], 'weekly_reference' => $reference,
            'forfait_days' => $v['forfait_days'],
            'origin' => $origin('work_model_key'), 'hours_origin' => $origin('weekly_hours'), 'basis_origin' => $v['time_basis'] !== null ? $origin('time_basis') : null,
        ];
        // C2.1 — the free-text category is kept ; its normalized reference is confirmed by HR (proposed when a published
        // category bears the same label — never deduced from the position or the JobDomain)
        // ADR-954.7 (D) — the normalized category only serves to apply a convention provision aimed at a category : asked
        // only once such a provision is VALIDATED (before that, nothing would change ; HR may still map it)
        $categoryNeeded = $ccRules->contains(fn ($r) => $r->isApplicable() && isset(((array) $r->population)['categories']));
        $ref = $v['category_ref_id'] ? \App\Core\Workforce\ConventionCategory::query()->find($v['category_ref_id']) : null;
        $usable = \App\Core\Workforce\ConventionCategory::usable((string) $company->market_key, $cc?->id);
        $proposal = ! $ref && $v['professional_category'] ? $usable->first(fn ($c) => mb_strtolower(trim($c->label)) === mb_strtolower(trim($v['professional_category'])) || mb_strtolower($c->key) === mb_strtolower(trim($v['professional_category']))) : null;
        $out['classification'] = ['category' => $v['professional_category'], 'coefficient' => $v['classification_coefficient'], 'label' => $v['classification'],
            'status' => ($v['professional_category'] || $v['classification_coefficient'] || $v['classification']) ? 'unverified' : 'empty',
            'origin' => $origin('professional_category'), 'grid' => null, // D01 : no validated grid → free entry, unverified
            'reference' => $ref ? ['id' => $ref->id, 'key' => $ref->key, 'label' => $ref->label, 'source' => $ref->source, 'origin' => $origin('category_ref_id')] : null,
            'reference_status' => $ref ? 'confirmed' : ($proposal ? 'proposed' : ($usable->isEmpty() ? 'none_published' : ($categoryNeeded ? 'to_map' : 'not_needed'))),
            'reference_proposal' => $proposal ? ['id' => $proposal->id, 'key' => $proposal->key, 'label' => $proposal->label] : null,
            // the categories of the convention that APPLIES to this person (and the Market's)
            'choices' => $usable->map(fn ($c) => ['id' => $c->id, 'key' => $c->key, 'label' => $c->label, 'convention' => $c->convention_collective_id !== null])->values()];
        if (! $ref && $categoryNeeded) {
            $warnings[] = 'category_not_mapped';
        }
        if ($out['classification']['status'] === 'empty') {
            $warnings[] = 'classification_empty';
        }
        // ADR-928 — who the person is for the convention (deduced / declared / to complete only when needed)
        $out['population'] = PopulationSituation::of($company, $contract, $day);
        if (collect($out['population'])->contains('status', 'to_complete')) {
            $warnings[] = 'population_to_complete';
        }
        $out['amendments'] = $situation['amendments'];
        $out['warnings'] = array_values(array_unique($warnings));

        return $out;
    }

    /**
     * C2.1 — every provision of the convention at the date, for THIS employee : the variant of his population (or why
     * none : excluded, unverifiable, conflict) and whether it applies (validated) — what the engines will do, explained.
     */
    private function provisions(int $conventionId, string $day, array $profile): array
    {
        $rules = ConventionCollectiveRule::query()->where('convention_collective_id', $conventionId)->activeAt($day)->orderBy('rule_key')->get();
        $out = [];
        foreach ($rules->groupBy(fn ($r) => $r->domain.'|'.$r->rule_key) as $versions) {
            $sel = \App\Core\Workforce\Conventions\ConventionPopulation::selectApplicable($versions, $profile); // ADR-916
            $first = $versions->first();
            $outcome = match (true) {
                $sel['pending'] !== null => 'applied_pending_review',
                $sel['rule'] !== null && $sel['rule']->isApplicable() => 'applied',
                $sel['rule'] !== null => 'not_validated',
                default => $sel['verdict'] === 'none' ? 'not_concerned' : $sel['verdict'],
            };
            $out[] = ['domain' => $first->domain, 'rule_key' => $first->rule_key, 'outcome' => $outcome, 'candidates' => $sel['candidates'], 'pending' => $sel['pending']];
        }

        return $out;
    }

    private function origin(?string $o, int $companyId): ?array
    {
        if ($o === null) {
            return null;
        }
        [$kind, $id] = array_pad(explode(':', $o, 2), 2, null);
        $date = match ($kind) {
            'contract' => EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->whereKey((int) $id)->value('start_date'),
            'amendment' => \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->whereKey((int) $id)->value('effective_date'),
            default => null,
        };

        return ['kind' => $kind, 'id' => $id ? (int) $id : null, 'date' => $date ? CarbonImmutable::parse($date)->toDateString() : null];
    }

    private function trade(Company $company): array
    {
        $jd = $company->jobdomain_key ? Jobdomain::query()->where('key', $company->jobdomain_key)->first() : null;

        return ['key' => $company->jobdomain_key, 'label' => $jd?->label, 'regulatory_effect' => false];
    }

    private function access(Employee $employee): array
    {
        $roleId = $employee->user_id ? Membership::query()->where('company_id', $employee->company_id)->where('user_id', $employee->user_id)->value('company_role_id') : null;
        $role = $roleId ? CompanyRole::query()->where('company_id', $employee->company_id)->whereKey($roleId)->first(['id', 'name', 'key']) : null;

        return ['has_account' => (bool) $employee->user_id, 'role' => $role?->name, 'regulatory_effect' => false];
    }

    /** What the contract forms offer : the company's establishments, its confirmed convention and the categories already in use. */
    public function companyOptions(int $companyId): array
    {
        $company = Company::query()->findOrFail($companyId);
        $cc = $company->default_convention_collective_id ? ConventionCollective::query()->find($company->default_convention_collective_id) : null;

        return [
            'establishments' => Establishment::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('archived_at')->orderByDesc('is_primary')->orderBy('name')->get(['id', 'name', 'is_primary', 'subdivision_key', 'timezone']),
            'company_convention' => ['id' => $cc?->id, 'idcc' => $cc?->idcc, 'name' => $cc?->short_name ?? $cc?->full_name, 'confirmed' => $company->convention_confirmed_at !== null],
            'category_refs' => \App\Core\Workforce\ConventionCategory::usable((string) $company->market_key, $cc?->id)->map(fn ($c) => ['id' => $c->id, 'key' => $c->key, 'label' => $c->label, 'convention' => $c->convention_collective_id !== null])->values(),
            // ADR-938 : the trade's proposals for the company (+ its confirmed one) ; another one = explicit search + reason
            'conventions' => ConventionCollective::query()->whereIn('id', collect(app(\App\Modules\Workforce\Conventions\ConventionDiscovery::class)->forCompany($company)['candidates'])->pluck('id')
                ->merge(array_filter([$cc?->id]))->all())->orderBy('idcc')->get(['id', 'idcc', 'short_name']),
            'categories_in_use' => EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->whereNotNull('professional_category')->distinct()->orderBy('professional_category')->pluck('professional_category'),
        ];
    }
}
