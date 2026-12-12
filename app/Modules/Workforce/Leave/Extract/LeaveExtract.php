<?php

namespace App\Modules\Workforce\Leave\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use App\Core\Workforce\Services\LeaveLedger;
use Illuminate\Support\Facades\DB;

/**
 * P1b-1 (ADR-966) — leave data of the company archive : absence types, the ledger (source of every balance), balances
 * RESTITUTED from the ledger (never the cache), accrual regularisation decisions, and the full request history.
 * Quantities are stored in hundredths : exported as decimals (2 places) in the type's counting unit.
 * References stay inside the archive : employee_number, type code, request_id. Never another company's rows.
 */
final class LeaveExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const TYPE_COLUMNS = ['code', 'name', 'category', 'description', 'counting_unit', 'accrual_mode', 'annual_entitlement', 'max_balance', 'carry_over',
        'carry_over_deadline_month', 'requires_approval', 'is_paid', 'is_system', 'enabled', 'archived_at', 'market_key', 'template_key', 'sort_order', 'durations',
        'justification_policy', 'justification_delay_hours', 'min_notice_days', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect', 'metadata', 'created_at', 'updated_at'];

    private const LEDGER_COLUMNS = ['entry_id', 'employee_number', 'leave_type', 'entry_type', 'period_key', 'credit', 'debit', 'balance_after', 'reference_type', 'reference_id',
        'correlation_id', 'description', 'actor_type', 'actor', 'recorded_at', 'metadata', 'created_at'];

    /**
     * Ledger metadata is projected KEY BY KEY (never the raw JSON) : only the keys written by the leave engine, each one
     * classified ; an unknown key (a future writer) is dropped and declared in the manifest until it is classified here.
     *  - paid_leave / paid_leave_rounding / paid_leave_seniority / paid_leave_conversion : acquisition computation (basis, days,
     *    rule). `paid_leave.reduced_*` counts days of absence types acquiring at a reduced rate (L3141-5-1) : derivable from the
     *    absence types and dates already exported (requests.csv, time/leaves) — no new disclosure ;
     *  - origin / origin_recorded_by : provenance of a seeded line ; original_entry_* : the entry a storno cancels.
     */
    public const LEDGER_METADATA_KEYS = ['paid_leave', 'paid_leave_rounding', 'paid_leave_seniority', 'paid_leave_conversion', 'origin', 'origin_recorded_by',
        'original_entry_id', 'original_correlation_id', 'original_entry_type'];

    private const BALANCE_COLUMNS = ['employee_number', 'leave_type', 'counting_unit', 'accrued', 'reserved', 'consumed', 'adjusted', 'available'];

    private const REGULARISATION_COLUMNS = ['period_key', 'status', 'reason', 'employees_credited', 'excluded_employees', 'decided_by', 'decided_at', 'created_at', 'updated_at'];

    private const REQUEST_COLUMNS = ['request_id', 'employee_number', 'leave_type', 'date_from', 'date_to', 'start_time', 'end_time', 'days', 'hours', 'status',
        'authorization_status', 'justification_status', 'justification_due_at', 'justification_reminded_at', 'justification_late_at', 'extends_request_id',
        'reviewer', 'review_note', 'reviewed_at', 'consumed_at', 'created_at', 'updated_at'];

    public function datasets(): array
    {
        return [
            new DatasetDefinition(key: 'workforce_leave:leave_types', scope: 'company', order: 100, format: 'csv', paths: ['workforce/leave/types.csv'], columns: self::TYPE_COLUMNS,
                sensitivity: 'standard', tables: ['workforce_leave_types'], permission: 'workforce.leave_manage',
                sourceColumns: ['workforce_leave_types' => ['code', 'name', 'category', 'description', 'counting_unit', 'accrual_mode', 'annual_entitlement_hundredths', 'max_balance_hundredths',
                    'carry_over_hundredths', 'carry_over_deadline_month', 'requires_approval', 'is_paid', 'is_system', 'enabled', 'archived_at', 'market_key', 'template_key', 'sort_order',
                    'durations', 'justification_policy', 'justification_delay_hours', 'min_notice_days', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect', 'metadata', 'created_at', 'updated_at']],
                excludedColumns: ['workforce_leave_types' => self::TENANT + ['id' => 'technical id : the type is referenced by its code']],
                columnTypes: ['code' => 'code', 'name' => 'text', 'description' => 'text?', 'category,counting_unit,justification_policy,payroll_effect,template_key,market_key' => 'code?',
                    'accrual_mode' => 'code', 'annual_entitlement,carry_over' => 'decimal', 'max_balance' => 'decimal?', 'carry_over_deadline_month,justification_delay_hours' => 'integer?',
                    'sort_order,min_notice_days' => 'integer', 'requires_approval,is_paid,is_system,enabled,extendable' => 'boolean', 'durations,declarable_by,validated_by,metadata' => 'json?',
                    'archived_at,created_at,updated_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27) — quantities are hundredths written as exact decimals (« 25.00 »)
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/leave/types.csv', 'leave_types', self::TYPE_COLUMNS, self::types($c))),

            new DatasetDefinition(key: 'workforce_leave:leave_ledger', scope: 'business_perimeter', order: 110, format: 'csv', paths: ['workforce/leave/ledger.csv'], columns: self::LEDGER_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_leave_ledger_entries'], permission: 'workforce.leave_view_all', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('leave'), temporal: 'recorded_at',
                sourceColumns: ['workforce_leave_ledger_entries' => ['id', 'employee_id', 'leave_type_id', 'entry_type', 'period_key', 'credit', 'debit', 'balance_after', 'reference_type', 'reference_id',
                    'correlation_id', 'description', 'actor_type', 'actor_id', 'recorded_at', 'metadata', 'created_at']],
                excludedColumns: ['workforce_leave_ledger_entries' => self::TENANT + ['idempotency_key' => 'technical : duplicate guard of the monthly accrual (derived from employee, type and period)']],
                columnTypes: ['entry_id' => 'integer', 'employee_number' => 'identifier', 'leave_type' => 'code', 'entry_type,actor_type' => 'code', 'period_key' => 'period',
                    'credit,debit,balance_after' => 'decimal', 'reference_type' => 'code?', 'reference_id' => 'integer?', 'correlation_id' => 'identifier', 'description' => 'text?',
                    'actor' => 'text?', 'recorded_at' => 'datetime_utc', 'metadata' => 'json?', 'created_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
                references: ['employee_number' => 'workforce/employees.csv#employee_number', 'leave_type' => 'workforce/leave/types.csv#code', 'reference_id' => 'workforce/leave/requests.csv#request_id'],
                produce: function (Company $c, ExtractSink $sink) {
                    $dropped = [];
                    $sink->csv('workforce/leave/ledger.csv', 'leave_ledger', self::LEDGER_COLUMNS, self::ledger($c, $dropped));
                    if ($dropped) {
                        ksort($dropped);
                        $sink->exclude('leave ledger metadata keys not yet classified : :keys', 'unclassified — never exported until classified', 'leave_metadata_unclassified', ['keys' => implode(', ', array_keys($dropped))]);
                    }
                }),

            new DatasetDefinition(key: 'workforce_leave:leave_balances', scope: 'business_perimeter', order: 120, format: 'csv', paths: ['workforce/leave/balances.csv'], columns: self::BALANCE_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_leave_balances'], permission: 'workforce.leave_view_all', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('leave'),
                sourceColumns: ['workforce_leave_balances' => ['employee_id', 'leave_type_id']],
                excludedColumns: ['workforce_leave_balances' => self::TENANT + ['id' => 'technical id', 'period_year' => 'cache partition ; the balance is restituted over the whole ledger',
                    'cached_accrued' => 'cache : recomputed from the ledger', 'cached_reserved' => 'cache : recomputed from the ledger', 'cached_consumed' => 'cache : recomputed from the ledger',
                    'cached_adjusted' => 'cache : recomputed from the ledger', 'cached_available' => 'cache : recomputed from the ledger', 'last_computed_at' => 'cache timestamp',
                    'created_at' => 'cache timestamp', 'updated_at' => 'cache timestamp']],
                columnTypes: ['employee_number' => 'identifier', 'leave_type' => 'code', 'counting_unit' => 'code?', 'accrued,reserved,consumed,adjusted,available' => 'decimal'], // P1c-3
                references: ['employee_number' => 'workforce/employees.csv#employee_number', 'leave_type' => 'workforce/leave/types.csv#code'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/leave/balances.csv', 'leave_balances', self::BALANCE_COLUMNS, self::balances($c))),

            new DatasetDefinition(key: 'workforce_leave:leave_regularisations', scope: 'business_perimeter', order: 130, format: 'csv', paths: ['workforce/leave/regularisations.csv'], columns: self::REGULARISATION_COLUMNS,
                sensitivity: 'standard', tables: ['leave_accrual_regularisations'], permission: 'workforce.leave_manage', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('leave'), temporal: 'period_key',
                sourceColumns: ['leave_accrual_regularisations' => ['period_key', 'status', 'reason', 'employees_credited', 'excluded_employee_ids', 'decided_by', 'decided_at', 'created_at', 'updated_at']],
                excludedColumns: ['leave_accrual_regularisations' => self::TENANT + ['id' => 'technical id : the decision is identified by its period']],
                columnTypes: ['period_key' => 'period', 'status' => 'code', 'reason,decided_by' => 'text?', 'employees_credited' => 'integer', 'excluded_employees' => 'identifier_list?',
                    'decided_at,created_at,updated_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('workforce/leave/regularisations.csv', 'leave_regularisations', self::REGULARISATION_COLUMNS, self::regularisations($c))),

            new DatasetDefinition(key: 'workforce_leave:leave_requests', scope: 'business_perimeter', order: 140, format: 'csv', paths: ['workforce/leave/requests.csv'], columns: self::REQUEST_COLUMNS,
                sensitivity: 'personal', tables: ['workforce_leave_requests'], permission: 'workforce.leave_view_all', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('leave'), temporal: 'date_from',
                documents: fn (Company $c) => \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::merge(\App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::bySubject($c, ['leave_request']), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::byProvenance($c, 'workforce_leave:leave_requests')), // ADR-966.19 / 966.22 : a document generated about a leave request
                sourceColumns: ['workforce_leave_requests' => ['id', 'employee_id', 'leave_type_id', 'date_from', 'date_to', 'start_time', 'end_time', 'days_count_hundredths', 'hours_count_hundredths',
                    'status', 'authorization_status', 'justification_status', 'justification_due_at', 'justification_reminded_at', 'justification_late_at', 'extends_leave_request_id',
                    'reviewer_id', 'review_note', 'reviewed_at', 'consumed_at', 'created_at', 'updated_at']],
                excludedColumns: ['workforce_leave_requests' => self::TENANT + [
                    'reason' => 'free reason, may disclose health : in workforce_leave:absence_files (sensitive, closed by default — ADR-966.14)',
                    'stoppage' => 'sick-leave stoppage (health) : in workforce_leave:absence_files (sensitive, closed by default — ADR-966.14)',
                    'metadata' => 'justification state of an absence : in workforce_leave:absence_files (sensitive, closed by default — ADR-966.14)',
                    'ledger_correlation_id' => 'technical : the link is the ledger reference (reference_type leave_request + request_id)',
                    'lock_version' => 'technical : optimistic lock']],
                columnTypes: ['request_id' => 'integer', 'employee_number' => 'identifier', 'leave_type' => 'code?', 'date_from,date_to' => 'date', 'start_time,end_time' => 'time?',
                    'days' => 'decimal?', 'hours' => 'decimal?', 'status' => 'enum:'.implode('|', \App\Core\Workforce\LeaveRequest::STATUSES),
                    'authorization_status,justification_status' => 'code?', 'extends_request_id' => 'integer?', 'reviewer,review_note' => 'text?',
                    'justification_due_at,justification_reminded_at,justification_late_at,reviewed_at,consumed_at,created_at,updated_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
                references: ['employee_number' => 'workforce/employees.csv#employee_number', 'leave_type' => 'workforce/leave/types.csv#code', 'extends_request_id' => 'workforce/leave/requests.csv#request_id'],
                produce: function (Company $c, ExtractSink $sink) {
                    $sink->csv('workforce/leave/requests.csv', 'leave_requests', self::REQUEST_COLUMNS, self::requests($c));
                    // declared and identifiable : provisionally NOT accessible (sensitive, awaiting the owner's policy)
                    $sink->exclude('absence requests : reason, sick-leave stoppage, metadata', 'sensitive (health) — in workforce_leave:absence_files, closed by default (ADR-966.14)', 'absence_details_elsewhere');
                }),
            ...AbsenceFilesExtract::datasets(),
        ];
    }

    private static function qty(?int $hundredths): string
    {
        return $hundredths === null ? '' : number_format($hundredths / 100, 2, '.', '');
    }

    private static function bool($v): string
    {
        return $v === null ? '' : ($v ? 'yes' : 'no');
    }

    private static function types(Company $company): \Generator
    {
        foreach (DB::table('workforce_leave_types')->where('company_id', $company->id)->orderBy('sort_order')->orderBy('code')->cursor() as $t) {
            yield ['code' => $t->code, 'name' => $t->name, 'category' => $t->category, 'description' => $t->description, 'counting_unit' => $t->counting_unit,
                'accrual_mode' => $t->accrual_mode, 'annual_entitlement' => self::qty($t->annual_entitlement_hundredths), 'max_balance' => self::qty($t->max_balance_hundredths),
                'carry_over' => self::qty($t->carry_over_hundredths), 'carry_over_deadline_month' => $t->carry_over_deadline_month,
                'requires_approval' => self::bool($t->requires_approval), 'is_paid' => self::bool($t->is_paid), 'is_system' => self::bool($t->is_system), 'enabled' => self::bool($t->enabled),
                'archived_at' => $t->archived_at, 'market_key' => $t->market_key, 'template_key' => $t->template_key, 'sort_order' => $t->sort_order, 'durations' => $t->durations,
                'justification_policy' => $t->justification_policy, 'justification_delay_hours' => $t->justification_delay_hours, 'min_notice_days' => $t->min_notice_days,
                'extendable' => self::bool($t->extendable), 'declarable_by' => $t->declarable_by, 'validated_by' => $t->validated_by, 'payroll_effect' => $t->payroll_effect,
                'metadata' => $t->metadata, 'created_at' => $t->created_at, 'updated_at' => $t->updated_at];
        }
    }

    /** @param  array<string, true>  $dropped  unknown metadata keys met (declared in the manifest) */
    private static function ledger(Company $company, array &$dropped): \Generator
    {
        $rows = DB::table('workforce_leave_ledger_entries as l')
            ->join('workforce_employees as e', fn ($j) => $j->on('e.id', '=', 'l.employee_id')->where('e.company_id', $company->id))
            ->join('workforce_leave_types as t', fn ($j) => $j->on('t.id', '=', 'l.leave_type_id')->where('t.company_id', $company->id))
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'l.actor_id')->where('l.actor_type', 'user'))
            ->where('l.company_id', $company->id)
            ->select('l.id', 'e.employee_number', 'e.id as eid', 't.code', 'l.entry_type', 'l.period_key', 'l.credit', 'l.debit', 'l.balance_after', 'l.reference_type', 'l.reference_id',
                'l.correlation_id', 'l.description', 'l.actor_type', 'u.first_name', 'u.last_name', 'l.recorded_at', 'l.metadata', 'l.created_at')
            ->orderBy('l.recorded_at')->orderBy('l.id')->cursor();
        foreach ($rows as $r) {
            yield ['entry_id' => $r->id, 'employee_number' => \App\Modules\Workforce\Employees\Extract\EmployeeKey::of($r->employee_number, $r->eid), 'leave_type' => $r->code, 'entry_type' => $r->entry_type, 'period_key' => $r->period_key,
                'credit' => self::qty($r->credit), 'debit' => self::qty($r->debit), 'balance_after' => self::qty($r->balance_after),
                'reference_type' => $r->reference_type, 'reference_id' => $r->reference_id, 'correlation_id' => $r->correlation_id, 'description' => $r->description,
                'actor_type' => $r->actor_type, 'actor' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')), 'recorded_at' => $r->recorded_at, 'metadata' => self::ledgerMetadata($r->metadata, $dropped), 'created_at' => $r->created_at];
        }
    }

    private static function ledgerMetadata(?string $json, array &$dropped): string
    {
        $meta = $json === null ? null : json_decode($json, true);
        if (! is_array($meta) || $meta === []) {
            return '';
        }
        foreach (array_diff(array_keys($meta), self::LEDGER_METADATA_KEYS) as $unknown) {
            $dropped[$unknown] = true;
        }
        $kept = array_intersect_key($meta, array_flip(self::LEDGER_METADATA_KEYS));

        return $kept === [] ? '' : json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Restituted from the ledger (LeaveLedger::computeBalance, the same rule as the screens) — never the balance cache. */
    private static function balances(Company $company): \Generator
    {
        $pairs = DB::table('workforce_leave_ledger_entries as l')
            ->join('workforce_employees as e', fn ($j) => $j->on('e.id', '=', 'l.employee_id')->where('e.company_id', $company->id))
            ->join('workforce_leave_types as t', fn ($j) => $j->on('t.id', '=', 'l.leave_type_id')->where('t.company_id', $company->id))
            ->where('l.company_id', $company->id)
            ->select('l.employee_id', 'l.leave_type_id', 'e.employee_number', 't.code', 't.counting_unit')->distinct()
            ->orderBy('e.employee_number')->orderBy('t.code')->get();
        foreach ($pairs as $p) {
            $b = LeaveLedger::computeBalance($company->id, $p->employee_id, $p->leave_type_id);
            yield ['employee_number' => \App\Modules\Workforce\Employees\Extract\EmployeeKey::of($p->employee_number, $p->employee_id), 'leave_type' => $p->code, 'counting_unit' => $p->counting_unit] + array_map(fn ($v) => self::qty($v), $b);
        }
    }

    private static function regularisations(Company $company): \Generator
    {
        $numbers = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($company->id);
        $rows = DB::table('leave_accrual_regularisations as r')->leftJoin('users as u', 'u.id', '=', 'r.decided_by')
            ->where('r.company_id', $company->id)->select('r.*', 'u.first_name', 'u.last_name')->orderBy('r.period_key')->cursor();
        foreach ($rows as $r) {
            $excluded = array_map(fn ($id) => $numbers[$id] ?? '', json_decode($r->excluded_employee_ids ?? '[]', true) ?: []);
            yield ['period_key' => $r->period_key, 'status' => $r->status, 'reason' => $r->reason, 'employees_credited' => $r->employees_credited,
                'excluded_employees' => implode(', ', array_filter($excluded)), 'decided_by' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
                'decided_at' => $r->decided_at, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
        }
    }

    private static function requests(Company $company): \Generator
    {
        $rows = DB::table('workforce_leave_requests as r')
            ->join('workforce_employees as e', fn ($j) => $j->on('e.id', '=', 'r.employee_id')->where('e.company_id', $company->id))
            ->leftJoin('workforce_leave_types as t', fn ($j) => $j->on('t.id', '=', 'r.leave_type_id')->where('t.company_id', $company->id))
            ->leftJoin('users as u', 'u.id', '=', 'r.reviewer_id')
            ->where('r.company_id', $company->id)
            ->select('r.id', 'e.employee_number', 'e.id as eid', 't.code', 'r.date_from', 'r.date_to', 'r.start_time', 'r.end_time', 'r.days_count_hundredths', 'r.hours_count_hundredths', 'r.status',
                'r.authorization_status', 'r.justification_status', 'r.justification_due_at', 'r.justification_reminded_at', 'r.justification_late_at', 'r.extends_leave_request_id',
                'u.first_name', 'u.last_name', 'r.review_note', 'r.reviewed_at', 'r.consumed_at', 'r.created_at', 'r.updated_at')
            ->orderBy('r.date_from')->orderBy('r.id')->cursor();
        foreach ($rows as $r) {
            yield ['request_id' => $r->id, 'employee_number' => \App\Modules\Workforce\Employees\Extract\EmployeeKey::of($r->employee_number, $r->eid), 'leave_type' => $r->code, 'date_from' => $r->date_from, 'date_to' => $r->date_to,
                'start_time' => $r->start_time, 'end_time' => $r->end_time, 'days' => self::qty($r->days_count_hundredths), 'hours' => self::qty($r->hours_count_hundredths),
                'status' => $r->status, 'authorization_status' => $r->authorization_status, 'justification_status' => $r->justification_status,
                'justification_due_at' => $r->justification_due_at, 'justification_reminded_at' => $r->justification_reminded_at, 'justification_late_at' => $r->justification_late_at,
                'extends_request_id' => $r->extends_leave_request_id, 'reviewer' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')), 'review_note' => $r->review_note,
                'reviewed_at' => $r->reviewed_at, 'consumed_at' => $r->consumed_at, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
        }
    }
}
