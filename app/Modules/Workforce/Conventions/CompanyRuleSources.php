<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use Illuminate\Support\Carbon;

/**
 * ADR-921 — the company's rules with WHERE each value comes from, read from the single dated engine (nothing copied) :
 * source (law / convention / own setting / default), provenance (inherited / overridden — explicit override row),
 * the reference and effective date of the version applied, its scope (category, establishment, territory), the last
 * update, and whether an own setting can go back to the recommended value. Per establishment / category when asked.
 */
final class CompanyRuleSources
{
    public function __construct(private readonly ConventionCompliance $compliance, private readonly WorkforceRuleResolver $rules) {}

    public function list(Company $company, ?int $establishmentId = null, ?string $category = null, ?string $date = null): array
    {
        $at = Carbon::parse($date ?? now())->startOfDay();
        $est = $establishmentId ? Establishment::withoutGlobalScopes()->where('company_id', $company->id)->find($establishmentId) : null;
        $conv = $est?->convention_collective_id ?: $company->default_convention_collective_id;
        $cat = $category ? ConventionCategory::usable((string) $company->market_key, $conv ? (int) $conv : null)->firstWhere('key', mb_strtolower($category)) : null;
        $contract = ($est || $cat) ? (new EmploymentContract)->forceFill(['company_id' => $company->id, 'convention_collective_id' => $conv, 'category_ref_id' => $cat?->id, 'establishment_id' => $est?->id]) : null;
        $policies = $this->rules->policyMap();
        $overrides = CompanyPolicy::withoutGlobalScopes()->where('company_id', $company->id)->domain(WorkforceRuleResolver::DOMAIN)->where('source', 'admin_manual')->activeAt($at)->get()->keyBy('policy_key');

        $out = [];
        foreach ($this->compliance->resolved($company, $at, $contract) as $key => $r) {
            if ($r['value'] === null && $r['source'] === 'to_complete') {
                continue;
            }
            $policy = $policies[$key] ?? null;
            $own = $policy ? $overrides->get($policy) : null;
            $overridden = $own !== null && $own->value !== null;
            $companyLayer = collect($r['chain'] ?? [])->firstWhere('layer', 'company');
            $incompatible = $overridden && $companyLayer && (collect($r['conflicts'] ?? [])->contains(fn ($c) => ($c['layer'] ?? null) === 'company')
                || ($r['source'] === 'company' && $r['value'] != $companyLayer['value']));
            $pending = collect($r['conflicts'] ?? [])->contains(fn ($c) => ($c['reason'] ?? null) === 'superseded_pending_review');
            $out[] = ['key' => $key, 'section' => $r['section'], 'label' => $this->label($key), 'value' => $r['value'],
                'source' => match ($r['source']) { 'market_law' => 'law', 'convention' => 'convention', 'company' => 'own', default => 'default' },
                'provenance' => $overridden ? 'overridden' : 'inherited', 'reference' => $r['reference'] ?? null, 'effective_from' => $r['effective_from'] ?? null,
                'recommended' => collect($r['chain'] ?? [])->whereIn('layer', ['convention', 'market_law'])->whereNull('discarded')->sortBy(fn ($l) => $l['layer'] === 'convention' ? 0 : 1)->first()['value'] ?? null,
                'scope' => array_filter(['category' => $cat?->label, 'establishment' => $est?->name, 'territory' => $r['scope'] ?? null]),
                'updated_at' => $own?->updated_at?->toIso8601String(), 'revertible' => $overridden, 'compliant' => ! $incompatible, 'pending_review' => $pending,
                // ADR-924 — validated legal rule / rule to check / software default : never confused
                'legal_status' => match ($r['source']) {
                    'convention' => 'validated', // the resolver only keeps validated convention provisions
                    'market_law' => ($r['market_review_status'] ?? null) === 'validated' ? 'validated' : 'to_review',
                    'company' => 'own',
                    default => 'software_default',
                }];
        }

        return ['date' => $at->toDateString(), 'rules' => $out,
            'establishments' => Establishment::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name'])->toArray(),
            'categories' => ConventionCategory::usable((string) $company->market_key, $company->default_convention_collective_id ? (int) $company->default_convention_collective_id : null)
                ->map(fn ($c) => ['key' => $c->key, 'label' => $c->label])->values()->all()];
    }

    /** « Revenir à la valeur recommandée » : the own setting stops today (dated, never rewritten backwards) ; the referential applies again */
    public function revert(Company $company, string $key, ?int $actorId): array
    {
        $policy = $this->rules->policyMap()[$key] ?? null;
        abort_unless($policy !== null, 422, __('workforce_errors.unknown_rule', ['p1' => $this->label($key)]));
        // the own setting stops the day before today (same dated rule as adopting a proposal : never rewritten backwards)
        $today = now()->startOfDay();
        CompanyPolicy::withoutGlobalScopes()->where('company_id', $company->id)->domain(WorkforceRuleResolver::DOMAIN)->forKey($policy)->where('source', 'admin_manual')
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today))->get()
            ->each(fn ($p) => $p->effective_from && $p->effective_from->gte($today) ? $p->delete() /* set today : no history to keep */ : $p->update(['effective_until' => $today->copy()->subDay()]));
        app(\App\Core\Audit\AuditLogger::class)->logCompany($company->id, 'workforce.rule_reverted_to_recommended', 'company_policy', $policy, ['actorId' => $actorId]);
        $propagated = app(ConventionPropagation::class)->run(null, $company->id); // pending proposals on this rule become « applied »

        return ['reverted' => $key, 'propagation' => $propagated];
    }

    private function label(string $key): string
    {
        $k = "planning_compliance.rules.{$key}";

        return __($k) !== $k ? __($k) : __('workforce_errors.this_rule');
    }
}
