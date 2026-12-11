<?php

namespace Database\Seeders;

use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\PlatformPaymentMethodRule;
use App\Core\Billing\PlatformPaymentModule;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

/**
 * Seeds payment modules, default payment rules, and dev Stripe test data.
 * Idempotent: uses updateOrCreate.
 */
class PaymentModuleSeeder extends Seeder
{
    public function run(): void
    {
        // ADR-832 — the internal module is a technical definition (name, description) ; its activation, health and
        // order are operated in Platform › Payments (creation only). The default manual rule is a Platform choice.
        \App\Core\System\SystemSync::reconcile('platform_payment_modules', PlatformPaymentModule::class, ['provider_key' => 'internal'],
            code: [
                'name' => 'Internal (Manual)',
                'description' => 'Built-in manual payment processing — no external provider required.',
            ],
            createOnly: [
                'is_installed' => true,
                'is_active' => true,
                'health_status' => 'healthy',
                'sort_order' => 0,
            ],
        );

        // Default rule: manual method via internal provider (disabled — Stripe preferred)
        \App\Core\System\SystemSync::reconcile('platform_payment_method_rules', PlatformPaymentMethodRule::class,
            ['method_key' => 'manual', 'provider_key' => 'internal', 'market_key' => null, 'plan_key' => null, 'interval' => null],
            createOnly: ['priority' => 0, 'is_active' => false],
        );

        // Billing audit C3 (2026-12-11) — the card and SEPA rules are system definitions, provisioned on EVERY environment
        // by system:sync (deploy step 5.5), create-only : a rule Platform has changed or switched off is never touched. Before,
        // they existed only in local/testing, so a deployed environment offered the card fallback alone and never SEPA.
        // SEPA stays behind the global switch (allow_sepa) and a euro market (PaymentPolicy).
        foreach (['card' => 10, 'sepa_debit' => 5] as $method => $priority) {
            $match = ['method_key' => $method, 'provider_key' => 'stripe', 'market_key' => null, 'plan_key' => null, 'interval' => null];
            $key = \App\Core\System\SystemSync::keyOf($match);
            // a rule provisioned once and then DELETED by Platform is a decision : never recreated silently
            if (\App\Core\System\SystemSync::baseline('platform_payment_method_rules', $key, 'provisioned') !== null
                && ! PlatformPaymentMethodRule::where($match)->exists()) {
                continue;
            }
            \App\Core\System\SystemSync::reconcile('platform_payment_method_rules', PlatformPaymentMethodRule::class, $match,
                createOnly: ['priority' => $priority, 'is_active' => true]);
            \App\Core\System\SystemSync::remember('platform_payment_method_rules', $key, 'provisioned', '1');
        }

        // Stripe payment module (test mode for dev)
        if (app()->environment('local', 'testing')) {
            // ADR-737: AUCUN secret Stripe en dur. Les credentials viennent de l'ENV uniquement
            // (STRIPE_TEST_PUBLISHABLE_KEY / STRIPE_TEST_SECRET_KEY / STRIPE_WEBHOOK_SECRET).
            // Si l'ENV est absent, on PRÉSERVE la config chiffrée déjà en base (pas de clobber) ;
            // sur une base vierge sans ENV, le module reste installé mais non configuré (à renseigner).
            $existing = PlatformPaymentModule::where('provider_key', 'stripe')->first();
            $envCreds = array_filter([
                'test_publishable_key' => env('STRIPE_TEST_PUBLISHABLE_KEY'),
                'test_secret_key' => env('STRIPE_TEST_SECRET_KEY'),
                'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
            ], fn ($v) => $v !== null && $v !== '');

            $stripeAttrs = [
                'name' => 'Stripe',
                'description' => 'Stripe payment processing — cards, SEPA, Apple Pay.',
                'is_installed' => true,
                'is_active' => true,
                'health_status' => 'healthy',
                'sort_order' => 1,
            ];
            if (! empty($envCreds)) {
                // ENV fourni → (re)configurer en fusionnant avec l'existant.
                $stripeAttrs['credentials'] = array_merge(['mode' => 'test'], $existing?->credentials ?? [], $envCreds);
            } elseif (! $existing) {
                // Base vierge + pas d'ENV → module installé, credentials vides (misconfigured, à renseigner).
                $stripeAttrs['credentials'] = ['mode' => 'test'];
            }
            // Sinon (existant + pas d'ENV) : on NE touche PAS aux credentials → préservation de la config chiffrée.

            $stripeModule = PlatformPaymentModule::updateOrCreate(
                ['provider_key' => 'stripe'],
                $stripeAttrs,
            );

            // Default rule: card via Stripe
            PlatformPaymentMethodRule::updateOrCreate(
                [
                    'method_key' => 'card',
                    'provider_key' => 'stripe',
                    'market_key' => null,
                    'plan_key' => null,
                    'interval' => null,
                ],
                [
                    'priority' => 10,
                    'is_active' => true,
                ],
            );

            // Default rule: SEPA Direct Debit via Stripe
            PlatformPaymentMethodRule::updateOrCreate(
                [
                    'method_key' => 'sepa_debit',
                    'provider_key' => 'stripe',
                    'market_key' => null,
                    'plan_key' => null,
                    'interval' => null,
                ],
                [
                    'priority' => 5,
                    'is_active' => true,
                ],
            );

            // Seed a test Visa card for Leezr Logistics
            $leezr = \App\Core\Models\Company::where('slug', 'leezr-logistics')->first();
            if ($leezr) {
                $this->seedTestCard($stripeModule, $leezr->id);
            }
        }
    }

