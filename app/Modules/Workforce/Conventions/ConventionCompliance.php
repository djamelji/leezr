<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use Illuminate\Support\Carbon;

/**
 * ADR-921 — provenance and compliance of ONE company rule at a date, read from the single dated engine
 * (WorkforceRuleResolver). Provenance is EXPLICIT : « overridden » = an active company override row (CompanyPolicy,
 * source admin_manual) ; « inherited » = none, the referential applies by itself. Never a value comparison.
 * An override is « incompatible » when the engine has to protect the employee from it at that date (less favourable
 * than a mandatory bound — ignored — or below a mandatory minimum — raised) : it is never presented as compliant.
 */
final class ConventionCompliance
{
    public function __construct(private readonly WorkforceRuleResolver $rules) {}

    /** @return array<string, array> every resolved rule of the four engine catalogues, at the date (optionally for a contract) */
    public function resolved(Company $company, Carbon $at, ?EmploymentContract $contract = null): array
    {
        $out = [];
        foreach (['work_time' => 'resolveWorkTimeRules', 'breaks' => 'resolveBreakRules', 'planning' => 'resolvePlanningLimits', 'organization' => 'resolveOrganizationRules'] as $section => $m) {
            foreach ($this->rules->$m($company, $at, $contract) as $key => $r) {
                $out[$key] = $r + ['section' => $section];
            }
        }

        return $out;
    }

    public static function overridden(Company $company, ?string $policyKey, Carbon $at): bool
    {
        return $policyKey !== null && CompanyPolicy::withoutGlobalScopes()->where('company_id', $company->id)->domain(WorkforceRuleResolver::DOMAIN)
            ->forKey($policyKey)->where('source', 'admin_manual')->activeAt($at)->whereNotNull('value')->exists();
    }

    /**
     * @return array{rule: string, provenance: 'inherited'|'overridden', compatible: bool, company_value: mixed, applied_value: mixed,
     *               referential_value: mixed, reason: ?string, source: ?string}|null
     */
    public function check(Company $company, string $conventionRuleKey, Carbon $at, ?EmploymentContract $contract = null): ?array
    {
        $map = $this->rules->conventionRuleMap()[$conventionRuleKey] ?? null;
        if (! $map) {
            return null;
        }
        $now = $this->resolved($company, $at, $contract);
        if (! isset($now[$map['rule']])) {
            return null;
        }
        // a convention value can move OTHER rules through the engine's bounds (a raised minimum clamps an own target) :
        // the own settings whose applied value changes on that date, or that become incompatible, are concerned too
        $before = $this->resolved($company, $at->copy()->subDay(), $contract);
        $policies = $this->rules->policyMap();
        $related = collect($now)->filter(fn ($r, $k) => $k !== $map['rule'] && collect($r['chain'] ?? [])->contains('layer', 'company')
            && (($before[$k]['value'] ?? null) != $r['value'] || $this->reason($r) !== null))->keys();
        $checks = collect([$map['rule']])->merge($related)->map(fn ($k) => $this->one($company, $k, $now[$k], $policies[$k] ?? null, $at));
        // the most important finding first : an incompatible own setting, then an own setting, then the inherited rule
        $pick = $checks->first(fn ($c) => $c['provenance'] === 'overridden' && ! $c['compatible'])
            ?? $checks->first(fn ($c) => $c['provenance'] === 'overridden') ?? $checks->first();

        return $pick + ['related' => $checks->pluck('rule')->values()->all()];
    }

    private function one(Company $company, string $key, array $res, ?string $policy, Carbon $at): array
    {
        $companyLayer = collect($res['chain'] ?? [])->firstWhere('layer', 'company');
        $referential = collect($res['chain'] ?? [])->whereIn('layer', ['convention', 'market_law'])->whereNull('discarded')->sortBy(fn ($l) => $l['layer'] === 'convention' ? 0 : 1)->first();
        $overridden = $companyLayer !== null && self::overridden($company, $policy, $at);
        $reason = $overridden ? $this->reason($res) : null;

        return ['rule' => $key, 'provenance' => $overridden ? 'overridden' : 'inherited', 'compatible' => $reason === null,
            'company_value' => $companyLayer['value'] ?? null, 'applied_value' => $res['value'], 'referential_value' => $referential['value'] ?? null,
            'reason' => $reason, 'source' => $res['source']];
    }

    /** why the engine had to protect the employee from the company layer (null : it did not) */
    private function reason(array $res): ?string
    {
        $companyLayer = collect($res['chain'] ?? [])->firstWhere('layer', 'company');
        if (! $companyLayer) {
            return null;
        }
        if (collect($res['conflicts'] ?? [])->contains(fn ($c) => ($c['layer'] ?? null) === 'company')) {
            return 'less_favourable_than_mandatory';
        }

        return ($res['source'] === 'company' && $res['value'] != $companyLayer['value']) ? 'below_mandatory_minimum' : null;
    }
}
