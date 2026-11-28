<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;

/**
 * ADR-929 (lot 6 of audit 923) — the trade's ACTIVITIES (NAF codes) and, for each, the conventions companies of that
 * activity DECLARE (official directory, DSN), as observed : share, sample, date, source. An observation is never the legal
 * scope : the screen says « observed », a dominant share below 80 % or a second convention above the threshold is
 * « ambiguous », and a code whose dominant convention is not one of the trade's main ones is flagged (e.g. 52.21Z →
 * IDCC 1090). Codes the trade's companies declare but the trade does not list are proposed. Pure read of existing stores.
 */
final class JobdomainActivities
{
    public function for(Jobdomain $jd, string $market = 'FR'): array
    {
        $codes = array_map('strtoupper', (array) (($jd->activity_codes ?? [])[$market] ?? []));
        $companies = Company::query()->where('jobdomain_key', $jd->key)->whereNotNull('naf_code')->pluck('naf_code')->map(fn ($c) => strtoupper((string) $c))->countBy();
        $conventions = ConventionCollective::query()->forMarket($market)->get();
        $official = fn (string $code) => $conventions->filter(fn ($c) => isset(($c->activity_criteria['official']['codes'] ?? [])[$code]));
        // ADR-932 — codes proposed by the OFFICIAL scope of the conventions that cite the trade's codes (same nomenclature
        // section only : a transport convention that also covers ambulances does not make ambulances a logistics activity)
        $sections = collect($codes)->map(fn ($c) => ActivityNomenclature::section($market, $c))->filter()->unique()->all();
        $proposedBy = [];
        foreach ($codes as $code) {
            foreach ($official($code) as $cc) {
                foreach ($cc->activity_criteria['official']['codes'] as $other => $m) {
                    if (($m['mention'] ?? null) === 'cited' && ! in_array($other, $codes, true) && in_array(ActivityNomenclature::section($market, $other), $sections, true)) {
                        $proposedBy[$other][$cc->idcc] = true;
                    }
                }
            }
        }
        $suggested = collect(array_keys($proposedBy))->merge($companies->keys())->reject(fn ($c) => in_array($c, $codes, true))->unique()->sort()->values()->all();
        $reports = $this->latestReports($market);
        $refs = collect((array) ($jd->convention_refs ?? []))->where('market_key', $market)->pluck('convention_collective_id')->map(fn ($v) => (int) $v)->all();

        $rows = collect(array_merge($codes, $suggested))->unique()->map(function ($code) use ($conventions, $reports, $codes, $companies, $official, $proposedBy, $refs, $market) {
            $kept = $conventions->filter(fn ($c) => isset(($c->activity_criteria['observed'] ?? [])[$code]))
                ->map(fn ($c) => $this->candidate($c, $c->activity_criteria['observed'][$code], $c->activity_criteria))->keyBy('id');
            $cites = $official($code);
            foreach ($cites as $c) {
                $m = $c->activity_criteria['official']['codes'][$code];
                if (($m['mention'] ?? null) !== 'cited') {
                    continue;
                }
                $kept[$c->id] = ($kept[$c->id] ?? $this->candidate($c, null, null)) + ['official' => ['article' => $m['article'] ?? null, 'text' => $m['text'] ?? null,
                    'reference' => $c->activity_criteria['official']['reference'] ?? null, 'as_of' => $c->activity_criteria['official']['as_of'] ?? null, 'url' => $c->legal_source_url]];
            }
            // a convention associated to the trade in the catalogue (Platform decision) is a candidate on the trade's codes
            if (in_array($code, $codes, true)) {
                foreach ($conventions->whereIn('id', $refs) as $c) {
                    $kept[$c->id] = ($kept[$c->id] ?? $this->candidate($c, null, null)) + ['catalogue' => true];
                }
            }
            $kept = $kept->sortBy([fn ($a, $b) => ($b['share'] ?? -1) <=> ($a['share'] ?? -1), fn ($a, $b) => isset($b['official']) <=> isset($a['official'])])->values();
            $report = $reports[$code] ?? null;
            $minor = collect((array) ($report['below_threshold'] ?? []))->map(function ($share, $idcc) use ($conventions) {
                $c = $conventions->firstWhere('idcc', (string) $idcc);

                return ['id' => $c?->id, 'idcc' => (string) $idcc, 'name' => $c?->short_name, 'share' => (float) $share, 'kept' => false];
            })->sortByDesc('share')->values();
            $observed = $kept->filter(fn ($k) => $k['share'] !== null)->values();
            $top = $observed->first();
            $citing = $kept->filter(fn ($k) => isset($k['official']))->count();

            return ['code' => $code, 'label' => ActivityNomenclature::label($market, $code), 'in_trade' => in_array($code, $codes, true), 'companies' => (int) ($companies[$code] ?? 0),
                'proposed_by' => array_map('strval', array_keys($proposedBy[$code] ?? [])),
                'status' => $observed->isNotEmpty() ? 'observed' : ($report ? ($report['status'] ?? 'observed') : 'not_observed'),
                'sample' => $top['sample'] ?? ($report['sample'] ?? null), 'as_of' => $top['as_of'] ?? null, 'without_convention' => $report['without_convention'] ?? null,
                'candidates' => $kept->all(), 'minor' => $minor->all(),
                'excluded_by' => $cites->filter(fn ($c) => ($c->activity_criteria['official']['codes'][$code]['mention'] ?? null) === 'excluded')->map(fn ($c) => ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name])->values()->all(),
                'dominant' => $top ? ['id' => $top['id'], 'idcc' => $top['idcc'], 'share' => $top['share']] : null,
                'ambiguous' => ($top !== null && ($top['share'] < 0.8 || $observed->count() > 1)) || $citing > 1];
        })->values();

