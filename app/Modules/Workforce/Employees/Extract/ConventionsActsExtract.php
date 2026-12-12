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

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projections(fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));

        return [new DatasetDefinition(key: 'workforce:conventions_acts', scope: 'company', order: 310, format: 'csv', paths: array_map(fn ($f) => "workforce/organisation/$f.csv", array_keys($p)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'standard', permission: 'workforce.view',
            tables: $tables, sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p))),
            excludedColumns: array_fill_keys($tables, self::TENANT),
            // P1c-3 bis (ADR-966.27) — IDCC are 4-digit convention identifiers ; declared_idcc / head_office_idcc are JSON lists of them
            columnTypes: ['evidence_id,impact_id,change_id,act_type_id' => 'integer', 'source,item,treatment,status,key' => 'code', 'identifier' => 'identifier',
                'declared_idcc' => 'json', 'head_office_idcc,detail' => 'json?', 'activity_code,jobdomain_key' => 'code?', 'fetched_at' => 'datetime_utc', 'effective_from' => 'date?',
                'decided_by,unit,description' => 'text?', 'name' => 'text', 'is_active' => 'boolean', 'decided_at,created_at,updated_at' => 'datetime_utc?'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $company->id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        foreach (self::projections(fn ($v) => $names[$v] ?? '') as $file => $x) {
            $sink->csv("workforce/organisation/$file.csv", "organisation_$file", $x->columns(), $x->rows($company->id));
        }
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
