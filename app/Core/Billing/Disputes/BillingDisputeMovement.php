<?php

namespace App\Core\Billing\Disputes;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-971 — one real funds movement of a dispute (one Stripe balance transaction) : withdrawal or reinstatement. */
class BillingDisputeMovement extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'dispute_id', 'provider_balance_transaction_id', 'kind', 'amount', 'fee', 'currency', 'exchange_rate', 'occurred_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'fee' => 'integer', 'occurred_at' => 'datetime'];
    }
}