    /**
     * Create a real Stripe test customer + attach pm_card_visa for a company.
     */
    private function seedTestCard(PlatformPaymentModule $module, int $companyId): void
    {
        // Skip if already has a payment profile
        if (CompanyPaymentProfile::where('company_id', $companyId)->exists()) {
            return;
        }

        $secretKey = $module->getStripeSecretKey();
        if (! $secretKey) {
            Log::warning('[seeder] Stripe secret key not available — skipping test card seed.');

            return;
        }

        try {
            \Stripe\Stripe::setApiKey($secretKey);

            $company = \App\Core\Models\Company::find($companyId);
            if (! $company) {
                return;
            }

            // Ensure Stripe customer
            $customerRecord = CompanyPaymentCustomer::where('company_id', $companyId)
                ->where('provider_key', 'stripe')
                ->first();

            if (! $customerRecord) {
                $stripeCustomer = \Stripe\Customer::create([
                    'name' => $company->name,
                    'metadata' => ['company_id' => (string) $companyId],
                ]);

                $customerRecord = CompanyPaymentCustomer::create([
                    'company_id' => $companyId,
                    'provider_key' => 'stripe',
                    'provider_customer_id' => $stripeCustomer->id,
                ]);
            }

            // Create test PaymentMethod (4242 4242 4242 4242)
            $pm = \Stripe\PaymentMethod::create([
                'type' => 'card',
                'card' => ['token' => 'tok_visa'],
            ]);

            // Attach to customer
            $pm->attach(['customer' => $customerRecord->provider_customer_id]);

            // Set as default
            \Stripe\Customer::update($customerRecord->provider_customer_id, [
                'invoice_settings' => ['default_payment_method' => $pm->id],
            ]);

            // Save locally
            CompanyPaymentProfile::create([
                'company_id' => $companyId,
                'provider_key' => 'stripe',
                'method_key' => 'card',
                'provider_payment_method_id' => $pm->id,
                'label' => 'Visa •••• 4242',
                'is_default' => true,
                'metadata' => [
                    'brand' => 'visa',
                    'last4' => '4242',
                    'exp_month' => $pm->card->exp_month,
                    'exp_year' => $pm->card->exp_year,
                ],
            ]);

            Log::info("[seeder] Test Visa card seeded for company {$companyId} (pm: {$pm->id})");
        } catch (\Throwable $e) {
            Log::warning("[seeder] Failed to seed test card for company {$companyId}: {$e->getMessage()}");
        }
    }
}
