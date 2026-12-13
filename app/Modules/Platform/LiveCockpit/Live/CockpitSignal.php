<?php

namespace App\Modules\Platform\LiveCockpit\Live;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * LC-2 (ADR-967.10) — a SIGNAL on Reverb, never a value (ChatGPT LC-2 ruling, DM-0 §10) : « something changed, read
 * again ». It carries the journal head and, for metrics, only their KEYS. The values and the facts are read through the
 * authorised API, which checks the CURRENT rights : a subscription authorised yesterday learns nothing readable after
 * a withdrawal. Sent synchronously (no queue, ADR-973 : nothing to route).
 */
final class CockpitSignal implements ShouldBroadcastNow
{
    /** @param string[] $channels  private channel names (without the `private-` prefix) */
    public function __construct(private readonly array $channels, private readonly string $name, private readonly array $data) {}

    public function broadcastOn(): array
    {
        return array_map(fn (string $c) => new PrivateChannel($c), $this->channels);
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    public function broadcastWith(): array
    {
        return $this->data;
    }
}
