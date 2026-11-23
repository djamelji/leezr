<?php

namespace App\Modules\Platform\Live;

use App\Core\Live\DomainEvent;
use App\Core\Live\LiveDispatcher;
use App\Core\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;

/**
 * ADR-880 — Platform › Opérations › Supervision temps réel: the event bus (outbox) seen as COUNTERS only (doc 24 §2,
 * W12): backlog, oldest pending age, events and consumptions over 24 h per consumer, transport configured. Never a
 * payload, a name or a company label. The replay (realtime.governance) runs the same idempotent dispatcher as the
 * scheduled sweeper and is audited.
 */
class OutboxSupervisionController
{
    public function show(): JsonResponse
    {
        $pending = DomainEvent::query()->withoutGlobalScopes()->whereNull('dispatched_at');
        $oldest = (clone $pending)->min('occurred_at');
        $since = now()->subDay();
        $consumers = collect(LiveDispatcher::consumers())->map(fn ($class) => app($class)->key())->values();
        $done = \App\Core\Live\OutboxStats::consumptionsSince($since);

        return response()->json([
            'transport' => config('broadcasting.default'),
            'pending' => (clone $pending)->count(),
            'oldest_pending_seconds' => $oldest ? (int) now()->diffInSeconds(\Carbon\Carbon::parse($oldest)) : 0,
            'events_24h' => DomainEvent::query()->withoutGlobalScopes()->where('occurred_at', '>=', $since)->count(),
            'companies_24h' => DomainEvent::query()->withoutGlobalScopes()->where('occurred_at', '>=', $since)->distinct('company_id')->count('company_id'),
            'consumers' => $consumers->map(fn ($k) => ['key' => $k, 'processed_24h' => (int) ($done[$k] ?? 0)]),
        ]);
    }

    public function replay(): JsonResponse
    {
        $companies = DomainEvent::query()->withoutGlobalScopes()->whereNull('dispatched_at')->distinct()->pluck('company_id');
        $n = 0;
        foreach ($companies as $cid) {
            $n += app(LiveDispatcher::class)->dispatchCompany((int) $cid);
        }
        app(AuditLogger::class)->logPlatform('realtime.outbox_replayed', 'outbox', null, ['diffAfter' => ['dispatched' => $n, 'companies' => $companies->count()]]);

        return response()->json(['dispatched' => $n]);
    }
}
