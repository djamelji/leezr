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
        $all = ConventionCollective::query()->forMarket($marketKey)->when($activeOnly, fn ($q) => $q->active())->orderBy('short_name')->get();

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
    public function forCompany(Company $company, ?string $activityCode = null): array
    {
        $market = (string) $company->market_key;
        $code = self::codes([$activityCode ?? $company->naf_code])[0] ?? null;
        $jd = Jobdomain::where('key', $company->jobdomain_key)->first();
        $byJobdomain = collect($jd ? $this->forJobdomain($jd, $market, activeOnly: true) : [])->keyBy('id');

        // the company's own code may point at a convention its JobDomain does not list (another activity) : shown too
        $byCode = $code === null ? collect() : ConventionCollective::query()->forMarket($market)->active()->get()
            ->filter(fn ($cc) => in_array($code, self::codes($cc->activity_criteria['codes'] ?? []), true))
            ->mapWithKeys(fn ($cc) => [$cc->id => $this->present($cc) + ['origins' => ['company_activity_code'], 'matched_codes' => [$code]]]);

        $candidates = $byJobdomain->union($byCode)->map(function (array $c) use ($code) {
            $criteria = $c['criteria_codes'];
            $c['match'] = match (true) {
                $code !== null && in_array($code, $criteria, true) => 'activity_code_matches',
                $code !== null && $criteria !== [] => 'activity_code_differs',
                default => 'no_criteria',
            };
            $c['explanation'] = __('conventions.explain.'.$c['match'], ['code' => (string) $code, 'name' => $c['name']]);

            return $c;
        })->sortBy(fn ($c) => [['activity_code_matches' => 0, 'no_criteria' => 1, 'activity_code_differs' => 2][$c['match']], $c['name']])->values();

        $matches = $candidates->where('match', 'activity_code_matches');

        return ['candidates' => $candidates->all(), 'single_match' => $matches->count() === 1 ? $matches->first()['id'] : null, 'activity_code' => $code];
    }

    private function present(ConventionCollective $cc): array
    {
        $rules = $cc->rules()->get();
        $validated = $rules->filter(fn ($r) => $r->isApplicable())->count();

        return ['id' => $cc->id, 'idcc' => $cc->idcc, 'name' => $cc->short_name, 'full_name' => $cc->full_name, 'active' => (bool) $cc->is_active,
            'criteria_codes' => self::codes($cc->activity_criteria['codes'] ?? []), 'criteria_reference' => $cc->activity_criteria['reference'] ?? null,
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
