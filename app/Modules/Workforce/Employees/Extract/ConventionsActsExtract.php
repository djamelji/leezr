<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-6 (ADR-966) — how the company's collective agreement was established (the evidence fetched : declared and head-office
 * IDCC, activity code) and the impacts of agreement changes it treated ; its act types. The agreements catalogue is the
 * Platform's reference : only the IDCC and the version that apply are exported (establishments, P1b-3).
 */
final class ConventionsActsExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    /**
     * P1c-4 (ADR-966.30) — the agreement the company CONFIRMED (ADR-938) : its IDCC (the catalogue is the Platform's
     * reference : the code and the title only), sub-sector, who confirmed it and when, the justification of a choice outside
     * the proposals, and the evidence seen at confirmation (classified key by key).
     */
    private const CONVENTION = ['idcc', 'title', 'scope', 'confirmed_at', 'confirmed_by', 'justification', 'basis'];

    private const BASIS_KEYS = ['origin', 'match', 'evidence.*.type', 'evidence.*.code', 'evidence.*.article', 'evidence.*.share', 'activity_code', 'at'];

    private const COMPANY_COLUMNS = ['id', 'name', 'siret', 'naf_code', 'address_street', 'address_complement', 'address_postal_code', 'address_city', 'address_insee_code',
        'address_country_code', 'average_headcount', 'slug', 'status', 'suspension_reason', 'financial_freeze', 'deferred_payment_allowed', 'plan_key', 'market_key', 'jobdomain_key',
        'org_profile_key', 'week_start_day', 'legal_status_key', 'created_at', 'updated_at', 'onboarding_dismissed_at', 'deferred_payment_override', 'deferred_max_outstanding_cents', 'contract_recovery_until'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projections(fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));

        return [new DatasetDefinition(key: 'workforce:conventions_acts', scope: 'company', order: 310, format: 'csv',
            paths: [...array_map(fn ($f) => "workforce/organisation/$f.csv", array_keys($p)), 'workforce/organisation/company_convention.csv'],
            columns: array_values(array_unique(array_merge(self::CONVENTION, ...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'standard', permission: 'workforce.view',
            tables: [...$tables, 'companies'],
            sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p)))
                + ['companies' => ['id', 'default_convention_collective_id', 'convention_scope', 'convention_confirmed_at', 'convention_confirmed_by', 'convention_justification', 'convention_basis']],
            excludedColumns: array_fill_keys($tables, self::TENANT) + ['companies' => array_fill_keys(array_diff(self::COMPANY_COLUMNS, ['id']), 'decided by core.settings:company (company.json)')],
            // P1c-3 bis (ADR-966.27) — IDCC are 4-digit convention identifiers ; declared_idcc / head_office_idcc are JSON lists of them
            columnTypes: ['evidence_id,impact_id,change_id,act_type_id' => 'integer', 'source,item,treatment,status,key' => 'code', 'identifier' => 'identifier',
                'declared_idcc' => 'json', 'head_office_idcc,detail' => 'json?', 'activity_code,jobdomain_key' => 'code?', 'fetched_at' => 'datetime_utc', 'effective_from' => 'date?',
                'decided_by,unit,description' => 'text?', 'name' => 'text', 'is_active' => 'boolean', 'decided_at,created_at,updated_at' => 'datetime_utc?',
                'idcc' => 'identifier?', 'title,confirmed_by,justification' => 'text?', 'scope' => 'code?', 'confirmed_at' => 'datetime_utc?', 'basis' => 'json?'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $company->id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        foreach (self::projections(fn ($v) => $names[$v] ?? '') as $file => $x) {
            $sink->csv("workforce/organisation/$file.csv", "organisation_$file", $x->columns(), $x->rows($company->id));
        }
        $json = new \App\Core\DataExtract\JsonProjection;
        $c = DB::table('companies')->where('id', $company->id)->first();
        $cc = $c->default_convention_collective_id ? DB::table('convention_collectives')->where('id', $c->default_convention_collective_id)->first(['idcc', 'short_name', 'full_name']) : null;
        $sink->csv('workforce/organisation/company_convention.csv', 'organisation_company_convention', self::CONVENTION, [[
            'idcc' => $cc?->idcc ?? '', 'title' => $cc ? ($cc->short_name ?: $cc->full_name) : '', 'scope' => $c->convention_scope, 'confirmed_at' => $c->convention_confirmed_at,
            'confirmed_by' => $names[$c->convention_confirmed_by] ?? '', 'justification' => $c->convention_justification,
            'basis' => $json->keep($c->convention_basis, self::BASIS_KEYS, 'companies.convention_basis'),
        ]]);
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(callable $user): array
    {
        return [
            'convention_evidence' => new TableProjection('company_convention_evidence', ['evidence_id' => 'id', 'source' => 'source', 'identifier' => 'identifier',
                'declared_idcc' => 'declared_idcc', 'head_office_idcc' => 'head_office_idcc', 'activity_code' => 'activity_code', 'fetched_at' => 'fetched_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'convention_change_impacts' => new TableProjection('convention_change_impacts', ['impact_id' => 'id', 'change_id' => 'convention_change_id', 'jobdomain_key' => 'jobdomain_key',
                'item' => 'item', 'treatment' => 'treatment', 'effective_from' => 'effective_from', 'detail' => 'detail', 'status' => 'status', 'decided_by' => ['decided_by', $user],
                'decided_at' => 'decided_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'act_types' => new TableProjection('workforce_act_types', ['key' => 'key', 'name' => 'name', 'unit' => 'unit', 'description' => 'description',
                'is_active' => ['is_active', fn ($v) => $v ? 'yes' : 'no'], 'source' => 'source', 'created_at' => 'created_at', 'updated_at' => 'updated_at', 'act_type_id' => 'id']),
        ];
    }
}
