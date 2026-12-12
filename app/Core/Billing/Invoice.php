<?php

namespace App\Core\Billing;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'subscription_id', 'renewal_key', 'parent_invoice_id', 'company_id', 'number', 'annexe_suffix',
        'amount', 'subtotal', 'tax_amount', 'tax_rate_bps', 'tax_exemption_reason',
        'wallet_credit_applied', 'amount_due', 'coupon_id',
        'currency', 'status', 'provider', 'provider_invoice_id',
        'period_start', 'period_end', 'billing_snapshot',
        'issued_at', 'due_at', 'paid_at',
        'finalized_at', 'voided_at',
        'retry_count', 'next_retry_at',
        'notes', 'metadata',
    ];

    /** Billing audit lot 3 — a voided renewal frees its period : it may be issued again (renewal_key is unique). */
    protected static function booted(): void
    {
        static::saving(function (Invoice $invoice) {
            if ($invoice->status === 'void' && $invoice->renewal_key !== null) {
                $invoice->renewal_key = null;
            }
        });

        // ADR-964.5 — a company told « paiement échoué » is told when the invoice is finally paid, whatever the path
        // (scheduled retry, « Payer », webhook, wallet) : never left on the bad news
        // ADR-969.4 — a wallet credit applied after issuance leaves the receivable in the ledger, whatever the path (pay
        // now, batch pay, dunning retry) : the same treatment as a wallet credit applied at issuance
        static::updated(function (Invoice $invoice) {
            $delta = (int) $invoice->wallet_credit_applied - (int) $invoice->getOriginal('wallet_credit_applied');
            if ($delta > 0 && $invoice->getOriginal('finalized_at') !== null && LedgerService::alreadyPosted('invoice_issued', 'invoice', $invoice->id)) {
                LedgerService::recordWalletAppliedAfterIssue($invoice, $delta, 'wallet:'.$invoice->getOriginal('wallet_credit_applied').'+'.$delta);
            }
        });

        static::updated(function (Invoice $invoice) {
            if ($invoice->wasChanged('status') && $invoice->status === 'paid' && ! empty($invoice->metadata['payment_failed_notified_at'] ?? null)) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => Dunning\DunningNotifier::notifyRecovered($invoice->fresh()));
            }
        });
    }

    public static function renewalKey(int $subscriptionId, string $start, string $end): string
    {
        return "renewal:{$subscriptionId}:{$start}:{$end}";
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'subtotal' => 'integer',
            'tax_amount' => 'integer',
            'tax_rate_bps' => 'integer',
            'wallet_credit_applied' => 'integer',
            'amount_due' => 'integer',
            'retry_count' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
            'billing_snapshot' => 'array',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'finalized_at' => 'datetime',
            'voided_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected $appends = ['display_number'];

    /** The amount as a notification reads it (« 34,80 EUR ») — used by the billing notices' :amount (ADR-964.4). */
    public function getFormattedTotalAttribute(): string
    {
        return number_format(((int) $this->amount) / 100, 2, ',', ' ').' '.($this->currency ?? 'EUR');
    }

    public function getDisplayNumberAttribute(): string
    {
        return $this->displayNumber();
    }

    // ── Relationships ──

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function parentInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_invoice_id');
    }

    public function annexes(): HasMany
    {
        return $this->hasMany(self::class, 'parent_invoice_id');
    }

    // ── Accessors ──

    /**
     * ADR-328: Display number includes annexe suffix when present.
     * Example: INV-2026-000001-A
     */
    public function displayNumber(): string
    {
        if ($this->annexe_suffix && $this->parent_invoice_id) {
            $parentNumber = $this->relationLoaded('parentInvoice')
                ? $this->parentInvoice->number
                : self::where('id', $this->parent_invoice_id)->value('number');

            return $parentNumber.'-'.$this->annexe_suffix;
        }

        return $this->number ?? '';
    }

    public function isAnnexe(): bool
    {
        return $this->parent_invoice_id !== null;
    }

    // ── Guards ──

    public function isFinalized(): bool
    {
        return $this->finalized_at !== null;
    }

    public function isMutable(): bool
    {
        return ! $this->isFinalized();
    }
}
