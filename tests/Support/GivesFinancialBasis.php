<?php

namespace Tests\Support;

use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use Illuminate\Support\Facades\Cache;

/**
 * Billing Lot 6a-bis — a paid period only starts on a financial basis (deferral authorised or a covering wallet). Tests
 * that exercise a LEGITIMATE paid activation give the company one explicitly : complete billing identity + Platform
 * deferral (`allow`, general limit explicitly unlimited unless a limit is given).
 */
trait GivesFinancialBasis
{
    protected function giveFinancialBasis(Company $company, ?int $limitCents = null): void
    {
        FieldDefinitionCatalog::sync();
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@basis.test'] as $code => $v) {
            FieldValue::updateOrCreate(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $company->id], ['value' => $v]);
        }
        $company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        Cache::flush();
        PlatformBillingPolicy::instance()->update($limitCents === null
            ? ['deferred_outstanding_unlimited' => true]
            : ['deferred_outstanding_unlimited' => false, 'deferred_max_outstanding_cents' => $limitCents]);
        Cache::flush();
    }
}
