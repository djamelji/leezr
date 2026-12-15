<?php

namespace App\Core\Documents\Services;

use App\Core\Documents\DocumentTemplate;
use Illuminate\Support\Str;

/**
 * Generates PDF from a DocumentTemplate + resolved variables.
 *
 * Uses strict regex parser for variable substitution (never Blade::render).
 * HTML-escapes all values by default for security.
 * Missing variables render as empty string (logged in generation_snapshot).
 */
class DocumentPdfGenerator
{
    /**
     * Generate a PDF and store it.
     *
     * @return array{file_path: string, file_size_bytes: int}
     */
    public function generate(DocumentTemplate $template, array $variables, int $companyId,
        \App\Core\Storage\StoragePurpose $purpose = \App\Core\Storage\StoragePurpose::SystemOptional): array
    {
        $pdfContent = $this->renderPdf($template, $variables);

        // 3. Store in structured path
        $disk = config('documents.generated_disk', 'local');
        $date = now();
        $uuid = Str::uuid();
        $relativePath = "documents/generated/{$companyId}/{$date->format('Y')}/{$date->format('m')}/{$uuid}.pdf";

        // ADR-963 — canonical write : counted ; blocked by the quota only for a generation that is NOT needed by an
        // obligation (the caller states the purpose ; an unqualified generation is optional, hence blockable)
        $stored = app(\App\Core\Storage\TenantStorage::class)->putContents(\App\Core\Models\Company::query()->findOrFail($companyId),
            $disk, $relativePath, $pdfContent, 'generated', $purpose);

        return [
            'file_path' => $relativePath,
            'file_size_bytes' => (int) $stored->size_bytes,
        ];
    }

    /**
     * W-CONTRACT-2 (ADR-648) — rend le PDF en MÉMOIRE via le MÊME pipeline que la génération
     * définitive (renderHtml + dompdf), sans persistance. Utilisé par l'aperçu PDF fidèle : garantit
     * que l'aperçu correspond exactement au document émis.
     */
    public function renderPdf(DocumentTemplate $template, array $variables): string
    {
        $html = $this->renderHtml($template, $variables);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html);
        $pdf->setPaper($template->paper_size ?? 'a4', $template->paper_orientation ?? 'portrait');

        return $pdf->output();
    }

    /**
     * Render the complete HTML document from template parts + variables.
     */
    public function renderHtml(DocumentTemplate $template, array $variables): string
    {
        $header = $this->substituteVariables($template->header_html ?? '', $variables);
        $body = $this->substituteVariables($template->body_html ?? '', $variables);
        $footer = $this->substituteVariables($template->footer_html ?? '', $variables);

        // MF-5 — the header and the footer repeat on EVERY page : dompdf repeats `position: fixed` elements placed
        // before the flow, inside the page margin reserved for them (they never overlap the text). A template
        // without header or footer keeps the plain margins.
        $hasHeader = trim(strip_tags($header, '<img>')) !== '';
        $hasFooter = trim(strip_tags($footer, '<img>')) !== '';
        $top = $hasHeader ? 38 : 20;
        $bottom = $hasFooter ? 28 : 20;
        $headerBlock = $hasHeader ? "<div class=\"header\">{$header}</div>" : '';
        $footerBlock = $hasFooter ? "<div class=\"footer\">{$footer}</div>" : '';

        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="utf-8">
            <style>
                @page { margin: {$top}mm 15mm {$bottom}mm 15mm; }
                body { font-family: DejaVu Sans, sans-serif; font-size: 11pt; line-height: 1.5; color: #333; }
                .header { position: fixed; top: -30mm; left: 0; right: 0; height: 26mm; overflow: hidden; }
                .footer { position: fixed; bottom: -20mm; left: 0; right: 0; height: 16mm; overflow: hidden; font-size: 9pt; color: #888; text-align: center; }
                .header img, .footer img { max-height: 22mm; }
                .body img { max-width: 100%; }
                table { width: 100%; border-collapse: collapse; }
                th, td { padding: 6px 8px; text-align: left; vertical-align: top; }
                tr { page-break-inside: avoid; }
                thead { display: table-header-group; }
                .text-right { text-align: right; }
                .text-center { text-align: center; }
                .font-bold { font-weight: bold; }
                .mt-4 { margin-top: 16px; }
                .mb-4 { margin-bottom: 16px; }
            </style>
        </head>
        <body>
            {$headerBlock}
            {$footerBlock}
            <div class="body">{$body}</div>
        </body>
        </html>
        HTML;
    }

    /**
     * Substitute {{ variable }} placeholders with HTML-escaped values.
     *
     * Uses strict regex: /\{\{\s*([\w.]+)\s*\}\}/
     * - Only word chars and dots allowed in variable names
     * - HTML-escapes all values by default
     * - Missing variables → empty string
     */
    public function substituteVariables(string $html, array $variables): string
    {
        $html = ConditionalClauses::compose($html, $variables); // ADR-934 : conditional clauses first

        return preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', function ($matches) use ($variables) {
            $key = $matches[1];
            $value = $variables[$key] ?? '';

            return e($value); // HTML-escape via Laravel helper
        }, $html);
    }
}
