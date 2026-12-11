<?php

namespace App\Core\Documents\Payslip;

use App\Core\Documents\DocumentProcessingPipeline;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;

/**
 * ADR-762 / ADR-763 (DMS M5/M5.1) — ingestion d'un lot : extraction ZIP, lecture des PAGES source
 * (matricule/période par page, best-effort OCR), DÉCOUPAGE multipage par le segmenteur, puis
 * reconstitution + rapprochement via le service. Les frontières incertaines restent en revue.
 */
class PayslipIngestor
{
    public function __construct(
        private readonly PayslipImportService $import,
        private readonly PayslipBatchValidator $validator,
    ) {
    }

    public function ingest(PayslipImportBatch $batch): PayslipImportBatch
    {
        $batch->update(['status' => PayslipImportBatch::STATUS_PROCESSING]);
        $dir = "payslip-imports/{$batch->company_id}/{$batch->id}";
        $errors = [];

        // 1. Rassemble les PDF sources (PDF direct ou extraits d'une archive).
        $sources = [];
        foreach (Storage::disk('local')->files($dir) as $sourcePath) {
            if (! str_contains(basename($sourcePath), 'source-')) {
                continue;
            }
            $abs = Storage::disk('local')->path($sourcePath);
            try {
                $magic = $this->validator->magic($abs);
                if ($magic === 'pdf') {
                    $sources[] = $sourcePath;
                } elseif ($magic === 'zip') {
                    $sources = array_merge($sources, $this->extractZipPdfs($abs, $dir));
                }
            } catch (\Throwable $e) {
                $errors[] = ['file' => basename($sourcePath), 'error' => mb_substr($e->getMessage(), 0, 300)];
            }
        }

        // 2. QUOTA EFFECTIF : nombre total de pages du lot plafonné (bloque le traitement si dépassé).
        $totalPages = 0;
        foreach ($sources as $relPath) {
            try {
                $totalPages += (new Fpdi())->setSourceFile(Storage::disk('local')->path($relPath));
            } catch (\Throwable) {
            }
        }
        if ($totalPages > PayslipQuotaUsage::MAX_PAGES_PER_BATCH) {
            $batch->update([
                'status' => PayslipImportBatch::STATUS_FAILED,
                'errors' => [['quota' => 'Batch exceeds the page limit ('.PayslipQuotaUsage::MAX_PAGES_PER_BATCH.').', 'pages' => $totalPages]],
                'processed_at' => now(),
            ]);

            return $batch->fresh();
        }

        // 3. Lit les pages (identifiants par page).
        $pages = [];
        $pagesProcessed = 0;
        $ocrPages = 0;
        foreach ($sources as $relPath) {
            try {
                $abs = Storage::disk('local')->path($relPath);
                $pdf = new Fpdi();
                $count = $pdf->setSourceFile($abs);
                for ($p = 1; $p <= $count; $p++) {
                    $extracted = $this->extractPageText($abs, $p);
                    $text = $extracted['text'];
                    $ocrPages += $extracted['ocr_ran'] ? 1 : 0;
                    $ids = $this->import->extractIdentifiers($text);
                    $pages[] = [
                        'source_file_path' => $relPath, 'page_no' => $p,
                        'matricule' => $ids['matricule'], 'period' => $ids['period'],
                        'page_index' => $ids['page_index'] ?? null, 'page_total' => $ids['page_total'] ?? null,
                        'is_blank' => trim($text) === '', 'name' => $ids['name'],
                        'text_source' => $extracted['source'],
                    ];
                    $pagesProcessed++;
                }
            } catch (\Throwable $e) {
                $errors[] = ['file' => basename($relPath), 'error' => mb_substr($e->getMessage(), 0, 300)];
                Log::warning('[dms.payslip] ingest error', ['batch' => $batch->id, 'error' => $e->getMessage()]);
            }
        }

        // 3. Découpe + reconstitution + matching.
        if ($pages) {
            $this->import->buildSegments($batch, $pages);
        }

        PayslipQuotaUsage::bump($batch->company_id, filesImported: count($sources), pagesProcessed: $pagesProcessed, ocrPages: $ocrPages);

        $batch->update([
            'status' => PayslipImportBatch::STATUS_REVIEW,
            'items_total' => $batch->items()->count(),
            'errors' => $errors ?: null,
            'processed_at' => now(),
        ]);

        return $batch->fresh();
    }

    /** Extrait les PDF d'une archive vers des fichiers sources (pour reconstitution ultérieure). */
    private function extractZipPdfs(string $absZip, string $dir): array
    {
        $out = [];
        $zip = new \ZipArchive();
        if ($zip->open($absZip) !== true) {
            return $out;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! str_ends_with(strtolower((string) $name), '.pdf')) {
                continue;
            }
            $content = $zip->getFromIndex($i);
            $rel = $dir.'/source-zip-'.$i.'.pdf';
            app(\App\Core\Storage\TenantStorage::class)->writeContents(\App\Core\Models\Company::query()->findOrFail((int) explode('/', $dir)[1]), 'local', $rel, $content, 'payroll', \App\Core\Storage\StoragePurpose::SystemMandatory); // ADR-963 (re-ingest = in place)
            if ($this->validator->magic(Storage::disk('local')->path($rel)) === 'pdf') {
                $out[] = $rel;
            }
        }
        $zip->close();

        return $out;
    }

    /**
     * Text of one page, through the shared DocumentProcessingPipeline (text layer first, OCR fallback).
     * ADR-767: the previous code probed a method that did not exist (`method_exists` guard) and silently
     * returned '' for every page. An unreadable page still yields '' → it stays in review (safe default).
     *
     * @return array{text: string, source: string, ocr_ran: bool}
     */
    private function extractPageText(string $absPdf, int $page): array
    {
        $result = app(DocumentProcessingPipeline::class)->extractTextFromPdf($absPdf, $page);

        return ['text' => (string) $result['text'], 'source' => (string) $result['source'], 'ocr_ran' => (bool) $result['ocr_ran']];
    }
}
