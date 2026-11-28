<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Documents\DocumentTemplate;
use App\Core\Jobdomains\JobdomainPresetResolver;
use App\Core\Jobdomains\Modernization\VersionedCompanyInitializer;
use App\Core\Models\Company;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\PresetService;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use Illuminate\Support\Carbon;

/**
 * ADR-915 — THE configuration a company should have, resolved from
 *   JobDomain + country / territory + applicable convention + professional category + establishment + date.
 * Pure read : nothing is written, nothing is activated. It composes the existing engines :
 *  - modules and dependencies : JobDomain + offer (VersionedCompanyInitializer::classifyModules) — a paid module is
 *    reported « requires the offer », never activated ;
 *  - fields, documents, functions : JobDomain presets with the market overlay ;
 *  - preset families : the most specific JobDomain recommendation matching convention / territory / category / date ;
 *  - classifications : the convention's categories (shared referential, never copied) ;
 *  - contract templates : Platform templates, conditioned by convention / JobDomain / category in their metadata ;
 *  - working time, breaks, planning limits, organisation, rest, overtime thresholds : WorkforceRuleResolver
 *    (market → VALIDATED convention variant of the population → company), at the date ;
 *  - conventional provisions (leave, overtime premiums, notice, minimum pay, payroll) : ConventionPopulation, at the date.
 * A provision that is not validated, conflicting or not verifiable for the population is listed as BLOCKED with its
 * reason — never applied, never invented.
 */
final class CompanyConfigurationResolver
{
    private const PROVISION_SECTIONS = ['leave' => 'leave', 'overtime' => 'overtime', 'working_time' => 'working_time', 'notice_period' => 'contract',
        'classification' => 'classification', 'salary_minimum' => 'payroll', 'contribution' => 'payroll', 'benefit' => 'payroll', 'seniority_bonus' => 'payroll'];

    public function __construct(private readonly WorkforceRuleResolver $rules) {}

    /**
     * @param  array{company?: ?Company, jobdomain_key?: string, market_key?: string, plan_key?: string, convention_id?: ?int,
     *               category?: ?string, work_model?: ?string, time_basis?: ?string, establishment_id?: ?int, subdivision_key?: ?string, date?: string}  $ctx
     */
    public function resolve(array $ctx): array
    {
        $company = $ctx['company'] ?? null;
        $jd = (string) ($ctx['jobdomain_key'] ?? $company?->jobdomain_key);
        $market = (string) ($ctx['market_key'] ?? $company?->market_key);
        $at = Carbon::parse($ctx['date'] ?? now())->startOfDay();
        $convId = array_key_exists('convention_id', $ctx) ? ($ctx['convention_id'] ? (int) $ctx['convention_id'] : null) : ($company?->default_convention_collective_id ? (int) $company->default_convention_collective_id : null);
        $est = $company && ! empty($ctx['establishment_id']) ? Establishment::withoutGlobalScopes()->where('company_id', $company->id)->find($ctx['establishment_id']) : null;
        $subdivision = $ctx['subdivision_key'] ?? $est?->subdivision_key;
        $category = ! empty($ctx['category']) ? mb_strtolower((string) $ctx['category']) : null;
        // ADR-918 : the sub-sector within the convention (establishment, else company) ; unknown = sub-sector items not applied
        $scope = array_key_exists('scope', $ctx) ? ($ctx['scope'] ?: null) : (($est?->convention_scope ?? null) ?: ($company?->convention_scope ?: null));
        $categoryRow = $category ? ConventionCategory::usable($market, $convId)->firstWhere('key', $category) : null;

        $probe = $company ?? new Company(['jobdomain_key' => $jd, 'market_key' => $market, 'plan_key' => $ctx['plan_key'] ?? 'starter']);
        $contract = (new EmploymentContract)->forceFill(['company_id' => $company?->id, 'convention_collective_id' => $convId, 'category_ref_id' => $categoryRow?->id,
            'work_model_key' => $ctx['work_model'] ?? null, 'time_basis' => $ctx['time_basis'] ?? null, 'establishment_id' => $est?->id]);
        $presets = JobdomainPresetResolver::resolve($jd, $market);

        $out = [
            'context' => ['jobdomain_key' => $jd, 'market_key' => $market, 'subdivision_key' => $subdivision, 'convention_id' => $convId,
                'category' => $category, 'category_known' => $category === null || $categoryRow !== null, 'establishment_id' => $est?->id, 'date' => $at->toDateString()],
            'convention' => $this->convention($convId),
            'modules' => array_map(fn ($m) => ['key' => $m['key'], 'name' => $m['name'], 'offer' => in_array($m['class'], ['core', 'included'], true) ? 'included' : $m['class'], 'requires' => $m['requires'],
                'core' => $m['class'] === 'core'], // ADR-934 : the platform's base (theme, members…) is never presented as the trade's offer
                VersionedCompanyInitializer::classifyModules($presets->modules, $jd, $ctx['plan_key'] ?? $company?->plan_key)),
            'fields' => $presets->fields,
            'documents' => $presets->documents,
            'functions' => $presets->roles,
            'classifications' => ConventionCategory::usable($market, $convId)->map(fn ($c) => ['key' => $c->key, 'label' => $c->label, 'source' => $c->source,
                'reference' => $c->reference, 'of_convention' => $c->convention_collective_id !== null])->values()->all(),
            'contract_types' => EmploymentContract::CONTRACT_TYPES,
            'contract_templates' => $this->contractTemplates($jd, $convId, $category),
            'preset_families' => $this->presetFamilies($jd, $market, $convId, $subdivision, $category, $at),
            'work_time' => $this->compact($this->rules->resolveWorkTimeRules($probe, $at, $contract)),
            'breaks' => $this->compact($this->rules->resolveBreakRules($probe, $at, $contract)),
            'planning' => $this->compact($this->rules->resolvePlanningLimits($probe, $at, $contract)),
            'organization' => $this->compact($this->rules->resolveOrganizationRules($probe, $at, $contract)),
            'provisions' => $convId ? $this->provisions($convId, $at, ConventionPopulation::profile($contract), $scope) : [],
            'scope' => $scope,
            'scopes' => $convId ? $this->scopes($convId, $at) : [],
        ];
        // ADR-916 : functions (job titles by coefficient) proposed by the VALIDATED classifications of the population
        $out['convention_functions'] = collect($out['provisions']['classification'] ?? [])->filter(fn ($p) => str_starts_with($p['status'], 'applicable'))
            ->flatMap(fn ($p) => collect($p['value']['levels'] ?? [])->flatMap(fn ($l) => collect($l['jobs'] ?? [])->map(fn ($j) => ['title' => $j, 'coefficient' => $l['coefficient'], 'classification' => $p['rule_key']])))
            ->unique('title')->values()->all();
        $out['blocked'] = $this->blocked($out);

        return $out;
    }

