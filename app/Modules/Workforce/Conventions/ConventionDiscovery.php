<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use Illuminate\Support\Collection;

/**
 * ADR-915 — which conventions MAY apply. Two sources, both traceable, never a guess :
 *  - curated : the JobDomain's `convention_refs` for the market (Platform choice) ;
 *  - activity code : the convention's published activity criteria intersect the JobDomain's (or the company's) code.
 * No candidate → none is proposed (country rules). The company always confirms ; this class never chooses.
 */
final class ConventionDiscovery
{
    /** @return list<array<string, mixed>> candidates for a JobDomain in a market (Platform view : includes inactive ones) */
    public function forJobdomain(Jobdomain $jd, string $marketKey, bool $activeOnly = false): array
    {
        $curated = collect($jd->convention_refs ?? [])->where('market_key', $marketKey)->pluck('convention_collective_id')->filter()->map(fn ($id) => (int) $id)->all();
        $codes = self::codes($jd->activity_codes[$marketKey] ?? []);
        $all = ConventionCollective::query()->forMarket($marketKey)->when($activeOnly, fn ($q) => $q->active())->orderBy('short_name')->get()
            ->filter(fn ($cc) => Sources\ConventionIdcc::isConvention((string) $cc->idcc)); // ADR-918.1 : never a « no convention » marker

        return $all->map(function (ConventionCollective $cc) use ($curated, $codes) {
            $criteria = self::codes($cc->activity_criteria['codes'] ?? []);
            $matched = array_values(array_intersect($codes, $criteria));
            $origins = array_values(array_filter([in_array($cc->id, $curated, true) ? 'curated' : null, $matched ? 'activity_code' : null]));

            return $origins ? $this->present($cc) + ['origins' => $origins, 'matched_codes' => $matched] : null;
        })->filter()->values()->all();
    }

    /**
     * Candidates for a company (its JobDomain + its own activity code, active conventions only), each with a plain
     * explanation. `single_match` is true only when exactly one candidate matches the company's activity code : it
     * may then be PRE-SELECTED in a form, never confirmed on the company's behalf.
     *
     * @return array{candidates: list<array<string, mixed>>, single_match: ?int, activity_code: ?string}
     */
    /**
     * @param  ?array{declared?: list<string>, head_office?: list<string>}  $evidence  for a company not created yet (signup) ;
     *                                                                              otherwise read from its stored evidence
     */
    public function forCompany(Company $company, ?string $activityCode = null, ?array $evidence = null): array
    {
        $market = (string) $company->market_key;
        $code = self::codes([$activityCode ?? $company->naf_code])[0] ?? null;
        $jd = Jobdomain::where('key', $company->jobdomain_key)->first();
        $byJobdomain = collect($jd ? $this->forJobdomain($jd, $market, activeOnly: true) : [])->keyBy('id');

        // the company's own code may point at a convention its JobDomain does not list (another activity) : shown too
        $byCode = $code === null ? collect() : ConventionCollective::query()->forMarket($market)->active()->get()
            ->filter(fn ($cc) => in_array($code, self::codes($cc->activity_criteria['codes'] ?? []), true))
            ->mapWithKeys(fn ($cc) => [$cc->id => $this->present($cc) + ['origins' => ['company_activity_code'], 'matched_codes' => [$code]]]);

        // ADR-916 : what the company itself DECLARES in its social declarations (official registry) is the strongest evidence
        if ($evidence === null && $company->id && \Illuminate\Support\Facades\Schema::hasTable('company_convention_evidence')) {
            $row = CompanyConventionEvidence::query()->where('company_id', $company->id)->first();
            $evidence = ['declared' => (array) ($row?->declared_idcc ?? []), 'head_office' => (array) ($row?->head_office_idcc ?? [])];
        }
        $declaredIdcc = (array) ($evidence['declared'] ?? []);
        // ADR-918 : the head office's own declaration identifies the company's default convention when the
        // establishments declare several ; the others belong to establishments (never one global choice for all)
        $headOffice = collect((array) ($evidence['head_office'] ?? []))->map(fn ($i) => ConventionCatalogue::find((string) $i, $market))->filter()->pluck('id')->all();
        $byDeclared = collect($declaredIdcc)->map(fn ($i) => ConventionCatalogue::find((string) $i, $market))->filter()
            ->mapWithKeys(fn ($cc) => [$cc->id => $this->present($cc) + ['origins' => ['declared_by_company'], 'matched_codes' => []]]);

        $candidates = $byDeclared->union($byJobdomain)->union($byCode)->map(function (array $c) use ($code, $byDeclared, $headOffice) {
            $criteria = $c['criteria_codes'];
            $observed = $code !== null ? ($c['observed'][$code] ?? null) : null;
            $c['match'] = match (true) {
                $byDeclared->has($c['id']) && $byDeclared->count() > 1 && count($headOffice) === 1 && in_array($c['id'], $headOffice, true) => 'declared_by_head_office',
                $byDeclared->has($c['id']) => 'declared_by_company',
                $code !== null && in_array($code, $criteria, true) => $observed ? 'activity_code_observed' : 'activity_code_matches',
                $code !== null && $criteria !== [] => 'activity_code_differs',
                default => 'no_criteria',
            };
            $c['explanation'] = __('conventions.explain.'.($c['match'] === 'declared_by_company' && $byDeclared->count() > 1 ? (count($headOffice) === 1 ? 'declared_by_establishment' : 'declared_by_company_several') : $c['match']), ['code' => (string) $code, 'name' => $c['name'],
                'share' => $observed ? (int) round($observed['share'] * 100) : '', 'sample' => $observed['sample'] ?? '']);

            return $c;
        })->sortBy(fn ($c) => [['declared_by_head_office' => -1, 'declared_by_company' => 0, 'activity_code_matches' => 1, 'activity_code_observed' => 1, 'no_criteria' => 2, 'activity_code_differs' => 3][$c['match']],
            -1 * (int) round(($c['observed'][$code ?? ''] ['share'] ?? 0) * 1000), $c['name']])->values();

        // pre-selection (never a confirmation) : the single declared convention, else the single code match, else the clear majority observed
        $declared = $candidates->whereIn('match', ['declared_by_company', 'declared_by_head_office']);
        $head = $candidates->where('match', 'declared_by_head_office');
        $matches = $candidates->whereIn('match', ['activity_code_matches', 'activity_code_observed']);
        $major = $matches->filter(fn ($c) => ($c['observed'][$code ?? ''] ['share'] ?? 0) >= 0.6);
        $single = $declared->count() === 1 ? $declared->first()['id'] : ($head->count() === 1 ? $head->first()['id']
            : ($declared->isEmpty() && $matches->count() === 1 ? $matches->first()['id'] : ($declared->isEmpty() && $major->count() === 1 ? $major->first()['id'] : null)));

        // conventions declared by OTHER establishments : confirmed per establishment after the signup
        $forEstablishments = $declared->pluck('id')->reject(fn ($id) => $id === $single)->values()->all();

        return ['candidates' => $candidates->all(), 'single_match' => $single, 'activity_code' => $code, 'establishment_conventions' => $single !== null ? $forEstablishments : $declared->pluck('id')->values()->all()];
    }

