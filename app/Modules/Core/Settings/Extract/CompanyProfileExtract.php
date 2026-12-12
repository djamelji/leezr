<?php

namespace App\Modules\Core\Settings\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/** P1a — the company's own profile (company.json). Platform-governed commercial settings are never exported. */
final class CompanyProfileExtract implements DataExtractProvider
{
    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.settings:company', scope: 'company', order: 10, format: 'json', paths: ['company.json'],
            columns: ['name', 'slug', 'status', 'siret', 'naf_code', 'address', 'market', 'legal_status', 'activity', 'plan', 'average_headcount', 'created_at', 'active_modules'],
            sensitivity: 'standard', tables: ['companies'],
            produce: function (Company $c, ExtractSink $sink) {
                $data = ['name' => $c->name, 'slug' => $c->slug, 'status' => $c->status, 'siret' => $c->siret, 'naf_code' => $c->naf_code,
                    'address' => array_filter(['street' => $c->address_street, 'complement' => $c->address_complement, 'postal_code' => $c->address_postal_code, 'city' => $c->address_city, 'country' => $c->address_country_code]),
                    'market' => $c->market_key, 'legal_status' => $c->legal_status_key, 'activity' => $c->jobdomain_key, 'plan' => $c->plan_key,
                    'average_headcount' => $c->average_headcount, 'created_at' => $c->created_at?->toIso8601String(),
                    'active_modules' => DB::table('company_modules')->where('company_id', $c->id)->where('is_enabled_for_company', true)->orderBy('module_key')->pluck('module_key')->all()];
                $sink->json('company.json', 'company', $data);
            },
        ), ...FieldsAndPoliciesExtract::datasets()];
    }
}
