<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** P1a — current version of every stored document of the company, within the size budget ; the rest is listed, never dropped silently. */
final class DocumentsExtract implements DataExtractProvider
{
    /** where the document producers write (tenant segment at a fixed position) — the proof of ownership of an unregistered file */
    private const CONVENTIONS = ['documents/{company}/', 'documents/generated/{company}/', 'payslip-imports/{company}/', 'payslips/{company}/'];

    private const SOURCES = [
        'member_documents' => ['dir' => 'documents/personnel', 'name' => 'file_name', 'kind' => 'personal_document'],
        'company_documents' => ['dir' => 'documents/company', 'name' => 'file_name', 'kind' => 'company_document'],
        'generated_documents' => ['dir' => 'documents/generated', 'name' => null, 'kind' => 'generated_document'],
        'published_payslips' => ['dir' => 'documents/payslips', 'name' => 'file_name', 'kind' => 'payslip'],
    ];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.documents:documents', scope: 'company', order: 90, format: 'files',
            paths: ['documents/index.csv', 'documents/personnel/*', 'documents/company/*', 'documents/generated/*', 'documents/payslips/*'],
            columns: ['kind', 'id', 'file', 'status'], sensitivity: 'confidential', tables: [...array_keys(self::SOURCES), 'stored_files'], withFiles: true,
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)), ...DocumentDetailsExtract::datasets()];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $index = [];
        $files = new FileInclusion($sink, $company->id, self::CONVENTIONS);
        foreach (self::SOURCES as $table => $src) {
            $q = DB::table($table)->where('company_id', $company->id)->whereNotNull('file_path');
            if ($table === 'published_payslips') {
                $q->whereNull('superseded_at')->whereNull('revoked_at');
            }
            foreach ($q->orderBy('id')->cursor() as $d) {
                $name = $src['name'] ? ($d->{$src['name']} ?: basename($d->file_path)) : basename($d->file_path);
                $target = $src['dir'].'/'.$d->id.'_'.Str::limit(preg_replace('/[^\w.\- ]+/u', '_', $name), 120, '');
                // P1b-4 bis : ownership proven, bytes verified against the recorded SHA-256 on the copy the archive takes
                $status = $files->include($d->file_path, $d->file_sha256 ?? null, $target);
                $index[] = ['kind' => $src['kind'], 'id' => $d->id, 'file' => $status === FileInclusion::INCLUDED ? $target : '', 'status' => $status];
            }
        }
        $sink->csv('documents/index.csv', 'documents', ['kind', 'id', 'file', 'status'], $index);
        $files->declare('documents', 'document file', 'documents/index.csv');
    }
}
