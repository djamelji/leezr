<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-4 (ADR-966) — the document domain beyond the historical files : the metadata of every exported document (same kind
 * and id as documents/index.csv), document types and templates the company uses, previous versions (metadata ; their files
 * stay out, historical rule), requests and their events, campaigns, requirements, settings. OCR text and AI analyses are
 * derived from the exported file (recomputable) ; the generation snapshot duplicates the generated PDF : both stay out.
 */
final class DocumentDetailsExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const DERIVED = 'derived from the exported file (OCR / AI analysis, recomputable)';

    private const FILES = [
        'metadata' => ['kind', 'id', 'document_type', 'template', 'template_version', 'subject', 'member', 'relation_type', 'parent_document_id', 'file_name', 'file_size_bytes', 'mime_type',
            'file_sha256', 'uploaded_by', 'generated_by', 'generated_at', 'expires_at', 'published_state', 'signature_status', 'signature_provider', 'signature_metadata', 'signed_at',
            'member_document_id', 'origin_employee_number', 'previous_member', 'metadata', 'created_at', 'updated_at'],
        'types' => ['code', 'owner', 'scope', 'label', 'validation_rules', 'requires_expiration', 'is_system', 'default_order', 'archived_at', 'enabled', 'required_override', 'order', 'created_at', 'updated_at'],
        'templates' => ['code', 'name', 'description', 'subject_type', 'version', 'is_system', 'is_active', 'paper_size', 'paper_orientation', 'variables_schema', 'metadata', 'body_html', 'header_html',
            'footer_html', 'created_at', 'updated_at'],
        // ADR-974.7 : version_id, delivered_path, delivery_status, reason_code appended (schema 2) — the historical columns unchanged
        'versions' => ['documentable', 'member_document_id', 'subject', 'version_no', 'file_name', 'file_size_bytes', 'mime_type', 'file_sha256', 'source', 'uploaded_by', 'metadata', 'created_at',
            'version_id', 'delivered_path', 'delivery_status', 'reason_code'],
        'requests' => ['request_id', 'subject', 'member', 'document_type', 'status', 'message', 'due_date', 'requires_validation', 'approved_version_id', 'reviewer', 'review_note', 'requested_at',
            'submitted_at', 'reviewed_at', 'last_reminded_at', 'origin_employee_number', 'previous_member', 'created_at', 'updated_at'],
        'request_events' => ['request_id', 'event', 'actor', 'note', 'version_id', 'metadata', 'created_at'],
        'campaigns' => ['campaign_id', 'name', 'document_type', 'created_by', 'message', 'due_date', 'requires_validation', 'targeting', 'reminder_policy', 'status', 'recipients_total',
            'launched_at', 'closed_at', 'created_at', 'updated_at'],
        'campaign_recipients' => ['campaign_id', 'subject', 'request_id', 'state', 'created_at', 'updated_at'],
        'requirements' => ['requirement_id', 'target_kind', 'subject_scope', 'field', 'document_type', 'effect', 'level', 'applicability', 'stage', 'source', 'source_ref', 'source_version',
            'derived_from_id', 'is_template', 'legal_reference', 'verified_at', 'status', 'effective_from', 'effective_until', 'customized_at', 'reason', 'created_by', 'created_at', 'updated_at'],
        'settings' => ['auto_renew_enabled', 'renew_days_before', 'auto_remind_enabled', 'remind_after_days', 'reminder_policy', 'ai_features', 'requirements_authority', 'module_obligation_scope',
            'requirements_authority_at', 'requirements_authority_by', 'created_at', 'updated_at'],
    ];

    private const REQUEST_EVENT_KEYS = ['origin', 'previous_status', 'new_status', 'previous_submitted_at', 'file_present', 'member_document_id', 'validated_file_name', 'validated_sha256'];

    private const SIGNATURE_META_KEYS = ['certified', 'provider', 'signature_count', 'signature_format', 'signature_request_id', 'signed_document_sha256'];

    /** ADR-974.7 — the version metadata keys exported : how it became a version, and its DEMONSTRATED upload date (ADR-975) */
    private const VERSION_META_KEYS = ['archived_from', 'file_stored_at'];

    private const TEMPLATE_META_KEYS = ['contract_type', 'contract_types', 'effective_date', 'function_keys', 'is_default', 'jobdomain_key', 'jurisdiction', 'legal_status', 'market_key', 'requires', 'serves', 'status'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.documents:document_details', scope: 'company', order: 200, format: 'csv', paths: array_map(fn ($f) => "documents/details/$f.csv", array_keys(self::FILES)),
            columns: array_values(array_unique(array_merge(...array_values(self::FILES)))), sensitivity: 'personal', permission: 'documents.manage', schemaVersion: 2,
            tables: ['member_documents', 'company_documents', 'generated_documents', 'document_types', 'document_type_activations', 'document_templates', 'document_versions', 'document_requests',
                'document_request_events', 'document_campaigns', 'document_campaign_recipients', 'requirements', 'company_document_settings'],
            // P1c-3 (ADR-966.27) — a subject is an employee number, a member's e-mail, or « type#id » for another kind of subject
            columnTypes: ['kind' => 'enum:personal_document|company_document|generated_document', 'id,request_id,campaign_id,requirement_id' => 'integer', 'request_events.csv#request_id,campaign_recipients.csv#request_id' => 'integer?',
                'version,version_no,default_order,recipients_total' => 'integer', 'template_version,parent_document_id,member_document_id,approved_version_id,version_id' => 'integer?',
                'derived_from_id,source_version,order,renew_days_before,remind_after_days' => 'integer?', 'file_size_bytes' => 'bytes?', 'versions.csv#file_size_bytes' => 'bytes?',
                'document_type,template,relation_type,published_state,signature_status,signature_provider,requirements_authority,module_obligation_scope' => 'code?',
                'code,owner,scope,subject_type,status,event,state,target_kind,subject_scope,effect,source,paper_size,paper_orientation' => 'code',
                'types.csv#owner' => 'enum:company|platform', 'field,source_ref,level,stage' => 'code?', 'subject,origin_employee_number,documentable' => 'identifier?',
                'member,previous_member' => 'email?', 'file_name,uploaded_by,generated_by,created_by,actor,reviewer,requirements_authority_by' => 'text?',
                'label,name' => 'text', 'description,message,note,review_note,reason,legal_reference' => 'text?', 'body_html' => 'html', 'header_html,footer_html' => 'html?',
                'mime_type' => 'mime?', 'file_sha256' => 'sha256?', 'versions.csv#file_sha256' => 'sha256?', // ADR-974.7 : nullable, as its source
                'versions.csv#version_id' => 'integer', 'delivered_path' => 'identifier?', 'delivery_status' => 'enum:delivered|not_delivered',
                'reason_code' => 'enum:'.implode('|', array_diff(\App\Core\DataExtract\FileInclusion::STATUSES, [\App\Core\DataExtract\FileInclusion::INCLUDED])).'?',
                'variables_schema' => 'json?', 'validation_rules,metadata,signature_metadata,targeting,reminder_policy,ai_features,applicability' => 'json?',
                'requires_expiration,is_system,is_active,requires_validation,is_template,auto_renew_enabled,auto_remind_enabled,enabled,required_override' => 'boolean?',
                'due_date' => 'date?', 'created_at,updated_at,generated_at,expires_at,signed_at,archived_at,requested_at,submitted_at,reviewed_at,last_reminded_at' => 'datetime_utc?',
                'launched_at,closed_at,verified_at,effective_from,effective_until,customized_at,requirements_authority_at' => 'datetime_utc?'],
            references: ['request_events.csv#request_id,campaign_recipients.csv#request_id' => 'documents/details/requests.csv#request_id',
                'campaign_recipients.csv#campaign_id' => 'documents/details/campaigns.csv#campaign_id',
                'document_type' => 'documents/details/types.csv#code', 'template' => 'documents/details/templates.csv#code', 'field' => 'fields/definitions.csv#code'],
            sourceColumns: [
                'member_documents' => ['id', 'document_subject_type', 'document_subject_id', 'relation_type', 'parent_document_id', 'user_id', 'document_type_id', 'file_name', 'file_size_bytes', 'mime_type',
                    'file_sha256', 'uploaded_by', 'expires_at', 'published_state', 'origin_employee_id', 'previous_user_id', 'created_at', 'updated_at'],
                'company_documents' => ['id', 'document_type_id', 'file_name', 'file_size_bytes', 'mime_type', 'file_sha256', 'uploaded_by', 'expires_at', 'published_state', 'created_at', 'updated_at'],
                'generated_documents' => ['id', 'document_template_id', 'template_version', 'subject_type', 'subject_id', 'generated_by', 'generated_at', 'file_size_bytes', 'signature_status',
                    'signature_provider', 'signature_metadata', 'signed_at', 'member_document_id', 'metadata', 'created_at', 'updated_at'],
                'document_types' => ['id', 'company_id', 'code', 'scope', 'label', 'validation_rules', 'requires_expiration', 'is_system', 'default_order', 'archived_at', 'created_at', 'updated_at'],
                'document_type_activations' => ['document_type_id', 'enabled', 'required_override', 'order'],
                'document_templates' => ['id', 'code', 'name', 'description', 'subject_type', 'version', 'is_system', 'is_active', 'paper_size', 'paper_orientation', 'variables_schema', 'metadata',
                    'body_html', 'header_html', 'footer_html', 'created_at', 'updated_at'],
                'document_versions' => ['id', 'documentable_type', 'documentable_id', 'member_document_id', 'subject_type', 'subject_id', 'version_no', 'file_name', 'file_size_bytes', 'mime_type', 'file_sha256',
                    'source', 'uploaded_by', 'metadata', 'created_at'],
                'document_requests' => ['id', 'document_subject_type', 'document_subject_id', 'user_id', 'document_type_id', 'status', 'message', 'due_date', 'requires_validation', 'approved_version_id',
                    'reviewer_id', 'review_note', 'requested_at', 'submitted_at', 'reviewed_at', 'last_reminded_at', 'origin_employee_id', 'previous_user_id', 'created_at', 'updated_at'],
                'document_request_events' => ['document_request_id', 'event', 'actor_id', 'note', 'version_id', 'metadata', 'created_at'],
                'document_campaigns' => ['id', 'name', 'document_type_id', 'created_by', 'message', 'due_date', 'requires_validation', 'targeting', 'reminder_policy', 'status', 'recipients_total',
                    'launched_at', 'closed_at', 'created_at', 'updated_at'],
                'document_campaign_recipients' => ['document_campaign_id', 'document_subject_type', 'document_subject_id', 'document_request_id', 'state', 'created_at', 'updated_at'],
                'requirements' => ['id', 'target_kind', 'subject_scope', 'field_definition_id', 'document_type_id', 'effect', 'level', 'applicability', 'stage', 'source', 'source_ref', 'source_version',
                    'derived_from_id', 'is_template', 'legal_reference', 'verified_at', 'status', 'effective_from', 'effective_until', 'customized_at', 'reason', 'created_by', 'created_at', 'updated_at'],
                'company_document_settings' => ['auto_renew_enabled', 'renew_days_before', 'auto_remind_enabled', 'remind_after_days', 'reminder_policy', 'ai_features', 'requirements_authority',
                    'module_obligation_scope', 'requirements_authority_at', 'requirements_authority_by', 'created_at', 'updated_at'],
            ],
            excludedColumns: [
                'member_documents' => self::TENANT + ['file_path' => 'the file itself is in documents/personnel (historical dataset)', 'generation_snapshot' => 'duplicates the generated document (exported)',
                    'ocr_text' => self::DERIVED, 'ai_analysis' => self::DERIVED, 'ai_insights' => self::DERIVED, 'ai_suggestions' => self::DERIVED, 'ai_status' => self::DERIVED],
                'company_documents' => self::TENANT + ['file_path' => 'the file itself is in documents/company (historical dataset)', 'ocr_text' => self::DERIVED, 'ai_analysis' => self::DERIVED,
                    'ai_insights' => self::DERIVED, 'ai_status' => self::DERIVED],
                'generated_documents' => self::TENANT + ['file_path' => 'the file itself is in documents/generated (historical dataset)',
                    'generation_snapshot' => 'the variables rendered into the generated PDF, which is exported (may hold pay : never duplicated outside the document)',
                    'idempotency_key' => 'technical duplicate guard'],
                'document_types' => [],
                'document_type_activations' => self::TENANT + ['id' => 'technical id', 'created_at' => 'technical timestamp', 'updated_at' => 'technical timestamp'],
                'document_templates' => self::TENANT + ['platform_template_id' => 'link to the Platform catalogue template (internal)'],
                'document_versions' => self::TENANT + ['file_path' => 'ADR-974.7 : the file itself is delivered by core.documents:documents under documents/versions/ (delivered_path, delivery_status, reason_code)'],
                'document_requests' => self::TENANT,
                'document_request_events' => self::TENANT + ['id' => 'technical id'],
                'document_campaigns' => self::TENANT,
                'document_campaign_recipients' => self::TENANT + ['id' => 'technical id', 'error' => 'technical delivery error'],
                'requirements' => self::TENANT,
                'company_document_settings' => self::TENANT + ['id' => 'technical id'],
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $json = new JsonProjection;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $members = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)->pluck('u.email', 'u.id');
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        // P1c-3 bis — a request id is exported only while the request exists : an older deletion could leave an event or a
        // campaign recipient pointing to nothing (counted, declared) — a reference in the archive always resolves
        $requests = DB::table('document_requests')->where('company_id', $id)->pluck('id')->flip();
        $orphans = 0;
        $request = function ($rid, int &$orphans) use ($requests) {
            if ($rid === null || isset($requests[$rid])) {
                return $rid;
            }
            $orphans++;

            return '';
        };
        $subject = fn (?string $type, $sid) => match ($type) {
            null, '' => '',
            'employee' => $employees[$sid] ?? '',
            'user' => $members[$sid] ?? '',
            default => "$type#$sid",
        };
        $types = DB::table('document_types')->pluck('code', 'id');
        $templates = DB::table('document_templates')->where('company_id', $id)->pluck('code', 'id');
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        // P1c-1 (ADR-966.19) : the metadata of a withheld document (name, subject, type, versions) is withheld with it
        $withheld = fn (string $source, $docId) => DocumentsExtract::refusal($company, $sink, $source, (int) $docId) !== null;
        $rows = [
            'metadata' => function () use ($id, $types, $templates, $subject, $members, $employees, $names, $json, $withheld) {
                foreach (DB::table('member_documents')->where('company_id', $id)->orderBy('id')->cursor() as $d) {
                    if ($withheld('member_documents', $d->id)) {
                        continue;
                    }
                    yield ['kind' => 'personal_document', 'id' => $d->id, 'document_type' => $types[$d->document_type_id] ?? '', 'subject' => $subject($d->document_subject_type, $d->document_subject_id),
                        'member' => $members[$d->user_id] ?? '', 'relation_type' => $d->relation_type, 'parent_document_id' => $d->parent_document_id, 'file_name' => $d->file_name,
                        'file_size_bytes' => $d->file_size_bytes, 'mime_type' => $d->mime_type, 'file_sha256' => $d->file_sha256, 'uploaded_by' => $names[$d->uploaded_by] ?? '',
                        'expires_at' => $d->expires_at, 'published_state' => $d->published_state, 'origin_employee_number' => $employees[$d->origin_employee_id] ?? '',
                        'previous_member' => $members[$d->previous_user_id] ?? '', 'created_at' => $d->created_at, 'updated_at' => $d->updated_at];
                }
                foreach (DB::table('company_documents')->where('company_id', $id)->orderBy('id')->cursor() as $d) {
                    if ($withheld('company_documents', $d->id)) {
                        continue;
                    }
                    yield ['kind' => 'company_document', 'id' => $d->id, 'document_type' => $types[$d->document_type_id] ?? '', 'file_name' => $d->file_name, 'file_size_bytes' => $d->file_size_bytes,
                        'mime_type' => $d->mime_type, 'file_sha256' => $d->file_sha256, 'uploaded_by' => $names[$d->uploaded_by] ?? '', 'expires_at' => $d->expires_at,
                        'published_state' => $d->published_state, 'created_at' => $d->created_at, 'updated_at' => $d->updated_at];
                }
                foreach (DB::table('generated_documents')->where('company_id', $id)->orderBy('id')->cursor() as $d) {
                    if ($withheld('generated_documents', $d->id)) {
                        continue;
                    }
                    yield ['kind' => 'generated_document', 'id' => $d->id, 'template' => $templates[$d->document_template_id] ?? '', 'template_version' => $d->template_version,
                        'subject' => $subject($d->subject_type, $d->subject_id), 'file_size_bytes' => $d->file_size_bytes, 'generated_by' => $names[$d->generated_by] ?? '',
                        'generated_at' => $d->generated_at, 'signature_status' => $d->signature_status, 'signature_provider' => $d->signature_provider,
                        'signature_metadata' => $json->keep($d->signature_metadata, self::SIGNATURE_META_KEYS, 'generated_documents.signature_metadata'), 'signed_at' => $d->signed_at,
                        'member_document_id' => $d->member_document_id, 'metadata' => $json->keep($d->metadata, [], 'generated_documents.metadata', ['provenance']), // ADR-966.22 : internal classification
                        'created_at' => $d->created_at, 'updated_at' => $d->updated_at];
                }
            },
            'types' => function () use ($id, $yes) {
                $q = DB::table('document_types as t')->leftJoin('document_type_activations as a', fn ($j) => $j->on('a.document_type_id', '=', 't.id')->where('a.company_id', $id))
                    // P1c-3 bis — also every platform type a record of the company still uses (deactivated or never activated) :
                    // without it a document, request, campaign or requirement would name a type the archive cannot describe
                    ->where(fn ($q) => $q->where('t.company_id', $id)->orWhereNotNull('a.id')->orWhereIn('t.id', DB::query()->fromSub(
                        collect(['member_documents', 'company_documents', 'document_requests', 'document_campaigns', 'requirements'])
                            ->map(fn ($table) => DB::table($table)->where('company_id', $id)->whereNotNull('document_type_id')->select('document_type_id'))
                            ->reduce(fn ($u, $q) => $u ? $u->union($q) : $q), 'used')->select('document_type_id')))
                    ->select('t.*', 'a.enabled', 'a.required_override', 'a.order as activation_order')
                    ->orderBy('t.default_order')->orderBy('t.code');
                foreach ($q->cursor() as $t) {
                    yield ['code' => $t->code, 'owner' => (int) $t->company_id === $id ? 'company' : 'platform', 'scope' => $t->scope, 'label' => $t->label, 'validation_rules' => $t->validation_rules,
                        'requires_expiration' => $yes($t->requires_expiration), 'is_system' => $yes($t->is_system), 'default_order' => $t->default_order, 'archived_at' => $t->archived_at,
                        'enabled' => $yes($t->enabled), 'required_override' => $yes($t->required_override), 'order' => $t->activation_order, 'created_at' => $t->created_at, 'updated_at' => $t->updated_at];
                }
            },
            'templates' => function () use ($id, $yes, $json) {
                foreach (DB::table('document_templates')->where('company_id', $id)->orderBy('code')->orderBy('version')->cursor() as $t) {
                    yield ['code' => $t->code, 'name' => $t->name, 'description' => $t->description, 'subject_type' => $t->subject_type, 'version' => $t->version, 'is_system' => $yes($t->is_system),
                        'is_active' => $yes($t->is_active), 'paper_size' => $t->paper_size, 'paper_orientation' => $t->paper_orientation, 'variables_schema' => $t->variables_schema,
                        'metadata' => $json->keep($t->metadata, self::TEMPLATE_META_KEYS, 'document_templates.metadata', ['origin_platform_id']),
                        'body_html' => $t->body_html, 'header_html' => $t->header_html, 'footer_html' => $t->footer_html, 'created_at' => $t->created_at, 'updated_at' => $t->updated_at];
                }
            },
            'versions' => function () use ($id, $company, $sink, $subject, $names, $json) {
                foreach (DB::table('document_versions')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $v) {
                    // ADR-974.7 : the SAME rule as its file (its parent's restrictions, OP_VERSIONS as every subject it concerns,
                    // a deleted parent) — an unauthorised version is absent, its row never says what it was
                    if (DocumentsExtract::versionRefusal($company, $sink, $v) !== null) {
                        continue;
                    }
                    $delivery = $sink->deliveries['document_versions'][(int) $v->id] ?? null; // null : the files dataset did not run
                    $delivered = $delivery !== null && $delivery['status'] === \App\Core\DataExtract\FileInclusion::INCLUDED;
                    yield ['documentable' => $v->documentable_type.'#'.$v->documentable_id, 'member_document_id' => $v->member_document_id, 'subject' => $subject($v->subject_type, $v->subject_id),
                        'version_no' => $v->version_no, 'file_name' => $v->file_name, 'file_size_bytes' => $v->file_size_bytes, 'mime_type' => $v->mime_type, 'file_sha256' => $v->file_sha256,
                        'source' => $v->source, 'uploaded_by' => $names[$v->uploaded_by] ?? '', 'metadata' => $json->keep($v->metadata, self::VERSION_META_KEYS, 'document_versions.metadata'), 'created_at' => $v->created_at,
                        'version_id' => (int) $v->id, 'delivered_path' => $delivered ? $delivery['path'] : '', 'delivery_status' => $delivered ? 'delivered' : 'not_delivered',
                        'reason_code' => $delivered ? '' : ($delivery['status'] ?? \App\Core\DataExtract\FileInclusion::POLICY)];
                }
            },
            'requests' => function () use ($id, $types, $subject, $members, $employees, $names, $yes) {
                foreach (DB::table('document_requests')->where('company_id', $id)->orderBy('requested_at')->orderBy('id')->cursor() as $r) {
                    yield ['request_id' => $r->id, 'subject' => $subject($r->document_subject_type, $r->document_subject_id), 'member' => $members[$r->user_id] ?? '',
                        'document_type' => $types[$r->document_type_id] ?? '', 'status' => $r->status, 'message' => $r->message, 'due_date' => $r->due_date,
                        'requires_validation' => $yes($r->requires_validation), 'approved_version_id' => $r->approved_version_id, 'reviewer' => $names[$r->reviewer_id] ?? '',
                        'review_note' => $r->review_note, 'requested_at' => $r->requested_at, 'submitted_at' => $r->submitted_at, 'reviewed_at' => $r->reviewed_at,
                        'last_reminded_at' => $r->last_reminded_at, 'origin_employee_number' => $employees[$r->origin_employee_id] ?? '', 'previous_member' => $members[$r->previous_user_id] ?? '',
                        'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
                }
            },
            'request_events' => function () use ($id, $names, $json, $request, &$orphans) {
                foreach (DB::table('document_request_events')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $e) {
                    yield ['request_id' => $request($e->document_request_id, $orphans), 'event' => $e->event, 'actor' => $names[$e->actor_id] ?? '', 'note' => $e->note, 'version_id' => $e->version_id,
                        'metadata' => $json->keep($e->metadata, self::REQUEST_EVENT_KEYS, 'document_request_events.metadata', ['adr', 'performed_by', 'authorized_by']), 'created_at' => $e->created_at];
                }
            },
            'campaigns' => function () use ($id, $types, $names, $yes) {
                foreach (DB::table('document_campaigns')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $c) {
                    yield ['campaign_id' => $c->id, 'name' => $c->name, 'document_type' => $types[$c->document_type_id] ?? '', 'created_by' => $names[$c->created_by] ?? '', 'message' => $c->message,
                        'due_date' => $c->due_date, 'requires_validation' => $yes($c->requires_validation), 'targeting' => $c->targeting, 'reminder_policy' => $c->reminder_policy, 'status' => $c->status,
                        'recipients_total' => $c->recipients_total, 'launched_at' => $c->launched_at, 'closed_at' => $c->closed_at, 'created_at' => $c->created_at, 'updated_at' => $c->updated_at];
                }
            },
            'campaign_recipients' => function () use ($id, $subject, $request, &$orphans) {
                foreach (DB::table('document_campaign_recipients')->where('company_id', $id)->orderBy('document_campaign_id')->orderBy('id')->cursor() as $r) {
                    yield ['campaign_id' => $r->document_campaign_id, 'subject' => $subject($r->document_subject_type, $r->document_subject_id), 'request_id' => $request($r->document_request_id, $orphans),
                        'state' => $r->state, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
                }
            },
            'requirements' => function () use ($id, $types, $names, $yes) {
                $fields = DB::table('field_definitions')->pluck('code', 'id');
                foreach (DB::table('requirements')->where('company_id', $id)->orderBy('id')->cursor() as $r) {
                    yield ['requirement_id' => $r->id, 'target_kind' => $r->target_kind, 'subject_scope' => $r->subject_scope, 'field' => $fields[$r->field_definition_id] ?? '',
                        'document_type' => $types[$r->document_type_id] ?? '', 'effect' => $r->effect, 'level' => $r->level, 'applicability' => $r->applicability, 'stage' => $r->stage,
                        'source' => $r->source, 'source_ref' => $r->source_ref, 'source_version' => $r->source_version, 'derived_from_id' => $r->derived_from_id, 'is_template' => $yes($r->is_template),
                        'legal_reference' => $r->legal_reference, 'verified_at' => $r->verified_at, 'status' => $r->status, 'effective_from' => $r->effective_from,
                        'effective_until' => $r->effective_until, 'customized_at' => $r->customized_at, 'reason' => $r->reason, 'created_by' => $names[$r->created_by] ?? '',
                        'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
                }
            },
            'settings' => function () use ($id, $names, $yes) {
                foreach (DB::table('company_document_settings')->where('company_id', $id)->cursor() as $s) {
                    yield ['auto_renew_enabled' => $yes($s->auto_renew_enabled), 'renew_days_before' => $s->renew_days_before, 'auto_remind_enabled' => $yes($s->auto_remind_enabled),
                        'remind_after_days' => $s->remind_after_days, 'reminder_policy' => $s->reminder_policy, 'ai_features' => $s->ai_features, 'requirements_authority' => $s->requirements_authority,
                        'module_obligation_scope' => $s->module_obligation_scope, 'requirements_authority_at' => $s->requirements_authority_at,
                        'requirements_authority_by' => $names[$s->requirements_authority_by] ?? '', 'created_at' => $s->created_at, 'updated_at' => $s->updated_at];
                }
            },
        ];
        foreach (self::FILES as $file => $columns) {
            $sink->csv("documents/details/$file.csv", "documents_$file", $columns, $rows[$file]());
        }
        if ($orphans) {
            $sink->exclude(':count reference(s) to a document request that no longer exists (deleted before the extraction)', 'emptied : request_id is left empty rather than pointing to nothing', 'request_orphans', ['count' => $orphans]);
        }
        $json->declareDropped($sink);
    }
}
