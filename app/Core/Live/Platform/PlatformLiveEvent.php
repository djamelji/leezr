<?php

namespace App\Core\Live\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * LC-2 (ADR-967.10) — one fact of the Platform live journal (see the migration). Never a source of truth : the values
 * are always read again through the authorised API.
 */
class PlatformLiveEvent extends Model
{
    public const UPDATED_AT = null;

    public const PRIORITIES = ['info', 'success', 'celebration', 'warning', 'critical'];

    protected $table = 'platform_live_events';

    protected $dateFormat = 'Y-m-d H:i:s.v'; // ms (latency measurement)

    protected $fillable = ['uuid', 'seq', 'type', 'priority', 'dedup_key', 'required_permission', 'metric_keys', 'payload', 'occurred_at', 'sequenced_at', 'dispatched_at'];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'metric_keys' => 'array',
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'sequenced_at' => 'datetime',
            'dispatched_at' => 'datetime',
        ];
    }

    /** The public shape read by the API — never the dedup key (it may name internal ids). */
    public function toWire(): array
    {
        return [
            'id' => $this->uuid, 'seq' => $this->seq, 'type' => $this->type, 'priority' => $this->priority,
            'metrics' => $this->metric_keys ?? [], 'payload' => $this->payload ?? (object) [],
            'occurred_at' => $this->occurred_at?->format('Y-m-d\TH:i:s.vP'),
        ];
    }
}
