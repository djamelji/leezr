<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\DocumentClaim;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\DataExtract\JsonProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7a (ADR-966.9) — payslip imports, CONFIDENTIAL (closed by default, ExposurePolicy ADR-966.8 ; permission
 * payslips.review : the one every review screen requires). Batches, recognised items (matched employee, confidence, review),
 * pages ; the imported source files and the rebuilt segments through FileInclusion. The published payslips themselves are
 * member documents, already in the archive. Never the raw processing error text (it may hold internals).
 */
final class PayslipImportsExtract implements DataExtractProvider
{
    private const BATCHES = ['batch_id', 'created_by', 'period', 'status', 'items_total', 'items_published', 'source_files', 'errors', 'processed_at', 'created_at', 'updated_at'];

    private const ITEMS = ['item_id', 'batch_id', 'segment_file', 'segment_file_status', 'source_file', 'source_file_status', 'file_sha256', 'page_range', 'page_numbers',
        'extracted_matricule', 'extracted_period', 'extracted_name', 'matched_employee', 'match_confidence', 'match_candidates', 'state', 'review_reason', 'confirmed',
        'published_member_document_id', 'error', 'created_at', 'updated_at'];

    /** P1c-4 (ADR-966.30) — the publication record of each payslip (period, version, supersession, revocation) : confidential, like the imports */
    private const PUBLICATIONS = ['payslip_id', 'employee', 'member', 'subject_type', 'period', 'file_name', 'file_sha256', 'file_size', 'source', 'item_id', 'version_no',
        'superseded_at', 'revoked_at', 'revoked_by', 'revoke_reason', 'created_by', 'created_at'];

