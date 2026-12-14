<?php

namespace App\Core\Workforce\Conventions;

use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\EmploymentContract;
use Illuminate\Support\Collection;

/**
 * C2.1 (ADR-907) — which variant of a conventional provision applies to an employee. Deterministic :
 *  - one version per population (the latest effective at the date) ;
 *  - a variant is CONCERNED when every dimension it targets matches the employee, EXCLUDED as soon as one does not,
 *    UNVERIFIABLE when a targeted dimension is unknown for the employee (category not mapped, base not confirmed) ;
 *  - the most specific concerned variant wins ; two concerned variants of equal specificity with different values =
 *    CONFLICT (none applied) ; an unverifiable variant more specific than the winner blocks it (UNVERIFIABLE) — an unknown
 *    population never makes a provision meant for another population apply silently.
 * Validation (C1) is NOT decided here : the caller applies the selected variant only if it is validated.
 */
final class ConventionPopulation
{
    /** ADR-927 — population dimensions a provision may target, and the profile key that answers each */
    public const DIMENSIONS = ['categories' => 'category', 'work_models' => 'work_model', 'time_bases' => 'time_basis', 'staff_groups' => 'staff_group', 'night_work' => 'night_work',
        'sub_sectors' => 'sub_sector', 'territories' => 'territory', 'driving_jobs' => 'driving_job', 'vehicle_classes' => 'vehicle_class'];

    /**
     * @return array{category: ?string, work_model: ?string, time_basis: ?string, staff_group: ?string, night_work: ?string}
     * ADR-927 : `staff_group` (driving / sedentary staff) and `night_work` (night work in the contract : contractual / none)
     * are read from the contract's declared population (metadata.population) — unknown = null : a provision targeting them is
     * UNVERIFIABLE for that person, never applied by default.
     */
    public static function profile(?EmploymentContract $contract, ?\App\Core\Models\Company $company = null): array
    {
        $cat = $contract?->category_ref_id ? ConventionCategory::query()->whereKey($contract->category_ref_id)->value('key') : null;
        $declared = (array) (($contract?->metadata ?? [])['population'] ?? []);

        // the sub-sector : declared on the contract, else its establishment's / company's convention scope (tenant-bound)
        $company ??= $contract?->company_id ? \App\Core\Models\Company::withoutGlobalScopes()->find($contract->company_id) : null; // ADR-927 : the company also without a contract
        $sub = $declared['sub_sector'] ?? ($company ? self::scopeOf($company, $contract) : null);

        $territory = $declared['territory'] ?? ($company ? app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->subdivisionFor($company, $contract) : null);

        // ADR-928 — the declared answers, else what Leezr deduces RELIABLY (function, classification) ; unknown stays null
        $inferred = $contract ? PopulationInference::for($contract, $company) : [];
        // M-D.3 (K2) — a dimension the company's JobDomain asks to confirm is a SUGGESTION until confirmed : a provision
        // targeting it applies to a confirmed answer only (it is « unverifiable » before ; the general rules still apply)
        $confirm = (array) (\App\Core\Jobdomains\JobdomainRegistry::capability($company?->jobdomain_key, 'population_capability')['confirm'] ?? []);
        $suggested = fn (string $dim) => in_array($dim, $confirm, true) ? null : ($inferred[$dim]['value'] ?? null);

        return ['staff_group' => $declared['staff_group'] ?? $suggested('staff_group'), 'driving_job' => $declared['driving_job'] ?? $suggested('driving_job'),
            'night_work' => $declared['night_work'] ?? null, 'vehicle_class' => $declared['vehicle_class'] ?? null, 'sub_sector' => $sub, 'territory' => $territory,
            'category' => $cat ? mb_strtolower($cat) : null, 'work_model' => $contract?->work_model_key, // a package has no full / part time base : « not applicable » (a part-time provision EXCLUDES it, never « unknown »)
            'time_basis' => $contract === null ? null : ($contract->work_model_key === 'horaire' ? $contract->time_basis : 'not_applicable')];
    }