    private function present(ConventionCollective $cc): array
    {
        $rules = $cc->rules()->get();
        $validated = $rules->filter(fn ($r) => $r->isApplicable())->count();

        return ['id' => $cc->id, 'idcc' => $cc->idcc, 'name' => $cc->short_name, 'full_name' => $cc->full_name, 'active' => (bool) $cc->is_active,
            'criteria_codes' => self::codes($cc->activity_criteria['codes'] ?? []), 'criteria_reference' => $cc->activity_criteria['reference'] ?? null,
            'observed' => collect($cc->activity_criteria['observed'] ?? [])->mapWithKeys(fn ($o, $k) => [self::codes([$k])[0] ?? $k => $o])->all(),
            'source_url' => $cc->legal_source_url, 'rules_validated' => $validated, 'rules_to_review' => $rules->count() - $validated,
            'legal_status' => $rules->isEmpty() ? 'no_rules' : ($validated === $rules->count() ? 'validated' : ($validated > 0 ? 'partially_validated' : 'not_validated'))];
    }

    /** activity codes compared without punctuation or case (« 49.41A » = « 4941a ») */
    public static function codes(array $codes): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($c) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $c)), $codes))));
    }

    /** @return Collection<int, Jobdomain> JobDomains that list or match a convention (for change impacts) */
    public static function jobdomainsFor(ConventionCollective $cc): Collection
    {
        $criteria = self::codes($cc->activity_criteria['codes'] ?? []);

        return Jobdomain::query()->get()->filter(function (Jobdomain $jd) use ($cc, $criteria) {
            $curated = collect($jd->convention_refs ?? [])->where('market_key', $cc->market_key)->pluck('convention_collective_id')->map(fn ($i) => (int) $i)->contains($cc->id);

            return $curated || array_intersect(self::codes($jd->activity_codes[$cc->market_key] ?? []), $criteria) !== [];
        })->values();
    }
}
