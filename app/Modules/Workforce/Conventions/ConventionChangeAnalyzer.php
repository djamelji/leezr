<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * ADR-915 — what a detected change means for each JobDomain and Company concerned, prepared at its effective date and
 * classified (automatic / legal_review / company_confirmation / preserved). It WRITES ONLY impact rows : no company
 * policy, contract, decision, balance or history is modified — the dated engines read the new provision from its date
 * once it is validated, and keep reading the former one before.
 */
final class ConventionChangeAnalyzer
{
    public function __construct(private readonly WorkforceRuleResolver $rules, private readonly CompanyConfigurationResolver $configuration) {}

    /** @return int number of impacts prepared */
    public function analyseOpen(): int
    {
        $n = 0;
        ConventionChange::where('status', 'open')->orderBy('id')->each(function (ConventionChange $c) use (&$n) {
            $n += $this->analyse($c);
        });

        return $n;
    }

    public function analyse(ConventionChange $change): int
    {
        $cc = ConventionCollective::find($change->convention_collective_id);
        if (! $cc) {
            return 0;
        }
        $rule = $change->convention_collective_rule_id ? ConventionCollectiveRule::find($change->convention_collective_rule_id) : null;
        $from = $change->effective_from?->toDateString();
        $impacts = [];

        foreach (ConventionDiscovery::jobdomainsFor($cc) as $jd) {
            $impacts[] = ['jobdomain_key' => $jd->key, 'company_id' => null, 'item' => in_array($change->kind, ['new_convention', 'criteria_changed'], true) ? 'candidates' : 'convention:'.$cc->id,
                'treatment' => in_array($change->kind, ['new_convention', 'criteria_changed'], true) ? 'automatic' : 'legal_review', 'detail' => ['kind' => $change->kind]];
        }

        if ($change->kind !== 'new_convention') {
            foreach ($this->companies($cc) as $company) {
                array_push($impacts, ...$this->forCompany($company, $cc, $change, $rule, $from));
            }
        }

        foreach ($impacts as $i) {
            ConventionChangeImpact::updateOrCreate(
                ['convention_change_id' => $change->id, 'company_id' => $i['company_id'], 'jobdomain_key' => $i['jobdomain_key'], 'item' => $i['item']],
                ['treatment' => $i['treatment'], 'effective_from' => $from, 'detail' => $i['detail']]);
        }
        $change->update(['status' => 'analysed']);

        return count($impacts);
    }

