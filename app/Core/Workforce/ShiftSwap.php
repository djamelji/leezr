<?php

namespace App\Core\Workforce;

use App\Core\Live\HasLockVersion;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-869 — an employee proposes to give away (`give`) or exchange (`swap`) a published shift with a colleague.
 * proposed → accepted (colleague) → applied (manager approval) ; declined / rejected / cancelled ;
 * needs_review when a shift changed since the proposal (never applied on a stale state).
 */
class ShiftSwap extends Model
{
    use BelongsToCompany, HasLockVersion;

    protected $table = 'workforce_shift_swaps';

    public const OPEN = ['proposed', 'accepted'];

    protected $fillable = ['company_id', 'type', 'shift_id', 'shift_version', 'requester_employee_id', 'target_employee_id', 'target_shift_id',
        'target_shift_version', 'status', 'message', 'decision_reason', 'decided_by', 'accepted_at', 'decided_at', 'lock_version'];

    protected $casts = ['accepted_at' => 'datetime', 'decided_at' => 'datetime', 'lock_version' => 'integer', 'shift_version' => 'integer', 'target_shift_version' => 'integer'];

    public function shift(): BelongsTo { return $this->belongsTo(Shift::class, 'shift_id'); }

    public function targetShift(): BelongsTo { return $this->belongsTo(Shift::class, 'target_shift_id'); }

    public function requester(): BelongsTo { return $this->belongsTo(Employee::class, 'requester_employee_id'); }

    public function target(): BelongsTo { return $this->belongsTo(Employee::class, 'target_employee_id'); }
}
