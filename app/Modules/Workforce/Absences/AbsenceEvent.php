<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Finalisation 2 (ADR-908) — the dated history of an absence file (decisions, documents, requests, reminders). */
class AbsenceEvent extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $table = 'workforce_absence_events';

    protected $fillable = ['company_id', 'leave_request_id', 'event', 'actor_id', 'actor_kind', 'payload', 'visible_to_employee', 'created_at'];

    protected $casts = ['payload' => 'array', 'visible_to_employee' => 'boolean', 'created_at' => 'datetime'];
}
