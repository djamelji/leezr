<?php

namespace App\Modules\Core\Billing\Http;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoicePayNowService;
use App\Core\Billing\ScheduledDebit;
use App\Core\Billing\ScheduledDebitService;
use App\Core\Realtime\PublishesRealtimeEvents;
use App\Modules\Core\Billing\UseCases\DeletePaymentMethodUseCase;
use App\Platform\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CompanyPaymentMethodController
{
    use PublishesRealtimeEvents;
    public function savedCards(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        $profiles = CompanyPaymentProfile::where('company_id', $company->id)->get();
        $cards = $profiles->map(fn ($p) => $p->toCardArray());

        return response()->json([
            'cards' => $cards,
            'max_payment_methods' => self::maxPaymentMethods(),
            // billing audit C3 — the last method may be removed only when nothing financially requires one
            'requires_payment_method' => \App\Core\Billing\PaymentMethodObligation::requiresOne($company),
        ]);
    }

    public static function maxPaymentMethods(): int
    {
        $policies = (PlatformSetting::instance()->billing ?? [])['policies'] ?? [];

        return (int) ($policies['max_payment_methods'] ?? 4);
    }

    public function deleteCard(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $result = DeletePaymentMethodUseCase::execute($company, $id);

        // ADR-427: SSE realtime event
        if ($result['code'] === 200) {
            $this->publishDomainEvent('billing.updated', $company->id, [
                'type' => 'payment_method.deleted',
                'entity' => 'CompanyPaymentProfile',
            ]);
        }

        return response()->json(
            ['message' => $result['message']],
            $result['code'],
        );
    }

    public function setDefault(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');

        $profile = CompanyPaymentProfile::where('id', $id)
            ->where('company_id', $company->id)
            ->first();

        if (! $profile) {
            return response()->json(['message' => 'Card not found.'], 404);
        }

        // Unset old defaults
        CompanyPaymentProfile::where('company_id', $company->id)
            ->where('id', '!=', $profile->id)
            ->update(['is_default' => false]);

        $profile->update(['is_default' => true]);
        // Billing audit C3 (2026-12-11) — the change of default method is traced in the company's audit log
        app(\App\Core\Audit\AuditLogger::class)->logCompany($company->id, 'billing.payment_method_default_changed', 'payment_profile', (string) $profile->id, [
            'metadata' => ['by' => 'company'],
        ]);

        // Stripe set default best-effort
        try {
            $customer = CompanyPaymentCustomer::where('company_id', $company->id)
                ->where('provider_key', 'stripe')
                ->first();

            if ($customer && $profile->provider_payment_method_id) {
                $adapter = app(StripePaymentAdapter::class);
                $adapter->setDefaultPaymentMethod(
                    $customer->provider_customer_id,
                    $profile->provider_payment_method_id,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[billing] Stripe set default PM failed', [
                'profile_id' => $profile->id,
                'error' => $e->getMessage(),
            ]);
        }

        // ADR-427: SSE realtime event
        $this->publishDomainEvent('billing.updated', $company->id, [
            'type' => 'payment_method.default_changed',
            'entity' => 'CompanyPaymentProfile',
        ]);

        return response()->json(['message' => 'Default card updated.']);
    }

    /** ADR-962.51 (F2e) — what an immediate settlement would charge (shown to the customer before consent). */
    public function outstanding(Request $request): JsonResponse
    {
        return response()->json(\App\Core\Billing\OutstandingSettlement::forCompany($request->attributes->get('company')));
    }

    public function retryInvoice(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');

        $invoice = Invoice::where('id', $id)
            ->where('company_id', $company->id)
            ->first();

        if (! $invoice) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        if (! in_array($invoice->status, ['open', 'overdue'])) {
            return response()->json(['message' => 'Only open or overdue invoices can be paid.'], 422);
        }

        if ($invoice->amount_due <= 0) {
            return response()->json(['message' => 'Invoice has no amount due.'], 422);
        }

        // For overdue invoices: use DunningEngine (provider-first + wallet fallback)
        if ($invoice->status === 'overdue') {
            // ADR-962.52 — a customer payment never consumes the automatic recovery quota
            $result = DunningEngine::customerAttempt($invoice);

            $messages = [
                'failed' => 'Payment refused. Automatic recovery continues as scheduled.',
                'in_flight' => 'A bank debit of this invoice is being processed. No new payment until it completes.',
                'rate_limited' => 'Too many attempts on this invoice today. Please try again tomorrow or contact support.',
                'claimed_elsewhere' => 'A payment of this invoice is already in progress.',
                'paid' => 'Payment successful.',
                'provider_attempted' => 'Payment submitted. Processing may take a moment.',
                'retried' => 'Payment scheduled for retry.',
                'exhausted' => 'All retry attempts exhausted.',
                'skipped' => 'Invoice already processed.',
            ];

            return response()->json([
                'result' => $result,
                'message' => $messages[$result] ?? 'Retry completed.',
            ]);
        }

        // For open invoices: use InvoicePayNowService (wallet + provider)
        try {
            $userId = $request->user()?->id;
            $idempotencyKey = "manual-pay-{$invoice->id}-" . now()->timestamp;

            $result = InvoicePayNowService::payNow($company, $idempotencyKey, $userId);

            if (in_array($invoice->id, $result['paid_invoice_ids'])) {
                return response()->json([
                    'result' => 'paid',
                    'message' => 'Payment successful.',
                ]);
            }

            return response()->json([
                'result' => 'partial',
                'message' => 'Wallet credit applied but insufficient to cover full amount.',
                'invoices_paid' => $result['invoices_paid'],
                'wallet_used' => $result['wallet_used'],
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * ADR-328 S3: Set preferred debit day for a SEPA payment profile.
     * PUT /billing/saved-cards/{id}/debit-day
     */
    public function setDebitDay(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');

        $validated = $request->validate([
            'preferred_debit_day' => ['nullable', 'integer', 'in:1,5,10,15,20,25'],
        ]);

        $profile = CompanyPaymentProfile::where('id', $id)
            ->where('company_id', $company->id)
            ->first();

        if (! $profile) {
            return response()->json(['message' => 'Payment method not found.'], 404);
        }

        if ($profile->method_key !== 'sepa_debit') {
            return response()->json(['message' => 'Debit day is only available for SEPA payment methods.'], 422);
        }

        $newDay = $validated['preferred_debit_day'];
        $profile->update(['preferred_debit_day' => $newDay]);

        // ADR-328: Pending debits for this profile are NOT modified.
        // The current month's scheduled debit executes as planned.
        // The new preferred_debit_day takes effect on the NEXT invoice only.
        // This prevents abuse (changing date repeatedly to delay payment).

        return response()->json([
            'message' => 'Preferred debit day updated.',
            'preferred_debit_day' => $newDay,
        ]);
    }
}
