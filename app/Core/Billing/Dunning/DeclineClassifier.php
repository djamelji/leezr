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

    public const DO_NOT_RETRY = ['do_not_try_again', 'revocation_of_authorization', 'revocation_of_all_authorizations',
        'transaction_not_allowed', 'restricted_card', 'security_violation', 'fraudulent', 'merchant_blacklist'];

    public static function classify(?string $code, ?string $declineCode = null, ?string $adviceCode = null): string
    {
        $codes = array_values(array_filter([$declineCode, $code]));

        if (in_array('authentication_required', $codes, true)) {
            return 'authentication';
        }
        // advice confirm_card_data : the card data must be updated by the customer before any new attempt
        if ($adviceCode === 'confirm_card_data' || array_intersect($codes, self::UNUSABLE)) {
            return 'unusable';
        }
        if ($adviceCode === 'do_not_try_again' || array_intersect($codes, self::DO_NOT_RETRY)) {
            return 'do_not_retry';
        }

        return 'retryable';
    }
}
