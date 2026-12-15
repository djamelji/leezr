<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-3 (ADR-966) — the company's HR organisation : establishments (with their collective agreement), departments (tree,
 * manager), job roles, and the functions held by each person (with their history). Pay elements (a function's allowance,
 * a job role's default hourly rate) are confidential : pending_policy, declared in the manifest.
 */
final class WorkforceOrganisationExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const PAY = 'decided by workforce:pay_references (confidential : closed unless the owner\'s exposure policy opens it)';

    private const FILES = [
        'establishments' => ['name', 'legal_identifier', 'subdivision_key', 'timezone', 'convention_idcc', 'convention_name', 'convention_scope', 'convention_justification',
            'activity_label', 'address', 'is_primary', 'archived_at', 'created_at', 'updated_at'],
        'departments' => ['name', 'parent', 'manager_employee_number', 'sort_order', 'source', 'preset_item_key', 'metadata', 'created_at', 'updated_at'],
        'job_roles' => ['title', 'department', 'level', 'description', 'source', 'preset_item_key', 'contract_template_code', 'metadata', 'created_at', 'updated_at', 'job_role_id'],
        'functions' => ['employee_number', 'job_role', 'status', 'starts_on', 'ends_on', 'permanent', 'reason', 'history', 'created_by', 'created_at', 'updated_at',
            'function_id', 'amendment_id', 'document_id'],
    ];

    /** Items of a function's history : who acted is resolved to a name, nothing else is kept. */
    private const HISTORY_KEYS = ['action', 'date', 'at', 'reason'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        return [new DatasetDefinition(key: 'workforce:organisation', scope: 'business_perimeter', order: 180, format: 'csv',
            paths: array_map(fn ($f) => "workforce/organisation/$f.csv", array_keys(self::FILES)), columns: array_values(array_unique(array_merge(...array_values(self::FILES)))),
            sensitivity: 'personal', permission: 'workforce.manage', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
            tables: ['workforce_establishments', 'workforce_departments', 'workforce_job_roles', 'workforce_employee_functions', 'convention_collectives'],
            // P1c-3 (ADR-966.27) — departments are referenced by their name ; schema 2 : job_role_id appended to job_roles.csv (last
            // column), the key other datasets (referrals, onboarding invitations) refer to
            // P1c-4 (ADR-966.30) — schema 3 : functions.csv gains function_id, amendment_id, document_id (appended) ; the pay elements are in workforce:pay_references
            schemaVersion: 3,
            columnTypes: ['name,title' => 'text', 'legal_identifier,convention_idcc,manager_employee_number' => 'identifier?', 'employee_number' => 'identifier',
                'subdivision_key,convention_scope,source,preset_item_key,contract_template_code,level' => 'code?', 'timezone' => 'timezone?', 'convention_name,convention_justification,activity_label' => 'text?',
                'address,parent,department,description,job_role,reason,created_by' => 'text?', 'is_primary,permanent' => 'boolean', 'sort_order,job_role_id' => 'integer',
                'metadata,history' => 'json?', 'status' => 'code', 'starts_on' => 'date', 'ends_on' => 'date?', 'archived_at,created_at,updated_at' => 'datetime_utc?',
                'function_id' => 'integer', 'amendment_id,document_id' => 'integer?'],
            references: ['parent,job_roles.csv#department' => 'workforce/organisation/departments.csv#name', 'functions.csv#job_role' => 'workforce/organisation/job_roles.csv#title',
                'manager_employee_number,employee_number' => 'workforce/employees.csv#employee_number',
                'functions.csv#amendment_id' => 'workforce/contracts/amendments.csv#amendment_id!', 'functions.csv#document_id' => 'documents/details/metadata.csv#id[kind=personal_document]!'],
            sourceColumns: [
                'workforce_establishments' => ['name', 'legal_identifier', 'subdivision_key', 'timezone', 'convention_collective_id', 'convention_scope', 'convention_justification',
                    'activity_label', 'address', 'is_primary', 'archived_at', 'created_at', 'updated_at'],
                'workforce_departments' => ['id', 'name', 'parent_id', 'manager_id', 'sort_order', 'source', 'preset_item_key', 'metadata', 'created_at', 'updated_at'],
                'workforce_job_roles' => ['id', 'title', 'department_id', 'level', 'description', 'source', 'preset_item_key', 'contract_template_code', 'metadata', 'created_at', 'updated_at'],
                'workforce_employee_functions' => ['id', 'employee_id', 'job_role_id', 'status', 'starts_on', 'ends_on', 'permanent', 'reason', 'history', 'created_by', 'created_at', 'updated_at',
                    'amendment_id', 'document_id'],
                'convention_collectives' => ['idcc', 'short_name'],
            ],
            excludedColumns: [
                'workforce_establishments' => self::TENANT + ['id' => 'technical id'],
                'workforce_departments' => self::TENANT,
                'workforce_job_roles' => self::TENANT + ['default_hourly_rate_cents' => self::PAY],
                'workforce_employee_functions' => self::TENANT + ['allowance_cents' => self::PAY, 'currency' => self::PAY, 'lock_version' => 'technical : optimistic lock'],
                'convention_collectives' => array_fill_keys(['id', 'full_name', 'scope_description', 'activity_criteria', 'legal_source_url', 'source_ref', 'version_label', 'effective_from',
                    'effective_until', 'verified_at', 'market_key', 'brochure_number', 'is_active', 'metadata', 'created_at', 'updated_at'], 'public reference catalogue (IDCC and name kept to read the establishment)'),
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)),
            // MF-5 — the main access of each job (canonical company role identity)
            new DatasetDefinition(key: 'workforce:job_access', scope: 'company', order: 520, format: 'csv', paths: ['workforce/organisation/job-access.csv'],
                columns: self::JOB_ACCESS_COLUMNS, sensitivity: 'standard', permission: 'roles.view', tables: ['company_job_roles_access'], temporal: null,
                sourceColumns: ['company_job_roles_access' => ['job_role_id', 'company_role_id', 'source', 'linked_by', 'created_at', 'updated_at']],
                excludedColumns: ['company_job_roles_access' => self::TENANT + ['id' => 'technical id']],
                columnTypes: ['job_role_id' => 'integer', 'job_role' => 'text', 'access' => 'code', 'source' => 'enum:recommended|observed|chosen', 'linked_by' => 'email?',
                    'created_at,updated_at' => 'datetime_utc?'],
                references: ['workforce/organisation/job-access.csv#job_role_id' => 'workforce/organisation/job_roles.csv#job_role_id', 'workforce/organisation/job-access.csv#access' => 'organisation/roles.csv#key'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/organisation/job-access.csv', 'job_access', self::JOB_ACCESS_COLUMNS, self::jobAccess($c))),
        ];
    }

    private const JOB_ACCESS_COLUMNS = ['job_role_id', 'job_role', 'access', 'source', 'linked_by', 'created_at', 'updated_at'];

    private static function jobAccess(Company $company): \Generator
    {
        $rows = DB::table('company_job_roles_access as a')->join('workforce_job_roles as j', 'j.id', '=', 'a.job_role_id')
            ->join('company_roles as r', 'r.id', '=', 'a.company_role_id')->leftJoin('users as u', 'u.id', '=', 'a.linked_by')
            ->where('a.company_id', $company->id)->orderBy('a.job_role_id')
            ->get(['a.job_role_id', 'j.title', 'r.key', 'a.source', 'u.email', 'a.created_at', 'a.updated_at']);
        foreach ($rows as $r) {
            yield ['job_role_id' => $r->job_role_id, 'job_role' => $r->title, 'access' => $r->key, 'source' => $r->source, 'linked_by' => $r->email,
                'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
        }
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $numbers = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $departments = DB::table('workforce_departments')->where('company_id', $id)->pluck('name', 'id');
        $roles = DB::table('workforce_job_roles')->where('company_id', $id)->pluck('title', 'id');
        $rows = [
            'establishments' => function () use ($id) {
                $q = DB::table('workforce_establishments as e')->leftJoin('convention_collectives as cc', 'cc.id', '=', 'e.convention_collective_id')
                    ->where('e.company_id', $id)->select('e.*', 'cc.idcc', 'cc.short_name')->orderByDesc('e.is_primary')->orderBy('e.name');
                foreach ($q->cursor() as $e) {
                    yield ['name' => $e->name, 'legal_identifier' => $e->legal_identifier, 'subdivision_key' => $e->subdivision_key, 'timezone' => $e->timezone,
                        'convention_idcc' => $e->idcc, 'convention_name' => $e->short_name, 'convention_scope' => $e->convention_scope, 'convention_justification' => $e->convention_justification,
                        'activity_label' => $e->activity_label, 'address' => $e->address, 'is_primary' => $e->is_primary ? 'yes' : 'no', 'archived_at' => $e->archived_at,
                        'created_at' => $e->created_at, 'updated_at' => $e->updated_at];
                }
            },
            'departments' => function () use ($id, $numbers, $departments) {
                foreach (DB::table('workforce_departments')->where('company_id', $id)->orderBy('sort_order')->orderBy('name')->cursor() as $d) {
                    yield ['name' => $d->name, 'parent' => $departments[$d->parent_id] ?? '', 'manager_employee_number' => $numbers[$d->manager_id] ?? '', 'sort_order' => $d->sort_order,
                        'source' => $d->source, 'preset_item_key' => $d->preset_item_key, 'metadata' => $d->metadata, 'created_at' => $d->created_at, 'updated_at' => $d->updated_at];
                }
            },
            'job_roles' => function () use ($id, $departments) {
                foreach (DB::table('workforce_job_roles')->where('company_id', $id)->orderBy('title')->orderBy('id')->cursor() as $r) {
                    yield ['title' => $r->title, 'department' => $departments[$r->department_id] ?? '', 'level' => $r->level, 'description' => $r->description, 'source' => $r->source,
                        'preset_item_key' => $r->preset_item_key, 'contract_template_code' => $r->contract_template_code, 'metadata' => $r->metadata, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at, 'job_role_id' => $r->id];
                }
            },
            'functions' => function () use ($id, $numbers, $roles) {
                $q = DB::table('workforce_employee_functions as f')->leftJoin('users as u', 'u.id', '=', 'f.created_by')->where('f.company_id', $id)
                    ->select('f.*', 'u.first_name', 'u.last_name')->orderBy('f.starts_on')->orderBy('f.id');
                foreach ($q->cursor() as $f) {
                    $history = array_map(fn ($h) => array_intersect_key((array) $h, array_flip(self::HISTORY_KEYS)), json_decode($f->history ?? '[]', true) ?: []);
                    yield ['employee_number' => $numbers[$f->employee_id] ?? '', 'job_role' => $roles[$f->job_role_id] ?? '', 'status' => $f->status, 'starts_on' => $f->starts_on,
                        'ends_on' => $f->ends_on, 'permanent' => $f->permanent ? 'yes' : 'no', 'reason' => $f->reason,
                        'history' => $history ? json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
                        'created_by' => trim(($f->first_name ?? '').' '.($f->last_name ?? '')), 'created_at' => $f->created_at, 'updated_at' => $f->updated_at,
                        'function_id' => $f->id, 'amendment_id' => $f->amendment_id, 'document_id' => $f->document_id];
                }
            },
        ];
        foreach (self::FILES as $file => $columns) {
            $sink->csv("workforce/organisation/$file.csv", "organisation_$file", $columns, $rows[$file]());
        }
        $sink->exclude('pay elements of the organisation : function allowances, job role default hourly rates', 'pending_policy — confidential (pay), provisionally not exported until the access policy is decided', 'organisation_pay');
    }
}
