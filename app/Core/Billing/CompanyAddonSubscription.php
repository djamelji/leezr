<?php

namespace App\Core\Billing;

use App\Core\Models\Company;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-220: Tracks addon module subscriptions per company.
 *
 * One row per (company_id, module_key) — UNIQUE constraint.
 * Reactivation = UPDATE deactivated_at = null, activated_at = now().
 */
class CompanyAddonSubscription extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'spend_intent_id', // Billing Lot 6b — the spend intent that prepaid this activation (null = historical invoicing)
        'company_id',
        'module_key',
        'interval',
        'amount_cents',
        // BILL-SEAT-01 — per-seat contractual snapshot (null pricing_model = historical row, billed as before)
        'pricing_model',
        'pricing_metric',
        'included_quantity',
        'unit_amount_cents',
        'billed_quantity',     // high-water mark already billed for the period starting billed_period_start
        'billed_period_start',
        'seat_settlement_due_at',   // BILL-SEAT-01 — a final recount at cancellation failed : its moment, settled by the daily recount
        'seat_settlement_quantity', // the head-count at that moment
        'currency',
        'activated_at',
        'deactivated_at',
        'deactivation_reason', // ADR-962.91
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'included_quantity' => 'integer',
            'unit_amount_cents' => 'integer',
            'billed_quantity' => 'integer',
            'billed_period_start' => 'date',
            'seat_settlement_due_at' => 'datetime',
            'seat_settlement_quantity' => 'integer',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    /** BILL-SEAT-01 — a per-seat contract with its snapshot (a historical row has none and is never recounted) */
    public function isSeatContract(): bool
    {
        return $this->pricing_model === 'per_seat' && $this->included_quantity !== null && $this->unit_amount_cents !== null;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereNull('deactivated_at')
                ->orWhere('deactivated_at', '>', now());
        });
    }

    public function scopePendingDeactivation(Builder $query): Builder
    {
        return $query->whereNotNull('deactivated_at')
            ->where('deactivated_at', '>', now());
    }

    /**
     * ADR-341: Calculate the period end date for this addon subscription.
     */
    public function periodEnd(): ?\Carbon\Carbon
    {
        if (! $this->activated_at) {
            return null;
        }

        return $this->interval === 'yearly'
            ? $this->activated_at->copy()->addYear()
            : $this->activated_at->copy()->addMonth();
    }

    /**
     * ADR-341: Calculate prorated credit in cents for immediate deactivation.
     *
     * Formula: amount_cents × (remaining_days / total_period_days)
     * Returns 0 if period already ended or no activated_at.
     */
    public function proratedCreditCents(): int
    {
        $periodEnd = $this->periodEnd();
        if (! $periodEnd || $periodEnd->lte(now())) {
            return 0;
        }

        $periodStart = $this->activated_at;
        $totalDays = $periodStart->diffInDays($periodEnd);
        if ($totalDays <= 0) {
            return 0;
        }

        $remainingDays = now()->diffInDays($periodEnd, false);
        if ($remainingDays <= 0) {
            return 0;
        }

        return (int) round($this->amount_cents * $remainingDays / $totalDays);
    }
}
