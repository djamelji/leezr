<?php

namespace Tests\Feature;

use App\Core\Billing\BillingIdentity;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-951 — owner decisions of 2026-12-08 : official registry ON (never blocking, a ghost record is « not found ») ;
 * free options the trade needs are preselected with their conditions ; a paid activation needs a complete billing
 * identity (address + e-mail), said in the purchase dialog and enforced by the server.
 */
class Adr951OwnerDecisionsTest extends TestCase
{
    public function test_an_unknown_siren_ghost_record_is_not_found_and_a_real_one_is(): void
    {
        Http::fake([
            'https://registry.test/search?q=123456789*' => Http::response(['results' => [['siren' => '123456789', 'nom_complet' => null, 'nom_raison_sociale' => null, 'siege' => [], 'nombre_etablissements_ouverts' => 0]]]),
            'https://registry.test/search?q=433691862*' => Http::response(['results' => [['siren' => '433691862', 'nom_raison_sociale' => 'LOGISTIQUE TEST', 'activite_principale' => '52.10B', 'siege' => ['siret' => '43369186200017', 'code_postal' => '69000', 'libelle_commune' => 'LYON']]]]),
        ]);
        $registry = new CompanyRegistry('https://registry.test', 0);

        $this->assertNull($registry->declared('12345678900011'), 'a ghost record is « not found », never a blank company');
        $found = $registry->declared('43369186200017');
        $this->assertSame('LOGISTIQUE TEST', $found['identity']['name']);
        $this->assertSame('43369186200017', $found['identity']['siret']);
    }

    public function test_billing_identity_is_the_invoice_fields_and_guards_paid_activation_only(): void
    {
        $this->assertSame(['billing_address', 'billing_postal_code', 'billing_city', 'billing_email'], BillingIdentity::FIELDS);
        $ctl = file_get_contents(app_path('Modules/Core/Modules/Http/CompanyModuleController.php'));
        $this->assertStringContainsString('$ttc = \\App\\Core\\Billing\\DeferredPaymentPolicy::moduleActivationExposure($company, $key);', $ctl);
        $this->assertStringContainsString('if ($ttc > 0', $ctl, 'free activations are untouched (ADR-964.5 R16 : billing right, then identity and a way to pay)');
        $this->assertStringContainsString('PaidActivationGate::refusal(', $ctl, 'ADR-952 : identity, then a way to pay');
        $this->assertStringContainsString("['code' => 'billing_identity_required', 'missing' => BillingIdentity::missingFor(\$company)]", file_get_contents(app_path('Core/Billing/PaidActivationGate.php')));
        $quote = file_get_contents(app_path('Modules/Core/Modules/Http/ModuleQuoteController.php'));
        $this->assertStringContainsString("'billing_identity_missing' => \$refusal['missing'] ?? []", $quote);
        $page = file_get_contents(resource_path('js/pages/company/modules/index.vue'));
        $this->assertStringContainsString('data-test="quote-billing-identity"', $page);
        $this->assertStringContainsString('!!quoteData.billing_identity_missing?.length', $page, 'the paid confirmation waits for the identity');
        foreach (['fr', 'en'] as $l) {
            $this->assertNotSame('modules.billing_identity_required', trans('modules.billing_identity_required', [], $l));
        }
    }

    public function test_needed_free_options_are_preselected_with_their_conditions_never_paid_ones(): void
    {
        $reg = file_get_contents(resource_path('js/pages/register/index.vue'));
        $this->assertStringContainsString('if (a && !a.price && !selectedAddons.value.includes(a.key))', $reg, 'free (0 € today) only');
        $this->assertStringContainsString('if (addonsTouched.value) return', $reg, 'never re-ticked once the person chose');
        $this->assertStringContainsString("'seat_pricing' => self::seatPricing(", file_get_contents(app_path('Modules/Infrastructure/Public/Http/PublicAddonController.php')));
        $this->assertStringContainsString('data-test="register-addon-seat-pricing"', file_get_contents(resource_path('js/pages/register/_RegisterStepAddons.vue')), 'free up to N employees, then X — said');
    }
}
