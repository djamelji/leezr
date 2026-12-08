<?php

namespace App\Core\Billing;

use App\Core\Fields\FieldValue;
use App\Core\Models\Company;

/**
 * ADR-951 (owner decision 2026-12-08) — a paid activation is billed at 30 days (ADR-224) only to a company whose billing
 * identity is complete : billing address (street, postal code, city) and billing e-mail. Read from the SAME company
 * fields the invoice snapshot uses (InvoiceIssuer), so what is required here is exactly what the invoice prints.
 */
class BillingIdentity
{
    public const FIELDS = ['billing_address', 'billing_postal_code', 'billing_city', 'billing_email'];

    /** @return list<string> the missing field codes (empty = complete) */
    public static function missingFor(Company $company): array
    {
        $values = FieldValue::where('model_type', 'company')->where('model_id', $company->id)
            ->whereHas('definition', fn ($q) => $q->whereIn('code', self::FIELDS))
            ->with('definition:id,code')->get()->pluck('value', 'definition.code')->toArray();

        return array_values(array_filter(self::FIELDS, fn ($code) => trim((string) ($values[$code] ?? '')) === ''));
    }
}
