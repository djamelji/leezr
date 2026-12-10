<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.79 — append-only journal of a disciplinary fact (state, known_on correction, contestation). */
class DisciplineFactEvent extends Model
{
    protected $table = 'workforce_discipline_fact_events';

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'fact_id', 'event', 'actor_user_id', 'payload', 'created_at'];

    protected $casts = ['payload' => 'array', 'created_at' => 'datetime'];

    public static function record(DisciplineFact $f, string $event, ?int $actorId, array $payload = []): self
    {
        return self::create(['company_id' => $f->company_id, 'fact_id' => $f->id, 'event' => $event, 'actor_user_id' => $actorId, 'payload' => $payload ?: null, 'created_at' => now()]);
    }
}
