<?php

namespace App\Modules\Workforce\Acts;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Workforce finalisation Lot 1 — acts performed by a person on a day (quantity), priced with the dated rate at that
 * date (snapshot), validated or contested, cancelled or rectified (never deleted ; a rectification is a new record
 * pointing to the one it corrects, which becomes `rectified`). An external reference guards against duplicates.
 */
class ActRecord extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['declared', 'approved', 'contested', 'rejected', 'cancelled', 'rectified'];

    /** statuses that still count (pending or validated) — cancelled / rejected / rectified never count */
    public const LIVE = ['declared', 'approved', 'contested'];

    protected $table = 'workforce_act_records';

    protected $fillable = ['company_id', 'employee_id', 'act_type_id', 'date', 'quantity', 'unit_amount_cents', 'currency', 'total_cents', 'rate_id',
        'status', 'reference', 'note', 'declared_by', 'decided_by', 'decided_at', 'decision_reason', 'corrects_id', 'lock_version'];

    protected $casts = ['date' => 'date', 'quantity' => 'float', 'unit_amount_cents' => 'integer', 'total_cents' => 'integer', 'decided_at' => 'datetime', 'lock_version' => 'integer'];

    public function type()
    {
        return $this->belongsTo(ActType::class, 'act_type_id');
    }
}
