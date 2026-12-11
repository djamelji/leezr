<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\Invoice;
use App\Core\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Billing Lot 6b — an accepted new spend settled immediately (docs/bmad/billing-lot6/02-6b-conception.md §3).
 *
 * awaiting_payment → requires_action / processing → paid (settled, operation not executed yet) → fulfilled ;
 * failed (refused, retryable until expiry) ; uncertain (provider outcome unknown, re-read by the reconciliation) ;
 * expired (quote validity over AND the provider payment confirmed cancelled) ; cancelled.
 */
class BillingSpendIntent extends Model
{
    public const KINDS = ['module_activation', 'plan_change', 'subscription_period'];

    /** States in which money may still arrive : never released, the reconciliation re-reads the provider. */
    public const OPEN = ['awaiting_payment', 'requires_action', 'processing', 'failed', 'uncertain'];

    public const QUOTE_VALIDITY_MINUTES = 30;

    protected $fillable = [
        'company_id', 'kind', 'payload', 'quote', 'quote_hash', 'amount_ttc', 'wallet_amount', 'currency', 'settlement', 'status',
        'draft_invoice_id', 'invoice_id', 'provider', 'provider_payment_id', 'user_id', 'idempotency_key',
        'expires_at', 'accepted_at', 'paid_at', 'fulfilled_at', 'failure_reason', 'result',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array', 'quote' => 'array', 'result' => 'array', 'amount_ttc' => 'integer', 'wallet_amount' => 'integer',
            'expires_at' => 'datetime', 'accepted_at' => 'datetime', 'paid_at' => 'datetime', 'fulfilled_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function draftInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'draft_invoice_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function toClient(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'status' => $this->status, 'settlement' => $this->settlement,
            'amount_ttc' => $this->amount_ttc, 'wallet_amount' => (int) $this->wallet_amount, 'card_amount' => (int) $this->amount_ttc - (int) $this->wallet_amount,
            'currency' => $this->currency, 'quote' => $this->quote,
            'expires_at' => $this->expires_at?->toIso8601String(), 'invoice_id' => $this->invoice_id,
            'failure_reason' => $this->failure_reason, 'modules' => $this->payload['modules'] ?? null,
        ];
    }
}
