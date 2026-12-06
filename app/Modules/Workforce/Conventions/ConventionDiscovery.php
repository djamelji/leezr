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
    /**
     * Candidates for a JobDomain in a market — ADR-938 : the ONE engine (ConventionCandidates) over every activity of the
     * trade ; `$activeOnly` is kept for compatibility and no longer filters (a convention without validated rules is still a
     * real convention : its legal status is shown, never hidden).
     *
     * @return list<array<string, mixed>>
     */
    public function forJobdomain(Jobdomain $jd, string $marketKey, bool $activeOnly = false): array
    {
        return array_map(fn ($c) => $c + ['active' => true, 'origins' => self::origins($c['evidence']), 'matched_codes' => array_values(array_unique(array_filter(array_column($c['evidence'], 'code')))),
            'criteria_codes' => [], 'observed' => collect($c['evidence'])->where('type', 'observed')->mapWithKeys(fn ($e) => [self::codes([$e['code']])[0] => ['share' => $e['share'], 'sample' => $e['sample'], 'as_of' => $e['as_of']]])->all()],
            app(ConventionCandidates::class)->forActivity($jd, $marketKey, null)['candidates']);
    }

    /**
     * Candidates for a company (its JobDomain, its own activity code, its own declarations), each with a plain
     * explanation. ADR-938 : read from the trade's managed candidates (official scope › Platform association › partial
     * scope › observation) for the company's activity code, or for every activity of the trade when it has none.
     * `single_match` may PRE-SELECT one in a form, never confirm it for the company.
     *
     * @param  ?array{declared?: list<string>, head_office?: list<string>}  $evidence  for a company not created yet (signup) ;
     *                                                                              otherwise read from its stored evidence
     * @return array{candidates: list<array<string, mixed>>, single_match: ?int, activity_code: ?string, establishment_conventions: list<int>, ambiguous: bool, basis: string, excluded: list<array>}
     */
    public function forCompany(Company $company, ?string $activityCode = null, ?array $evidence = null): array
    {
        $market = (string) $company->market_key;
        // the company's activity code as its PROFILE states it (legal identity, ADR-785) ; the column is only the historical fallback
        $profileCode = $activityCode === null && $company->exists ? (\App\Company\Fields\ReadModels\CompanyLegalIdentity::for($company)['naf_code'] ?? null) : null;
        $code = self::codes([$activityCode ?? $profileCode ?? $company->naf_code])[0] ?? null;
        $jd = Jobdomain::where('key', $company->jobdomain_key)->first();
        $engine = app(ConventionCandidates::class);
        // a company without a trade still gets what the official scope says of its own code
        $found = $jd ? $engine->forActivity($jd, $market, $code !== null ? [$code] : null)
            : ($code !== null ? $engine->forActivity(new Jobdomain(['key' => '__none__']), $market, [$code]) : ['candidates' => [], 'excluded' => [], 'ambiguous' => false]);
        $byEngine = collect($found['candidates'])->keyBy('id');
        // conventions of the trade's OTHER activities stay visible below, flagged « to check » (the company's own code differs)
        $neighbours = collect($jd && $code !== null ? $engine->forActivity($jd, $market, null)['candidates'] : [])
            ->reject(fn ($c) => $byEngine->has($c['id']) || collect($found['excluded'] ?? [])->contains('id', $c['id']))->keyBy('id')->map(fn ($c) => $c + ['neighbour' => true]);
        $byEngine = $byEngine->union($neighbours);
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
            ->mapWithKeys(fn ($cc) => [$cc->id => ($byEngine[$cc->id] ?? $engine->present($cc) + ['evidence' => [], 'best' => 0, 'associations' => []])]);
        $excludedIds = collect($found['excluded'])->pluck('id')->all();
        $candidates = $byDeclared->union($byEngine)->map(function (array $c) use ($code, $byDeclared, $headOffice, $excludedIds) {
            $types = array_column($c['evidence'], 'type');
            $share = (float) collect($c['evidence'])->where('type', 'observed')->max('share');
            $c['match'] = match (true) {
                $byDeclared->has($c['id']) && $byDeclared->count() > 1 && count($headOffice) === 1 && in_array($c['id'], $headOffice, true) => 'declared_by_head_office',
                $byDeclared->has($c['id']) => 'declared_by_company',
                ! empty($c['neighbour']) => array_intersect($types, ['official_scope', 'published_criteria', 'official_scope_partial', 'observed']) !== [] ? 'activity_code_differs'
                    : (collect($c['evidence'])->contains(fn ($e) => $e['type'] === 'administered' && empty($e['reference'])) ? 'administered' : 'no_criteria'),
                in_array('official_scope', $types, true) => $code !== null ? 'official_scope' : 'trade_official_scope',
                in_array('published_criteria', $types, true) => 'activity_code_matches',
                in_array('administered', $types, true) => collect($c['evidence'])->contains(fn ($e) => $e['type'] === 'administered' && empty($e['reference'])) ? 'administered' : 'no_criteria',
                in_array('official_scope_partial', $types, true) => 'official_scope_partial',
                default => 'activity_code_observed',
            };
            $sample = collect($c['evidence'])->where('type', 'observed')->sortByDesc('share')->first()['sample'] ?? '';
            $c['explanation'] = __('conventions.explain.'.($c['match'] === 'declared_by_company' && $byDeclared->count() > 1 ? (count($headOffice) === 1 ? 'declared_by_establishment' : 'declared_by_company_several') : $c['match']),
                ['code' => $code !== null && strlen($code) === 5 ? substr($code, 0, 2).'.'.substr($code, 2) : (string) $code, 'name' => $c['name'], 'share' => $share ? (int) round($share * 100) : '', 'sample' => $sample]);
            $c['excluded_by_platform'] = in_array($c['id'], $excludedIds, true); // a company's own declaration stays, flagged
            $c['observed'] = $share ? [(string) $code => ['share' => $share, 'sample' => $sample]] : [];
            $c['criteria_codes'] = array_values(array_unique(array_filter(array_column($c['evidence'], 'code'))));

            return $c;
        })->sortBy(fn ($c) => [['declared_by_head_office' => -1, 'declared_by_company' => 0, 'official_scope' => 1, 'activity_code_matches' => 1, 'trade_official_scope' => 2, 'administered' => 2, 'no_criteria' => 2, 'official_scope_partial' => 3, 'activity_code_observed' => 4, 'activity_code_differs' => 5][$c['match']],
            -1 * (int) round(collect($c['evidence'])->where('type', 'observed')->max('share') * 1000), -1 * (int) ($c['trade_fit'] ?? 0), $c['name']])->values();
        // pre-selection (never a confirmation) : the single declared convention, else the single official match of the
        // company's own code, else the clear observed majority — never when the scope is ambiguous
        $declared = $candidates->whereIn('match', ['declared_by_company', 'declared_by_head_office']);
        $head = $candidates->where('match', 'declared_by_head_office');
        $official = $candidates->whereIn('match', ['official_scope', 'activity_code_matches']);
        $major = $candidates->where('match', 'activity_code_observed')->filter(fn ($c) => (collect($c['evidence'])->where('type', 'observed')->max('share') ?? 0) >= 0.6);
        $single = $declared->count() === 1 ? $declared->first()['id'] : ($head->count() === 1 ? $head->first()['id']
            : ($declared->isEmpty() && $official->count() === 1 && $candidates->where('match', 'official_scope_partial')->isEmpty() ? $official->first()['id']
                : ($declared->isEmpty() && $official->isEmpty() && $major->count() === 1 ? $major->first()['id'] : null)));
        // conventions declared by OTHER establishments : confirmed per establishment after the signup
        $forEstablishments = $declared->pluck('id')->reject(fn ($id) => $id === $single)->values()->all();

        return ['candidates' => $candidates->all(), 'single_match' => $single, 'activity_code' => $code !== null && strlen($code) === 5 ? substr($code, 0, 2).'.'.substr($code, 2) : $code, // shown as « 49.41B »
            'establishment_conventions' => $single !== null ? $forEstablishments : $declared->pluck('id')->values()->all(),
            'ambiguous' => (bool) ($found['ambiguous'] ?? false), 'basis' => $code !== null ? 'company_activity' : 'trade_activities', 'excluded' => $found['excluded'] ?? []];
    }

    /** ADR-938 → historical `origins` vocabulary (Platform screens) */
    private static function origins(array $evidence): array
    {
        $types = array_column($evidence, 'type');

        return array_values(array_unique(array_filter([
            in_array('administered', $types, true) ? 'curated' : null,
            array_intersect($types, ['official_scope', 'published_criteria', 'official_scope_partial']) !== [] ? 'official_scope' : null,
            in_array('observed', $types, true) ? 'activity_code' : null,
        ])));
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
