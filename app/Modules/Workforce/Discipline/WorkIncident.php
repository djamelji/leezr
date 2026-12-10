<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.79 (D4) — a professional incident : a DECLARED fact, to examine ; never a fault by itself. */
class WorkIncident extends Model
{
    protected $table = 'workforce_work_incidents';

    public const CATEGORIES = ['customer', 'safety', 'equipment', 'conduct', 'instruction', 'other'];

    public const STATUS_DECLARED = 'declared';

    public const STATUS_ESTABLISHED = 'established';

    public const STATUS_NO_ACTION = 'no_action';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = ['company_id', 'employee_id', 'category', 'occurred_on', 'known_on', 'title', 'description', 'employee_summary', 'witnesses',
        'status', 'declared_by_user_id', 'qualified_by_user_id', 'qualified_at', 'qualification_reason', 'lock_version'];

    protected $casts = ['occurred_on' => 'date', 'known_on' => 'date', 'witnesses' => 'array', 'qualified_at' => 'datetime'];

    public function documents()
    {
        return $this->hasMany(WorkIncidentDocument::class, 'incident_id');
    }
}
