<?php

namespace App\Modules\Workforce\Payroll\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7a (ADR-966.9) — payroll and DSN, CONFIDENTIAL : produced only when the owner's exposure policy opens the dataset and
 * the recipient holds its permission (ExposurePolicy, ADR-966.8) — closed by default.
 *  - payroll : runs, lines, calculations (amounts, contribution / tax / benefit / deduction / relief details by classified
 *    keys), year-to-date cumuls, payroll rule overrides. Permission workforce.compensation_read : the one the application
 *    requires to show salary amounts (PayrollConfidentiality, ADR-680).
 *  - DSN : declarations, their file, technical receipt and business report (FileInclusion). Permission
 *    workforce.payroll_export : the one every DSN screen requires (ADR-962.35).
 * The DSN validation MESSAGES are never exported : one of them copies the employee's NIR (« NIR '…' fails modulo-97 ») —
 * severity, category, rubrique and field say the same without it.
 * P1c-6 (ADR-980) — the historical calculation snapshots, classified KEY BY KEY, exported as they were written (never
 * recomputed, never completed from today's data ; an absent key stays absent, an unknown key is counted, never exported) :
 *  - in this dataset : what an export transmitted and under which rules (runs), what each line was computed from (lines) ;
 *  - workforce_payroll:calculation_snapshots : the full context of each calculation (pay AND the right to read calculations) ;
 *  - workforce_payroll:dsn_snapshots : the declared DSN WITHOUT the employees' identity (DSN export AND pay).
 * Internal ids become archive references (employee number, member name) ; a reference into a dataset with other rights is
 * never kept. Free text is never duplicated : the snapshot keeps the reference, its source keeps its own rights.
 */
final class PayrollExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const CONTRIBUTIONS = ['lines.*.code', 'lines.*.label', 'lines.*.category', 'lines.*.base_type', 'lines.*.base_cents', 'lines.*.employee_rate_bps',
        'lines.*.employer_rate_bps', 'lines.*.employee_cents', 'lines.*.employer_cents', 'lines.*.bulletin_group', 'total_employee_cents', 'total_employer_cents', 'csg_non_deductible_cents'];

    private const DSN_COLUMNS = ['declaration_id', 'run_id', 'declaration_type', 'period_month', 'status', 'payload_hash', 'declaration_file', 'declaration_file_status',
        'validation_errors', 'generated_by', 'generated_at', 'exported_by', 'exported_at', 'submission_reference', 'submitted_by', 'submitted_at', 'gateway_driver',
        'gateway_environment', 'gateway_status', 'gateway_error_code', 'gateway_error_message', 'technical_receipt_file', 'technical_receipt_file_status',
        'business_report_file', 'business_report_file_status', 'attempt_count', 'created_at', 'updated_at', 'supersedes_declaration_id', 'superseded_at'];

    /** P1c-6 — the columns the snapshot datasets leave to the dataset that decides them (coverage) */
    private const CALCULATION_COLUMNS = ['id', 'rule_version', 'plafond_ss_monthly_cents', 'gross_total_cents', 'contributions_employee_cents', 'contributions_employer_cents',
        'total_cost_employer_cents', 'taxable_income_cents', 'tax_cents', 'net_before_tax_cents', 'net_payable_cents', 'benefits_cents', 'deductions_cents', 'contribution_lines',
        'tax_breakdown', 'benefit_lines', 'deduction_lines', 'blocking_anomalies', 'status', 'calculated_at', 'calculated_by', 'created_at', 'updated_at', 'net_social_cents', 'relief_lines'];

    private const DSN_SOURCE_COLUMNS = ['payroll_run_id', 'declaration_type', 'period_month', 'status', 'payload_hash', 'file_path', 'validation_errors', 'generated_by', 'generated_at',
        'exported_by', 'exported_at', 'created_at', 'updated_at', 'submission_reference', 'submitted_by', 'submitted_at', 'gateway_driver', 'gateway_environment',
        'technical_receipt_path', 'business_report_path', 'gateway_status', 'gateway_error_code', 'gateway_error_message', 'gateway_metadata', 'last_polled_at', 'next_poll_at', 'attempt_count',
        'supersedes_id', 'superseded_at', 'current_run_key'];

    private const DSN_CONVENTIONS = ['workforce/dsn/{company}/', 'workforce/dsn/returns/{company}/', 'workforce/dsn/transmitted/{company}/'];

    /** M-D.2 — the answers and decisions of each declaration (append-only history) */
    private const DSN_RETURN_COLUMNS = ['return_id', 'declaration_id', 'kind', 'late', 'source', 'gateway_status', 'decision', 'reference', 'note',
        'report_file', 'report_file_status', 'proof_file', 'proof_file_status', 'actor', 'received_at', 'created_at'];

    public function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '', fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));
        $excluded = [
            'workforce_payroll_runs' => self::TENANT + ['idempotency_key' => 'technical (retry key)', 'export_path' => 'technical : storage path (unused)'],
            'workforce_payroll_lines' => self::TENANT,
            'workforce_payroll_calculations' => self::TENANT + ['calculation_snapshot' => 'decided by workforce_payroll:calculation_snapshots', 'id' => 'technical id'],
            'workforce_payroll_ytd_snapshots' => self::TENANT + ['id' => 'technical id'],
            'company_payroll_rule_overrides' => self::TENANT,
        ];

        return [
            new DatasetDefinition(key: 'workforce_payroll:payroll', scope: 'company', order: 400, format: 'csv', paths: array_map(fn ($f) => "workforce/payroll/$f.csv", array_keys($p)),
                // P1c-6 (ADR-980) — schema 2 : runs gain exported_snapshot / policy_snapshot, lines compensation_snapshot / timesheet_snapshot / export_payload
                schemaVersion: 2,
                columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'confidential',
                permission: 'workforce.compensation_read', tables: $tables, sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p))),
                excludedColumns: array_combine($tables, array_map(fn ($t) => $excluded[$t], $tables)),
                // P1c-3 bis (ADR-966.27) — every amount in cents of the run's currency ; minutes and hundredths of a day as integers
                columnTypes: ['run_id,line_id,employee_count,anomaly_count,override_id' => 'integer', 'timesheet_period_id' => 'integer?', 'period_start,period_end,effective_from' => 'date',
                    'effective_until' => 'date?', 'pay_frequency_scope,export_format,resolver_version' => 'code?', 'status,currency,domain,rule_type,rule_key,override_mode' => 'code',
                    'rule_version,snapshot_version,calc_rule_version,source' => 'identifier', 'reference,justification' => 'text?', 'employee' => 'identifier',
                    'total_gross_cents,base_salary_cents,gross_basis_cents,plafond_ss_monthly_cents,gross_total_cents,contributions_employee_cents,contributions_employer_cents' => 'amount_cents',
                    'total_cost_employer_cents,taxable_income_cents,tax_cents,net_before_tax_cents,net_payable_cents,benefits_cents,deductions_cents' => 'amount_cents', 'net_social_cents' => 'amount_cents?',
                    'ytd_gross_total_cents,ytd_gross_basis_cents,ytd_contributions_employee_cents,ytd_contributions_employer_cents,ytd_total_cost_employer_cents,ytd_plafond_ss_cents' => 'amount_cents',
                    'ytd_base_plafonnee_cents,ytd_base_tranche2_cents,ytd_taxable_income_cents,ytd_tax_cents,ytd_net_before_tax_cents,ytd_net_payable_cents,ytd_benefits_cents,ytd_deductions_cents' => 'amount_cents',
                    'total_worked_minutes,total_overtime_minutes,worked_minutes,break_minutes,daily_overtime_minutes,weekly_overtime_minutes,planned_minutes,leave_minutes' => 'minutes',
                    'total_leave_days_hundredths,leave_days_hundredths,paid_leave_days_hundredths,unpaid_leave_days_hundredths' => 'hundredths', 'overtime_rate_bps' => 'basis_points',
                    'anomalies,metadata,gross_breakdown,contribution_lines,tax_breakdown,benefit_lines,deduction_lines,relief_lines,blocking_anomalies' => 'json?',
                    'exported_snapshot,policy_snapshot,compensation_snapshot,timesheet_snapshot,export_payload' => 'json?',
                    'ytd_contribution_lines,months_included,rule_versions_used,value' => 'json?', 'fiscal_year,period_month' => 'integer', 'calculation_line_id' => 'integer?',
                    'computed_by,validated_by,exported_by,calculated_by,approved_by,validation_note' => 'text?', 'calculated_at' => 'datetime_utc',
                    'computed_at,validated_at,exported_at,created_at,updated_at' => 'datetime_utc?'],
                references: ['employee' => 'workforce/employees.csv#employee_number', 'lines.csv#run_id' => 'workforce/payroll/runs.csv#run_id',
                    'calculations.csv#line_id,calculation_line_id' => 'workforce/payroll/lines.csv#line_id', 'timesheet_period_id' => 'workforce/time/details/periods.csv#period_id'],
                documents: fn (Company $c) => \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::merge(\App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::bySubject($c, ['payroll_line', 'payroll_run']), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::byProvenance($c, 'workforce_payroll:payroll')), // ADR-966.19 / 966.22 : payslip drafts and official payslips
                produce: fn (Company $c, ExtractSink $sink) => self::producePayroll($c, $sink)),
            new DatasetDefinition(key: 'workforce_payroll:dsn', scope: 'company', order: 410, format: 'csv', paths: ['workforce/payroll/dsn_declarations.csv', 'workforce/payroll/dsn/*'],
                columns: self::DSN_COLUMNS, sensitivity: 'confidential', permission: 'workforce.payroll_export', tables: ['workforce_dsn_declarations'], withFiles: true,
                sourceColumns: ['workforce_dsn_declarations' => ['id', 'payroll_run_id', 'declaration_type', 'period_month', 'status', 'payload_hash', 'file_path',
                    'validation_errors', 'generated_by', 'generated_at', 'exported_by', 'exported_at', 'submission_reference', 'submitted_by', 'submitted_at', 'gateway_driver',
                    'gateway_environment', 'gateway_status', 'gateway_error_code', 'gateway_error_message', 'technical_receipt_path', 'business_report_path', 'attempt_count',
                    'created_at', 'updated_at', 'supersedes_id', 'superseded_at']],
                // ADR-981 (lot E) — every declaration, replaced ones included, with its replacement link : schema 2 (two columns at the end)
                schemaVersion: 2,
                // P1c-3 bis (ADR-966.27) — files are archive paths of their copies ; validation errors never name a person
                columnTypes: ['declaration_id,run_id,attempt_count' => 'integer', 'supersedes_declaration_id' => 'integer?', 'superseded_at' => 'datetime_utc?', 'declaration_type,status' => 'code', 'period_month' => 'period', 'payload_hash' => 'sha256?',
                    'declaration_file,technical_receipt_file,business_report_file,submission_reference' => 'identifier?',
                    'declaration_file_status,technical_receipt_file_status,business_report_file_status,gateway_driver,gateway_environment,gateway_status,gateway_error_code' => 'code?',
                    'validation_errors' => 'json?', 'generated_by,exported_by,submitted_by,gateway_error_message' => 'text?',
                    'generated_at,exported_at,submitted_at,created_at,updated_at' => 'datetime_utc?'],
                references: ['run_id' => 'workforce/payroll/runs.csv#run_id', 'supersedes_declaration_id' => 'workforce/payroll/dsn_declarations.csv#declaration_id'],
                excludedColumns: ['workforce_dsn_declarations' => self::TENANT + ['payload_snapshot' => 'decided by workforce_payroll:dsn_snapshots',
                    'current_run_key' => 'technical uniqueness key of the current declaration (ADR-981), derived from run_id and superseded_at',
                    'gateway_metadata' => 'technical transport data (transmitted copy path, raw gateway answer)', 'last_polled_at' => 'technical polling schedule',
                    'next_poll_at' => 'technical polling schedule']],
                produce: fn (Company $c, ExtractSink $sink) => self::produceDsn($c, $sink)),
            // M-D.2 — what the organisation answered (late included) and what an operator established, with its proof
            new DatasetDefinition(key: 'workforce_payroll:dsn_returns', scope: 'company', order: 412, format: 'csv', paths: ['workforce/payroll/dsn_returns.csv', 'workforce/payroll/dsn_returns/*'],
                columns: self::DSN_RETURN_COLUMNS, sensitivity: 'confidential', permission: 'workforce.payroll_export', tables: ['workforce_dsn_gateway_returns'], withFiles: true,
                sourceColumns: ['workforce_dsn_gateway_returns' => ['id', 'dsn_declaration_id', 'kind', 'late', 'source', 'gateway_status', 'decision', 'reference', 'note',
                    'report_path', 'proof_path', 'proof_scanned_at', 'actor_id', 'received_at', 'created_at']],
                columnTypes: ['return_id,declaration_id' => 'integer', 'late' => 'boolean', 'kind,source' => 'code', 'gateway_status,decision,report_file_status,proof_file_status' => 'code?',
                    'reference,report_file,proof_file' => 'identifier?', 'note,actor' => 'text?', 'received_at' => 'datetime_utc', 'created_at' => 'datetime_utc?'],
                references: ['declaration_id' => 'workforce/payroll/dsn_declarations.csv#declaration_id'],
                excludedColumns: ['workforce_dsn_gateway_returns' => self::TENANT + ['proof_scan_engine' => 'technical antivirus data']],
                produce: fn (Company $c, ExtractSink $sink) => self::produceDsnReturns($c, $sink)),
            // P1c-6 (ADR-980) — the full context of each calculation : CONFIDENTIAL, for who reads pay AND calculations (the right
            // every calculation screen requires, routes /workforce/payroll/*/calculations : payroll_prepare)
            new DatasetDefinition(key: 'workforce_payroll:calculation_snapshots', scope: 'company', order: 405, format: 'csv', paths: ['workforce/payroll/calculation_snapshots.csv'],
                columns: ['line_id', 'calculation_snapshot'], sensitivity: 'confidential', permission: 'workforce.compensation_read&workforce.payroll_prepare',
                tables: ['workforce_payroll_calculations'], sourceColumns: ['workforce_payroll_calculations' => ['payroll_line_id', 'calculation_snapshot']],
                excludedColumns: ['workforce_payroll_calculations' => self::TENANT + array_fill_keys(self::CALCULATION_COLUMNS, 'decided by workforce_payroll:payroll (workforce/payroll/calculations.csv)')],
                columnTypes: ['line_id' => 'integer', 'calculation_snapshot' => 'json?'], references: ['line_id' => 'workforce/payroll/lines.csv#line_id'],
                produce: fn (Company $c, ExtractSink $sink) => self::produceCalculationSnapshots($c, $sink)),
            // P1c-6 (ADR-980) — the declared DSN without the employees' identity : CONFIDENTIAL, for who exports the DSN AND reads pay
            // (the API shows no pay detail without compensation_read, ADR-680 ; ADR-978)
            new DatasetDefinition(key: 'workforce_payroll:dsn_snapshots', scope: 'company', order: 415, format: 'csv', paths: ['workforce/payroll/dsn_snapshots.csv'],
                columns: ['declaration_id', 'payload_snapshot'], sensitivity: 'confidential', permission: 'workforce.payroll_export&workforce.compensation_read',
                tables: ['workforce_dsn_declarations'], sourceColumns: ['workforce_dsn_declarations' => ['id', 'payload_snapshot']],
                excludedColumns: ['workforce_dsn_declarations' => self::TENANT + array_fill_keys(self::DSN_SOURCE_COLUMNS, 'decided by workforce_payroll:dsn (workforce/payroll/dsn_declarations.csv)')],
                columnTypes: ['declaration_id' => 'integer', 'payload_snapshot' => 'json?'], references: ['declaration_id' => 'workforce/payroll/dsn_declarations.csv#declaration_id'],
                produce: fn (Company $c, ExtractSink $sink) => self::produceDsnSnapshots($c, $sink)),
            ...TaxProfilesExtract::datasets(),
        ];
    }

    /** @return array{0: callable, 1: callable, 2: callable} employee number, member name, payroll line of a calculation */
    private static function resolvers(int $id): array
    {
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);

        // P1c-3 ter : the line of each calculation, read ONCE for the company (was one query per year-to-date row) — loaded
        // on first use only, tenant-scoped : a calculation of another company never resolves
        $lines = null;
        $line = function ($v) use (&$lines, $id) {
            $lines ??= DB::table('workforce_payroll_calculations')->where('company_id', $id)->pluck('payroll_line_id', 'id')->all();

            return $lines[$v] ?? '';
        };

        return [fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? '', $line];
    }

    private static function producePayroll(Company $company, ExtractSink $sink): void
    {
        [$employee, $user, $line] = self::resolvers($company->id);
        $json = new JsonProjection;
        foreach (self::projections($json, $employee, $user, $line) as $file => $x) {
            $sink->csv("workforce/payroll/$file.csv", "payroll_$file", $x->columns(), $x->rows($company->id));
        }
        $scalars = DB::table('company_payroll_rule_overrides')->where('company_id', $company->id)->pluck('value')
            ->filter(fn ($v) => ! is_array(json_decode((string) $v, true)) && json_decode((string) $v, true) !== null)->count();
        if ($scalars) {
            $sink->exclude(':count payroll rule override value(s) that are not a rule object', 'unclassified scalar — never exported until classified', 'payroll_override_scalars', ['count' => $scalars]);
        }
        $json->declareDropped($sink);
    }

    private static function produceCalculationSnapshots(Company $company, ExtractSink $sink): void
    {
        [, $user] = self::resolvers($company->id);
        $json = new JsonProjection;
        $sink->csv('workforce/payroll/calculation_snapshots.csv', 'payroll_calculation_snapshots', ['line_id', 'calculation_snapshot'], (function () use ($company, $json, $user) {
            foreach (DB::table('workforce_payroll_calculations')->where('company_id', $company->id)->orderBy('payroll_line_id')->orderBy('id')->cursor(['payroll_line_id', 'calculation_snapshot']) as $r) {
                yield ['line_id' => $r->payroll_line_id, 'calculation_snapshot' => $json->keep($r->calculation_snapshot, self::calculationSnapshot(), 'payroll_calculations.calculation_snapshot',
                    self::CALCULATION_SNAPSHOT_EXCLUDED, ['company_override.rules_applied.*.approved_by' => $user])];
            }
        })());
        $json->declareDropped($sink);
    }

    private static function produceDsnSnapshots(Company $company, ExtractSink $sink): void
    {
        [$employee] = self::resolvers($company->id);
        $json = new JsonProjection;
        $sink->csv('workforce/payroll/dsn_snapshots.csv', 'payroll_dsn_snapshots', ['declaration_id', 'payload_snapshot'], (function () use ($company, $json, $employee) {
            foreach (DB::table('workforce_dsn_declarations')->where('company_id', $company->id)->orderBy('period_month')->orderBy('id')->cursor(['id', 'payload_snapshot']) as $d) {
                yield ['declaration_id' => $d->id, 'payload_snapshot' => $json->keep($d->payload_snapshot, self::DSN_SNAPSHOT, 'dsn_declarations.payload_snapshot',
                    self::DSN_SNAPSHOT_EXCLUDED, ['employees.*.employee_id' => ['employee', $employee]])];
            }
        })());
        $json->declareDropped($sink);
    }

    private static function produceDsn(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        [, $user] = self::resolvers($id);
        $json = new JsonProjection;
        $files = new FileInclusion($sink, $id, self::DSN_CONVENTIONS);
        $file = function (?string $path, string $target) use ($files): array {
            if (! $path) {
                return ['', ''];
            }
            $state = $files->include($path, null, $target);

            return [$state === FileInclusion::INCLUDED ? $target : '', $state];
        };
        $sink->csv('workforce/payroll/dsn_declarations.csv', 'payroll_dsn_declarations', self::DSN_COLUMNS, (function () use ($id, $user, $json, $file) {
            foreach (DB::table('workforce_dsn_declarations')->where('company_id', $id)->orderBy('period_month')->orderBy('id')->cursor() as $d) {
                $dir = "workforce/payroll/dsn/{$d->id}/";
                [$decl, $declState] = $file($d->file_path, $dir.'declaration_'.basename((string) $d->file_path));
                [$tech, $techState] = $file($d->technical_receipt_path, $dir.'technical_receipt_'.basename((string) $d->technical_receipt_path));
                [$report, $reportState] = $file($d->business_report_path, $dir.'business_report_'.basename((string) $d->business_report_path));
                yield ['declaration_id' => $d->id, 'run_id' => $d->payroll_run_id, 'declaration_type' => $d->declaration_type, 'period_month' => $d->period_month,
                    'status' => $d->status, 'payload_hash' => $d->payload_hash, 'declaration_file' => $decl, 'declaration_file_status' => $declState,
                    'validation_errors' => $json->keep($d->validation_errors, ['*.severity', '*.category', '*.rubrique', '*.field', '*.payroll_line_id'], 'dsn_declarations.validation_errors', ['*.employee_id', '*.message']),
                    'generated_by' => $user($d->generated_by), 'generated_at' => $d->generated_at, 'exported_by' => $user($d->exported_by), 'exported_at' => $d->exported_at,
                    'submission_reference' => $d->submission_reference, 'submitted_by' => $user($d->submitted_by), 'submitted_at' => $d->submitted_at,
                    'gateway_driver' => $d->gateway_driver, 'gateway_environment' => $d->gateway_environment, 'gateway_status' => $d->gateway_status,
                    'gateway_error_code' => $d->gateway_error_code, 'gateway_error_message' => $d->gateway_error_message,
                    'technical_receipt_file' => $tech, 'technical_receipt_file_status' => $techState, 'business_report_file' => $report, 'business_report_file_status' => $reportState,
                    'attempt_count' => $d->attempt_count, 'created_at' => $d->created_at, 'updated_at' => $d->updated_at,
                    'supersedes_declaration_id' => $d->supersedes_id, 'superseded_at' => $d->superseded_at];
            }
        })());
        $files->declare('dsn', 'DSN file', 'workforce/payroll/dsn_declarations.csv');
        $json->declareDropped($sink);
    }

    private static function produceDsnReturns(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        [, $user] = self::resolvers($id);
        $files = new FileInclusion($sink, $id, [...self::DSN_CONVENTIONS, 'workforce/dsn/resolutions/{company}/']);
        $file = function (?string $path, string $target) use ($files): array {
            if (! $path) {
                return ['', ''];
            }
            $state = $files->include($path, null, $target);

            return [$state === FileInclusion::INCLUDED ? $target : '', $state];
        };
        $sink->csv('workforce/payroll/dsn_returns.csv', 'payroll_dsn_returns', self::DSN_RETURN_COLUMNS, (function () use ($id, $user, $file, $files) {
            foreach (DB::table('workforce_dsn_gateway_returns')->where('company_id', $id)->orderBy('id')->cursor() as $r) {
                $dir = "workforce/payroll/dsn_returns/{$r->id}/";
                [$report, $reportState] = $file($r->report_path, $dir.'report_'.basename((string) $r->report_path));
                // M-D.2 : a proof without antivirus verdict is never delivered (counted as withheld by policy)
                [$proof, $proofState] = $r->proof_path && ! $r->proof_scanned_at ? ['', $files->withhold(FileInclusion::POLICY)]
                    : $file($r->proof_path, $dir.'proof_'.basename((string) $r->proof_path));
                yield ['return_id' => $r->id, 'declaration_id' => $r->dsn_declaration_id, 'kind' => $r->kind, 'late' => $r->late ? 'yes' : 'no', 'source' => $r->source, // M-D.2 : the archive's boolean
                    'gateway_status' => $r->gateway_status, 'decision' => $r->decision, 'reference' => $r->reference, 'note' => $r->note,
                    'report_file' => $report, 'report_file_status' => $reportState, 'proof_file' => $proof, 'proof_file_status' => $proofState,
                    'actor' => $user($r->actor_id), 'received_at' => $r->received_at, 'created_at' => $r->created_at];
            }
        })());
        $files->declare('dsn_return', 'DSN answer or resolution proof', 'workforce/payroll/dsn_returns.csv');
    }

    /**
     * An override only targets a contribution or a benefit rule (PayrollRuleResolver) : its value is a rule object, projected
     * by the classified keys of those rules. A scalar value is NOT exported (no classification says what it is) : it is
     * counted and declared (ADR-966.11, review of ADR-966.9).
     */
    public const OVERRIDE_VALUE = ['code', 'label', 'category', 'base_type', 'employee_rate_bps', 'employer_rate_bps', 'bulletin_group', 'amount', 'amount_cents',
        'taxable', 'is_cash', 'frequency'];

    // ── P1c-6 (ADR-980) — the snapshots, key by key ─────────────────────────────────────────────────────────────────

    /** runs.exported_snapshot — what the export transmitted (ExportPayrollUseCase), its three historical shapes */
    public const EXPORTED_SNAPSHOT = ['format', 'exported_at', 'employee_count', 'total_gross_cents',
        'lines.*.employee_id', 'lines.*.gross_basis_cents', 'lines.*.amount_status', 'lines.*.hours_not_valued_minutes',
        'exit_settlement.*.employee_id', 'exit_settlement.*.key', 'exit_settlement.*.gross_cents', 'exit_settlement.*.validated_at', 'exit_settlement.*.rule', 'exit_settlement.*.amount_type',
        'population.counts', 'population.excluded.*.employee_id', 'population.excluded.*.reason', 'population.excluded.*.evidence.approved_by', 'population.excluded.*.evidence.approved_at'];

    /** technical item id ; the leave requests (a dataset with its own rights) ; the validator's free-text reference (its source, the run's metadata, is not exported) */
    public const EXPORTED_SNAPSHOT_EXCLUDED = ['exit_settlement.*.item_id', 'population.excluded.*.evidence.leave_request_ids', 'population.excluded.*.evidence.reference'];

    /** runs.policy_snapshot — the rules in force at the computation (policy-snapshot-v1, its only shape) ; « policies » is the classified business map (same as the time policy snapshots) */
    public const POLICY_SNAPSHOT = ['snapshot_version', 'captured_at', 'resolver_version', 'workforce_policies.domain', 'workforce_policies.snapshot_at', 'workforce_policies.policies',
        'compute_metadata.employee_count_at_compute', 'compute_metadata.lines_created', 'compute_metadata.anomalies_at_run_level', 'compute_metadata.formula_version'];

    /** lines.compensation_snapshot — the pay basis the line was computed from (two shapes : convention / population_profile since C2.1) */
    public const COMPENSATION_SNAPSHOT = ['compensation_type', 'base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents', 'effective_hourly_rate_cents', 'overtime_rate_bps',
        'overtime_rate_status', 'currency', 'pay_frequency', 'effective_from', 'contract_type', 'work_model_key', 'weekly_hours',
        'convention.origin', 'population_profile.staff_group', 'population_profile.driving_job', 'population_profile.night_work', 'population_profile.sub_sector',
        'population_profile.territory', 'population_profile.work_model', 'population_profile.time_basis'];

    /** technical ids (plan, contract, catalogue, establishment, pending rule) ; free texts delivered by their source (contract, establishment) */
    public const COMPENSATION_SNAPSHOT_EXCLUDED = ['compensation_plan_id', 'contract_id', 'convention.id', 'convention.establishment_id', 'convention.pending_id',
        'convention.reason', 'convention.activity', 'population_profile.category'];

    /** lines.timesheet_snapshot — the locked timesheets the line read (period ids : the line's own reference to time details) */
    public const TIMESHEET_SNAPSHOT = ['timesheet_period_id', 'timesheet_period_ids', 'period_start', 'period_end', 'status', 'total_worked_minutes', 'total_break_minutes',
        'total_overtime_minutes', 'total_planned_minutes', 'total_leave_days_hundredths', 'counting', 'total_worked_days', 'anomaly_count', 'locked_at', 'locked_by'];

    /** lines.export_payload — the line as transmitted (formula_version payroll-prep-v1) */
    public const EXPORT_PAYLOAD = ['employee_id', 'period_start', 'period_end', 'worked_minutes', 'break_minutes', 'total_overtime_minutes', 'leave_days_hundredths',
        'paid_leave_days_hundredths', 'unpaid_leave_days_hundredths', 'base_salary_cents', 'gross_basis_cents', 'currency', 'formula_version', 'amount_status',
        'hours_not_valued_minutes', 'hours_decision', 'partial_export.ref', 'partial_export.at', 'partial_export.gross_basis_cents', 'partial_export.changed_since'];

    /** the employee number duplicates the employee reference */
    public const EXPORT_PAYLOAD_EXCLUDED = ['employee_number'];

    /** a rule object (convention or override value, discarded candidate) : the classified keys of a contribution / benefit rule */
    private static function ruleValue(string $at): array
    {
        return array_map(fn ($k) => "$at.$k", self::OVERRIDE_VALUE);
    }

    /** calculations.calculation_snapshot — the full context of one calculation (calc-snapshot-v3, rule payroll-calc-v1/v2, resolver payroll-resolver-v2) */
    public static function calculationSnapshot(): array
    {
        $cc = 'convention_collective';

        return ['snapshot_version', 'calculated_at', 'rule_version', 'resolver_version', 'disclaimer',
            'input.gross_total_cents', 'input.plafond_ss_monthly_cents', 'input.overtime_25_cents', 'input.overtime_50_cents', 'input.overtime_daily_cents',
            'input.overtime_25_hours', 'input.overtime_50_hours', 'input.overtime_daily_hours', 'input.base_hours', 'input.total_hours', 'input.overtime_cents', 'input.base_salary_cents',
            'rules_applied.*.code', 'rules_applied.*.rule_key', 'rules_applied.*.base_type', 'rules_applied.*.employee_rate_bps', 'rules_applied.*.employer_rate_bps',
            'rules_applied.*.source_level', 'rules_applied.*.source_ref', 'rules_applied.*.resolution_chain',
            'result.contributions_employee_cents', 'result.contributions_employer_cents', 'result.taxable_income_cents', 'result.tax_cents', 'result.net_before_tax_cents',
            'result.net_payable_cents', 'result.total_cost_employer_cents',
            "$cc.idcc", "$cc.name", "$cc.brochure_number", "$cc.rules_applied_count", "$cc.override_modes_used",
            "$cc.rules_applied.*.rule_key", "$cc.rules_applied.*.rule_type", "$cc.rules_applied.*.override_mode", "$cc.rules_applied.*.effective_from",
            "$cc.rules_applied.*.effective_until", "$cc.rules_applied.*.source", ...self::ruleValue("$cc.rules_applied.*.value"),
            "$cc.rules_discarded.*.rule_key", "$cc.rules_discarded.*.reason", "$cc.rules_discarded.*.review_status", "$cc.rules_discarded.*.population",
            "$cc.rules_discarded.*.pending.effective_from", "$cc.rules_discarded.*.pending.review_status", "$cc.rules_discarded.*.pending.reference",
            ...self::ruleValue("$cc.rules_discarded.*.pending.value"),
            "$cc.rules_discarded.*.candidates.*.population", "$cc.rules_discarded.*.candidates.*.population_key", "$cc.rules_discarded.*.candidates.*.annex",
            "$cc.rules_discarded.*.candidates.*.effective_from", "$cc.rules_discarded.*.candidates.*.review_status", "$cc.rules_discarded.*.candidates.*.reference",
            "$cc.rules_discarded.*.candidates.*.specificity", "$cc.rules_discarded.*.candidates.*.verdict",
            "$cc.rules_discarded.*.candidates.*.reasons.*.dimension", "$cc.rules_discarded.*.candidates.*.reasons.*.expected",
            ...self::ruleValue("$cc.rules_discarded.*.candidates.*.value"),
            'company_override.rules_applied_count', 'company_override.rules_applied.*.rule_key', 'company_override.rules_applied.*.rule_type',
            'company_override.rules_applied.*.override_mode', 'company_override.rules_applied.*.effective_from', 'company_override.rules_applied.*.effective_until',
            'company_override.rules_applied.*.approved_by', ...self::ruleValue('company_override.rules_applied.*.value'),
            'regularization.regularization_method', 'regularization.prior_cumuls.months_included', 'regularization.prior_cumuls.ytd_gross_total_cents',
            'regularization.prior_cumuls.ytd_contributions_employee_cents', 'regularization.prior_cumuls.ytd_contributions_employer_cents', 'regularization.prior_cumuls.ytd_tax_cents',
            'regularization.current_month.gross_total_cents', 'regularization.current_month.contributions_employee_cents', 'regularization.current_month.contributions_employer_cents',
            'regularization.current_month.tax_cents', 'references_used', 'references_not_validated'];
    }

    /**
     * technical ids (catalogue, platform rules, company) ; the employee's own value in a population check (it may be the
     * contract's free-text category) ; the override's justification and source (delivered by rule_overrides.csv, with its own
     * rights) ; copies of the calculation's own columns (net_social_cents, relief_lines, blocking_anomalies : calculations.csv)
     */
    public const CALCULATION_SNAPSHOT_EXCLUDED = ['convention_collective.id', 'convention_collective.rules_discarded.*.pending.rule_id',
        'convention_collective.rules_discarded.*.candidates.*.rule_id', 'convention_collective.rules_discarded.*.candidates.*.reasons.*.employee',
        'company_override.company_id', 'company_override.rules_applied.*.source', 'company_override.rules_applied.*.justification',
        'net_social_cents', 'relief_summary', 'blocking_anomalies'];

    /** dsn_declarations.payload_snapshot — the declared DSN (DsnPayload::toArray), WITHOUT employees[].identity */
    public const DSN_SNAPSHOT = ['declaration_type', 'nature', 'period_start', 'period_end', 'fraction', 'payroll_run_id', 'created_at', 'employees_count',
        'company.name', 'company.siret', 'company.naf_code',
        'employees.*.employee_id', 'employees.*.payroll_line_id',
        'employees.*.contract.start_date', 'employees.*.contract.status_code', 'employees.*.contract.nature_code', 'employees.*.contract.contract_number',
        'employees.*.contract.company_weekly_hours_hundredths', 'employees.*.contract.contract_weekly_hours_hundredths', 'employees.*.contract.idcc',
        'employees.*.payment.payment_date', 'employees.*.payment.net_taxable_cents', 'employees.*.payment.net_payable_cents', 'employees.*.payment.tax_rate_bps',
        'employees.*.payment.tax_rate_type', 'employees.*.payment.tax_cents',
        'employees.*.remuneration_lines.*.period_start', 'employees.*.remuneration_lines.*.period_end', 'employees.*.remuneration_lines.*.type_code',
        'employees.*.remuneration_lines.*.hours', 'employees.*.remuneration_lines.*.amount_cents',
        'employees.*.csg_crds_lines.*.base_code', 'employees.*.csg_crds_lines.*.period_start', 'employees.*.csg_crds_lines.*.period_end', 'employees.*.csg_crds_lines.*.amount_cents',
        'employees.*.contribution_lines.*.code', 'employees.*.contribution_lines.*.base_cents', 'employees.*.contribution_lines.*.employee_cents', 'employees.*.contribution_lines.*.employer_cents',
        'ctp_aggregates.*.ctp_code', 'ctp_aggregates.*.ctp_label', 'ctp_aggregates.*.base_cents', 'ctp_aggregates.*.employee_cents', 'ctp_aggregates.*.employer_cents',
        'ctp_aggregates.*.employee_count'];

    /** NIR, surname, first name : never duplicated in the archive (the official file is its own export) ; the company is the archive itself */
    public const DSN_SNAPSHOT_EXCLUDED = ['employees.*.identity', 'company.company_id'];

    /** an export format not (or no longer) produced is said « other », never mapped onto a known one ; the source is not rewritten */
    private static function knownFormat(?string $json): ?string
    {
        $data = $json === null ? null : json_decode($json, true);
        if (is_array($data) && array_key_exists('format', $data) && ! in_array($data['format'], \App\Core\Workforce\PayrollRun::EXPORT_FORMATS, true)) {
            $data['format'] = 'other';

            return json_encode($data);
        }

        return $json;
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user, ?callable $line = null): array
    {
        $keep = fn (string $label, array $keys) => fn ($v) => $json->keep($v, $keys, $label);
        $months = array_map('strval', range(1, 12));

        return [
            'runs' => new TableProjection('workforce_payroll_runs', ['run_id' => 'id', 'period_start' => 'period_start', 'period_end' => 'period_end',
                'pay_frequency_scope' => 'pay_frequency_scope', 'status' => 'status', 'currency' => 'currency', 'total_gross_cents' => 'total_gross_cents',
                'total_worked_minutes' => 'total_worked_minutes', 'total_overtime_minutes' => 'total_overtime_minutes', 'total_leave_days_hundredths' => 'total_leave_days_hundredths',
                'employee_count' => 'employee_count', 'anomalies' => ['anomalies', $keep('payroll_runs.anomalies', ['*.type', '*.severity', '*.employee_name', '*.message', '*.work_model',
                    '*.pending.*.from', '*.pending.*.to', '*.pending.*.status', '*.uncovered.*.from', '*.uncovered.*.to'])], 'anomaly_count' => 'anomaly_count',
                'computed_by' => ['computed_by', $user], 'computed_at' => 'computed_at', 'validated_by' => ['validated_by', $user], 'validated_at' => 'validated_at',
                'validation_note' => 'validation_note', 'exported_by' => ['exported_by', $user], 'exported_at' => 'exported_at', 'export_format' => 'export_format',
                'metadata' => ['metadata', $keep('payroll_runs.metadata', [])],
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
                'exported_snapshot' => ['exported_snapshot', fn ($v) => $json->keep(self::knownFormat($v), self::EXPORTED_SNAPSHOT, 'payroll_runs.exported_snapshot', self::EXPORTED_SNAPSHOT_EXCLUDED,
                    ['lines.*.employee_id' => ['employee', $employee], 'exit_settlement.*.employee_id' => ['employee', $employee],
                        'population.excluded.*.employee_id' => ['employee', $employee], 'population.excluded.*.evidence.approved_by' => $user])],
                'policy_snapshot' => ['policy_snapshot', fn ($v) => $json->keep($v, self::POLICY_SNAPSHOT, 'payroll_runs.policy_snapshot', ['workforce_policies.company_id'])]], ['period_start', 'id']),
            'lines' => new TableProjection('workforce_payroll_lines', ['line_id' => 'id', 'run_id' => 'payroll_run_id', 'employee' => ['employee_id', $employee],
                'timesheet_period_id' => 'timesheet_period_id', 'worked_minutes' => 'worked_minutes', 'break_minutes' => 'break_minutes', 'daily_overtime_minutes' => 'daily_overtime_minutes',
                'weekly_overtime_minutes' => 'weekly_overtime_minutes', 'total_overtime_minutes' => 'total_overtime_minutes', 'planned_minutes' => 'planned_minutes',
                'leave_days_hundredths' => 'leave_days_hundredths', 'paid_leave_days_hundredths' => 'paid_leave_days_hundredths',
                'unpaid_leave_days_hundredths' => 'unpaid_leave_days_hundredths', 'leave_minutes' => 'leave_minutes', 'base_salary_cents' => 'base_salary_cents',
                'overtime_rate_bps' => 'overtime_rate_bps', 'gross_basis_cents' => 'gross_basis_cents',
                'gross_breakdown' => ['gross_breakdown', $keep('payroll_lines.gross_breakdown', ['base', 'overtime'])],
                'anomalies' => ['anomalies', $keep('payroll_lines.anomalies', ['*.type', '*.severity', '*.message'])],
                'metadata' => ['metadata', $keep('payroll_lines.metadata', [])],
                'created_at' => 'created_at', 'updated_at' => 'updated_at',
                'compensation_snapshot' => ['compensation_snapshot', fn ($v) => $json->keep($v, self::COMPENSATION_SNAPSHOT, 'payroll_lines.compensation_snapshot', self::COMPENSATION_SNAPSHOT_EXCLUDED)],
                'timesheet_snapshot' => ['timesheet_snapshot', fn ($v) => $json->keep($v, self::TIMESHEET_SNAPSHOT, 'payroll_lines.timesheet_snapshot', [], ['locked_by' => $user])],
                'export_payload' => ['export_payload', fn ($v) => $json->keep($v, self::EXPORT_PAYLOAD, 'payroll_lines.export_payload', self::EXPORT_PAYLOAD_EXCLUDED, ['employee_id' => ['employee', $employee]])]], ['payroll_run_id', 'id']),
            'calculations' => new TableProjection('workforce_payroll_calculations', ['line_id' => 'payroll_line_id', 'rule_version' => 'rule_version',
                'plafond_ss_monthly_cents' => 'plafond_ss_monthly_cents', 'gross_total_cents' => 'gross_total_cents', 'contributions_employee_cents' => 'contributions_employee_cents',
                'contributions_employer_cents' => 'contributions_employer_cents', 'total_cost_employer_cents' => 'total_cost_employer_cents',
                'taxable_income_cents' => 'taxable_income_cents', 'tax_cents' => 'tax_cents', 'net_before_tax_cents' => 'net_before_tax_cents',
                'net_payable_cents' => 'net_payable_cents', 'benefits_cents' => 'benefits_cents', 'deductions_cents' => 'deductions_cents', 'net_social_cents' => 'net_social_cents',
                'contribution_lines' => ['contribution_lines', $keep('payroll_calculations.contribution_lines', self::CONTRIBUTIONS)],
                'tax_breakdown' => ['tax_breakdown', $keep('payroll_calculations.tax_breakdown', ['taxable_income_cents', 'tax_rate_bps', 'tax_cents'])],
                'benefit_lines' => ['benefit_lines', $keep('payroll_calculations.benefit_lines', ['taxable_benefits_cents', 'non_cash_benefits_cents', 'cash_benefits_cents',
                    'lines.*.code', 'lines.*.label', 'lines.*.amount_cents', 'lines.*.taxable', 'lines.*.is_cash'])],
                'deduction_lines' => ['deduction_lines', $keep('payroll_calculations.deduction_lines', ['total_cents', 'lines.*.code', 'lines.*.label', 'lines.*.amount_cents'])],
                'relief_lines' => ['relief_lines', $keep('payroll_calculations.relief_lines', ['total_employer_relief_cents', 'status', 'not_computable',
                    'lines.*.code', 'lines.*.label', 'lines.*.employer_relief_cents'])],
                'blocking_anomalies' => ['blocking_anomalies', $keep('payroll_calculations.blocking_anomalies', ['*.type', '*.code', '*.message', '*.severity'])],
                'status' => 'status', 'calculated_at' => 'calculated_at', 'calculated_by' => ['calculated_by', $user], 'created_at' => 'created_at', 'updated_at' => 'updated_at'],
                ['payroll_line_id', 'id']),
            'year_to_date' => new TableProjection('workforce_payroll_ytd_snapshots', ['employee' => ['employee_id', $employee], 'fiscal_year' => 'fiscal_year',
                'period_month' => 'period_month', 'calculation_line_id' => ['payroll_calculation_id', $line ?? fn () => ''],
                'ytd_gross_total_cents' => 'ytd_gross_total_cents', 'ytd_gross_basis_cents' => 'ytd_gross_basis_cents', 'ytd_contributions_employee_cents' => 'ytd_contributions_employee_cents',
                'ytd_contributions_employer_cents' => 'ytd_contributions_employer_cents', 'ytd_total_cost_employer_cents' => 'ytd_total_cost_employer_cents',
                'ytd_plafond_ss_cents' => 'ytd_plafond_ss_cents', 'ytd_base_plafonnee_cents' => 'ytd_base_plafonnee_cents', 'ytd_base_tranche2_cents' => 'ytd_base_tranche2_cents',
                'ytd_taxable_income_cents' => 'ytd_taxable_income_cents', 'ytd_tax_cents' => 'ytd_tax_cents', 'ytd_net_before_tax_cents' => 'ytd_net_before_tax_cents',
                'ytd_net_payable_cents' => 'ytd_net_payable_cents', 'ytd_benefits_cents' => 'ytd_benefits_cents', 'ytd_deductions_cents' => 'ytd_deductions_cents',
                'ytd_contribution_lines' => ['ytd_contribution_lines', $keep('payroll_ytd.ytd_contribution_lines', ['*.code', '*.label', '*.category', '*.bulletin_group',
                    '*.ytd_employee_cents', '*.ytd_employer_cents'])],
                'snapshot_version' => 'snapshot_version', 'calc_rule_version' => 'calc_rule_version', 'resolver_version' => 'resolver_version',
                'months_included' => ['months_included', $keep('payroll_ytd.months_included', ['*'])],
                'rule_versions_used' => ['rule_versions_used', $keep('payroll_ytd.rule_versions_used', $months)],
                'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['fiscal_year', 'period_month', 'employee_id']),
            'rule_overrides' => new TableProjection('company_payroll_rule_overrides', ['override_id' => 'id', 'domain' => 'domain', 'rule_type' => 'rule_type', 'rule_key' => 'rule_key',
                'value' => ['value', fn ($v) => $json->keep($v, self::OVERRIDE_VALUE, 'payroll_rule_overrides.value')], 'effective_from' => 'effective_from', 'effective_until' => 'effective_until',
                'override_mode' => 'override_mode', 'approved_by' => ['approved_by', $user], 'justification' => 'justification', 'source' => 'source', 'reference' => 'reference',
                'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['domain', 'rule_key', 'effective_from']),
        ];
    }
}