    private function convention(?int $id): ?array
    {
        $cc = $id ? ConventionCollective::find($id) : null;
        if (! $cc) {
            return null;
        }
        $rules = $cc->rules()->get();
        $validated = $rules->filter(fn ($r) => $r->isApplicable())->count();

        return ['id' => $cc->id, 'idcc' => $cc->idcc, 'name' => $cc->short_name, 'version' => $cc->version_label, 'source_url' => $cc->legal_source_url,
            'rules_validated' => $validated, 'rules_to_review' => $rules->count() - $validated];
    }

    /** per kind, the most specific recommendation whose conditions all hold (then the latest effective one) */
    private function presetFamilies(string $jd, string $market, ?int $convId, ?string $sub, ?string $category, Carbon $at): array
    {
        $links = JobdomainPresetLink::where('jobdomain_key', $jd)->where(fn ($q) => $q->whereNull('market_key')->orWhere('market_key', $market))->get()
            ->filter(fn (JobdomainPresetLink $l) => ($l->convention_collective_id === null || $l->convention_collective_id === $convId)
                && ($l->subdivision_key === null || $l->subdivision_key === $sub)
                && (empty($l->categories) || ($category !== null && in_array($category, $l->categories, true)))
                && ($l->effective_from === null || $l->effective_from->lte($at)) && ($l->effective_until === null || $l->effective_until->gte($at)));

        return $links->groupBy('kind')->map(function ($group) {
            $l = $group->sortByDesc(fn ($x) => [$x->specificity(), (int) ($x->market_key !== null), $x->effective_from?->toDateString() ?? ''])->first();
            $versions = PresetService::familyVersions($l->kind, $l->family_key);
            $v = $l->pinned_version ? $versions->firstWhere('version', $l->pinned_version) : $versions->firstWhere('status', 'published');

            return ['kind' => $l->kind, 'family_key' => $l->family_key, 'version' => $v?->version, 'usable' => $v !== null && $v->published_at !== null,
                'because' => array_filter(['convention' => $l->convention_collective_id, 'territory' => $l->subdivision_key, 'categories' => $l->categories,
                    'from' => $l->effective_from?->toDateString()])];
        })->values()->all();
    }

    private function contractTemplates(string $jd, ?int $convId, ?string $category): array
    {
        return DocumentTemplate::withoutGlobalScopes()->whereNull('company_id')->where('is_active', true)->whereIn('subject_type', ['contract', 'contract_amendment'])->get()
            ->filter(function ($t) use ($jd, $convId, $category) {
                $m = $t->metadata ?? [];

                return (empty($m['convention_collective_id']) || (int) $m['convention_collective_id'] === $convId) && (empty($m['jobdomain_key']) || $m['jobdomain_key'] === $jd)
                    && (empty($m['categories']) || ($category !== null && in_array($category, array_map('mb_strtolower', (array) $m['categories']), true)));
            })
            ->groupBy('code')->map(fn ($g) => $g->sortByDesc(fn ($t) => count(array_filter([$t->metadata['convention_collective_id'] ?? null, $t->metadata['jobdomain_key'] ?? null, $t->metadata['categories'] ?? null])))->first())
            ->map(fn ($t) => ['code' => $t->code, 'name' => $t->name, 'subject' => $t->subject_type, 'version' => $t->version, 'convention_specific' => ! empty($t->metadata['convention_collective_id'])])
            ->values()->all();
    }

