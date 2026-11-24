<?php

namespace App\Core\Workforce;

use App\Core\Live\HasLockVersion;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-873 — an expense report line (decided by a person, never by the AI). */
class Expense extends Model
{
    use BelongsToCompany, HasLockVersion;

    protected $table = 'workforce_expenses';

    public const CATEGORIES = ['meal', 'transport', 'lodging', 'mileage', 'supplies', 'other'];

    protected $fillable = ['company_id', 'employee_id', 'spent_on', 'category', 'amount_cents', 'currency', 'description', 'status', 'decided_by', 'decided_at', 'decision_reason', 'lock_version', 'receipt_path', 'receipt_name', 'receipt_mime', 'receipt_size', 'receipt_status', 'receipt_engine', 'receipt_scanned_at'];

    protected $casts = ['spent_on' => 'date', 'decided_at' => 'datetime', 'amount_cents' => 'integer', 'lock_version' => 'integer', 'receipt_size' => 'integer', 'receipt_scanned_at' => 'datetime'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
