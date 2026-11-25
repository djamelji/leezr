<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** C3 (ADR-907, I6) — a dated regularisation of a validated day (the validated day itself never changes). */
class TimeRegularization extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_time_regularizations';

    public const KINDS = ['worked_added', 'worked_removed'];

    // C3.1 — processing by payroll preparation (never a rewrite of the locked period)
    public const TO_PROCESS = 'to_process';
    public const INCLUDED = 'included';
    public const DISMISSED = 'dismissed';

    protected $fillable = ['company_id', 'employee_id', 'local_date', 'timesheet_period_id', 'kind', 'from_at', 'to_at', 'timezone', 'minutes', 'reason', 'booked_on', 'created_by',
        'status', 'payroll_run_id', 'processed_by', 'processed_at', 'processing_note'];

    protected $casts = ['local_date' => 'date', 'booked_on' => 'date', 'from_at' => 'datetime', 'to_at' => 'datetime', 'minutes' => 'integer', 'processed_at' => 'datetime'];
}
