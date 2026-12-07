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
        // ADR-932/933 — codes cited by the OFFICIAL scope of the conventions that cite the trade's codes. Proposed only when
        // in the trade's perimeter : same NAF group as one of its activities, or the citing text names the trade
        // (« prestations logistiques ») ; any other code is listed apart as « à examiner », with its justification —
        // nothing is attached automatically.
        $groups = collect($codes)->map(fn ($c) => substr($c, 0, 4))->unique()->all();
        $stems = collect(preg_split('/[^\p{L}]+/u', mb_strtolower((string) $jd->label)))->filter(fn ($w) => mb_strlen($w) >= 6)->map(fn ($w) => mb_substr($w, 0, 7))->values()->all();
        $names = fn (?string $t) => $t !== null && $stems && collect($stems)->contains(fn ($st) => str_contains(mb_strtolower($t), $st));
        $proposedBy = [];
        $outside = [];
        // the conventions whose official scope cites the trade's activities, the most cited first : only their scope is read
        // for proposals (a dairy convention citing milk collection by road does not define logistics)
        // score : how many cited codes share a NAF division with the trade's activities (the transport convention cites many
        // 49.xx codes, a dairy one cites a single road-collection code)
        $divisions = collect($codes)->map(fn ($c) => substr($c, 0, 2))->unique()->all();
        $score = collect($codes)->flatMap(fn ($c) => $official($c)->filter(fn ($cc) => ($cc->activity_criteria['official']['codes'][$c]['mention'] ?? null) === 'cited'))->unique('id')
            ->mapWithKeys(fn ($cc) => [$cc->id => collect($cc->activity_criteria['official']['codes'])->keys()->filter(fn ($k) => in_array(substr($k, 0, 2), $divisions, true))->count()]);
        $scopeOwners = $conventions->whereIn('id', $score->filter(fn ($n) => $n === $score->max())->keys()->all());
        foreach ($codes as $code) {
            foreach ($official($code)->whereIn('id', $scopeOwners->pluck('id')->all()) as $cc) {
                foreach ($cc->activity_criteria['official']['codes'] as $other => $m) {
                    if (($m['mention'] ?? null) !== 'cited' || in_array($other, $codes, true)) {
                        continue;
                    }
                    $why = in_array(substr($other, 0, 4), $groups, true) ? 'same_group' : (($names($m['excerpt'] ?? null) || $names($m['text'] ?? null)) ? 'text_names_trade' : null);
                    $evidence = ['idcc' => (string) $cc->idcc, 'article' => $m['article'] ?? null, 'text' => $m['text'] ?? null, 'via' => $m['via'] ?? null, 'excerpt' => $m['excerpt'] ?? null];
                    if ($why) {
                        $proposedBy[$other][$cc->idcc] = $evidence + ['why' => $why];
                    } else {
                        $outside[$other] ??= ['code' => $other, 'label' => ActivityNomenclature::label($market, $other), 'group' => substr($other, 0, 4), 'cited_by' => $evidence];
                    }
                }
            }
        }
        $outside = array_diff_key($outside, $proposedBy);
        $suggested = collect(array_keys($proposedBy))->merge($companies->keys())->reject(fn ($c) => in_array($c, $codes, true))->unique()->sort()->values()->all();
        $reports = $this->latestReports($market);
        $refs = collect((array) ($jd->convention_refs ?? []))->where('market_key', $market)->pluck('convention_collective_id')->map(fn ($v) => (int) $v)->all();

        $rows = collect(array_merge($codes, $suggested))->unique()->map(function ($code) use ($conventions, $reports, $codes, $companies, $official, $proposedBy, $refs, $market, $score) {
            $kept = $conventions->filter(fn ($c) => isset(($c->activity_criteria['observed'] ?? [])[$code]))
                ->map(fn ($c) => $this->candidate($c, $c->activity_criteria['observed'][$code], $c->activity_criteria))->keyBy('id');
            $cites = $official($code);
            foreach ($cites as $c) {
                $m = $c->activity_criteria['official']['codes'][$code];
                if (($m['mention'] ?? null) !== 'cited') {
                    continue;
                }
                $kept[$c->id] = ($kept[$c->id] ?? $this->candidate($c, null, null)) + ['official' => ['article' => $m['article'] ?? null, 'text' => $m['text'] ?? null,
                    'via' => $m['via'] ?? null, 'partial' => (bool) ($m['partial'] ?? false), 'conditional' => (bool) ($m['conditional'] ?? false), 'excerpt' => $m['excerpt'] ?? null,
                    'reference' => $c->activity_criteria['official']['reference'] ?? null, 'as_of' => $c->activity_criteria['official']['as_of'] ?? null, 'url' => $c->legal_source_url]];
            }
            // a convention associated to the trade in the catalogue (Platform decision) is a candidate on the trade's codes
            if (in_array($code, $codes, true)) {
                foreach ($conventions->whereIn('id', $refs) as $c) {
                    $kept[$c->id] = ($kept[$c->id] ?? $this->candidate($c, null, null)) + ['catalogue' => true];
                }
            }
            $kept = $kept->map(fn ($k) => $k + ['trade_codes' => (int) ($score[$k['id']] ?? 0)])
                ->sortBy([fn ($a, $b) => ($b['share'] ?? -1) <=> ($a['share'] ?? -1), fn ($a, $b) => $b['trade_codes'] <=> $a['trade_codes'], fn ($a, $b) => isset($b['official']) <=> isset($a['official'])])->values();
            $report = $reports[$code] ?? null;
            $minor = collect((array) ($report['below_threshold'] ?? []))->map(function ($share, $idcc) use ($conventions) {
                $c = $conventions->firstWhere('idcc', (string) $idcc);

                return ['id' => $c?->id, 'idcc' => (string) $idcc, 'name' => $c?->short_name, 'share' => (float) $share, 'kept' => false];
            })->sortByDesc('share')->values();
            $observed = $kept->filter(fn ($k) => $k['share'] !== null)->values();
            $top = $observed->first();
            $citing = $kept->filter(fn ($k) => isset($k['official']))->count();

            return ['code' => $code, 'label' => ActivityNomenclature::label($market, $code), 'in_trade' => in_array($code, $codes, true), 'companies' => (int) ($companies[$code] ?? 0),
                'proposed_by' => array_map('strval', array_keys($proposedBy[$code] ?? [])), 'proposal' => array_values($proposedBy[$code] ?? [])[0] ?? null,
                'status' => $observed->isNotEmpty() ? 'observed' : ($report ? ($report['status'] ?? 'observed') : 'not_observed'),
                'sample' => $top['sample'] ?? ($report['sample'] ?? null), 'as_of' => $top['as_of'] ?? null, 'without_convention' => $report['without_convention'] ?? null,
                'candidates' => $kept->all(), 'minor' => $minor->all(),
                'excluded_by' => $cites->filter(fn ($c) => ($c->activity_criteria['official']['codes'][$code]['mention'] ?? null) === 'excluded')->map(fn ($c) => ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name])->values()->all(),
                'dominant' => $top ? ['id' => $top['id'], 'idcc' => $top['idcc'], 'share' => $top['share']] : null,
                'ambiguous' => ($top !== null && ($top['share'] < 0.8 || $observed->count() > 1)) || $citing > 1,
                'observed_ambiguous' => $top !== null && ($top['share'] < 0.8 || $observed->count() > 1)];
        })->values();

        // ADR-938 — the Platform decisions and the managed candidates (same engine as the companies) for each activity :
        // administered inclusions join the candidates, exclusions leave them (listed apart with their justification)
        $engine = app(ConventionCandidates::class);
        $rows = $rows->map(function ($r) use ($engine, $jd, $market) {
            $m = $engine->forActivity($jd, $market, [$r['code']]);
            $byId = collect($m['candidates'])->keyBy('id');
            $excludedIds = collect($m['excluded'])->pluck('id')->all();
            $candidates = collect($r['candidates'])->reject(fn ($c) => in_array($c['id'], $excludedIds, true))
                ->map(fn ($c) => $c + ['evidence' => $byId[$c['id']]['evidence'] ?? [], 'associations' => $byId[$c['id']]['associations'] ?? [], 'legal_status' => $byId[$c['id']]['legal_status'] ?? null]);
            foreach ($byId as $id => $c) {
                if (! $candidates->contains('id', $id)) {
                    $candidates->push($this->candidate(\App\Core\Workforce\ConventionCollective::find($id), null, null) + ['evidence' => $c['evidence'], 'associations' => $c['associations'],
                        'legal_status' => $c['legal_status'], 'administered' => collect($c['evidence'])->contains('type', 'administered')]);
                }
            }

            // ADR-946 — ambiguity is read AFTER the Platform exclusions (an excluded convention no longer competes), as for the companies
            $ambiguous = $r['observed_ambiguous'] || $candidates->filter(fn ($c) => isset($c['official']))->count() > 1 || $m['ambiguous'];
            unset($r['observed_ambiguous']);

            return array_merge($r, ['candidates' => $candidates->values()->all(), 'excluded' => array_map(fn ($e) => array_intersect_key($e, array_flip(['id', 'idcc', 'name', 'reason', 'justification', 'associations', 'official_exclusion'])), $m['excluded']),
                'managed_order' => array_column($m['candidates'], 'id'), 'stale' => $m['stale'], 'ambiguous' => $ambiguous]);
        });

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
            'out_of_scope' => array_values(collect($outside)->sortKeys()->all()),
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
