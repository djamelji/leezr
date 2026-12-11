<?php

namespace App\Core\Billing;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-962.97 — one restitution of collected money (to the bank or to the wallet) and its life cycle :
 * requested → pending → succeeded | failed | canceled. Its amount is reserved on the payment while requested / pending.
 */
class PaymentRefund extends Model
{
    use BelongsToCompany;

    public const ACTIVE = ['requested', 'pending', 'succeeded'];

    /** reversed : recorded as succeeded, then the provider confirmed the money came back (ADR-962.97 addendum 2) */
    public const TERMINAL = ['succeeded', 'failed', 'canceled', 'reversed'];

    protected $fillable = [
        'company_id', 'payment_id', 'invoice_id', 'credit_note_id', 'amount', 'currency', 'destination', 'status', 'origin',
        'provider', 'provider_refund_id', 'idempotency_key', 'reason_internal', 'reason_public', 'failure_code', 'last_error',
        'requested_by', 'processed_at', 'provider_status', 'contradiction_at', 'contradiction', 'contradiction_resolved_at',
        'contradiction_resolved_by', 'contradiction_note', 'regularizes_refund_id',
    ];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'processed_at' => 'datetime', 'contradiction_at' => 'datetime', 'contradiction_resolved_at' => 'datetime'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }
}
