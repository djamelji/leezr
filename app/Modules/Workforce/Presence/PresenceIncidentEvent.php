<?php

namespace App\Modules\Workforce\Presence;

use Illuminate\Database\Eloquent\Model;

/** ADR-903 — one line of an incident's history (append-only). */
class PresenceIncidentEvent extends Model
{
    protected $table = 'workforce_presence_incident_events';

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'incident_id', 'event', 'from_status', 'to_status', 'from_type', 'to_type', 'actor_kind', 'actor_user_id', 'payload', 'created_at'];

    protected $casts = ['payload' => 'array', 'created_at' => 'datetime'];

    public static function record(PresenceIncident $i, string $event, string $actorKind, ?int $actorId = null, array $payload = [], ?string $fromStatus = null, ?string $fromType = null): self
    {
        return self::create(['company_id' => $i->company_id, 'incident_id' => $i->id, 'event' => $event, 'from_status' => $fromStatus, 'to_status' => $i->status,
            'from_type' => $fromType, 'to_type' => $i->type, 'actor_kind' => $actorKind, 'actor_user_id' => $actorId, 'payload' => $payload ?: null,
            'created_at' => now()]);
    }
}
