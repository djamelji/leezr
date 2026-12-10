<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.82 — a pronounced sanction (its own row : the antecedents read it), its frozen regulatory versions, its notification. */
class DisciplineSanction extends Model
{
    protected $table = 'workforce_discipline_sanctions';

    public const STATUS_PRONOUNCED = 'pronounced';

    public const STATUS_NOTIFIED = 'notified';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = ['company_id', 'employee_id', 'case_id', 'code', 'label', 'decision_text', 'pronounced_on', 'pronounced_by', 'regulatory', 'status',
        'notification_mode', 'notified_on', 'received_on', 'notified_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'lock_version'];

    protected $casts = ['pronounced_on' => 'date', 'notified_on' => 'date', 'received_on' => 'date', 'regulatory' => 'array', 'cancelled_at' => 'datetime'];
}