    /**
     * @param  Collection<int, ConventionCollectiveRule>  $rules  versions of ONE provision active at the date
     * @return array{rule: ?ConventionCollectiveRule, verdict: string, candidates: list<array<string, mixed>>}
     */
    public static function select(Collection $rules, array $profile): array
    {
        $latest = $rules->sortByDesc(fn ($r) => [$r->effective_from?->toDateString(), $r->id])->unique(fn ($r) => (string) $r->population_key)->values();
        $map = self::DIMENSIONS;
        $candidates = [];
        foreach ($latest as $r) {
            $pop = $r->population ?? [];
            $verdict = 'concerned';
            $reasons = [];
            foreach ($pop as $dim => $values) {
                $have = $profile[$map[$dim] ?? $dim] ?? null;
                if ($have === null) {
                    $reasons[] = ['dimension' => $dim, 'expected' => $values, 'employee' => null];
                    $verdict = $verdict === 'excluded' ? 'excluded' : 'unverifiable';
                } elseif (! in_array(mb_strtolower((string) $have), $values, true)) {
                    $reasons[] = ['dimension' => $dim, 'expected' => $values, 'employee' => $have];
                    $verdict = 'excluded';
                }
            }
            $candidates[] = ['rule_id' => $r->id, 'population' => $pop ?: null, 'population_key' => (string) $r->population_key, 'annex' => $r->annex,
                'value' => $r->value, 'effective_from' => $r->effective_from?->toDateString(), 'review_status' => $r->effectiveReviewStatus(),
                'reference' => $r->reference, 'specificity' => count($pop), 'verdict' => $verdict, 'reasons' => $reasons];
        }

        $concerned = array_values(array_filter($candidates, fn ($c) => $c['verdict'] === 'concerned'));
        usort($concerned, fn ($a, $b) => $b['specificity'] <=> $a['specificity'] ?: $a['rule_id'] <=> $b['rule_id']);
        $winner = $concerned[0] ?? null;
        $verdict = $winner ? 'selected' : 'none';
        if ($winner) {
            $rivals = array_filter($concerned, fn ($c) => $c['specificity'] === $winner['specificity'] && $c['rule_id'] !== $winner['rule_id'] && $c['value'] != $winner['value']);
            if ($rivals !== []) {
                $verdict = 'conflict';
            }
        }
        $blocking = array_filter($candidates, fn ($c) => $c['verdict'] === 'unverifiable' && $c['specificity'] > ($winner['specificity'] ?? -1));
        if ($verdict !== 'conflict' && $blocking !== []) {
            $verdict = 'unverifiable';
        }
        foreach ($candidates as &$c) {
            $c['selected'] = $verdict === 'selected' && $winner && $c['rule_id'] === $winner['rule_id'];
        }

        return ['rule' => $verdict === 'selected' ? $latest->firstWhere('id', $winner['rule_id']) : null, 'verdict' => $verdict, 'candidates' => $candidates];
    }

    /**
     * ADR-927 — the sub-sector (annex) filter, the SAME for every reader : a provision limited to a sub-sector applies only
     * to a contract whose establishment (else company) declared that sub-sector ; a company without one never receives it.
     */
    public static function inScope(Collection $rules, ?\App\Core\Models\Company $company, ?EmploymentContract $contract): Collection
    {
        $scope = self::scopeOf($company, $contract);

        return $rules->filter(fn ($r) => ! $r->annex || self::scopeSlug((string) $r->annex) === $scope)->values();
    }

    public static function scopeOf(?\App\Core\Models\Company $company, ?EmploymentContract $contract): ?string
    {
        // tenant-bound : an establishment is read only within the company concerned
        $est = $contract?->establishment_id && $company?->id ? \App\Core\Workforce\Establishment::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $contract->establishment_id)->first() : null;

        return ($est?->convention_scope ?: null) ?? ($company?->convention_scope ?: null);
    }

    /** the stable key of a sub-sector label (the same on the provision's annex and on the company) */
    public static function scopeSlug(string $label): string
    {
        return mb_substr(\Illuminate\Support\Str::slug(preg_replace("/^(entreprises?|activités?) (exerçant des activités de |de |d')?/iu", '', trim($label)), '_', 'fr'), 0, 48);
    }

    /**
     * ADR-916 — the variant that may APPLY. Same selection as `select()`, plus : when the selected (latest) version of
     * the population is NOT validated, the latest VALIDATED earlier version of that same population keeps applying —
     * a pending new text never silently drops a validated right back to the national rule — and the result says so
     * (verdict `superseded_pending_review`, `pending` = the version waiting for the legal review). Compliance with the
     * new text is therefore never assumed : callers surface the flag.
     *
     * @return array{rule: ?ConventionCollectiveRule, verdict: string, candidates: list<array<string, mixed>>, pending: ?array<string, mixed>}
     */
    public static function selectApplicable(Collection $rules, array $profile): array
    {
        $sel = self::select($rules, $profile) + ['pending' => null];
        $rule = $sel['rule'];
        if ($rule === null || $rule->isApplicable()) {
            return $sel;
        }
        $previous = $rules->filter(fn ($r) => (string) $r->population_key === (string) $rule->population_key && $r->id !== $rule->id
            && $r->effective_from !== null && $rule->effective_from !== null && $r->effective_from->lt($rule->effective_from) && $r->isApplicable())
            ->sortByDesc(fn ($r) => [$r->effective_from->toDateString(), $r->id])->first();
        if ($previous === null) {
            return $sel; // nothing validated before : the caller keeps the national rule, flagged « not validated »
        }

        return ['rule' => $previous, 'verdict' => 'superseded_pending_review', 'candidates' => $sel['candidates'],
            'pending' => ['rule_id' => $rule->id, 'effective_from' => $rule->effective_from?->toDateString(), 'value' => $rule->value,
                'review_status' => $rule->effectiveReviewStatus(), 'reference' => $rule->reference]];
    }
}
