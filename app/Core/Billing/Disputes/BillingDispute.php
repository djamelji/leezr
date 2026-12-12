<?php

namespace App\Core\Billing\Disputes;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ADR-971 — a payment dispute, canonical record (one per provider dispute id). */
class BillingDispute extends Model
{
    use BelongsToCompany;

    public const OPEN_STATUSES = ['warning_needs_response', 'warning_under_review', 'needs_response', 'under_review', 'appeal_needs_response', 'appeal_under_review'];

    public const TERMINAL_STATUSES = ['warning_closed', 'won', 'lost', 'prevented'];

    protected $fillable = ['company_id', 'payment_id', 'invoice_id', 'provider_key', 'provider_dispute_id', 'provider_charge_id', 'provider_payment_intent_id',
        'amount', 'currency', 'reason', 'status', 'outcome', 'evidence_due_by', 'opened_at', 'closed_at', 'last_event_at', 'needs_provider_check', 'claim_written_off_at', 'claim_written_off_by', 'claim_write_off_reason'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'evidence_due_by' => 'datetime', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'last_event_at' => 'datetime', 'needs_provider_check' => 'boolean', 'claim_written_off_at' => 'datetime'];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(BillingDisputeMovement::class, 'dispute_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(BillingDisputeEvent::class, 'dispute_id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    /** Funds still held by the dispute (withdrawn − reinstated), cents. */
    public function heldAmount(): int
    {
        $m = $this->movements()->withoutGlobalScopes()->get(['kind', 'amount']);

        return (int) $m->where('kind', 'withdrawal')->sum('amount') - (int) $m->where('kind', 'reinstatement')->sum('amount');
    }
}
