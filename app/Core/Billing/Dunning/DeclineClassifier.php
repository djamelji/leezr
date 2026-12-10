<?php

namespace App\Core\Billing\Dunning;

/**
 * ADR-962.51 (F2e) — what a refusal says about the payment method, from Stripe's code / decline_code / advice_code.
 *
 *  - unusable        : the method itself can no longer pay (expired, lost, stolen, wrong number, closed account…) →
 *                      excluded from automatic attempts, a new method is asked from the customer ;
 *  - do_not_retry    : the issuer asks not to try again (advice do_not_try_again, revoked authorisation…) → no more
 *                      attempts with this method FOR THIS INVOICE ;
 *  - authentication  : the customer must authenticate (SCA) → never retried blindly (unchanged, ADR-962.48) ;
 *  - retryable       : temporary or ambiguous (insufficient funds, generic decline, do_not_honor, try_again_later…) →
 *                      the normal recovery policy. An ambiguous refusal never marks a card unusable.
 */
final class DeclineClassifier
{
    public const UNUSABLE = ['expired_card', 'lost_card', 'stolen_card', 'pickup_card', 'incorrect_number', 'invalid_number',
        'invalid_account', 'card_not_supported', 'account_closed', 'new_account_information_available'];

    /**
     * ADR-962.55 — SEPA bank returns (Stripe charge.failure_code). Invalid / closed account or wrong holder details →
     * new bank details (a new mandate) are required ; revoked / missing / mismatched authorisation → never represented
     * with this mandate, a new authorisation is required. Both make THIS method unusable (a new IBAN registration
     * creates a new method and mandate). insufficient_funds, could_not_process… stay retryable (normal policy).
     */
    public const SEPA_BANK_DETAILS = ['account_closed', 'bank_account_restricted', 'invalid_account_number', 'no_account',
        'bank_ownership_changed', 'branch_does_not_exist', 'incorrect_account_holder_name', 'incorrect_account_holder_address',
        'incorrect_account_holder_tax_id', 'invalid_currency'];

    public const SEPA_MANDATE = ['debit_not_authorized', 'debit_authorization_not_match', 'debit_disputed', 'mandate_revoked'];

    public const DO_NOT_RETRY = ['do_not_try_again', 'revocation_of_authorization', 'revocation_of_all_authorizations',
        'transaction_not_allowed', 'restricted_card', 'security_violation', 'fraudulent', 'merchant_blacklist'];

    public static function classify(?string $code, ?string $declineCode = null, ?string $adviceCode = null): string
    {
        $codes = array_values(array_filter([$declineCode, $code]));

        if (in_array('authentication_required', $codes, true)) {
            return 'authentication';
        }
        // advice confirm_card_data : the card data must be updated by the customer before any new attempt
        if ($adviceCode === 'confirm_card_data' || array_intersect($codes, [...self::UNUSABLE, ...self::SEPA_BANK_DETAILS, ...self::SEPA_MANDATE])) {
            return 'unusable';
        }
        if ($adviceCode === 'do_not_try_again' || array_intersect($codes, self::DO_NOT_RETRY)) {
            return 'do_not_retry';
        }

        return 'retryable';
    }
}
