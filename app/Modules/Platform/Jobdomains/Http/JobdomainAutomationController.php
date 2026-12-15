<?php

namespace App\Modules\Platform\Jobdomains\Http;

use App\Core\Jobdomains\Jobdomain;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Conventions\ConventionWatch;
use App\Modules\Workforce\Conventions\JobdomainAutoPreparation;
use App\Modules\Workforce\Conventions\JobdomainReadiness;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use App\Modules\Workforce\Conventions\Sources\LegifranceKaliSource;
use App\Modules\Workforce\Conventions\Sources\SnapshotFileSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-921 — the self-maintaining trade : its readiness and exceptions (read), its automatic preparation (re-run), and an
 * immediate run of the convention watch (operator action ; the recurring one has its own entry, never the scheduler).
 */
class JobdomainAutomationController extends Controller
{
    public function readiness(Request $request, int $id, JobdomainReadiness $readiness): JsonResponse
    {
        $market = (string) ($request->validate(['market_key' => ['nullable', 'string', 'exists:markets,key']])['market_key'] ?? 'FR');

        return response()->json($readiness->for(Jobdomain::findOrFail($id), $market) + [
            'sources' => ['registry' => (bool) config('conventions.registry.enabled'), 'texts' => (bool) config('conventions.kali_archive'), 'watch' => (bool) config('conventions.watch.enabled')],
        ]);
    }

    public function prepare(Request $request, int $id, JobdomainAutoPreparation $preparation): JsonResponse
    {
        $market = (string) ($request->validate(['market_key' => ['nullable', 'string', 'exists:markets,key']])['market_key'] ?? 'FR');
        $run = $preparation->run(Jobdomain::findOrFail($id), $market, $request->user('platform')?->id);

        return response()->json(['run' => $run->id, 'status' => $run->status, 'steps' => $run->stats]);
    }

    public function watch(Request $request, ConventionWatch $watch): JsonResponse
    {
        abort_unless(config('conventions.watch.enabled'), 409, __('conventions.platform.watch_disabled'));
        $market = (string) ($request->validate(['market_key' => ['nullable', 'string', 'exists:markets,key']])['market_key'] ?? 'FR');
        config(['conventions.watch.backoff_seconds' => [0]]); // interactive : one immediate retry, no waiting
        $name = config('conventions.sync.default_source');
        $source = $name === 'legifrance' ? new LegifranceKaliSource((array) config('conventions.sources.legifrance')) : new SnapshotFileSource(config('conventions.sources.snapshot.path'));
        $run = $watch->run($source, $market, config('conventions.kali_archive') ? new KaliArchiveReader((string) config('conventions.kali_archive')) : null);

        return response()->json(['run' => $run->id, 'status' => $run->status, 'error' => $run->error, 'steps' => $run->stats]);
    }

    /** ADR-922 — the compliance configuration a company of this trade receives, for a convention / category / sub-sector */
    public function reference(Request $request, int $id, \App\Modules\Workforce\Conventions\ReferenceConfiguration $reference): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $d = $request->validate(['market_key' => ['nullable', 'string', 'exists:markets,key'], 'convention_id' => ['nullable', 'integer', 'exists:convention_collectives,id'],
            'category' => ['nullable', 'string', 'max:60'], 'scope' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'], 'date' => ['nullable', 'date'],
            // ADR-930 — the person the configuration is for
            // MF-4 (C6) — a dimension's value : one the trade declares when it declares the dimension, else a value key
            'staff_group' => self::dimensionRule($jd, 'staff_group'), 'driving_job' => self::dimensionRule($jd, 'driving_job'), 'night_work' => self::dimensionRule($jd, 'night_work'),
            'territory' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z]{2}-[A-Za-z0-9]{1,6}$/']]);

        return response()->json($reference->build(['jobdomain_key' => $jd->key, 'market_key' => $d['market_key'] ?? 'FR', 'convention_id' => $d['convention_id'] ?? null,
            'category' => $d['category'] ?? null, 'scope' => $d['scope'] ?? null, 'date' => $d['date'] ?? null, 'staff_group' => $d['staff_group'] ?? null,
            'driving_job' => $d['driving_job'] ?? null, 'night_work' => $d['night_work'] ?? null, 'territory' => isset($d['territory']) ? strtoupper($d['territory']) : null]));
    }

    /** ADR-929 — the trade's activities (NAF) and the conventions observed for each (never the legal scope) */
    public function activities(Request $request, int $id, \App\Modules\Workforce\Conventions\JobdomainActivities $activities): JsonResponse
    {
        $d = $request->validate(['market_key' => ['nullable', 'string', 'exists:markets,key']]);

        return response()->json($activities->for(Jobdomain::findOrFail($id), $d['market_key'] ?? 'FR'));
    }

    /** MF-4 (C6) — validation of a population dimension's value against what the trade declares */
    public static function dimensionRule(Jobdomain $jd, string $dimension): array
    {
        $values = \App\Core\Jobdomains\JobdomainCapabilities::values(\App\Core\Jobdomains\JobdomainCapabilities::for($jd->key), $dimension);

        return $values !== [] ? ['nullable', \Illuminate\Validation\Rule::in($values)] : ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'];
    }
}
