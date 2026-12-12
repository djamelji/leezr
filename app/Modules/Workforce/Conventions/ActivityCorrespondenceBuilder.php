<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\Sources\CdtnAgreementDirectory;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use Illuminate\Support\Facades\DB;

/**
 * ADR-916 — feeds the JobDomain → conventions correspondence from official data, automatically :
 * for every activity code of the JobDomain, the conventions the companies of that activity DECLARE (official directory,
 * DSN declarations), kept when their share reaches a threshold on a sufficient sample ; their identity comes from the
 * Code du travail numérique. Evidence is stored with the convention (basis, share, sample, date, source) ; an IDCC
 * without an official identity is skipped. This is a correspondence by OBSERVATION, never the legal scope : the
 * company still confirms its convention.
 */
final class ActivityCorrespondenceBuilder
{
    public function __construct(private readonly CompanyRegistry $registry, private readonly CdtnAgreementDirectory $directory) {}

    public function build(Jobdomain $jd, string $market, int $pages = 4, float $minShare = 0.10, int $minSample = 20): array
    {
        $codes = (array) ($jd->activity_codes[$market] ?? []);
        $run = ConventionSyncRun::create(['source' => $this->registry->name(), 'market_key' => $market, 'status' => 'running', 'started_at' => now()]);
        $report = [];
        $observed = []; // convention id => [code => evidence]
        try {
            foreach ($codes as $code) {
                $o = $this->registry->observedForActivity((string) $code, $pages);
                $line = ['code' => $code, 'sample' => $o['sample'], 'without_convention' => $o['without'], 'kept' => [], 'below_threshold' => [], 'unknown_identity' => []];
                if ($o['sample'] < $minSample) {
                    $report[] = $line + ['status' => 'insufficient_sample'];

                    continue;
                }
                foreach ($o['counts'] as $idcc => $n) {
                    $share = round($n / $o['sample'], 3);
                    if ($share < $minShare) {
                        $line['below_threshold'][$idcc] = $share;

                        continue;
                    }
                    $cc = $this->convention((string) $idcc, $market, $run);
                    if (! $cc) {
                        $line['unknown_identity'][] = $idcc;

                        continue;
                    }
                    $observed[$cc->id][strtoupper((string) $code)] = ['share' => $share, 'declared' => $n, 'sample' => $o['sample']];
                    $line['kept'][$idcc] = $share;
                }
                $report[] = $line + ['status' => 'ok'];
            }
            $this->store($observed, array_map('strtoupper', $codes), $market, $run);
            $run->update(['status' => 'succeeded', 'stats' => ['codes' => count($codes), 'conventions' => count($observed), 'report' => $report], 'finished_at' => now()]);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'stats' => ['report' => $report], 'finished_at' => now()]);
        }

        return ['run' => $run->id, 'status' => $run->status, 'report' => $report];
    }

    private function convention(string $idcc, string $market, ConventionSyncRun $run): ?ConventionCollective
    {
        return ConventionCatalogue::ensure($idcc, $market, $this->directory, $run->id);
    }

    /** writes the observed codes on each convention ; a code no longer observed for a convention is removed from it */
    private function store(array $observed, array $codes, string $market, ConventionSyncRun $run): void
    {
        DB::transaction(function () use ($observed, $codes, $market, $run) {
            $touched = ConventionCollective::query()->forMarket($market)->get()
                ->filter(fn ($c) => isset($observed[$c->id]) || array_intersect(array_keys($c->activity_criteria['observed'] ?? []), $codes) !== []);
            foreach ($touched as $cc) {
                $before = $cc->activity_criteria;
                $keptObserved = array_diff_key($before['observed'] ?? [], array_flip($codes)) + ($observed[$cc->id] ?? []);
                $legal = ($before['basis'] ?? null) === 'observed_declarations' ? [] : array_map('strtoupper', (array) ($before['codes'] ?? []));
                $after = $keptObserved === [] && $legal === [] ? null : [
                    'codes' => array_values(array_unique(array_merge($legal, array_keys($keptObserved)))),
                    'basis' => $legal === [] ? 'observed_declarations' : 'published_scope_and_observed',
                    'observed' => $keptObserved,
                    'reference' => "API Recherche d'entreprises (DINUM) — conventions déclarées en DSN".($legal ? ' ; '.($before['reference'] ?? '') : ''),
                    'source' => 'registry_dsn', 'as_of' => now()->toDateString()];
                // ADR-969.10 — compared by CONTENT : a JSON column read back from MySQL has its keys reordered, and a byte
                // comparison then saw a « change » on every run (a spurious open criteria_changed each time)
                if (self::canon($before['codes'] ?? null) === self::canon($after['codes'] ?? null) && self::canon($before['observed'] ?? null) === self::canon($after['observed'] ?? null)) {
                    continue;
                }
                $cc->update(['activity_criteria' => $after]);
                ConventionChange::create(['convention_collective_id' => $cc->id, 'sync_run_id' => $run->id, 'kind' => 'criteria_changed', 'before' => $before, 'after' => $after, 'status' => 'open']);
            }
        });
    }

    /** Key order of associative arrays ignored (recursively), list order kept. */
    private static function canon(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        $v = array_map(self::canon(...), $v);
        if (! array_is_list($v)) {
            ksort($v);
        }

        return $v;
    }
}
