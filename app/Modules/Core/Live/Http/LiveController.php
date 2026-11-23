<?php

namespace App\Modules\Core\Live\Http;

use App\Core\Live\DomainEvent;
use App\Core\Live\LiveAudience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-868 — the consistency path of the living core (independent of the transport):
 *   GET /api/live/config        transport the client should use (reverb when configured, otherwise polling)
 *   GET /api/live/events?since  events after a sequence that THIS user may see (same audience rule as realtime);
 *                               `resync_required` when the gap exceeds the retained window → the client reloads.
 */
class LiveController extends Controller
{
    private const MAX = 200;

    public function config(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        // ADR-889 — the historical SSE invalidation stream is opened by the client only when the server runs it
        $sse = config('realtime.driver') === 'sse';
        // ADR-889 — live tables not migrated yet: an explicit « unavailable » transport (the client shows « Dégradé » and
        // does not poll /live/events), never a 500 that breaks every page at start-up.
        if (! \App\Core\System\SchemaGate::ready('live')) {
            return response()->json(['transport' => 'unavailable', 'reason' => 'schema_pending', 'sse' => $sse, 'reverb' => null, 'head' => 0,
                'company_id' => $company->id, 'user_id' => $request->user()->id, 'permission_channels' => []]);
        }
        $reverb = config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key');
        $head = \App\Core\Live\LiveEvents::head($company->id);

        return response()->json([
            'sse' => $sse,
            'transport' => $reverb ? 'reverb' : 'polling',
            'reverb' => $reverb ? [
                'key' => config('broadcasting.connections.reverb.key'),
                'host' => config('broadcasting.connections.reverb.client.host') ?? config('broadcasting.connections.reverb.options.host'),
                'port' => (int) (config('broadcasting.connections.reverb.client.port') ?? config('broadcasting.connections.reverb.options.port', 443)),
                'scheme' => config('broadcasting.connections.reverb.client.scheme') ?? config('broadcasting.connections.reverb.options.scheme', 'https'),
            ] : null,
            'poll_interval_ms' => 15000,
            'head' => $head,
            'company_id' => $company->id,
            'user_id' => $request->user()->id,
            // ADR-884 — only the permission channels that exist and that this member may join
            'permission_channels' => array_values(array_filter(\App\Core\Live\LiveAudience::BROADCAST_PERMISSIONS, fn ($p) => $request->user()->hasCompanyPermission($company, $p))),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        if (! \App\Core\System\SchemaGate::ready('live')) {
            return \App\Core\System\SchemaGate::pendingResponse('live');
        }
        $since = max(0, (int) $request->query('since', 0));
        $head = \App\Core\Live\LiveEvents::head($company->id);
        $oldest = (int) (DomainEvent::where('company_id', $company->id)->min('seq') ?? ($head + 1));

        if ($since > 0 && $since < $oldest - 1) {
            return response()->json(['events' => [], 'head' => $head, 'resync_required' => true]);
        }
        $audience = app(LiveAudience::class);
        $rows = DomainEvent::where('company_id', $company->id)->where('seq', '>', $since)->orderBy('seq')->limit(self::MAX + 1)->get();
        $more = $rows->count() > self::MAX;
        $visible = $rows->take(self::MAX)->filter(fn ($e) => $audience->canSee($request->user(), $company, $e))->map->toWire()->values();
        $last = $rows->take(self::MAX)->last()?->seq ?? $since;

        return response()->json([
            'events' => $visible,
            'cursor' => $more ? $last : max($last, $head),   // next `since`
            'head' => $head,
            'more' => $more,
            'resync_required' => false,
        ]);
    }
}
