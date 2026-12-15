<?php

namespace App\Modules\Core\Jobdomain\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-3 (ADR-966) — the company's business activity (ONE jobdomain per company) with the reference needed to read it ;
 * the jobdomain's Platform configuration (presets, defaults, modules) is never exported.
 */
final class JobdomainExtract implements DataExtractProvider
{
    private const COLUMNS = ['key', 'label', 'sector', 'assigned_at'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.jobdomain:jobdomain', scope: 'company', order: 170, format: 'csv', paths: ['organisation/jobdomain.csv'], columns: self::COLUMNS,
            sensitivity: 'standard', tables: ['company_jobdomain', 'jobdomains'], permission: 'jobdomain.view', // ADR-982 (O1) : the industry screen
            columnTypes: ['key' => 'code', 'label' => 'text', 'sector' => 'text?', 'assigned_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
            sourceColumns: ['company_jobdomain' => ['jobdomain_id', 'created_at'], 'jobdomains' => ['key', 'label', 'sector']],
            excludedColumns: [
                'company_jobdomain' => ['company_id' => 'tenant key (implicit : the archive is one company)', 'updated_at' => 'technical timestamp'],
                'jobdomains' => array_fill_keys(['id', 'description', 'terminology', 'convention_refs', 'is_active', 'signup_available', 'default_modules', 'recommended_modules', 'experience',
                    'default_fields', 'default_documents', 'default_roles', 'workforce_presets', 'allow_custom_fields', 'activity_codes', 'capabilities', 'created_at', 'updated_at'],
                    'Platform catalogue configuration of the jobdomain (not a company data)'),
            ],
            produce: fn (Company $c, ExtractSink $sink) => $sink->csv('organisation/jobdomain.csv', 'jobdomain', self::COLUMNS, (function () use ($c) {
                $rows = DB::table('company_jobdomain as cj')->join('jobdomains as j', 'j.id', '=', 'cj.jobdomain_id')->where('cj.company_id', $c->id)
                    ->get(['j.key', 'j.label', 'j.sector', 'cj.created_at']);
                foreach ($rows as $r) {
                    yield ['key' => $r->key, 'label' => $r->label, 'sector' => $r->sector, 'assigned_at' => $r->created_at];
                }
            })()))];
    }
}
