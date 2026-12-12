<?php

namespace App\Modules\Core\Roles\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-3 (ADR-966) — the company's roles, complete (configuration JSON included) with the permissions each grants, and the
 * permission reference needed to read them (only the permissions the company's roles use).
 */
final class RolesExtract implements DataExtractProvider
{
    private const ROLE_COLUMNS = ['key', 'name', 'is_system', 'is_administrative', 'archetype', 'required_tags', 'field_config', 'doc_config', 'permissions', 'created_at', 'updated_at'];

    private const PERMISSION_COLUMNS = ['key', 'label', 'module_key', 'is_admin'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.roles:roles', scope: 'company', order: 160, format: 'csv', paths: ['organisation/roles.csv', 'organisation/permissions.csv'],
            columns: array_values(array_unique(array_merge(self::ROLE_COLUMNS, self::PERMISSION_COLUMNS))), sensitivity: 'standard', permission: 'roles.manage',
            tables: ['company_roles', 'company_role_permission', 'company_permissions'],
            sourceColumns: [
                'company_roles' => ['key', 'name', 'is_system', 'is_administrative', 'archetype', 'required_tags', 'field_config', 'doc_config', 'created_at', 'updated_at'],
                'company_role_permission' => ['company_role_id', 'company_permission_id'],
                'company_permissions' => ['key', 'label', 'module_key', 'is_admin'],
            ],
            excludedColumns: [
                'company_roles' => ['id' => 'technical id : the role is referenced by its key', 'company_id' => 'tenant key (implicit : the archive is one company)'],
                'company_permissions' => ['id' => 'technical id : the permission is referenced by its key', 'created_at' => 'catalogue timestamp (Platform)', 'updated_at' => 'catalogue timestamp (Platform)'],
            ],
            // P1c-3 (ADR-966.27) — a role grants permissions by their key (permissions.csv)
            columnTypes: ['key' => 'code', 'name,label' => 'text', 'is_system,is_administrative,is_admin' => 'boolean', 'archetype' => 'code?',
                'required_tags,field_config,doc_config' => 'json?', 'permissions' => 'identifier_list?', 'created_at,updated_at' => 'datetime_utc?', 'module_key' => 'code'],
            references: ['roles.csv#permissions' => 'organisation/permissions.csv#key'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $grants = DB::table('company_role_permission as rp')->join('company_roles as r', fn ($j) => $j->on('r.id', '=', 'rp.company_role_id')->where('r.company_id', $company->id))
            ->join('company_permissions as p', 'p.id', '=', 'rp.company_permission_id')->orderBy('p.key')->get(['rp.company_role_id', 'p.key']);
        $byRole = $grants->groupBy('company_role_id')->map(fn ($g) => $g->pluck('key')->all());
        $sink->csv('organisation/roles.csv', 'roles', self::ROLE_COLUMNS, (function () use ($company, $byRole) {
            foreach (DB::table('company_roles')->where('company_id', $company->id)->orderBy('key')->cursor() as $r) {
                yield ['key' => $r->key, 'name' => $r->name, 'is_system' => $r->is_system ? 'yes' : 'no', 'is_administrative' => $r->is_administrative ? 'yes' : 'no',
                    'archetype' => $r->archetype, 'required_tags' => $r->required_tags, 'field_config' => $r->field_config, 'doc_config' => $r->doc_config,
                    'permissions' => implode(', ', $byRole[$r->id] ?? []), 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
            }
        })());
        $used = $grants->pluck('key')->unique()->values()->all();
        $sink->csv('organisation/permissions.csv', 'permissions', self::PERMISSION_COLUMNS, (function () use ($used) {
            foreach (DB::table('company_permissions')->whereIn('key', $used)->orderBy('key')->cursor() as $p) {
                yield ['key' => $p->key, 'label' => $p->label, 'module_key' => $p->module_key, 'is_admin' => $p->is_admin ? 'yes' : 'no'];
            }
        })());
    }
}
