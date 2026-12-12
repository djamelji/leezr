<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Modules\Core\Settings\Extract\FieldsAndPoliciesExtract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P1b-5b (ADR-966) — the rest of the HR life of the company : expense claims and their receipts (shared file rule, only
 * once cleared by the antivirus), announcements and read receipts, arrival invitations (what was asked, the answers to
 * ORDINARY fields — the one rule of the custom fields — and the uploads' status ; never a token nor a verification code),
 * exit documents (versions, hand-over, history). Pay figures (exit corrections, payment confirmation) wait for the
 * owner's policy (P1b-7).
 */
final class WorkforceHrExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const LOCK = ['lock_version' => 'technical optimistic-lock counter'];

    private const SECRET = 'secret : invitation link / verification code material (never exported)';

    private const TECH = 'technical delivery / anti-abuse counter';

    private const PAY = 'pay figures of the departure : in workforce:exit_pay (confidential, closed by default — ADR-966.11)';

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $projections = self::projections(new JsonProjection, fn () => '', fn () => '');
        $tables = [...array_map(fn ($p) => $p->table, array_values($projections)), 'workforce_expenses', 'onboarding_values'];
        $sources = array_combine(array_map(fn ($p) => $p->table, array_values($projections)), array_map(fn ($p) => $p->sources(), array_values($projections))) + [
            'workforce_expenses' => ['id', 'employee_id', 'spent_on', 'category', 'amount_cents', 'currency', 'description', 'status', 'decided_by', 'decided_at', 'decision_reason',
                'receipt_path', 'receipt_name', 'receipt_mime', 'receipt_size', 'receipt_status', 'receipt_scanned_at', 'created_at', 'updated_at'],
            'onboarding_values' => ['onboarding_invitation_id', 'field_definition_id', 'value', 'status', 'decided_at', 'decided_by', 'created_at', 'updated_at'],
        ];
        $excluded = [
            'workforce_expenses' => self::TENANT + self::LOCK + ['receipt_engine' => 'technical : antivirus engine name'],
            'onboarding_values' => ['id' => 'technical id'],
            'workforce_announcement_receipts' => self::TENANT + ['id' => 'technical id'],
            'onboarding_invitations' => self::TENANT + array_fill_keys(['token_hash', 'code_hash', 'code_expires_at'], self::SECRET)
                + array_fill_keys(['code_attempts', 'code_sends', 'code_window_at', 'code_failures', 'verification_locked_at', 'open_attempts', 'mail_count', 'mail_window_at'], self::TECH)
                + ['delivery_error' => 'technical delivery error'],
            'onboarding_uploads' => self::TENANT + ['files' => 'individual : the files a candidate uploaded and HR has not validated belong to that person (an individual extraction) ; once validated they become member documents, delivered in documents/personnel',
                'scan_engine' => 'technical antivirus data', 'scan_signature' => 'technical antivirus data', 'scan_attempts' => 'technical antivirus data', 'last_error' => 'technical error'],
            'workforce_exit_documents' => self::TENANT + ['corrections' => self::PAY, 'payment_confirmation' => self::PAY],
        ];

        return [new DatasetDefinition(key: 'workforce:hr_details', scope: 'business_perimeter', order: 240, format: 'files',
            paths: [...array_map(fn ($f) => "workforce/hr/$f.csv", [...array_keys($projections), 'expenses', 'onboarding_answers']), 'workforce/hr/expense_receipts/*'],
            columns: array_values(array_unique(array_merge(self::EXPENSE_COLUMNS, self::ANSWER_COLUMNS, ...array_map(fn ($p) => $p->columns(), array_values($projections))))),
            sensitivity: 'personal', permission: 'workforce.view', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'), withFiles: true,
            tables: $tables, sourceColumns: $sources,
            excludedColumns: array_combine($tables, array_map(fn ($t) => $excluded[$t] ?? self::TENANT, $tables)),
            // P1c-3 (ADR-966.27) — an expense amount is in cents of its currency ; a receipt is the archive path of its copy
            columnTypes: ['announcement_id,invitation_id,upload_id,exit_document_id,expense_id,snapshot_version,retention_days' => 'integer',
                'audience_id,job_role_id,member_document_id,official_member_document_id' => 'integer?', 'employee' => 'identifier', 'title' => 'text', 'body,description' => 'text',
                'audience,status,kind,category,document_code' => 'code', 'purpose' => 'text', 'onboarding_answers.csv#field' => 'code', 'field' => 'code',
                'legal_basis,notice_version,delivery_status,receipt_status,receipt_file_status' => 'code?', 'ack_required' => 'boolean',
                'created_by,validated_by,decided_by,notice_text,hr_message,decision_reason,receipt_name' => 'text?', 'candidate_email' => 'email?',
                'requested_items' => 'json', 'requested_items_history,versions,handover,history' => 'json?', 'value' => 'json?',
                'termination_date,spent_on' => 'date', 'amount_cents' => 'amount_cents', 'currency' => 'currency', 'receipt_mime' => 'mime?', 'receipt_size' => 'bytes?',
                'receipt_file' => 'identifier?', 'published_at,read_at,expires_at,revoked_at,expired_at,sent_at,mailed_at,verified_at,started_at,submitted_at' => 'datetime_utc?',
                'validated_at,purged_at,scanned_at,files_deleted_at,decided_at,receipt_scanned_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'announcement_receipts.csv#announcement_id' => 'workforce/hr/announcements.csv#announcement_id',
                'onboarding_uploads.csv#invitation_id,onboarding_answers.csv#invitation_id' => 'workforce/hr/onboarding_invitations.csv#invitation_id',
                'field' => 'fields/definitions.csv#code', 'job_role_id' => 'workforce/organisation/job_roles.csv#job_role_id', 'member_document_id,official_member_document_id' => 'documents/details/metadata.csv#id[kind=personal_document]!'],
            documents: fn (Company $c) => \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::merge(\App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::bySubject($c, ['employee']), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::byProvenance($c, 'workforce:hr_details'), \App\Modules\Workforce\Documents\Extract\GeneratedDocumentClaims::unprovable($c)), // ADR-966.19 / 966.22 : every document generated about a person is HR file content (other domains add theirs)
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private const EXPENSE_COLUMNS = ['expense_id', 'employee', 'spent_on', 'category', 'amount_cents', 'currency', 'description', 'status', 'decided_by', 'decided_at', 'decision_reason',
        'receipt_name', 'receipt_mime', 'receipt_size', 'receipt_status', 'receipt_scanned_at', 'receipt_file', 'receipt_file_status', 'created_at', 'updated_at'];

    private const ANSWER_COLUMNS = ['invitation_id', 'field', 'value', 'status', 'decided_at', 'decided_by', 'created_at', 'updated_at'];

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $employee = fn ($v) => $employees[$v] ?? '';
        $user = fn ($v) => $names[$v] ?? '';
        $json = new JsonProjection;
        foreach (self::projections($json, $employee, $user) as $file => $p) {
            $sink->csv("workforce/hr/$file.csv", "hr_$file", $p->columns(), $p->rows($id));
        }

        $files = new FileInclusion($sink, $id, ['expenses/{company}/']);
        $sink->csv('workforce/hr/expenses.csv', 'hr_expenses', self::EXPENSE_COLUMNS, (function () use ($id, $employee, $user, $files) {
            foreach (DB::table('workforce_expenses')->where('company_id', $id)->orderBy('spent_on')->orderBy('id')->cursor() as $x) {
                [$file, $state] = ['', ''];
                if ($x->receipt_path) {
                    $target = "workforce/hr/expense_receipts/{$x->id}_".Str::limit(preg_replace('/[^\w.\- ]+/u', '_', $x->receipt_name ?: basename($x->receipt_path)), 120, '');
                    $state = $x->receipt_status === 'clean' ? $files->include($x->receipt_path, null, $target) : $files->withhold(FileInclusion::POLICY); // never a file the antivirus has not cleared
                    $file = $state === FileInclusion::INCLUDED ? $target : '';
                }
                yield ['expense_id' => $x->id, 'employee' => $employee($x->employee_id), 'spent_on' => $x->spent_on, 'category' => $x->category, 'amount_cents' => $x->amount_cents,
                    'currency' => $x->currency, 'description' => $x->description, 'status' => $x->status, 'decided_by' => $user($x->decided_by), 'decided_at' => $x->decided_at,
                    'decision_reason' => $x->decision_reason, 'receipt_name' => $x->receipt_name, 'receipt_mime' => $x->receipt_mime, 'receipt_size' => $x->receipt_size,
                    'receipt_status' => $x->receipt_status, 'receipt_scanned_at' => $x->receipt_scanned_at, 'receipt_file' => $file, 'receipt_file_status' => $state,
                    'created_at' => $x->created_at, 'updated_at' => $x->updated_at];
            }
        })());
        $files->declare('expense_receipts', 'expense receipt', 'workforce/hr/expenses.csv');

        // answers given at arrival : the ONE rule of the custom fields (ordinary fields only), the others are counted
        $definitions = DB::table('field_definitions')->get()->keyBy('id');
        $withheld = 0;
        $sink->csv('workforce/hr/onboarding_answers.csv', 'hr_onboarding_answers', self::ANSWER_COLUMNS, (function () use ($id, $definitions, $user, &$withheld) {
            $q = DB::table('onboarding_values as v')->join('onboarding_invitations as i', 'i.id', '=', 'v.onboarding_invitation_id')->where('i.company_id', $id)
                ->orderBy('v.onboarding_invitation_id')->orderBy('v.id')->select('v.*');
            foreach ($q->cursor() as $v) {
                $d = $definitions[$v->field_definition_id] ?? null;
                if (! $d || ! FieldsAndPoliciesExtract::isOrdinary($d)) {
                    $withheld++;

                    continue;
                }
                yield ['invitation_id' => $v->onboarding_invitation_id, 'field' => $d->code, 'value' => $v->value, 'status' => $v->status, 'decided_at' => $v->decided_at,
                    'decided_by' => $user($v->decided_by), 'created_at' => $v->created_at, 'updated_at' => $v->updated_at];
            }
        })());
        if ($withheld) {
            $sink->exclude(':count onboarding answer(s) to sensitive, encrypted or role-restricted fields', 'pending_policy — same rule as the custom field values', 'onboarding_answers_classified', ['count' => $withheld]);
        }
        $exitPay = DB::table('workforce_exit_documents')->where('company_id', $id)->where(fn ($q) => $q->whereNotNull('corrections')->orWhereNotNull('payment_confirmation'))->count();
        if ($exitPay) {
            $sink->exclude(':count exit document(s) : corrections and payment confirmation', 'pay figures — in workforce:exit_pay (confidential, closed by default)', 'exit_pay_elsewhere', ['count' => $exitPay]);
        }
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user): array
    {
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        $t = fn (string $table, array $map, array $order = ['id']) => new TableProjection($table, $map, $order);
        $keep = fn (string $label, array $keys, array $excluded = []) => fn ($v) => $json->keep($v, $keys, $label, $excluded);

        return [
            'announcements' => $t('workforce_announcements', ['announcement_id' => 'id', 'title' => 'title', 'body' => 'body', 'audience' => 'audience', 'audience_id' => 'audience_id',
                'ack_required' => ['ack_required', $yes], 'status' => 'status', 'created_by' => ['created_by', $user], 'published_at' => 'published_at', 'created_at' => 'created_at',
                'updated_at' => 'updated_at']),
            'announcement_receipts' => $t('workforce_announcement_receipts', ['announcement_id' => 'announcement_id', 'employee' => ['employee_id', $employee], 'read_at' => 'read_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['announcement_id', 'id']),
            'onboarding_invitations' => $t('onboarding_invitations', ['invitation_id' => 'id', 'employee' => ['employee_id', $employee], 'job_role_id' => 'job_role_id', 'status' => 'status',
                'candidate_email' => 'candidate_email', 'requested_items' => ['snapshot', $keep('onboarding_invitations.snapshot', ['version', 'frozen_at', 'job_role_id', 'items.*.code',
                    'items.*.kind', 'items.*.label', 'items.*.required', 'items.*.sensitive', 'items.*.sources'])],
                'requested_items_history' => ['snapshot_history', $keep('onboarding_invitations.snapshot_history', [])], 'snapshot_version' => 'snapshot_version',
                'purpose' => 'purpose', 'legal_basis' => 'legal_basis', 'notice_version' => 'notice_version', 'notice_text' => 'notice_text', 'retention_days' => 'retention_days',
                'hr_message' => 'hr_message', 'expires_at' => 'expires_at', 'revoked_at' => 'revoked_at', 'expired_at' => 'expired_at', 'sent_at' => 'sent_at',
                'delivery_status' => 'delivery_status', 'mailed_at' => 'mailed_at', 'verified_at' => 'verified_at', 'started_at' => 'started_at', 'submitted_at' => 'submitted_at',
                'validated_at' => 'validated_at', 'validated_by' => ['validated_by', $user], 'created_by' => ['created_by', $user], 'purged_at' => 'purged_at',
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'onboarding_uploads' => $t('onboarding_uploads', ['upload_id' => 'id', 'invitation_id' => 'onboarding_invitation_id', 'document_code' => 'document_code', 'status' => 'status',
                'scanned_at' => 'scanned_at', 'member_document_id' => 'member_document_id', 'files_deleted_at' => 'files_deleted_at', 'created_at' => 'created_at',
                'updated_at' => 'updated_at']),
            'exit_documents' => $t('workforce_exit_documents', ['exit_document_id' => 'id', 'employee' => ['employee_id', $employee], 'termination_date' => 'termination_date', 'kind' => 'kind',
                'status' => 'status', 'versions' => ['versions', $keep('workforce_exit_documents.versions', ['*.version', '*.generated_document_id', '*.at', '*.released'])],
                'official_member_document_id' => 'official_member_document_id', 'validated_by' => ['validated_by', $user], 'validated_at' => 'validated_at',
                'handover' => ['handover', $keep('workforce_exit_documents.handover', ['date', 'method', 'note', 'by', 'at', 'history'])],
                'history' => ['history', $keep('workforce_exit_documents.history', ['*.action', '*.at', '*.version', '*.field', '*.date', '*.method'])],
                'created_at' => 'created_at', 'updated_at' => 'updated_at']),
        ];
    }
}
