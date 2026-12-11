<?php

namespace App\Modules\Core\Billing\Http;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\Adapters\StripePaymentMethodDataExtractor;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\PlatformPaymentModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CompanyPaymentSetupController
{
    public function createSetupIntent(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        $module = PlatformPaymentModule::where('provider_key', 'stripe')->first();
        $publishableKey = $module?->getStripePublishableKey() ?? config('billing.stripe.key');
        $secretKey = $module?->getStripeSecretKey() ?? config('billing.stripe.secret');

        if (! $publishableKey || ! $secretKey) {
            Log::error('[billing] Stripe setup-intent configuration missing', [
                'company_id' => $company->id,
                'mode' => $module?->getStripeMode(),
                'publishable_key' => $publishableKey ? 'present' : 'missing',
                'secret_key' => $secretKey ? 'present' : 'missing',
            ]);

            return response()->json(['message' => 'Stripe is not configured correctly.'], 422);
        }

        if (! str_starts_with($secretKey, 'sk_test_') && ! str_starts_with($secretKey, 'sk_live_')) {
            Log::error('[billing] Stripe secret key has wrong format', [
                'company_id' => $company->id,
                'mode' => $module?->getStripeMode(),
                'key_prefix' => substr($secretKey, 0, 7),
            ]);

            return response()->json(['message' => 'Stripe is not configured correctly.'], 422);
        }

        $methodType = $request->input('method', 'card');

        if (! in_array($methodType, ['card', 'sepa_debit'])) {
            return response()->json(['message' => 'Invalid payment method type.'], 422);
        }

        // Billing audit C3 (2026-12-11) — the server applies the same payment policy as the screen (market / plan /
        // interval rules + the global SEPA switch) : a method hidden from the company cannot be registered by a direct call.
        if (! in_array($methodType, \App\Core\Billing\PaymentPolicy::allowedMethods($company), true)) {
            return response()->json(['message' => __('billing.payment_method_not_allowed')], 422);
        }

        try {
            $adapter = app(StripePaymentAdapter::class);
            $result = $adapter->createSetupIntent($company, $methodType);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            Log::error('[billing] Stripe SetupIntent invalid request', [
                'company_id' => $company->id,
                'method' => $methodType,
                'message' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[billing] SetupIntent fatal error', [
                'company_id' => $company->id,
                'method' => $methodType,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $userMessage = str_contains($e->getMessage(), 'Invalid API Key')
                ? 'Stripe is not configured correctly.'
                : 'Payment service temporarily unavailable.';

            return response()->json(['message' => $userMessage], 503);
        }

        return response()->json([
            'client_secret' => $result['client_secret'],
            'publishable_key' => $publishableKey,
        ]);
    }

    public function confirmSetupIntent(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $paymentMethodId = $request->validate(['payment_method_id' => 'required|string'])['payment_method_id'];

        // Guard: max payment methods per company (platform policy)
        $max = CompanyPaymentMethodController::maxPaymentMethods();
        $count = CompanyPaymentProfile::where('company_id', $company->id)->count();
        if ($count >= $max) {
            return response()->json([
                'message' => "Maximum of {$max} payment methods allowed.",
            ], 422);
        }

        try {
            $adapter = app(StripePaymentAdapter::class);
            $pm = $adapter->retrievePaymentMethod($paymentMethodId);
        } catch (\Throwable $e) {
            Log::error('[billing] Confirm setup-intent: failed to retrieve PM', [
                'company_id' => $company->id,
                'payment_method_id' => $paymentMethodId,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Could not verify payment method.'], 422);
        }

        [$methodKey, $label, $profileMetadata, $fingerprint] = StripePaymentMethodDataExtractor::extract($pm);

        // Deduplicate by fingerprint
        if ($fingerprint) {
            $existing = CompanyPaymentProfile::where('company_id', $company->id)
                ->where('provider_key', 'stripe')
                ->get()
                ->first(fn ($p) => ($p->metadata['fingerprint'] ?? null) === $fingerprint);

            // ADR-962.51 (F2e) — the same card number comes back renewed (new expiry) or after being flagged unusable :
            // the saved profile is REPLACED by the new payment method (marks cleared, audited), never left as a dead
            // duplicate. Otherwise it is a true duplicate, as before.
            $renewed = $existing && (! empty($existing->metadata['unusable_at'])
                || ($existing->metadata['exp_month'] ?? null) != ($profileMetadata['exp_month'] ?? null)
                || ($existing->metadata['exp_year'] ?? null) != ($profileMetadata['exp_year'] ?? null));

            if ($existing && ! $renewed) {
                try { $adapter->detachPaymentMethod($paymentMethodId); } catch (\Throwable) {}

                return response()->json([
                    'message' => 'Payment method already saved.',
                    'card' => $existing->toCardArray(),
                    'duplicate' => true,
                ]);
            }

            if ($existing && $renewed) {
                $oldPm = $existing->provider_payment_method_id;
                CompanyPaymentProfile::where('company_id', $company->id)->where('id', '!=', $existing->id)->where('is_default', true)->update(['is_default' => false]);
                $meta = array_merge($existing->metadata ?? [], $profileMetadata);
                unset($meta['unusable_at'], $meta['unusable_reason'], $meta['blocked_invoice_ids'], $meta['blocked_reason']);
                $existing->update(['provider_payment_method_id' => $paymentMethodId, 'label' => $label, 'method_key' => $methodKey, 'is_default' => true, 'metadata' => $meta]);
                try { $adapter->detachPaymentMethod($oldPm); } catch (\Throwable) {}
                app(\App\Core\Audit\AuditLogger::class)->logPlatform('billing.payment_method_cleared', 'payment_profile', (string) $existing->id, [
                    'severity' => 'info', 'actorType' => 'system', 'metadata' => ['company_id' => $company->id, 'trigger' => 'replaced_by_customer'],
                ]);

                return response()->json([
                    'message' => 'Payment method updated.',
                    'card' => $existing->fresh()->toCardArray(),
                    'replaced' => true,
                    'settlement' => $this->settleOutstandingIfAsked($request, $company),
                ]);
            }
        }

        CompanyPaymentProfile::where('company_id', $company->id)
            ->where('is_default', true)
            ->update(['is_default' => false]);

        // ADR-328 S4: Store SEPA mandate acceptance metadata
        if ($methodKey === 'sepa_debit') {
            $profileMetadata['mandate_accepted_at'] = now()->toIso8601String();
            $profileMetadata['mandate_reference'] = 'MNDT-' . $company->id . '-' . \Illuminate\Support\Str::random(8);
        }

        // Merge with existing metadata to preserve mandate/debit-day data across updates
        $existing = CompanyPaymentProfile::where('company_id', $company->id)
            ->where('provider_key', 'stripe')
            ->where('provider_payment_method_id', $paymentMethodId)
            ->first();

        $mergedMetadata = array_merge($existing?->metadata ?? [], $profileMetadata);

        $profile = CompanyPaymentProfile::updateOrCreate(
            [
                'company_id' => $company->id,
                'provider_key' => 'stripe',
                'provider_payment_method_id' => $paymentMethodId,
            ],
            [
                'method_key' => $methodKey,
                'label' => $label,
                'is_default' => true,
                'metadata' => $mergedMetadata,
            ],
        );

        return response()->json([
            'message' => 'Payment method saved.',
            'card' => $profile->toCardArray(),
            'settlement' => $this->settleOutstandingIfAsked($request, $company),
        ]);
    }

    /**
     * ADR-962.51 (F2e) — immediate settlement after the customer saved a method, ONLY when the customer asked for it
     * after seeing the exact amount and scope (settle_outstanding + expected_outstanding_cents = what the screen showed).
     * A changed outstanding (new invoice, payment meanwhile) is refused : nothing is charged that was not announced.
     * Queued once per company (unique job) ; each invoice goes through the existing engine under its claim lock.
     */
    /** ADR-962.52 — the customer re-confirms a settlement after the amount changed (with the default method). */
    public function settleOutstanding(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate(['expected_outstanding_cents' => ['required', 'integer', 'min:1']]);
        $request->merge(['settle_outstanding' => true]);

        return response()->json(['settlement' => $this->settleOutstandingIfAsked($request, $request->attributes->get('company'))]);
    }

    private function settleOutstandingIfAsked(Request $request, $company): ?array
    {
        if (! $request->boolean('settle_outstanding')) {
            return null;
        }
        $outstanding = \App\Core\Billing\OutstandingSettlement::forCompany($company);
        if ((int) $request->input('expected_outstanding_cents', -1) !== $outstanding['total_cents'] || $outstanding['total_cents'] <= 0) {
            return ['status' => 'amount_changed', 'outstanding' => $outstanding];
        }
        \App\Jobs\Billing\SettleOutstandingJob::dispatch($company->id, array_column($outstanding['invoices'], 'id'), $outstanding['total_cents']);

        return ['status' => 'queued', 'outstanding' => $outstanding];
    }

}