        // the trade's main conventions : dominant on most of its own codes ; failing observations, those its official scope cites
        $main = $rows->where('in_trade', true)->pluck('dominant.id')->filter()->countBy()->sortDesc();
        $mainIds = $main->keys()->take(max(1, (int) ceil($main->count() / 2)))->all();
        if (! $mainIds) {
            $mainIds = $rows->where('in_trade', true)->flatMap(fn ($r) => collect($r['candidates'])->filter(fn ($k) => isset($k['official']) || isset($k['catalogue']))->pluck('id'))->unique()->values()->all();
        }
        $rows = $rows->map(fn ($r) => $r + ['other_convention_dominant' => $r['dominant'] !== null && ! in_array($r['dominant']['id'], $mainIds, true)]);

        return ['market' => $market, 'codes' => $rows->all(), 'main_conventions' => $conventions->whereIn('id', $mainIds)->map(fn ($c) => ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name ?: $c->full_name])->values()->all(),
            'registry_enabled' => (bool) config('conventions.registry.enabled'), 'basis' => 'observed_declarations',
            // every known convention of the Market : any of them can be previewed (a choice, never a ruling on applicability)
            'catalogue' => $conventions->sortBy(fn ($c) => (int) $c->idcc)->map(fn ($c) => ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name ?: $c->full_name])->values()->all(),
            'nomenclature' => ActivityNomenclature::reference($market), 'official_scope_known' => $conventions->contains(fn ($c) => isset($c->activity_criteria['official']))];
    }

    /** ADR-932 — the conventions whose official scope cites an activity of any trade (their texts are followed by the watch) */
    public static function officialCandidateIds(string $market): array
    {
        $codes = Jobdomain::query()->get(['activity_codes'])->flatMap(fn ($j) => (array) (($j->activity_codes ?? [])[$market] ?? []))->map(fn ($c) => strtoupper((string) $c))->unique()->all();

        return ConventionCollective::query()->forMarket($market)->whereNotNull('activity_criteria')->get(['id', 'activity_criteria'])
            ->filter(fn ($c) => collect($c->activity_criteria['official']['codes'] ?? [])->only($codes)->contains(fn ($m) => ($m['mention'] ?? null) === 'cited'))->pluck('id')->all();
    }

    private function candidate(ConventionCollective $c, ?array $obs, ?array $criteria): array
    {
        $rules = ConventionCollectiveRule::where('convention_collective_id', $c->id)->get(['id', 'review_status', 'reviewed_value', 'value', 'effective_until', 'effective_from']);

        return ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name ?: $c->full_name, 'share' => $obs ? (float) $obs['share'] : null, 'declared' => (int) ($obs['declared'] ?? 0), 'sample' => (int) ($obs['sample'] ?? 0),
            'as_of' => $obs ? ($criteria['as_of'] ?? null) : null, 'source' => $obs ? ($criteria['reference'] ?? null) : null, 'kept' => true,
            'provisions' => $rules->count(), 'validated' => $rules->filter(fn ($r) => $r->isApplicable())->count(),
            'texts' => ConventionArticle::where('convention_collective_id', $c->id)->count()];
    }

    /** code => the line of the LATEST observation run that measured it (sample, below threshold, without convention) */
    private function latestReports(string $market): array
    {
        $out = [];
        ConventionSyncRun::query()->where('market_key', $market)->where('status', 'succeeded')->whereNotNull('stats')->orderBy('id')->get(['id', 'stats'])
            ->each(function ($run) use (&$out) {
                foreach ((array) (($run->stats ?? [])['report'] ?? []) as $line) {
                    if (isset($line['code'])) {
                        $out[strtoupper((string) $line['code'])] = $line;
                    }
                }
            });

        return $out;
    }
}
