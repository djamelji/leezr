<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-962.79 (D4) — a line of the disciplinary facts registry : a PROJECTION of an established source fact (a presence
 * incident qualified unjustified, a professional incident established), never a copy. Never erased ; never a counter.
 */
class DisciplineFact extends Model
{
    protected $table = 'workforce_discipline_facts';

    public const SOURCE_PRESENCE = 'presence_incident';

    public const SOURCE_WORK = 'work_incident';

    public const STATE_ELIGIBLE = 'eligible';

    public const STATE_RESERVED = 'reserved';       // D5 : held by a procedure in progress

    public const STATE_SANCTIONED = 'sanctioned';   // D5 : founded a pronounced sanction

    public const STATE_TIME_BARRED = 'time_barred';

    public const STATE_INVALIDATED = 'invalidated'; // the initial fact was wrong

    public const STATE_DISMISSED = 'dismissed';     // real, decided not to pursue

    public const STATES = [self::STATE_ELIGIBLE, self::STATE_RESERVED, self::STATE_SANCTIONED, self::STATE_TIME_BARRED, self::STATE_INVALIDATED, self::STATE_DISMISSED];

    public const CONTEST_STATUSES = ['none', 'open', 'upheld', 'rejected'];

    protected $fillable = ['company_id', 'employee_id', 'source_type', 'source_id', 'nature', 'occurred_on', 'known_on', 'known_on_origin', 'known_on_confirmed_at', 'known_on_confirmed_by', 'state', 'state_reason',
        'state_changed_at', 'state_changed_by', 'procedure_id', 'sanction_id', 'contest_status', 'contested_at', 'contested_by', 'contest_reason',
        'contest_resolution', 'contest_resolved_at', 'contest_resolved_by', 'lock_version'];

    protected $casts = ['occurred_on' => 'date', 'known_on' => 'date', 'known_on_confirmed_at' => 'datetime', 'state_changed_at' => 'datetime', 'contested_at' => 'datetime', 'contest_resolved_at' => 'datetime'];
}
