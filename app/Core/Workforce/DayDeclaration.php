<?php

namespace App\Core\Workforce;

use App\Core\Live\HasLockVersion;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-870 — mode B: the employee confirms a day (worked, half day, rest, absence); a manager validates per policy. */
class DayDeclaration extends Model
{
    use BelongsToCompany, HasLockVersion;

    protected $table = 'workforce_day_declarations';

    public const KINDS = ['worked', 'half_am', 'half_pm', 'rest', 'absence'];

    protected $fillable = ['company_id', 'employee_id', 'date', 'kind', 'note', 'status', 'policy_id', 'decided_by', 'decided_at', 'decision_reason', 'lock_version',
        'start_time', 'end_time', 'break_minutes', 'worked_minutes', 'counting', 'declared_by']; // C2.3

    protected $casts = ['date' => 'date', 'decided_at' => 'datetime', 'lock_version' => 'integer', 'break_minutes' => 'integer', 'worked_minutes' => 'integer'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Days counted (forfait jours): worked 1, half day 0.5, otherwise 0. */
    public function days(): float
    {
        return match ($this->kind) { 'worked' => 1.0, 'half_am', 'half_pm' => 0.5, default => 0.0 };
    }
}
