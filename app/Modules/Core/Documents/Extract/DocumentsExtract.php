<?php

namespace App\Modules\Core\Documents\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** P1a — current version of every stored document of the company, within the size budget ; the rest is listed, never dropped silently. */
final class DocumentsExtract implements DataExtractProvider
{
    private const SOURCES = [
        'member_documents' => ['dir' => 'documents/personnel', 'name' => 'file_name', 'kind' => 'personal_document'],
        'company_documents' => ['dir' => 'documents/company', 'name' => 'file_name', 'kind' => 'company_document'],
        'generated_documents' => ['dir' => 'documents/generated', 'name' => null, 'kind' => 'generated_document'],
        'published_payslips' => ['dir' => 'documents/payslips', 'name' => 'file_name', 'kind' => 'payslip'],
    ];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.documents:documents', order: 90, format: 'files',
            paths: ['documents/index.csv', 'documents/personnel/*', 'documents/company/*', 'documents/generated/*', 'documents/payslips/*'],
            columns: ['kind', 'id', 'file', 'status'], sensitivity: 'confidential', tables: [...array_keys(self::SOURCES), 'stored_files'], withFiles: true,
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)), ...DocumentDetailsExtract::datasets()];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $budget = (int) config('company_lifecycle.export.max_document_bytes');
        $used = 0;
        $index = [];
        $disk = Storage::disk('local');
        $skipped = 0;
        $absent = 0;
        foreach (self::SOURCES as $table => $src) {
            $q = DB::table($table)->where('company_id', $company->id)->whereNotNull('file_path');
            if ($table === 'published_payslips') {
                $q->whereNull('superseded_at')->whereNull('revoked_at');
            }
            foreach ($q->orderBy('id')->cursor() as $d) {
                $name = $src['name'] ? ($d->{$src['name']} ?: basename($d->file_path)) : basename($d->file_path);
                $target = $src['dir'].'/'.$d->id.'_'.Str::limit(preg_replace('/[^\w.\- ]+/u', '_', $name), 120, '');
                if (str_contains($d->file_path, '..') || ! $disk->exists($d->file_path)) {
                    $absent++;
                    $index[] = ['kind' => $src['kind'], 'id' => $d->id, 'file' => '', 'status' => 'missing_file'];

                    continue;
                }
                $size = $disk->size($d->file_path);
                if ($used + $size > $budget) {
                    $skipped++;
                    $index[] = ['kind' => $src['kind'], 'id' => $d->id, 'file' => '', 'status' => 'over_size_budget'];

                    continue;
                }
                $sink->file($disk->path($d->file_path), $target);
                $used += $size;
                $index[] = ['kind' => $src['kind'], 'id' => $d->id, 'file' => $target, 'status' => 'included'];
            }
        }
        $sink->fileBytes += $used; // P1b-4 : the budget is shared with the providers that come after (signed documents)
        $sink->csv('documents/index.csv', 'documents', ['kind', 'id', 'file', 'status'], $index);
        if ($skipped) {
            $sink->exclude("$skipped document file(s)", 'beyond the size budget of one archive — listed in documents/index.csv, ask support for a complement');
            $sink->missing('documents', 'over_size_budget', $skipped);
        }
        if ($absent) {
            $sink->missing('documents', 'missing_file', $absent);
        }
    }
}
