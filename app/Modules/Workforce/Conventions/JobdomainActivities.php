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
        $suggested = $companies->keys()->reject(fn ($c) => in_array($c, $codes, true))->values()->all();
        $conventions = ConventionCollective::query()->forMarket($market)->get();
        $reports = $this->latestReports($market);

        $rows = collect(array_merge($codes, $suggested))->unique()->map(function ($code) use ($conventions, $reports, $codes, $companies) {
            $kept = $conventions->filter(fn ($c) => isset(($c->activity_criteria['observed'] ?? [])[$code]))
                ->map(fn ($c) => $this->candidate($c, $c->activity_criteria['observed'][$code], $c->activity_criteria))->sortByDesc('share')->values();
            $report = $reports[$code] ?? null;
            $minor = collect((array) ($report['below_threshold'] ?? []))->map(function ($share, $idcc) use ($conventions) {
                $c = $conventions->firstWhere('idcc', (string) $idcc);

                return ['id' => $c?->id, 'idcc' => (string) $idcc, 'name' => $c?->short_name, 'share' => (float) $share, 'kept' => false];
            })->sortByDesc('share')->values();
            $top = $kept->first();
            $sample = $top['sample'] ?? ($report['sample'] ?? null);

            return ['code' => $code, 'in_trade' => in_array($code, $codes, true), 'companies' => (int) ($companies[$code] ?? 0),
                'status' => $kept->isNotEmpty() ? 'observed' : ($report ? ($report['status'] ?? 'observed') : 'not_observed'),
                'sample' => $sample, 'as_of' => $top['as_of'] ?? null, 'without_convention' => $report['without_convention'] ?? null,
                'candidates' => $kept->all(), 'minor' => $minor->all(),
                'dominant' => $top ? ['id' => $top['id'], 'idcc' => $top['idcc'], 'share' => $top['share']] : null,
                'ambiguous' => $top !== null && ($top['share'] < 0.8 || $kept->count() > 1)];
        })->values();

        // the trade's main conventions : dominant on most of its own codes
        $main = $rows->where('in_trade', true)->pluck('dominant.id')->filter()->countBy()->sortDesc();
        $mainIds = $main->keys()->take(max(1, (int) ceil($main->count() / 2)))->all();
        $rows = $rows->map(fn ($r) => $r + ['other_convention_dominant' => $r['dominant'] !== null && ! in_array($r['dominant']['id'], $mainIds, true)]);

        return ['market' => $market, 'codes' => $rows->all(), 'main_conventions' => $conventions->whereIn('id', $mainIds)->map(fn ($c) => ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name])->values()->all(),
            'registry_enabled' => (bool) config('conventions.registry.enabled'), 'basis' => 'observed_declarations'];
    }

    private function candidate(ConventionCollective $c, array $obs, ?array $criteria): array
    {
        $rules = ConventionCollectiveRule::where('convention_collective_id', $c->id)->get(['id', 'review_status', 'reviewed_value', 'value', 'effective_until', 'effective_from']);

        return ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name, 'share' => (float) $obs['share'], 'declared' => (int) ($obs['declared'] ?? 0), 'sample' => (int) ($obs['sample'] ?? 0),
            'as_of' => $criteria['as_of'] ?? null, 'source' => $criteria['reference'] ?? null, 'kept' => true,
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