    private const PAGES = ['batch_id', 'item_id', 'source_file', 'source_page_no', 'extracted_matricule', 'extracted_period', 'page_index', 'page_total', 'is_blank', 'role', 'created_at'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.documents:payslip_imports', scope: 'company', order: 420, format: 'csv',
            paths: ['documents/payslip_imports/batches.csv', 'documents/payslip_imports/items.csv', 'documents/payslip_imports/pages.csv', 'documents/payslip_imports/files/*',
                'documents/payslip_imports/publications.csv'],
            columns: array_values(array_unique([...self::BATCHES, ...self::ITEMS, ...self::PAGES, ...self::PUBLICATIONS])), sensitivity: 'confidential', permission: 'payslips.review', withFiles: true,
            tables: ['payslip_import_batches', 'payslip_import_items', 'payslip_import_pages', 'published_payslips'],
            // P1c-3 (ADR-966.27) — schema 2 : « error » is yes / no (an absent error was an empty cell, indistinguishable from unknown)
            schemaVersion: 2,
            columnTypes: ['batch_id,item_id' => 'integer', 'pages.csv#item_id' => 'integer?', 'created_by,extracted_name' => 'text?', 'period,extracted_period' => 'period?',
                'status,state,match_confidence' => 'code', 'segment_file_status,source_file_status,review_reason,role' => 'code?',
                'items_total,items_published,source_page_no' => 'integer', 'page_index,page_total,published_member_document_id' => 'integer?',
                'source_files,errors,page_numbers' => 'json?', 'segment_file,source_file' => 'identifier?', 'file_sha256' => 'sha256?', 'page_range' => 'integer_range?',
                'extracted_matricule,matched_employee' => 'identifier?', 'match_candidates' => 'identifier_list?', 'confirmed,error,is_blank' => 'boolean',
                'processed_at' => 'datetime_utc?', 'created_at,updated_at' => 'datetime_utc?',
                'payslip_id,version_no' => 'integer', 'publications.csv#item_id' => 'integer?', 'employee' => 'identifier?', 'member' => 'email?', 'subject_type,source' => 'code', 'file_name,revoked_by,revoke_reason,publications.csv#created_by' => 'text?',
                'publications.csv#file_sha256' => 'sha256?', 'file_size' => 'bytes?', 'superseded_at,revoked_at' => 'datetime_utc?', 'publications.csv#period' => 'period'],
            references: ['items.csv#batch_id,pages.csv#batch_id' => 'documents/payslip_imports/batches.csv#batch_id', 'pages.csv#item_id' => 'documents/payslip_imports/items.csv#item_id',
                'matched_employee' => 'workforce/employees.csv#employee_number', 'publications.csv#employee' => 'workforce/employees.csv#employee_number', 'publications.csv#member' => 'members.csv#email',
                'publications.csv#item_id' => 'documents/payslip_imports/items.csv#item_id', 'payslip_id' => 'internal:published_payslip'],
            sourceColumns: [
                'payslip_import_batches' => ['id', 'created_by', 'period', 'status', 'items_total', 'items_published', 'source_files', 'errors', 'processed_at', 'created_at', 'updated_at'],
                'payslip_import_items' => ['id', 'payslip_import_batch_id', 'file_path', 'source_file_path', 'file_sha256', 'page_range', 'page_numbers', 'extracted_matricule',
                    'extracted_period', 'extracted_name', 'matched_employee_id', 'match_confidence', 'match_candidates', 'state', 'review_reason', 'confirmed',
                    'published_member_document_id', 'error', 'created_at', 'updated_at'],
                'payslip_import_pages' => ['payslip_import_batch_id', 'payslip_import_item_id', 'source_file_path', 'source_page_no', 'extracted_matricule', 'extracted_period',
                    'page_index', 'page_total', 'is_blank', 'role', 'created_at'],
                'published_payslips' => ['id', 'document_subject_type', 'document_subject_id', 'period', 'file_name', 'file_sha256', 'file_size_bytes', 'source', 'source_item_id', 'version_no',
                    'superseded_at', 'revoked_at', 'revoked_by', 'revoke_reason', 'created_by', 'created_at'],
            ],
            excludedColumns: [
                'payslip_import_batches' => ['company_id' => 'tenant key (implicit : the archive is one company)'],
                'payslip_import_items' => ['company_id' => 'tenant key (implicit : the archive is one company)'],
                'payslip_import_pages' => ['company_id' => 'tenant key (implicit : the archive is one company)', 'id' => 'technical id'],
                'published_payslips' => ['company_id' => 'tenant key (implicit : the archive is one company)',
                    'file_path' => 'P1c-5 : the file of the CURRENT version is delivered by core.documents:documents (documents/payslips) ; superseded or revoked versions are files beyond the current version (volumes)'],
            ],
            documents: fn (Company $c) => self::claims($c), // ADR-966.19 : published payslips (and their vault publication) are this domain's
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $json = new JsonProjection;
        $files = new FileInclusion($sink, $id, ['payslip-imports/{company}/']);
        $shipped = []; // a source file shared by many items and pages is included once
        $file = function (?string $path, ?string $sha = null) use ($files, &$shipped): array {
            if (! $path) {
                return ['', ''];
            }
            if (! isset($shipped[$path])) {
                $target = 'documents/payslip_imports/files/'.str_replace('/', '_', preg_replace('#^payslip-imports/\d+/#', '', $path));
                $state = $files->include($path, $sha, $target);
                $shipped[$path] = [$state === FileInclusion::INCLUDED ? $target : '', $state];
            }

            return $shipped[$path];
        };

        $sink->csv('documents/payslip_imports/batches.csv', 'payslip_import_batches', self::BATCHES, (function () use ($id, $names, $json) {
            foreach (DB::table('payslip_import_batches')->where('company_id', $id)->orderBy('id')->cursor() as $b) {
                yield ['batch_id' => $b->id, 'created_by' => $names[$b->created_by] ?? '', 'period' => $b->period, 'status' => $b->status, 'items_total' => $b->items_total,
                    'items_published' => $b->items_published, 'source_files' => $json->keep($b->source_files, ['*.name', '*.size'], 'payslip_import_batches.source_files'),
                    'errors' => $json->keep($b->errors, ['*.file', '*.quota', '*.pages'], 'payslip_import_batches.errors', ['*.error']),
                    'processed_at' => $b->processed_at, 'created_at' => $b->created_at, 'updated_at' => $b->updated_at];
            }
        })());
        $sink->csv('documents/payslip_imports/items.csv', 'payslip_import_items', self::ITEMS, (function () use ($id, $employees, $json, $file) {
            foreach (DB::table('payslip_import_items')->where('company_id', $id)->orderBy('payslip_import_batch_id')->orderBy('id')->cursor() as $i) {
                [$segment, $segmentState] = $file($i->file_path, $i->file_sha256);
                [$source, $sourceState] = $file($i->source_file_path);
                $candidates = json_decode((string) $i->match_candidates, true);
                yield ['item_id' => $i->id, 'batch_id' => $i->payslip_import_batch_id, 'segment_file' => $segment, 'segment_file_status' => $segmentState,
                    'source_file' => $source, 'source_file_status' => $sourceState, 'file_sha256' => $i->file_sha256, 'page_range' => $i->page_range,
                    'page_numbers' => $json->keep($i->page_numbers, ['*'], 'payslip_import_items.page_numbers'), 'extracted_matricule' => $i->extracted_matricule,
                    'extracted_period' => $i->extracted_period, 'extracted_name' => $i->extracted_name, 'matched_employee' => $employees[$i->matched_employee_id] ?? '',
                    'match_confidence' => $i->match_confidence,
                    'match_candidates' => is_array($candidates) ? implode(', ', array_filter(array_map(fn ($c) => is_scalar($c) ? ($employees[$c] ?? '') : '', $candidates))) : '',
                    'state' => $i->state, 'review_reason' => $i->review_reason, 'confirmed' => $i->confirmed ? 'yes' : 'no',
                    'published_member_document_id' => $i->published_member_document_id, 'error' => $i->error ? 'yes' : 'no' /* P1c-3 : never an empty cell (schema 2) */, 'created_at' => $i->created_at, 'updated_at' => $i->updated_at];
            }
        })());
        $sink->csv('documents/payslip_imports/pages.csv', 'payslip_import_pages', self::PAGES, (function () use ($id, $file) {
            foreach (DB::table('payslip_import_pages')->where('company_id', $id)->orderBy('payslip_import_batch_id')->orderBy('source_page_no')->orderBy('id')->cursor() as $p) {
                yield ['batch_id' => $p->payslip_import_batch_id, 'item_id' => $p->payslip_import_item_id, 'source_file' => $file($p->source_file_path)[0],
                    'source_page_no' => $p->source_page_no, 'extracted_matricule' => $p->extracted_matricule, 'extracted_period' => $p->extracted_period,
                    'page_index' => $p->page_index, 'page_total' => $p->page_total, 'is_blank' => $p->is_blank ? 'yes' : 'no', 'role' => $p->role, 'created_at' => $p->created_at];
            }
        })());
        $emails = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)->pluck('u.email', 'u.id');
        $sink->csv('documents/payslip_imports/publications.csv', 'payslip_publications', self::PUBLICATIONS, (function () use ($id, $employees, $names, $emails) {
            foreach (DB::table('published_payslips')->where('company_id', $id)->orderBy('period')->orderBy('id')->cursor() as $p) {
                yield ['payslip_id' => $p->id, 'employee' => $p->document_subject_type === 'employee' ? ($employees[$p->document_subject_id] ?? '') : '',
                    'member' => $p->document_subject_type === 'user' ? ($emails[$p->document_subject_id] ?? '') : '', 'subject_type' => $p->document_subject_type,
                    'period' => $p->period, 'file_name' => $p->file_name, 'file_sha256' => $p->file_sha256, 'file_size' => $p->file_size_bytes, 'source' => $p->source, 'item_id' => $p->source_item_id,
                    'version_no' => $p->version_no, 'superseded_at' => $p->superseded_at, 'revoked_at' => $p->revoked_at, 'revoked_by' => $names[$p->revoked_by] ?? '',
                    'revoke_reason' => $p->revoke_reason, 'created_by' => $names[$p->created_by] ?? '', 'created_at' => $p->created_at];
            }
        })());
        $files->declare('payslip_imports', 'payslip import file', 'documents/payslip_imports/items.csv');
        $json->declareDropped($sink);
    }

    /** ADR-966.19 — the published payslips, and their publication in the person's vault (recorded on the import item) */
    private static function claims(Company $c): \Generator
    {
        foreach (DB::table('published_payslips')->where('company_id', $c->id)->orderBy('id')->get(['id', 'document_subject_type', 'document_subject_id']) as $p) {
            yield DocumentClaim::of('published_payslips', (int) $p->id, $p->document_subject_type === 'employee' ? (int) $p->document_subject_id : null);
        }
        foreach (DB::table('payslip_import_items')->where('company_id', $c->id)->whereNotNull('published_member_document_id')->orderBy('id')->get(['published_member_document_id', 'matched_employee_id']) as $i) {
            yield DocumentClaim::of('member_documents', (int) $i->published_member_document_id, $i->matched_employee_id === null ? null : (int) $i->matched_employee_id);
        }
    }
}
