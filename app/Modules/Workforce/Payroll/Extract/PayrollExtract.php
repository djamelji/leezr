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
 * Not exported (pending the owner's policy, counted) : the full calculation / policy / export / declaration snapshots —
 * copies of the whole rule context with technical ids.
 */
final class PayrollExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    // P1c-4 (ADR-966.30) — the full snapshots are the traceability of historical calculations : P1c-6 classifies them key by key
    // (the amounts, details by classified keys and references they produced are already exported ; nothing is recomputed)
    private const SNAPSHOT = 'P1c-6 : full snapshot of the calculation context (rules and their versions, inputs, technical ids) — traceability of historical calculations, classified key by key in P1c-6';

    private const CONTRIBUTIONS = ['lines.*.code', 'lines.*.label', 'lines.*.category', 'lines.*.base_type', 'lines.*.base_cents', 'lines.*.employee_rate_bps',
        'lines.*.employer_rate_bps', 'lines.*.employee_cents', 'lines.*.employer_cents', 'lines.*.bulletin_group', 'total_employee_cents', 'total_employer_cents', 'csg_non_deductible_cents'];

    private const DSN_COLUMNS = ['declaration_id', 'run_id', 'declaration_type', 'period_month', 'status', 'payload_hash', 'declaration_file', 'declaration_file_status',
        'validation_errors', 'generated_by', 'generated_at', 'exported_by', 'exported_at', 'submission_reference', 'submitted_by', 'submitted_at', 'gateway_driver',
        'gateway_environment', 'gateway_status', 'gateway_error_code', 'gateway_error_message', 'technical_receipt_file', 'technical_receipt_file_status',
        'business_report_file', 'business_report_file_status', 'attempt_count', 'created_at', 'updated_at'];

    private const DSN_CONVENTIONS = ['workforce/dsn/{company}/', 'workforce/dsn/returns/{company}/', 'workforce/dsn/transmitted/{company}/'];

    public function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '', fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));
        $excluded = [
            'workforce_payroll_runs' => self::TENANT + ['exported_snapshot' => self::SNAPSHOT, 'policy_snapshot' => self::SNAPSHOT,
                'idempotency_key' => 'technical (retry key)', 'export_path' => 'technical : storage path (unused)'],
            'workforce_payroll_lines' => self::TENANT + ['compensation_snapshot' => self::SNAPSHOT, 'timesheet_snapshot' => self::SNAPSHOT, 'export_payload' => self::SNAPSHOT],
            'workforce_payroll_calculations' => self::TENANT + ['calculation_snapshot' => self::SNAPSHOT, 'id' => 'technical id'],
            'workforce_payroll_ytd_snapshots' => self::TENANT + ['id' => 'technical id'],
            'company_payroll_rule_overrides' => self::TENANT,
        ];

        return [
            new DatasetDefinition(key: 'workforce_payroll:payroll', scope: 'company', order: 400, format: 'csv', paths: array_map(fn ($f) => "workforce/payroll/$f.csv", array_keys($p)),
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
                    'created_at', 'updated_at']],
                // P1c-3 bis (ADR-966.27) — files are archive paths of their copies ; validation errors never name a person
                columnTypes: ['declaration_id,run_id,attempt_count' => 'integer', 'declaration_type,status' => 'code', 'period_month' => 'period', 'payload_hash' => 'sha256?',
                    'declaration_file,technical_receipt_file,business_report_file,submission_reference' => 'identifier?',
                    'declaration_file_status,technical_receipt_file_status,business_report_file_status,gateway_driver,gateway_environment,gateway_status,gateway_error_code' => 'code?',
                    'validation_errors' => 'json?', 'generated_by,exported_by,submitted_by,gateway_error_message' => 'text?',
                    'generated_at,exported_at,submitted_at,created_at,updated_at' => 'datetime_utc?'],
                references: ['run_id' => 'workforce/payroll/runs.csv#run_id'],
                excludedColumns: ['workforce_dsn_declarations' => self::TENANT + ['payload_snapshot' => self::SNAPSHOT,
                    'gateway_metadata' => 'technical transport data (transmitted copy path, raw gateway answer)', 'last_polled_at' => 'technical polling schedule',
                    'next_poll_at' => 'technical polling schedule']],
                produce: fn (Company $c, ExtractSink $sink) => self::produceDsn($c, $sink)),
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
                    'attempt_count' => $d->attempt_count, 'created_at' => $d->created_at, 'updated_at' => $d->updated_at];
            }
        })());
        $files->declare('dsn', 'DSN file', 'workforce/payroll/dsn_declarations.csv');
        $json->declareDropped($sink);
    }

    /**
     * An override only targets a contribution or a benefit rule (PayrollRuleResolver) : its value is a rule object, projected
     * by the classified keys of those rules. A scalar value is NOT exported (no classification says what it is) : it is
     * counted and declared (ADR-966.11, review of ADR-966.9).
     */
    public const OVERRIDE_VALUE = ['code', 'label', 'category', 'base_type', 'employee_rate_bps', 'employer_rate_bps', 'bulletin_group', 'amount', 'amount_cents',
        'taxable', 'is_cash', 'frequency'];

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
                'metadata' => ['metadata', $keep('payroll_runs.metadata', [])], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['period_start', 'id']),
            'lines' => new TableProjection('workforce_payroll_lines', ['line_id' => 'id', 'run_id' => 'payroll_run_id', 'employee' => ['employee_id', $employee],
                'timesheet_period_id' => 'timesheet_period_id', 'worked_minutes' => 'worked_minutes', 'break_minutes' => 'break_minutes', 'daily_overtime_minutes' => 'daily_overtime_minutes',
                'weekly_overtime_minutes' => 'weekly_overtime_minutes', 'total_overtime_minutes' => 'total_overtime_minutes', 'planned_minutes' => 'planned_minutes',
                'leave_days_hundredths' => 'leave_days_hundredths', 'paid_leave_days_hundredths' => 'paid_leave_days_hundredths',
                'unpaid_leave_days_hundredths' => 'unpaid_leave_days_hundredths', 'leave_minutes' => 'leave_minutes', 'base_salary_cents' => 'base_salary_cents',
                'overtime_rate_bps' => 'overtime_rate_bps', 'gross_basis_cents' => 'gross_basis_cents',
                'gross_breakdown' => ['gross_breakdown', $keep('payroll_lines.gross_breakdown', ['base', 'overtime'])],
                'anomalies' => ['anomalies', $keep('payroll_lines.anomalies', ['*.type', '*.severity', '*.message'])],
                'metadata' => ['metadata', $keep('payroll_lines.metadata', [])], 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['payroll_run_id', 'id']),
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
