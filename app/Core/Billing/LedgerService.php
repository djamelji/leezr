<?php

namespace App\Core\Billing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ADR-142 D3f: Double-entry financial ledger service.
 *
 * Every financial event produces at least 2 entries:
 *   - SUM(debit) == SUM(credit) per correlation_id
 *
 * Account codes: AR, CASH, REVENUE, REFUND, BAD_DEBT
 *
 * Ledger writes happen AFTER business state success.
 * Never throws — failures are logged, never break the business flow.
 */
class LedgerService
{
    /**
     * Record invoice issued (finalized).
     *
     * Debit AR (accounts receivable), Credit REVENUE.
     */
    public static function recordInvoiceIssued(Invoice $invoice): void
    {
        self::assertPeriodOpen($invoice->company_id);
        self::assertNotFrozen($invoice->company_id);

        if (self::alreadyPosted('invoice_issued', 'invoice', $invoice->id)) {
            return; // Idempotent: this invoice was already posted
        }

        $correlationId = Str::uuid()->toString();
        $amount = self::toCents($invoice->amount_due);

        if ($amount <= 0) {
            return; // Zero-amount invoices don't hit the ledger
        }

        // F3: isolate VAT. REVENUE must carry HT only; collected VAT lives on its own
        // account. When a wallet credit reduced amount_due below the gross (subtotal+VAT),
        // split the receivable proportionally so the ledger stays balanced
        // (AR = REVENUE + VAT_PAYABLE) without double-counting the wallet credit.
        $subtotal = self::toCents($invoice->subtotal);
        $tax = self::toCents($invoice->tax_amount);
        $gross = $subtotal + $tax;

        if ($tax > 0 && $gross > 0) {
            $revenue = round($amount * $subtotal / $gross);
            $vat = $amount - $revenue;
        } else {
            $revenue = $amount;
            $vat = 0.0;
        }

        DB::transaction(function () use ($invoice, $correlationId, $amount, $revenue, $vat) {
            $now = now();
            $base = [
                'company_id' => $invoice->company_id,
                'entry_type' => 'invoice_issued',
                'currency' => strtoupper($invoice->currency ?? config('billing.default_currency', 'EUR')),
                'reference_type' => 'invoice',
                'reference_id' => $invoice->id,
                'correlation_id' => $correlationId,
                'recorded_at' => $now,
                'metadata' => json_encode([
                    'invoice_number' => $invoice->number,
                    'amount_due' => $invoice->amount_due,
                    'subtotal' => $invoice->subtotal,
                    'tax_amount' => $invoice->tax_amount,
                ]),
            ];

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'AR',
                'debit' => $amount,
                'credit' => 0,
            ]));

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'REVENUE',
                'debit' => 0,
                'credit' => $revenue,
            ]));

            if ($vat > 0) {
                LedgerEntry::create(array_merge($base, [
                    'account_code' => 'VAT_PAYABLE',
                    'debit' => 0,
                    'credit' => $vat,
                ]));
            }
        });
    }

    /**
     * Record payment received.
     *
     * Debit CASH, Credit AR.
     */
    public static function recordPaymentReceived(Payment $payment): void
    {
        self::assertPeriodOpen($payment->company_id);
        self::assertNotFrozen($payment->company_id);

        if (self::alreadyPosted('payment_received', 'payment', $payment->id)) {
            return; // Idempotent: this payment was already posted (webhook replay, recovery…)
        }

        $correlationId = Str::uuid()->toString();
        $amount = self::toCents($payment->amount);

        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($payment, $correlationId, $amount) {
            $now = now();
            $base = [
                'company_id' => $payment->company_id,
                'entry_type' => 'payment_received',
                'currency' => strtoupper($payment->currency ?? config('billing.default_currency', 'EUR')),
                'reference_type' => 'payment',
                'reference_id' => $payment->id,
                'correlation_id' => $correlationId,
                'recorded_at' => $now,
                'metadata' => json_encode([
                    'provider' => $payment->provider,
                    'provider_payment_id' => $payment->provider_payment_id,
                ]),
            ];

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'CASH',
                'debit' => $amount,
                'credit' => 0,
            ]));

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'AR',
                'debit' => 0,
                'credit' => $amount,
            ]));
        });
    }

    /**
     * Record refund issued (credit note).
     *
     * Debit REFUND, Credit CASH.
     */
    public static function recordRefundIssued(CreditNote $creditNote): void
    {
        self::assertPeriodOpen($creditNote->company_id);
        self::assertNotFrozen($creditNote->company_id);

        if (self::alreadyPosted('refund_issued', 'credit_note', $creditNote->id)) {
            return; // Idempotent
        }

        $correlationId = Str::uuid()->toString();
        $amount = self::toCents($creditNote->amount);

        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($creditNote, $correlationId, $amount) {
            $now = now();
            $base = [
                'company_id' => $creditNote->company_id,
                'entry_type' => 'refund_issued',
                'currency' => strtoupper($creditNote->currency ?? config('billing.default_currency', 'EUR')),
                'reference_type' => 'credit_note',
                'reference_id' => $creditNote->id,
                'correlation_id' => $correlationId,
                'recorded_at' => $now,
                'metadata' => json_encode([
                    'credit_note_number' => $creditNote->number,
                    'invoice_id' => $creditNote->invoice_id,
                ]),
            ];

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'REFUND',
                'debit' => $amount,
                'credit' => 0,
            ]));

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'CASH',
                'debit' => 0,
                'credit' => $amount,
            ]));
        });
    }

    /**
     * ADR-962.97 addendum 3 — each bank movement of a restitution after its first one has its own entry, keyed by the
     * restitution (never by the credit note, which is one document for the whole story) :
     *  - refund_reversed : the provider returned the money (Debit CASH, Credit REFUND) ;
     *  - refund_reissued : a regularization gave it back again, reusing the credit note (Debit REFUND, Credit CASH).
     * Out (refund_issued) → in (refund_reversed) → out (refund_reissued) : every real cash movement is in the ledger.
     */
    public static function recordRefundMovement(PaymentRefund $refund, string $entryType): void
    {
        if (! in_array($entryType, ['refund_reversed', 'refund_reissued'], true) || self::alreadyPosted($entryType, 'payment_refund', $refund->id)) {
            return; // idempotent per restitution
        }
        self::assertPeriodOpen($refund->company_id);
        self::assertNotFrozen($refund->company_id);
        $amount = (int) $refund->amount;
        if ($amount <= 0) {
            return;
        }
        [$debit, $credit] = $entryType === 'refund_reversed' ? ['CASH', 'REFUND'] : ['REFUND', 'CASH'];

        DB::transaction(function () use ($refund, $entryType, $amount, $debit, $credit) {
            $base = [
                'company_id' => $refund->company_id, 'entry_type' => $entryType,
                'currency' => strtoupper($refund->currency ?? config('billing.default_currency', 'EUR')),
                'reference_type' => 'payment_refund', 'reference_id' => $refund->id,
                'correlation_id' => Str::uuid()->toString(), 'recorded_at' => now(),
                'metadata' => json_encode(['credit_note_id' => $refund->credit_note_id, 'invoice_id' => $refund->invoice_id,
                    'payment_id' => $refund->payment_id, 'regularizes_refund_id' => $refund->regularizes_refund_id]),
            ];
            LedgerEntry::create(array_merge($base, ['account_code' => $debit, 'debit' => $amount, 'credit' => 0]));
            LedgerEntry::create(array_merge($base, ['account_code' => $credit, 'debit' => 0, 'credit' => $amount]));
        });
    }

    /**
     * Record invoice write-off (bad debt).
     *
     * Debit BAD_DEBT, Credit AR.
     */
    public static function recordWriteOff(Invoice $invoice): void
    {
        self::assertPeriodOpen($invoice->company_id);
        self::assertNotFrozen($invoice->company_id);

        if (self::alreadyPosted('writeoff', 'invoice', $invoice->id)) {
            return; // Idempotent
        }

        $correlationId = Str::uuid()->toString();
        $amount = self::toCents($invoice->amount_due);

        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($invoice, $correlationId, $amount) {
            $now = now();
            $base = [
                'company_id' => $invoice->company_id,
                'entry_type' => 'writeoff',
                'currency' => strtoupper($invoice->currency ?? config('billing.default_currency', 'EUR')),
                'reference_type' => 'invoice',
                'reference_id' => $invoice->id,
                'correlation_id' => $correlationId,
                'recorded_at' => $now,
                'metadata' => json_encode([
                    'invoice_number' => $invoice->number,
                    'amount_due' => $invoice->amount_due,
                ]),
            ];

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'BAD_DEBT',
                'debit' => $amount,
                'credit' => 0,
            ]));

            LedgerEntry::create(array_merge($base, [
                'account_code' => 'AR',
                'debit' => 0,
                'credit' => $amount,
            ]));
        });
    }

    /**
     * ADR-969.4 — a wallet credit applied to an invoice AFTER its issuance. At issuance the wallet part never reaches the
     * receivable (recordInvoiceIssued posts amount_due net of the wallet, REVENUE / VAT pro rata) ; applied later it reduced
     * amount_due without any entry, so AR kept the paid part. Same economic event, same result whatever its moment : the
     * applied part leaves AR with the same HT / VAT split (Dr REVENUE, Dr VAT_PAYABLE, Cr AR). One entry per application.
     */
    public static function recordWalletAppliedAfterIssue(Invoice $invoice, int $amount, string $correlationKey): void
    {
        self::reverseReceivable($invoice, $amount, 'wallet_applied', ['correlation_key' => $correlationKey]);
    }

    /**
     * ADR-969.4 — voiding an invoice cancels what is still receivable on it (its amount_due at the void) : Dr REVENUE,
     * Dr VAT_PAYABLE (the issuance split), Cr AR. What was already settled stays settled (payments, wallet). Idempotent.
     */
    public static function recordInvoiceVoided(Invoice $invoice): void
    {
        if (self::alreadyPosted('invoice_voided', 'invoice', $invoice->id) || ! self::alreadyPosted('invoice_issued', 'invoice', $invoice->id)) {
            return; // never posted (zero amount, draft) : nothing to reverse
        }
        self::reverseReceivable($invoice, (int) $invoice->amount_due, 'invoice_voided', []);
    }

    private static function reverseReceivable(Invoice $invoice, int $amount, string $entryType, array $meta): void
    {
        if ($amount <= 0) {
            return;
        }
        self::assertPeriodOpen($invoice->company_id);
        self::assertNotFrozen($invoice->company_id);
        $subtotal = (int) $invoice->subtotal;
        $gross = $subtotal + (int) $invoice->tax_amount;
        $revenue = (int) $invoice->tax_amount > 0 && $gross > 0 ? (int) round($amount * $subtotal / $gross) : $amount;
        $vat = $amount - $revenue;
        $base = [
            'company_id' => $invoice->company_id, 'entry_type' => $entryType,
            'currency' => strtoupper($invoice->currency ?? config('billing.default_currency', 'EUR')),
            'reference_type' => 'invoice', 'reference_id' => $invoice->id, 'correlation_id' => Str::uuid()->toString(), 'recorded_at' => now(),
            'metadata' => json_encode(['invoice_number' => $invoice->number, 'amount' => $amount] + $meta),
        ];
        DB::transaction(function () use ($base, $amount, $revenue, $vat) {
            LedgerEntry::create($base + ['account_code' => 'REVENUE', 'debit' => $revenue, 'credit' => 0]);
            if ($vat > 0) {
                LedgerEntry::create($base + ['account_code' => 'VAT_PAYABLE', 'debit' => $vat, 'credit' => 0]);
            }
            LedgerEntry::create($base + ['account_code' => 'AR', 'debit' => 0, 'credit' => $amount]);
        });
    }

    /**
     * Compute trial balance for a company.
     *
     * Returns account balances as SUM(debit) - SUM(credit) per account.
     *
     * @return array<string, float> Account code → balance
     */
    public static function trialBalance(int $companyId): array
    {
        $rows = LedgerEntry::where('company_id', $companyId)
            ->selectRaw('account_code, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('account_code')
            ->get();

        $balance = [];

        foreach ($rows as $row) {
            $balance[$row->account_code] = round((float) $row->total_debit - (float) $row->total_credit, 2);
        }

        // Ensure all standard accounts are present
        foreach (['AR', 'CASH', 'REVENUE', 'VAT_PAYABLE', 'REFUND', 'BAD_DEBT', 'DISPUTED_FUNDS', 'DISPUTE_FEES', 'DISPUTE_RECOVERABLE'] as $code) {
            $balance[$code] ??= 0.0;
        }

        return $balance;
    }

    /**
     * Record an adjustment entry within a closed period.
     *
     * Adjustment entries are the ONLY way to modify the ledger
     * after a period is closed. They use entry_type='adjustment'
     * and require an explicit reason in metadata.
     *
     * @throws RuntimeException If company is financially frozen
     */
    public static function recordAdjustment(
        int $companyId,
        string $accountCodeDebit,
        string $accountCodeCredit,
        float $amount,
        string $currency,
        string $referenceType,
        int $referenceId,
        string $reason,
    ): string {
        // Financial freeze blocks ALL ledger writes including adjustments
        $company = \App\Core\Models\Company::find($companyId);
        if ($company && $company->financial_freeze) {
            throw new RuntimeException('Company is financially frozen — no ledger writes allowed.');
        }

        if ($amount <= 0) {
            throw new RuntimeException('Adjustment amount must be positive.');
        }

        $correlationId = Str::uuid()->toString();

        DB::transaction(function () use ($companyId, $accountCodeDebit, $accountCodeCredit, $amount, $currency, $referenceType, $referenceId, $reason, $correlationId) {
            $now = now();
            $base = [
                'company_id' => $companyId,
                'entry_type' => 'adjustment',
                'currency' => strtoupper($currency),
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'correlation_id' => $correlationId,
                'recorded_at' => $now,
                'metadata' => json_encode(['reason' => $reason]),
            ];

            LedgerEntry::create(array_merge($base, [
                'account_code' => $accountCodeDebit,
                'debit' => $amount,
                'credit' => 0,
            ]));

            LedgerEntry::create(array_merge($base, [
                'account_code' => $accountCodeCredit,
                'debit' => 0,
                'credit' => $amount,
            ]));
        });

        return $correlationId;
    }

    /**
     * Guard: reject ledger writes if the recording date falls within a closed period.
     *
     * Called before every normal recording method.
     *
     * @throws RuntimeException If the date falls within a closed period
     */
    public static function assertPeriodOpen(int $companyId, ?\DateTimeInterface $date = null): void
    {
        $date = $date ?? now();
        $dateStr = $date->format('Y-m-d');

        $closed = FinancialPeriod::where('company_id', $companyId)
            ->where('is_closed', true)
            ->where('start_date', '<=', $dateStr)
            ->where('end_date', '>=', $dateStr)
            ->exists();

        if ($closed) {
            throw new RuntimeException(
                "Ledger write rejected: date {$dateStr} falls within a closed financial period."
            );
        }
    }

    /**
     * Guard: reject ledger writes if the company is financially frozen.
     *
     * @throws RuntimeException If the company is frozen
     */
    public static function assertNotFrozen(int $companyId): void
    {
        $company = \App\Core\Models\Company::find($companyId);

        if ($company && $company->financial_freeze) {
            throw new RuntimeException('Company is financially frozen — no ledger writes allowed.');
        }
    }

    /**
     * Idempotency guard (audit F4): a given financial event must post exactly once.
     * Keyed on (entry_type, reference_type, reference_id) so webhook replays, dunning
     * recovery, or a double-confirm never produce duplicate double-entry postings.
     * NOT applied to adjustments (recordAdjustment), which are intentionally repeatable.
     */
    /**
     * ADR-971 — one real funds movement of a dispute (a Stripe balance transaction), posted once :
     *  - withdrawal    : Dr DISPUTED_FUNDS / Cr CASH (amount) ; fee charged Dr DISPUTE_FEES / Cr CASH ;
     *  - reinstatement : Dr CASH / Cr DISPUTED_FUNDS (amount) ; fee returned Dr CASH / Cr DISPUTE_FEES.
     * The payment, the invoice and the revenue are never touched.
     */
    public static function recordDisputeMovement(\App\Core\Billing\Disputes\BillingDisputeMovement $m): void
    {
        $type = $m->kind === 'withdrawal' ? 'dispute_funds_withdrawn' : 'dispute_funds_reinstated';
        if (self::alreadyPosted($type, 'dispute_movement', $m->id)) {
            return;
        }
        self::assertPeriodOpen($m->company_id);
        self::assertNotFrozen($m->company_id);
        $lines = [];
        $amount = (int) $m->amount;
        if ($amount > 0) {
            $lines[] = $m->kind === 'withdrawal' ? ['DISPUTED_FUNDS', 'CASH', $amount] : ['CASH', 'DISPUTED_FUNDS', $amount];
        }
        $fee = (int) $m->fee;
        if ($fee !== 0) {
            $lines[] = $fee > 0 ? ['DISPUTE_FEES', 'CASH', $fee] : ['CASH', 'DISPUTE_FEES', -$fee];
        }
        self::postPairs($m->company_id, $type, 'dispute_movement', $m->id, strtoupper($m->currency), $lines,
            ['dispute_id' => $m->dispute_id, 'provider_balance_transaction_id' => $m->provider_balance_transaction_id]);
    }

    /**
     * ADR-971 — a LOST dispute turns the funds still held into a claim on the customer (Dr DISPUTE_RECOVERABLE / Cr
     * DISPUTED_FUNDS). Recomputed from the canonical state at every snapshot : only the difference is posted (a late win
     * reverses it), so the same loss is never counted twice. Never a write-off (a human decision, see below).
     */
    public static function syncDisputeLoss(\App\Core\Billing\Disputes\BillingDispute $d): void
    {
        // per SETTLEMENT currency : the funds were withdrawn in the currency of the balance transactions
        $held = [];
        foreach ($d->movements()->withoutGlobalScopes()->get(['kind', 'amount', 'currency']) as $m) {
            $held[strtoupper($m->currency)] = ($held[strtoupper($m->currency)] ?? 0) + ($m->kind === 'withdrawal' ? 1 : -1) * (int) $m->amount;
        }
        $posted = LedgerEntry::where('reference_type', 'dispute')->where('reference_id', $d->id)
            ->whereIn('entry_type', ['dispute_lost', 'dispute_lost_reversed'])->where('account_code', 'DISPUTE_RECOVERABLE')
            ->selectRaw('currency, COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')->groupBy('currency')->pluck('net', 'currency');
        foreach (array_unique([...array_keys($held), ...array_map('strtoupper', $posted->keys()->all())]) as $cur) {
            $target = $d->outcome === 'lost' ? max(0, (int) ($held[$cur] ?? 0)) : 0;
            $delta = $target - (int) round((float) ($posted[$cur] ?? 0));
            if ($delta === 0) {
                continue;
            }
            self::assertPeriodOpen($d->company_id);
            self::assertNotFrozen($d->company_id);
            if ($delta < 0) {
                // a claim already written off by a person, then funds come back (late win) : the loss is RECOVERED first
                // (Dr DISPUTE_RECOVERABLE / Cr BAD_DEBT), so the claim never goes negative and BAD_DEBT is never overstated
                $writtenOff = (int) round((float) LedgerEntry::where('reference_type', 'dispute')->where('reference_id', $d->id)->where('currency', $cur)
                    ->whereIn('entry_type', ['dispute_claim_written_off', 'dispute_claim_write_off_recovered'])->where('account_code', 'BAD_DEBT')
                    ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')->value('net'));
                $recover = min($writtenOff, -$delta);
                if ($recover > 0) {
                    self::postPairs($d->company_id, 'dispute_claim_write_off_recovered', 'dispute', $d->id, $cur, [['DISPUTE_RECOVERABLE', 'BAD_DEBT', $recover]],
                        ['provider_dispute_id' => $d->provider_dispute_id, 'outcome' => $d->outcome]);
                }
            }
            $lines = $delta > 0 ? [['DISPUTE_RECOVERABLE', 'DISPUTED_FUNDS', $delta]] : [['DISPUTED_FUNDS', 'DISPUTE_RECOVERABLE', -$delta]];
            self::postPairs($d->company_id, $delta > 0 ? 'dispute_lost' : 'dispute_lost_reversed', 'dispute', $d->id, $cur, $lines,
                ['provider_dispute_id' => $d->provider_dispute_id, 'outcome' => $d->outcome]);
        }
    }

    /** ADR-971 — the explicit, human write-off of a lost dispute's claim : Dr BAD_DEBT / Cr DISPUTE_RECOVERABLE. */
    public static function recordDisputeClaimWriteOff(\App\Core\Billing\Disputes\BillingDispute $d, string $currency, int $amount, int $actorId, string $reason): void
    {
        $currency = strtoupper($currency);
        if ($amount <= 0 || LedgerEntry::where('entry_type', 'dispute_claim_written_off')->where('reference_type', 'dispute')->where('reference_id', $d->id)->where('currency', $currency)->exists()) {
            return;
        }
        self::assertPeriodOpen($d->company_id);
        self::assertNotFrozen($d->company_id);
        self::postPairs($d->company_id, 'dispute_claim_written_off', 'dispute', $d->id, $currency, [['BAD_DEBT', 'DISPUTE_RECOVERABLE', $amount]],
            ['provider_dispute_id' => $d->provider_dispute_id, 'actor_id' => $actorId, 'reason' => $reason]);
    }

    /** Balanced pairs [debit account, credit account, cents] under one correlation id, in one transaction. */
    private static function postPairs(int $companyId, string $entryType, string $refType, int $refId, string $currency, array $lines, array $metadata): void
    {
        if ($lines === []) {
            return;
        }
        DB::transaction(function () use ($companyId, $entryType, $refType, $refId, $currency, $lines, $metadata) {
            $base = ['company_id' => $companyId, 'entry_type' => $entryType, 'currency' => $currency, 'reference_type' => $refType, 'reference_id' => $refId,
                'correlation_id' => Str::uuid()->toString(), 'recorded_at' => now(), 'metadata' => json_encode($metadata)];
            foreach ($lines as [$debit, $credit, $cents]) {
                LedgerEntry::create(array_merge($base, ['account_code' => $debit, 'debit' => $cents, 'credit' => 0]));
                LedgerEntry::create(array_merge($base, ['account_code' => $credit, 'debit' => 0, 'credit' => $cents]));
            }
        });
    }

    public static function alreadyPosted(string $entryType, string $referenceType, int $referenceId): bool
    {
        return LedgerEntry::where('entry_type', $entryType)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->exists();
    }

    /**
     * Normalize cents integer for ledger storage.
     * Both billing models AND the ledger store amounts in cents (smallest currency unit).
     */
    private static function toCents(int $amountInCents): float
    {
        return (float) $amountInCents;
    }

    /**
     * ADR-632 (M7) — VENTILATION ANALYTIQUE d'une facture consolidée V2 (pas une créance, pas un
     * débit/crédit). Décompose le HT/TVA/TTC PAR LIGNE (plan/module/prorata/remise), TVA répartie
     * déterministe (Σ == invoice.tax_amount, la TVA agrégée faisant foi). Référence invoice_id +
     * invoice_line_id + l'éventuel BillableEvent. Idempotent (unique invoice_line_id). N'altère JAMAIS
     * le grand livre ni les factures historiques V1. Ne lève jamais.
     */
    public static function recordInvoiceAnalytics(Invoice $invoice): void
    {
        try {
            $lines = $invoice->lines()->get();
            if ($lines->isEmpty()) {
                return;
            }

            $lineHts = $lines->mapWithKeys(fn ($l) => [$l->id => (int) $l->amount])->all();
            $taxByLine = TaxAllocation::allocate($lineHts, (int) $invoice->tax_amount);

            $eventByLine = BillableEvent::whereIn('invoice_line_id', array_keys($lineHts))
                ->pluck('id', 'invoice_line_id');

            foreach ($lines as $line) {
                if (BillingInvoiceLineAnalytic::where('invoice_line_id', $line->id)->exists()) {
                    continue; // idempotent
                }
                $ht = (int) $line->amount;
                $tax = $taxByLine[$line->id] ?? 0;
                BillingInvoiceLineAnalytic::create([
                    'invoice_id' => $invoice->id,
                    'invoice_line_id' => $line->id,
                    'company_id' => $invoice->company_id,
                    'subscription_id' => $invoice->subscription_id,
                    'prestation_type' => $line->type,
                    'module_key' => $line->module_key,
                    'service_period_start' => $line->period_start,
                    'service_period_end' => $line->period_end,
                    'ht_cents' => $ht,
                    'tax_rate_bps' => (int) $invoice->tax_rate_bps,
                    'tax_cents' => $tax,
                    'ttc_cents' => $ht + $tax,
                    'currency' => $invoice->currency,
                    'billable_event_id' => $eventByLine[$line->id] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[ledger] analytics ventilation failed', [
                'invoice_id' => $invoice->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
