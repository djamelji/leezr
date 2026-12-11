<?php

namespace App\Modules\Core\Billing\UseCases;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-362: Delete a payment method — extracted from CompanyPaymentMethodController.
 *
 * Guards:
 *   - Profile must exist and belong to company
 *   - At least one payment method must remain
 * Side effects:
 *   - Stripe detach (best-effort, non-blocking)
 *   - If deleted was default, promote next card
 */
class DeletePaymentMethodUseCase
{
    /**
     * @return array{success: bool, message: string, code: int}
     */
    public static function execute(Company $company, int $profileId, string $by = 'company'): array
    {
        $profile = CompanyPaymentProfile::where('id', $profileId)
            ->where('company_id', $company->id)
            ->first();

        if (! $profile) {
            return ['success' => false, 'message' => 'Card not found.', 'code' => 404];
        }

        $totalMethods = CompanyPaymentProfile::where('company_id', $company->id)->count();
        // Billing audit C3 — the last method is kept only while the company's financial situation requires one
        if ($totalMethods <= 1 && \App\Core\Billing\PaymentMethodObligation::requiresOne($company)) {
            return ['success' => false, 'message' => 'You must keep at least one payment method.', 'code' => 422];
        }

        // Stripe detach best-effort
        if ($profile->provider_payment_method_id) {
            try {
                $adapter = app(StripePaymentAdapter::class);
                $adapter->detachPaymentMethod($profile->provider_payment_method_id);
            } catch (\Throwable $e) {
                Log::warning('[billing] Stripe detach failed', [
                    'profile_id' => $profile->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Atomicité : suppression + promotion du suivant ensemble (sinon zéro moyen par défaut).
        // Le détach Stripe (ci-dessus) reste best-effort hors transaction (appel externe).
        $wasDefault = $profile->is_default;
        DB::transaction(function () use ($profile, $wasDefault, $company) {
            $profile->delete();

            // Promote next card if deleted was default
            if ($wasDefault) {
                CompanyPaymentProfile::where('company_id', $company->id)
                    ->orderBy('id')
                    ->first()
                    ?->update(['is_default' => true]);
            }
        });

        // Billing audit C3 — every removal is traced in the company's audit log (who : company or platform)
        app(\App\Core\Audit\AuditLogger::class)->logCompany($company->id, 'billing.payment_method_removed', 'payment_profile', (string) $profile->id, [
            'metadata' => ['by' => $by, 'type' => $profile->method_key ?? null, 'was_default' => (bool) $wasDefault],
        ]);

        return ['success' => true, 'message' => 'Card removed.', 'code' => 200];
    }
}
