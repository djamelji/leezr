<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.79 — append-only journal of a professional incident. */
class WorkIncidentEvent extends Model
{
    protected $table = 'workforce_work_incident_events';

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'incident_id', 'event', 'actor_kind', 'actor_user_id', 'payload', 'created_at'];

    protected $casts = ['payload' => 'array', 'created_at' => 'datetime'];

    public static function record(WorkIncident $i, string $event, string $actorKind, ?int $actorId, array $payload = []): self
    {
        return self::create(['company_id' => $i->company_id, 'incident_id' => $i->id, 'event' => $event, 'actor_kind' => $actorKind,
            'actor_user_id' => $actorId, 'payload' => $payload ?: null, 'created_at' => now()]);
    }
}
