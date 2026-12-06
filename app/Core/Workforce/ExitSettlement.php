<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ADR-942 — the end-of-contract settlement of one departure (see ExitSettlementService). */
class ExitSettlement extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_exit_settlements';

    protected $fillable = ['company_id', 'employee_id', 'termination_date', 'end_kind', 'inputs', 'inputs_fingerprint', 'computed_at', 'computed_by'];

    protected $casts = ['termination_date' => 'date', 'inputs' => 'array', 'computed_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(ExitSettlementItem::class, 'settlement_id');
    }
}
