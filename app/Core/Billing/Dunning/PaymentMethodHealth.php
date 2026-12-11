<?php

namespace App\Core\Billing\Dunning;

use App\Core\Audit\AuditLogger;
use App\Core\Billing\CompanyPaymentProfile;

/**
 * ADR-962.51 (F2e) — reversible, audited marks on a saved payment method after a refusal (DeclineClassifier) :
 *  - metadata.unusable_at / unusable_reason : excluded from every automatic attempt until replaced or cleared ;
 *  - metadata.blocked_invoice_ids[]        : « do not try again » — no more attempts with it for those invoices.
 * Never deletes the method. A later successful payment with it, or the customer saving it again with new data,
 * clears the marks (audited). Skipping a marked method is NOT a bank attempt : the recovery schedule goes on.
 */
final class PaymentMethodHealth
{
    /** Apply the classification of a refusal of $paymentMethodId for $invoiceId. Returns the classification. */
    public static function recordDecline(int $companyId, ?string $paymentMethodId, ?int $invoiceId, ?string $code, ?string $declineCode = null, ?string $adviceCode = null): string
    {
        $class = DeclineClassifier::classify($code, $declineCode, $adviceCode);
        if (! $paymentMethodId || ! in_array($class, ['unusable', 'do_not_retry'], true)) {
            return $class;
        }
        $profile = CompanyPaymentProfile::where('company_id', $companyId)->where('provider_payment_method_id', $paymentMethodId)->first();
        if (! $profile) {
            return $class;
        }

        $meta = $profile->metadata ?? [];
        $reason = $declineCode ?: $code ?: $adviceCode;
        if ($class === 'unusable') {
            if (! empty($meta['unusable_at'])) {
                return $class; // idempotent (webhook + synchronous path)
            }
            $meta['unusable_at'] = now()->toIso8601String();
            $meta['unusable_reason'] = $reason;
        } else {
            $blocked = $meta['blocked_invoice_ids'] ?? [];
            if (! $invoiceId || in_array($invoiceId, $blocked, true)) {
                return $class;
            }
            $meta['blocked_invoice_ids'] = array_values(array_unique([...$blocked, $invoiceId]));
            $meta['blocked_reason'] = $reason;
        }
        $profile->update(['metadata' => $meta]);

        app(AuditLogger::class)->logPlatform('billing.payment_method_flagged', 'payment_profile', (string) $profile->id, [
            'severity' => 'warning',
            'actorType' => 'system',
            'metadata' => ['company_id' => $companyId, 'classification' => $class, 'reason' => $reason, 'advice_code' => $adviceCode, 'invoice_id' => $invoiceId],
        ]);

        return $class;
    }

    /** May an automatic attempt use this method for this invoice ? */
    public static function usableFor(CompanyPaymentProfile $profile, ?int $invoiceId): bool
    {
        $meta = $profile->metadata ?? [];
        if (! empty($meta['unusable_at'])) {
            return false;
        }

        return ! ($invoiceId && in_array($invoiceId, $meta['blocked_invoice_ids'] ?? [], true));
    }

    /**
     * Billing audit C3 (2026-12-11) — mark a method unusable because of a provider-side state (revoked or inactive SEPA
     * mandate, method detached at Stripe). Idempotent, audited ; same mark as a definitive refusal.
     */
    public static function markUnusable(CompanyPaymentProfile $profile, string $reason, string $trigger): void
    {
        $meta = $profile->metadata ?? [];
        if (! empty($meta['unusable_at'])) {
            return;
        }
        $meta['unusable_at'] = now()->toIso8601String();
        $meta['unusable_reason'] = $reason;
        $profile->update(['metadata' => $meta]);

        app(AuditLogger::class)->logPlatform('billing.payment_method_flagged', 'payment_profile', (string) $profile->id, [
            'severity' => 'warning',
            'actorType' => 'system',
            'metadata' => ['company_id' => $profile->company_id, 'classification' => 'unusable', 'reason' => $reason, 'trigger' => $trigger],
        ]);
        app(AuditLogger::class)->logCompany($profile->company_id, 'billing.payment_method_flagged', 'payment_profile', (string) $profile->id, [
            'actorType' => 'system',
            'metadata' => ['reason' => $reason],
        ]);
    }

    /** Lift the marks (successful payment with it, or saved again with new data). */
    public static function clear(CompanyPaymentProfile $profile, string $trigger): void
    {
        $meta = $profile->metadata ?? [];
        if (empty($meta['unusable_at']) && empty($meta['blocked_invoice_ids'])) {
            return;
        }
        unset($meta['unusable_at'], $meta['unusable_reason'], $meta['blocked_invoice_ids'], $meta['blocked_reason']);
        $profile->update(['metadata' => $meta]);

        app(AuditLogger::class)->logPlatform('billing.payment_method_cleared', 'payment_profile', (string) $profile->id, [
            'severity' => 'info',
            'actorType' => 'system',
            'metadata' => ['company_id' => $profile->company_id, 'trigger' => $trigger],
        ]);
    }

    public static function clearByMethodId(int $companyId, ?string $paymentMethodId, string $trigger): void
    {
        if ($paymentMethodId && $p = CompanyPaymentProfile::where('company_id', $companyId)->where('provider_payment_method_id', $paymentMethodId)->first()) {
            self::clear($p, $trigger);
        }
    }
}