    /** @return Collection<int, Company> companies whose confirmed convention, an establishment or a current contract uses it */
    private function companies(ConventionCollective $cc): Collection
    {
        $ids = Company::query()->where('default_convention_collective_id', $cc->id)->pluck('id')
            ->merge(Establishment::withoutGlobalScopes()->where('convention_collective_id', $cc->id)->pluck('company_id'))
            ->merge(EmploymentContract::withoutGlobalScopes()->where('convention_collective_id', $cc->id)->where('is_current', true)->pluck('company_id'))
            ->unique()->values();

        return Company::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    private function forCompany(Company $company, ConventionCollective $cc, ConventionChange $change, ?ConventionCollectiveRule $rule, ?string $from): array
    {
        $out = [];
        $base = ['company_id' => $company->id, 'jobdomain_key' => null];

        // signed contracts, acquired rights and history are never rewritten : they are listed as preserved
        $contracts = EmploymentContract::withoutGlobalScopes()->where('company_id', $company->id)->where('is_current', true)->whereIn('status', ['active', 'signed'])->count();
        if ($contracts > 0) {
            $out[] = $base + ['item' => 'contracts', 'treatment' => 'preserved', 'detail' => ['current_contracts' => $contracts]];
        }

        if (in_array($change->kind, ['new_version', 'amendment'], true)) {
            $recheck = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->activeAt($from ?? now())->get()->filter(fn ($r) => $r->isApplicable())->count();
            $out[] = $base + ['item' => 'convention_text', 'treatment' => 'legal_review', 'detail' => ['kind' => $change->kind, 'validated_provisions_to_recheck' => $recheck]];

            return $out;
        }
        if ($change->kind === 'criteria_changed') {
            $code = ConventionDiscovery::codes([$company->naf_code])[0] ?? null;
            if ($code !== null && (int) $company->default_convention_collective_id === $cc->id && ! in_array($code, ConventionDiscovery::codes($cc->activity_criteria['codes'] ?? []), true)) {
                $out[] = $base + ['item' => 'convention_choice', 'treatment' => 'company_confirmation', 'detail' => ['activity_code' => $code]];
            }

            return $out;
        }
        if (! $rule) {
            return $out;
        }

        // a provision added, changed or validated
        $item = 'provision:'.$rule->rule_key.($rule->population_key ? '|'.$rule->population_key : '');
        $held = ($change->after['held'] ?? null) === 'validated_value_kept';
        if ($held || ! $rule->isApplicable()) {
            // ADR-916 : a validated earlier version of the same population keeps applying until the review — said here
            $previous = ConventionCollectiveRule::where('convention_collective_id', $rule->convention_collective_id)->where('domain', $rule->domain)->where('rule_key', $rule->rule_key)
                ->where('population_key', $rule->population_key)->where('id', '!=', $rule->id)->whereDate('effective_from', '<', $rule->effective_from)->get()
                ->filter(fn ($r) => $r->isApplicable())->sortByDesc(fn ($r) => $r->effective_from->toDateString())->first();
            $out[] = $base + ['item' => $item, 'treatment' => 'legal_review', 'detail' => ['proposed' => $change->after['value'] ?? null, 'current' => $held ? $rule->value : $previous?->value,
                'previous_value_kept' => $held || $previous !== null, 'review_due_by' => $from]];

            return $out;
        }
        $annex = $rule->annex ? Extraction\ArticleContext::slugOf((string) $rule->annex) : null;
        if ($annex !== null && $annex !== ($company->convention_scope ?: null)) {
            // ADR-918 : a sub-sector provision concerns the company only once its sub-sector is known and equal
            return $out;
        }
        if ($rule->rule_type === 'classification') {
            // functions of the classification : created in the company only on its confirmation
            $have = \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $company->id)->pluck('title')->map(fn ($t) => mb_strtolower(trim($t)))->all();
            $jobs = collect($rule->value['levels'] ?? [])->flatMap(fn ($l) => collect($l['jobs'] ?? [])->map(fn ($j) => ['title' => $j, 'coefficient' => $l['coefficient']]))
                ->reject(fn ($j) => in_array(mb_strtolower($j['title']), $have, true))->unique('title')->values()->all();
            // ADR-921 : a company that kept its convention's functions inherits the classification — updated / completed
            // automatically at the date ; one that never took them is only proposed them
            $inherits = \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $company->id)->get()
                ->contains(fn ($r) => ($r->metadata['origin'] ?? null) === 'convention_classification' && ($r->metadata['provenance'] ?? null) === 'inherited');
            if ($jobs !== [] || $inherits) {
                $out[] = $base + ['item' => 'functions:'.$rule->id, 'treatment' => $inherits ? 'automatic' : 'company_confirmation',
                    'detail' => ['functions' => $jobs, 'classification' => $rule->rule_key, 'annex' => $rule->annex, 'inherited' => $inherits]];
            }

            return $out;
        }
        // ADR-921 : provenance is explicit (an override row), compliance is read from the dated engine at the date
        $at = Carbon::parse($from ?? now());
        $check = app(ConventionCompliance::class)->check($company, $rule->rule_key, $at);
        $customised = ($check['provenance'] ?? null) === 'overridden';
        $prepared = $this->prepared($company, $rule, $from);
        $out[] = $base + ['item' => $item, 'treatment' => $customised ? ($check['compatible'] ? 'company_confirmation' : 'incompatible') : 'automatic',
            'detail' => ['value_from_date' => $rule->value, 'customised_by_company' => $customised, 'compliance' => $check, 'prepared' => $prepared]];

        return $out;
    }

    /** the configuration item as the dated engine will resolve it on the effective date (preparation, nothing applied) */
    private function prepared(Company $company, ConventionCollectiveRule $rule, ?string $from): ?array
    {
        if (! $from) {
            return null;
        }
        $config = $this->configuration->resolve(['company' => $company, 'convention_id' => $rule->convention_collective_id, 'date' => $from,
            'category' => $rule->population['categories'][0] ?? null]);
        $key = $this->rules->conventionRuleMap()[$rule->rule_key]['rule'] ?? null;
        foreach (['work_time', 'breaks', 'planning', 'organization'] as $s) {
            if ($key && isset($config[$s][$key])) {
                return ['section' => $s, 'item' => $key] + $config[$s][$key];
            }
        }
        foreach ($config['provisions'] as $s => $items) {
            foreach ($items as $p) {
                if ($p['rule_key'] === $rule->rule_key) {
                    return ['section' => $s] + $p;
                }
            }
        }

        return null;
    }
}
