<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-942 — one item of an end-of-contract settlement : gross amount (never net), state, origin, justification. */
class ExitSettlementItem extends Model
{
    use BelongsToCompany;

    public const STATES = ['computed', 'to_check', 'not_computable', 'validated', 'in_payroll', 'not_due'];

    protected $table = 'workforce_exit_settlement_items';

    protected $fillable = ['company_id', 'settlement_id', 'item_key', 'gross_cents', 'state', 'origin', 'justification', 'missing', 'inputs_fingerprint',
        'validated_by', 'validated_at', 'payroll_run_id', 'transmitted_at', 'transmitted_by', 'exported_at', 'history'];

    protected $casts = ['origin' => 'array', 'justification' => 'array', 'missing' => 'array', 'history' => 'array',
        'validated_at' => 'datetime', 'transmitted_at' => 'datetime', 'exported_at' => 'datetime'];
}
