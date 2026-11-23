<?php

namespace App\Core\Live;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-868 — one domain event in the transactional outbox (written in the SAME transaction as the business change).
 * Never carries personal data: consumers re-read the resource with the recipient's own rights.
 */
class DomainEvent extends Model
{
    public $timestamps = false;

    protected $table = 'domain_events';

    protected $fillable = ['uuid', 'company_id', 'seq', 'type', 'resource_type', 'resource_id', 'version', 'origin', 'audience', 'payload', 'occurred_at', 'dispatched_at'];

    protected $casts = ['audience' => 'array', 'payload' => 'array', 'occurred_at' => 'datetime', 'dispatched_at' => 'datetime', 'seq' => 'integer', 'version' => 'integer'];

    /** What a client receives (transport or resync) — identical in both paths. */
    public function toWire(): array
    {
        return [
            'id' => $this->uuid, 'seq' => $this->seq, 'type' => $this->type,
            'resource' => $this->resource_type ? ['type' => $this->resource_type, 'id' => $this->resource_id] : null,
            'version' => $this->version, 'origin' => $this->origin, 'payload' => $this->payload ?? [],
            'at' => $this->occurred_at?->toIso8601String(),
        ];
    }
}
