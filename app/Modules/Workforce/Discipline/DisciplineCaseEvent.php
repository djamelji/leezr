<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.81 — append-only journal of a disciplinary case. */
class DisciplineCaseEvent extends Model
{
    protected $table = 'workforce_discipline_case_events';

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'case_id', 'event', 'actor_id', 'payload', 'created_at'];

    protected $casts = ['payload' => 'array', 'created_at' => 'datetime'];

    public static function record(DisciplineCase $c, string $event, ?int $actorId, array $payload = []): self
    {
        return self::create(['company_id' => $c->company_id, 'case_id' => $c->id, 'event' => $event, 'actor_id' => $actorId, 'payload' => $payload ?: null, 'created_at' => now()]);
    }
}
