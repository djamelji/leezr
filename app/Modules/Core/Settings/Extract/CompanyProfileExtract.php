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
            columns: ['name', 'slug', 'status', 'siret', 'naf_code', 'address', 'market', 'legal_status', 'activity', 'plan', 'average_headcount', 'created_at', 'active_modules',
                'org_profile', 'week_start_day', 'updated_at'],
            sensitivity: 'standard', tables: ['companies'], permission: 'settings.view', // ADR-982 (O1) : the company profile screen's right
            // P1c-4 (ADR-966.30) — schema 2 : address.insee_code, org_profile, week_start_day and updated_at added ; every column decided.
            // The applicable collective agreement is the Workforce module's (it confirms it) : exported by workforce:conventions_acts
            schemaVersion: 2,
            sourceColumns: ['companies' => ['name', 'slug', 'status', 'siret', 'naf_code', 'address_street', 'address_complement', 'address_postal_code', 'address_city',
                'address_insee_code', 'address_country_code', 'market_key', 'legal_status_key', 'jobdomain_key', 'plan_key', 'average_headcount', 'org_profile_key', 'week_start_day',
                'created_at', 'updated_at']],
            excludedColumns: ['companies' => ['id' => 'technical id (the archive is one company)',
                'onboarding_dismissed_at' => 'technical : interface state (the onboarding panel was dismissed)']
                + array_fill_keys(['suspension_reason', 'financial_freeze', 'deferred_payment_allowed', 'deferred_payment_override', 'deferred_max_outstanding_cents', 'contract_recovery_until'],
                    'platform internal : a commercial or risk decision of the Platform about the company (its own record, not the company\'s data)')
                + array_fill_keys(['default_convention_collective_id', 'convention_confirmed_at', 'convention_confirmed_by', 'convention_scope', 'convention_justification', 'convention_basis'],
                    'decided by workforce:conventions_acts (workforce/organisation/company_convention.csv)')],
            // P1c-3 bis (ADR-966.27) — properties of company.json : a JSON value is typed like a CSV cell (null = empty, an object or list = json)
            columnTypes: ['name' => 'text', 'slug,status' => 'code', 'siret' => 'identifier?', 'naf_code,market,legal_status,activity,plan' => 'code?', 'address' => 'json',
                'average_headcount' => 'integer?', 'created_at' => 'datetime_iso?', 'active_modules' => 'json',
                'org_profile' => 'code?', 'week_start_day' => 'integer?', 'updated_at' => 'datetime_iso?'],
            produce: function (Company $c, ExtractSink $sink) {
                $c = $c->newQuery()->findOrFail($c->id); // as stored (database defaults included), never an in-memory instance
                $data = ['name' => $c->name, 'slug' => $c->slug, 'status' => $c->status, 'siret' => $c->siret, 'naf_code' => $c->naf_code,
                    'address' => array_filter(['street' => $c->address_street, 'complement' => $c->address_complement, 'postal_code' => $c->address_postal_code, 'city' => $c->address_city,
                        'insee_code' => $c->address_insee_code, 'country' => $c->address_country_code]),
                    'market' => $c->market_key, 'legal_status' => $c->legal_status_key, 'activity' => $c->jobdomain_key, 'plan' => $c->plan_key,
                    'average_headcount' => $c->average_headcount, 'created_at' => $c->created_at?->toIso8601String(),
                    'active_modules' => DB::table('company_modules')->where('company_id', $c->id)->where('is_enabled_for_company', true)->orderBy('module_key')->pluck('module_key')->all(),
                    'org_profile' => $c->org_profile_key, 'week_start_day' => $c->week_start_day === null ? null : (int) $c->week_start_day, 'updated_at' => $c->updated_at?->toIso8601String()];
                $sink->json('company.json', 'company', $data);
            },
        ), ...FieldsAndPoliciesExtract::datasets()];
    }
}
