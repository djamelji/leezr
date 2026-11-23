<?php

namespace App\Core\Live;

/**
 * ADR-868 — realtime consumer: broadcasts the minimal wire form on the private channels of the event audience.
 * With BROADCAST_CONNECTION=reverb it reaches the browsers over WebSocket; with log/null (tests, DEV before the
 * infrastructure is validated) nothing is pushed and clients rely on the resync endpoint — consistency unchanged.
 */
final class BroadcastConsumer implements LiveConsumer
{
    public function key(): string
    {
        return 'broadcast';
    }

    public function handle(DomainEvent $event): void
    {
        $channels = app(LiveAudience::class)->channels($event);
        if ($channels === []) {
            return;
        }
        broadcast(new LiveEventBroadcast($event, $channels));
    }
}