    /** @return list<array{slug: string, label: string, validated: bool}> sub-sectors some provisions are limited to */
    private function scopes(int $convId, Carbon $at): array
    {
        return ConventionCollectiveRule::where('convention_collective_id', $convId)->whereNotNull('annex')->activeAt($at)->get()
            ->groupBy(fn ($r) => \App\Modules\Workforce\Conventions\Extraction\ArticleContext::slugOf((string) $r->annex))
            ->map(fn ($g, $slug) => ['slug' => $slug, 'label' => (string) $g->first()->annex, 'validated' => $g->contains(fn ($r) => $r->isApplicable())])
            ->sortBy('label')->values()->all();
    }

    private function provisions(int $convId, Carbon $at, array $profile, ?string $scope = null): array
    {
        $out = [];
        $rows = ConventionCollectiveRule::where('convention_collective_id', $convId)->activeAt($at)->get();
        foreach ($rows->groupBy(fn ($r) => $r->domain.'|'.$r->rule_type.'|'.$r->rule_key) as $versions) {
            $first = $versions->first();
            $annex = $first->annex ? \App\Modules\Workforce\Conventions\Extraction\ArticleContext::slugOf((string) $first->annex) : null;
            if ($annex !== null && $scope !== null && $annex !== $scope) {
                continue; // another sub-sector of the convention
            }
            if ($annex !== null && $scope === null) {
                $section = self::PROVISION_SECTIONS[$first->rule_type] ?? 'other';
                $out[$section][] = ['rule_key' => $first->rule_key, 'domain' => $first->domain, 'status' => 'blocked_scope_unknown', 'value' => null, 'proposed_value' => null,
                    'pending' => null, 'population' => null, 'reference' => null, 'effective_from' => null, 'review_status' => null, 'annex' => $first->annex];

                continue; // sub-sector not known : never applied to the wrong activity
            }
            $sel = ConventionPopulation::selectApplicable($versions, $profile); // ADR-916
            $rule = $sel['rule'];
            $status = match (true) {
                $sel['pending'] !== null => 'applicable_pending_review',
                $rule !== null && $rule->isApplicable() => 'applicable',
                $rule !== null => 'blocked_not_validated',
                $sel['verdict'] === 'none' => 'not_concerned',
                default => 'blocked_population_'.$sel['verdict'],
            };
            if ($status === 'not_concerned') {
                continue;
            }
            $section = self::PROVISION_SECTIONS[$first->rule_type] ?? 'other';
            $out[$section][] = ['rule_key' => $first->rule_key, 'domain' => $first->domain, 'status' => $status,
                'value' => str_starts_with($status, 'applicable') ? $rule->value : null, 'proposed_value' => $status === 'blocked_not_validated' ? $rule->value : ($sel['pending']['value'] ?? null),
                'pending' => $sel['pending'],
                'population' => $rule?->population, 'reference' => $rule?->reference, 'effective_from' => $rule?->effective_from?->toDateString(),
                'review_status' => $rule?->effectiveReviewStatus()];
        }
        ksort($out);

        return $out;
    }

    /** the explainable output of WorkforceRuleResolver, without its full chain */
    private function compact(array $resolved): array
    {
        return collect($resolved)->map(fn ($r) => ['value' => $r['value'], 'source' => $r['source'], 'status' => $r['status'], 'review_status' => $r['review_status'] ?? null,
            'reference' => $r['reference'], 'effective_from' => $r['effective_from'],
            'blocked' => collect($r['conflicts'] ?? [])->pluck('reason')->filter(fn ($x) => is_string($x) && in_array($x, ['not_validated', 'superseded_pending_review'], true) || (is_string($x) && str_starts_with($x, 'population_')))->values()->all(),
            'pending' => collect($r['conflicts'] ?? [])->firstWhere('reason', 'superseded_pending_review')['pending'] ?? null])->all();
    }

    private function blocked(array $out): array
    {
        $list = [];
        foreach (['work_time', 'breaks', 'planning', 'organization'] as $s) {
            foreach ($out[$s] as $key => $r) {
                foreach ($r['blocked'] as $reason) {
                    $list[] = ['section' => $s, 'item' => $key, 'reason' => $reason];
                }
            }
        }
        foreach ($out['provisions'] as $s => $items) {
            foreach ($items as $p) {
                if (str_starts_with($p['status'], 'blocked_')) {
                    $list[] = ['section' => $s, 'item' => $p['rule_key'], 'reason' => substr($p['status'], 8)];
                } elseif ($p['status'] === 'applicable_pending_review') {
                    $list[] = ['section' => $s, 'item' => $p['rule_key'], 'reason' => 'superseded_pending_review'];
                }
            }
        }

        return $list;
    }
}
