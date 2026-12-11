<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\CompanyWallet;
use App\Core\Billing\CompanyWalletTransaction;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;

/**
 * ADR-964.2 — mixed settlement wallet + card of an immediate spend (module, first period, plan change), on the ONE
 * spend-intent engine.
 *
 *  - quote : the wallet part (the wallet-first rule, WalletLedger::applicableCredit) and the card part are shown before
 *    acceptance and carried by the hash : a wallet that changed means a new quote and a new acceptance ;
 *  - acceptance : the wallet part is DEBITED (reserved) in the transaction that creates the intent, on the locked wallet
 *    row — never used twice ; the card is asked only the card part, fixed for the life of the intent ;
 *  - the wallet a payable intent of the SAME spend already reserved counts as available to it (a double click or a
 *    retry finds the same quote, never a second reservation) ;
 *  - released (credited back) only when the intent is released (provider cancellation CONFIRMED, or no provider
 *    payment ever handed out) — never while money may still arrive.
 */
final class SpendSplit
{
    /** Adds wallet_amount / card_amount to a canonical quote and binds them in its hash. */
    public static function apply(Company $company, array $quote, string $kind, string $payloadKey, string|int $target): array
    {
        $reserved = (int) BillingSpendIntent::where('company_id', $company->id)->where('kind', $kind)
            ->where('payload->'.$payloadKey, $target)->whereIn('status', BillingSpendIntent::OPEN)->sum('wallet_amount');
        $wallet = $reserved + WalletLedger::applicableCredit($company, (int) $quote['total']);
        $wallet = max(0, min($wallet, (int) $quote['total']));
        $quote['wallet_amount'] = $wallet;
        $quote['card_amount'] = (int) $quote['total'] - $wallet;
        $quote['hash'] = hash('sha256', $quote['hash'].'|wallet:'.$wallet);

        return $quote;
    }

    /**
     * In the intent's creation transaction : the wallet part is debited on the locked wallet row. A balance that no
     * longer covers it refuses the acceptance (rolls the intent and its draft back) : a new quote, never a bigger card.
     */
    public static function reserve(Company $company, BillingSpendIntent $intent): void
    {
        $amount = (int) $intent->wallet_amount;
        if ($amount <= 0) {
            return;
        }
        $balance = (int) (CompanyWallet::where('company_id', $company->id)->lockForUpdate()->value('cached_balance') ?? 0);
        if ($balance < $amount) {
            throw new SpendIntentRefused('quote_changed', 409);
        }
        $sources = WalletLedger::computeFifoBreakdown($company, $amount); // before the debit, as InvoiceIssuer::finalize does
        WalletLedger::debit($company, $amount, 'spend_intent', $intent->id, 'Spend intent #'.$intent->id.' (wallet part)',
            actorType: 'system', idempotencyKey: self::reserveKey($intent),
            metadata: ['spend_intent_id' => $intent->id, 'kind' => $intent->kind] + ($sources ? ['sources' => $sources] : []));
    }

    /**
     * Settled : the reservation IS the invoice's wallet settlement — re-attached to the invoice (source invoice_payment,
     * as a finalisation's wallet debit) so every reader (credit sources, financial history, refunds) sees one shape.
     * The intent stays in its metadata.
     */
    public static function attachToInvoice(BillingSpendIntent $intent, int $invoiceId): void
    {
        if ((int) $intent->wallet_amount > 0) {
            CompanyWalletTransaction::where('idempotency_key', self::reserveKey($intent))
                ->update(['source_type' => 'invoice_payment', 'source_id' => $invoiceId]);
        }
    }

    private static function reserveKey(BillingSpendIntent $intent): string
    {
        return 'spend-intent-reserve-'.$intent->id;
    }

    /** The reserved part goes back to the wallet : once (idempotent), in the release transaction. */
    public static function giveBack(BillingSpendIntent $intent): void
    {
        $amount = (int) $intent->wallet_amount;
        if ($amount <= 0) {
            return;
        }
        WalletLedger::credit(Company::findOrFail($intent->company_id), $amount, 'spend_intent', $intent->id,
            'Spend intent #'.$intent->id.' released (wallet part)', actorType: 'system',
            idempotencyKey: 'spend-intent-release-'.$intent->id, metadata: ['spend_intent_id' => $intent->id, 'kind' => $intent->kind]);
    }

    public static function cardAmount(BillingSpendIntent $intent): int
    {
        return (int) $intent->amount_ttc - (int) $intent->wallet_amount;
    }
}
