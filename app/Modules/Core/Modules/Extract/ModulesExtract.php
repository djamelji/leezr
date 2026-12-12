<?php

namespace App\Modules\Core\Modules\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-6 (ADR-966) — what the company decided about the modules : the fields it mapped to a module's needs, its decisions on
 * the modules' contributions (proposed requirements, documents…). The contributions catalogue itself is the Platform's.
 */
final class ModulesExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    public function datasets(): array
    {
        $p = self::projections(fn () => '', fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));

        return [new DatasetDefinition(key: 'core.modules:decisions', scope: 'company', order: 280, format: 'csv', paths: array_map(fn ($f) => "settings/modules/$f.csv", array_keys($p)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'standard', permission: 'modules.manage',
            tables: $tables, sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p))),
            excludedColumns: array_fill_keys($tables, self::TENANT + ['id' => 'technical id']),
            columnTypes: ['module_key,need_key,decision' => 'code', 'ref' => 'identifier', 'version' => 'integer', 'field' => 'code?', 'requirement_id' => 'integer?',
                'confirmed_by,decided_by' => 'text?', 'confirmed_at' => 'datetime_utc?', 'created_at,updated_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
            references: ['field' => 'fields/definitions.csv#code'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $fields = DB::table('field_definitions')->pluck('code', 'id');
        foreach (self::projections(fn ($v) => $names[$v] ?? '', fn ($v) => $fields[$v] ?? '') as $file => $x) {
            $sink->csv("settings/modules/$file.csv", "modules_$file", $x->columns(), $x->rows($id));
        }
    }

    /** @return array<string, TableProjection> */
    private static function projections(callable $user, callable $field): array
    {
        return [
            'field_mappings' => new TableProjection('company_module_field_mappings', ['module_key' => 'module_key', 'need_key' => 'need_key', 'field' => ['field_definition_id', $field],
                'confirmed_at' => 'confirmed_at', 'confirmed_by' => ['confirmed_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['module_key', 'need_key']),
            'contribution_decisions' => new TableProjection('module_contribution_decisions', ['module_key' => 'module_key', 'ref' => 'ref', 'version' => 'version', 'decision' => 'decision',
                'requirement_id' => 'requirement_id', 'decided_by' => ['decided_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['module_key', 'ref', 'version']),
        ];
    }
}
