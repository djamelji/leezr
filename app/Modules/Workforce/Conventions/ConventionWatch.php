<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Alerts\PlatformAlert;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Establishment;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Sources\ConventionSource;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-921 — the recurring watch of the official convention sources, end to end, under its own lock (never the global
 * scheduler : scripts/conventions-watch.sh is its own entry) :
 *   catalogue (new conventions, versions / amendments, value and classification changes, effective dates, abrogations)
 *   → official texts of the conventions in use (hash, idempotent) → extraction → legal-review submission
 *   → impacts of what changed → propagation of what reached its date.
 * Each step is retried (back-off) ; a step still failing ends the run `failed` and raises ONE Platform alert ; the next
 * successful run resolves it. Re-running is idempotent (hash / upsert / unique impacts) : no duplicate.
 */
final class ConventionWatch
{
    public const ALERT_TYPE = 'convention_watch_failed';

    public function __construct(private readonly ConventionCatalogueSync $catalogue, private readonly ConventionChangeAnalyzer $analyzer,
        private readonly ConventionPropagation $propagation) {}

    public function run(ConventionSource $source, string $market, ?KaliArchiveReader $texts = null): ConventionSyncRun
    {
        $lock = Cache::lock('conventions-watch:'.$market, (int) config('conventions.sync.lock_seconds', 900));
        if (! $lock->get()) {
            return ConventionSyncRun::create(['source' => 'watch', 'market_key' => $market, 'status' => 'refused', 'error' => 'already_running', 'started_at' => now(), 'finished_at' => now()]);
        }
        $run = ConventionSyncRun::create(['source' => 'watch', 'market_key' => $market, 'status' => 'running', 'started_at' => now()]);
        $steps = [];
        try {
            $steps['catalogue'] = $this->retry(function () use ($source, $market) {
                $r = $this->catalogue->run($source, $market);
                if ($r->status !== 'succeeded') {
                    throw new \RuntimeException($r->error ?: $r->status);
                }

                return ['run' => $r->id] + (array) $r->stats;
            });
            $steps['texts'] = $texts === null || ! $texts->available() ? ['status' => 'unavailable', 'reason' => 'no_official_text_archive']
                : $this->retry(fn () => $this->texts($market, $texts));
            // ADR-960 — what passes every proof applies by itself (before impacts) ; the rest is an exception, said
            if (\App\Modules\Platform\Markets\Rules\RuleAutoValidator::enabled()) {
                $auto = app(\App\Modules\Platform\Markets\Rules\RuleAutoValidator::class)->runAll($market);
                $steps['auto_validation'] = ['validated' => count($auto['market']['validated']) + collect($auto['conventions'])->sum(fn ($c) => count($c['validated'])),
                    'exceptions' => count($auto['market']['exceptions']) + collect($auto['conventions'])->sum(fn ($c) => count($c['exceptions']))];
            }
            $steps['impacts'] = ['prepared' => $this->analyzer->analyseOpen()];
            $steps['propagation'] = $this->propagation->run();
            $failed = collect($steps)->filter(fn ($s) => ($s['status'] ?? null) === 'failed');
            $run->update(['status' => $failed->isEmpty() ? 'succeeded' : 'failed', 'stats' => $steps, 'finished_at' => now(),
                'error' => $failed->isEmpty() ? null : $failed->map(fn ($s, $k) => $k.': '.$s['error'])->implode(' ; ')]);
            $failed->isEmpty() ? $this->resolveAlert($market) : $this->alert($market, $run);

            return $run->fresh();
        } finally {
            $lock->release();
        }
    }

    /** the conventions in use (companies, establishments, trades) : their official texts, then extraction of what changed */
    private function texts(string $market, KaliArchiveReader $reader): array
    {
        $ids = Company::query()->whereNotNull('default_convention_collective_id')->pluck('default_convention_collective_id')
            ->merge(Establishment::withoutGlobalScopes()->whereNotNull('convention_collective_id')->pluck('convention_collective_id'))
            ->merge(JobdomainActivities::officialCandidateIds($market))->unique(); // ADR-932 : and the conventions whose official scope cites a trade's activity
        $out = ['conventions' => 0, 'new_articles' => 0, 'changes' => 0, 'submitted' => 0];
        foreach (ConventionCollective::query()->forMarket($market)->whereIn('id', $ids)->get() as $cc) {
            if (! Sources\ConventionIdcc::isConvention($cc->idcc)) {
                continue;
            }
            $r = app(ConventionTextSync::class)->run($cc, $reader, now()->toDateString());
            if (($r['status'] ?? null) === 'refused') {
                continue;
            }
            $out['conventions']++;
            $out['new_articles'] += (int) ($r['new'] ?? 0);
            $out['changes'] += (int) ($r['changes'] ?? 0);
            if (($r['new'] ?? 0) > 0) {
                $out['submitted'] += (int) (app(ProvisionExtractionService::class)->extract($cc)['submitted'] ?? 0);
            }
        }

        return $out;
    }

    /** a step is retried with back-off ; the last error is kept (never swallowed) */
    private function retry(callable $step): array
    {
        $delays = (array) config('conventions.watch.backoff_seconds', [30, 120, 600]);
        $attempt = 0;
        $last = null;
        do {
            try {
                return ['status' => 'succeeded', 'attempts' => $attempt + 1] + $step();
            } catch (\Throwable $e) {
                $last = mb_substr($e->getMessage(), 0, 300);
                if ($attempt < count($delays) && $delays[$attempt] > 0) {
                    sleep((int) $delays[$attempt]);
                }
            }
        } while (++$attempt <= count($delays));

        return ['status' => 'failed', 'attempts' => $attempt, 'error' => $last];
    }

    private function alert(string $market, ConventionSyncRun $run): void
    {
        PlatformAlert::updateOrCreate(['fingerprint' => PlatformAlert::fingerprint('conventions', self::ALERT_TYPE, 'market', crc32($market))], [
            'source' => 'conventions', 'type' => self::ALERT_TYPE, 'severity' => 'critical', 'status' => 'active', 'company_id' => null,
            'title' => 'Convention watch failed ('.$market.')', 'description' => 'Run #'.$run->id.' : '.$run->error.'. Automatic retries are exhausted ; the next run resumes from where it stopped.',
            'metadata' => ['run' => $run->id, 'market' => $market], 'target_type' => 'market', 'target_id' => crc32($market)]);
    }

    private function resolveAlert(string $market): void
    {
        PlatformAlert::query()->where('fingerprint', PlatformAlert::fingerprint('conventions', self::ALERT_TYPE, 'market', crc32($market)))
            ->where('status', '!=', 'resolved')->update(['status' => 'resolved', 'resolved_at' => now()]);
    }
}
