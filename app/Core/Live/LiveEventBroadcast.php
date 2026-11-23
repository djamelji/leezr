<?php

namespace App\Core\Live;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** ADR-868 — the broadcast envelope of a domain event (no personal data, same shape as the resync endpoint). */
final class LiveEventBroadcast implements ShouldBroadcastNow
{
    public function __construct(private readonly DomainEvent $event, private readonly array $channels) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($c) => new PrivateChannel($c), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'live';
    }

    public function broadcastWith(): array
    {
        return $this->event->toWire();
    }
}
