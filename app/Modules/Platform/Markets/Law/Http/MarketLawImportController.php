<?php

namespace App\Modules\Platform\Markets\Law\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Platform\Markets\Law\CdtnLabourCodeSource;
use App\Modules\Platform\Markets\Law\LabourCodeSource;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ADR-945 — Market › Code du travail : the labour code import, operated by a Platform manager (`manage_markets`) :
 *   simulate  the extraction and comparison, nothing written ;
 *   import    only after a simulation of the SAME source less than an hour old, nothing imported since ; the Market's
 *             rule versions are saved first (JSON backup) ; it only adds versions « to review » — never a validation,
 *             never an amount applied (the engines read validated rules only) ;
 * Source : the official publication when enabled here (`conventions.law.enabled`), else the dated capture shipped with
 * the release (`resources/data/labour-code`, read from code.travail.gouv.fr — LEGI text).
 */
class MarketLawImportController
{
    private function source(string $market): LabourCodeSource
    {
        if (config('conventions.law.enabled')) {
            return new CdtnLabourCodeSource;
        }
        $path = config('conventions.law.snapshot_path') ?: (config('conventions.law.snapshots')[$market] ?? null);
        if (! $path || ! is_file($path)) {
            throw ValidationException::withMessages(['source' => ['No labour code source for this Market.']]);
        }

        return new SnapshotLabourCodeSource($path);
    }

    private function present(ConventionSyncRun $r): array
    {
        return ['id' => $r->id, 'status' => $r->status, 'at' => $r->created_at?->toIso8601String(), 'error' => $r->error,
            'source' => $r->stats['source'] ?? null, 'counts' => $r->stats['counts'] ?? [], 'backup' => $r->stats['backup'] ?? null,
            'rules' => collect((array) ($r->stats['rules'] ?? []))->map(fn ($x, $k) => ['rule_key' => $k, 'outcome' => $x['outcome'] ?? null, 'articles' => $x['articles'] ?? [],
                'version_id' => $x['version_id'] ?? null, 'review_status' => $x['review_status'] ?? null])->values()->all()];
    }

    public function index(string $marketKey): JsonResponse
    {
        abort_unless(config('conventions.law.extractors.'.$marketKey), 404);
        $runs = ConventionSyncRun::query()->where('source', 'law')->where('market_key', $marketKey)->latest('id')->limit(10)->get();
        $name = rescue(fn () => $this->source($marketKey)->name(), null, false);

        return response()->json(['source' => $name, 'official' => (bool) config('conventions.law.enabled'), 'runs' => $runs->map(fn ($r) => $this->present($r))->values()]);
    }

    public function simulate(Request $request, string $marketKey, MarketLawSync $sync): JsonResponse
    {
        abort_unless(config('conventions.law.extractors.'.$marketKey), 404);
        $run = $sync->run($marketKey, $this->source($marketKey), true, $request->user('platform')?->id);
        app(AuditLogger::class)->logPlatform('market_law.simulated', 'market', $marketKey, ['metadata' => ['run' => $run->id, 'counts' => $run->stats['counts'] ?? null]]);

        return response()->json(['run' => $this->present($run)]);
    }

    public function import(Request $request, string $marketKey, MarketLawSync $sync): JsonResponse
    {
        abort_unless(config('conventions.law.extractors.'.$marketKey), 404);
        $d = $request->validate(['simulation_run_id' => ['required', 'integer'], 'rules' => ['nullable', 'array', 'max:100'], 'rules.*' => ['string', 'max:80']]);
        $simId = (int) $d['simulation_run_id'];
        $source = $this->source($marketKey);
        $sim = ConventionSyncRun::query()->where('source', 'law')->where('market_key', $marketKey)->whereKey($simId)->first();
        $since = $sim ? ConventionSyncRun::query()->where('source', 'law')->where('market_key', $marketKey)->where('id', '>', $sim->id)->where('status', 'succeeded')->exists() : true;
        if (! $sim || $sim->status !== 'simulated' || ($sim->stats['source'] ?? null) !== $source->name() || $sim->created_at->lt(now()->subHour()) || $since) {
            throw ValidationException::withMessages(['simulation_run_id' => [__('market_rules.law_simulation_required')]]);
        }
        // ADR-945 : only rules the simulation covered ; a selection imports those alone
        $only = ! empty($d['rules']) ? array_values(array_intersect($d['rules'], array_keys((array) ($sim->stats['rules'] ?? [])))) : null;
        if ($only === []) {
            throw ValidationException::withMessages(['rules' => ['Unknown rules.']]);
        }
        $run = $sync->run($marketKey, $source, false, $request->user('platform')?->id, $only);
        app(AuditLogger::class)->logPlatform('market_law.imported', 'market', $marketKey, ['metadata' => ['run' => $run->id, 'simulation' => $sim->id,
            'counts' => $run->stats['counts'] ?? null, 'backup' => $run->stats['backup']['path'] ?? null]]);

        return response()->json(['run' => $this->present($run)]);
    }
}
