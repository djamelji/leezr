<?php

namespace App\Modules\Core\DataExport;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * ADR-845 (Leezr 4.2 M8) — builds the full data archive of ONE company (ZIP on the private disk) : one CSV per dataset
 * (UTF-8 + BOM, « ; »), the authorised document files, and `manifest.json` describing every file (format, rows, period),
 * the exclusions and the datasets that failed (partial failure never hides data : the archive is still produced and the
 * manifest says what is missing).
 *
 * P1a (Data Extract Engine) — the datasets are no longer listed here : every module declares its own (manifest key
 * `dataExtract`, App\Core\DataExtract\DataExtractRegistry) and this builder only orchestrates them, in archive order,
 * one isolated attempt per dataset. The archive is identical to the historical one (tests/Support/Legacy).
 *
 * Every query filters `company_id` explicitly (in each provider). Never exported : password hashes, 2FA secrets, tokens,
 * sessions, API keys, IP addresses / user agents of the audit log, other companies' data.
 */
class CompanyDataExportBuilder
{
    private array $errors = [];

    private int $attempted = 0;

    public function __construct(private readonly Company $company) {}

    /** @return array{path: string, size: int, manifest: array} */
    public function build(CompanyDataExport $export): array
    {
        $disk = Storage::disk($export->disk);
        $relative = 'company-exports/'.$this->company->id.'/'.Str::uuid().'.zip';
        $disk->makeDirectory(dirname($relative));
        $zip = new ZipArchive;
        if ($zip->open($disk->path($relative), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('archive could not be created');
        }
        $sink = new ExtractSink($zip);

        foreach (DataExtractRegistry::datasets() as $dataset) {
            $this->attempt($dataset->part(), fn () => ($dataset->produce)($this->company, $sink));
        }

        // ADR-846 : nothing usable produced → total failure (the caller marks the export failed, keeps every other archive)
        if (count($this->errors) === $this->attempted) {
            $zip->close();
            $disk->delete($relative);
            throw new \RuntimeException('every dataset failed');
        }
        $missing = $sink->missing;
        foreach ($this->errors as $e) {
            $missing[] = ['part' => $e['part'], 'reason' => $e['reason'], 'count' => null];
        }

        $exclusions = array_merge([
            ['what' => 'passwords, two-factor secrets, sessions, API tokens', 'reason' => 'security secrets — never exported'],
            ['what' => 'IP addresses and user agents of the audit log', 'reason' => 'technical connection data of individual users'],
            ['what' => 'previous versions of documents', 'reason' => 'only the current version of each document is exported'],
            ['what' => 'social declarations (DSN) files', 'reason' => 'available from Payroll › DSN, filed with the authorities'],
            ['what' => 'files still in antivirus quarantine', 'reason' => 'not verified'],
        ], $sink->exclusions);

        $manifest = [
            'format_version' => 1,
            'company' => ['id' => $this->company->id, 'name' => $this->company->name],
            'generated_at' => now()->toIso8601String(),
            'requested_by_user_id' => $export->requested_by_user_id,
            'timezone' => $this->company->market?->timezone ?: config('app.timezone'),
            'encoding' => 'CSV UTF-8 with BOM, separator « ; », durations in minutes, amounts in the invoice currency',
            'files' => $sink->files,
            'exclusions' => $exclusions,
            'errors' => $this->errors,
            'outcome' => $missing ? 'partial' : 'complete',
            'missing' => $missing,
            'retention_policy' => config('company_lifecycle.retention.markets.'.($this->company->market_key ?? ''), null),
        ];
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->close();

        return ['path' => $relative, 'size' => $disk->size($relative), 'manifest' => $manifest];
    }

    private function attempt(string $part, callable $fn): void
    {
        $this->attempted++;
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
            $this->errors[] = ['part' => $part, 'reason' => 'generation_failed']; // the message may hold internals : not exported
        }
    }
}
