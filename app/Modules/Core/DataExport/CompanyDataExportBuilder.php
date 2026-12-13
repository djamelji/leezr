<?php

namespace App\Modules\Core\DataExport;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExposurePolicy;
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
    /**
     * P1c-1 (ADR-966.19) — version of the document provenance rules an archive was built with (kept with the export, not in
     * the archive). An archive holding documents without it was built before every document inherited its domain's
     * restrictions : its conformity cannot be shown, so it is never downloaded again (a new archive is generated instead).
     */
    public const DOCUMENT_PROVENANCE = 2; // 2 (ADR-966.25) : the delivered documents are recorded, re-checked one by one

    private array $errors = [];

    private int $attempted = 0;

    public function __construct(private readonly Company $company) {}

    /** @return array{path: string, size: int, manifest: array, guarded: list<string>} */
    public function build(CompanyDataExport $export, ?\App\Core\DataExtract\ExtractLease $lease = null): array
    {
        $disk = Storage::disk($export->disk);
        $startedAt = now()->toIso8601String();
        $extractId = (string) Str::uuid();
        // ADR-974.2 (P1c-5.4b) : the artefacts of an attempt are its own — export / attempt / attempt identity ; a direct build
        // (no lease) keeps the historical location
        $relative = $lease
            ? 'company-exports/'.$this->company->id.'/'.$export->id.'/a'.$lease->attempt.'-'.substr(hash('sha256', $lease->owner), 0, 16).'.zip'
            : 'company-exports/'.$this->company->id.'/'.$extractId.'.zip';
        $disk->makeDirectory(dirname($relative));
        $zip = new ZipArchive;
        if ($zip->open($disk->path($relative), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('archive could not be created');
        }
        $sink = new ExtractSink($zip);
        $sink->lease = $lease;
        try {
            return $this->produce($export, $disk, $relative, $zip, $sink, $extractId, $startedAt);
        } catch (\App\Core\DataExtract\LeaseLost|\App\Core\DataExtract\LeaseDeadline $e) {
            // the attempt stops : its OWN unpublished archive is discarded (never another attempt's file)
            try {
                $zip->unchangeAll();
                $zip->close();
            } catch (\Throwable) {
                // already closed
            }
            $disk->delete($relative);
            throw $e;
        }
    }

    private function produce(CompanyDataExport $export, $disk, string $relative, ZipArchive $zip, ExtractSink $sink, string $extractId, string $startedAt): array
    {
        $sink->holderId = ExposurePolicy::holder($export->recipient_user_id, $export->requested_by_user_id)?->id;

        $guarded = [];
        $selfScopes = [];
        $delivered = []; // P1c-3 : the datasets produced for this recipient (never a withheld one) — described by the manifest v2
        foreach (DataExtractRegistry::datasets() as $dataset) {
            if (ExposurePolicy::isGuarded($dataset)) {
                // P1b-7 (ADR-966.8) : re-read before EACH locked dataset — a revocation or a lost right during the build counts
                if ($export->exists && $export->refresh()->status !== CompanyDataExport::RUNNING) { // a stored export only (not a direct build)
                    $zip->close();
                    $disk->delete($relative);
                    throw new ExportWithdrawn;
                }
                if ($refusal = ExposurePolicy::refusal($dataset, $this->company, ExposurePolicy::holder($export->recipient_user_id, $export->requested_by_user_id))) {
                    // a withholding DECIDED by policy is a declared exclusion (like the historical ones), not a delivery failure :
                    // it does not make the archive « partial », and it is never counted as recoverable (ADR-966.9)
                    [$code, $reason] = match ($refusal) {
                        ExposurePolicy::LOCKED => ['locked_by_policy', 'locked_by_policy : not opened by the owner\'s exposure policy'],
                        ExposurePolicy::PERIMETER => ['perimeter_denied', 'perimeter_denied : the recipient does not see the whole company in this domain'],
                        ExposurePolicy::UNDECLARED => ['scope_undeclared', 'scope_undeclared : the dataset does not declare whom its data is about'],
                        ExposurePolicy::INDIVIDUAL => ['individual_scope', 'individual_scope : data of one person, never in a company archive'],
                        default => ['permission_denied', 'permission_denied : the recipient does not hold the required permission'],
                    };
                    $sink->exclude('dataset :key (:sensitivity)', $reason, "dataset_$code", ['key' => $dataset->key, 'sensitivity' => $dataset->sensitivity]);

                    continue;
                }
                $guarded[] = $dataset->key;
                if (($print = ExposurePolicy::selfFingerprint($dataset, $this->company, $sink->holderId)) !== null) {
                    $selfScopes[$dataset->key] = $print;
                }
            }
            $sink->checkpoint(); // ADR-974.2 : before each dataset
            $sink->dataset = $dataset->key;
            $this->attempt($dataset->part(), fn () => ($dataset->produce)($this->company, $sink));
            $sink->dataset = null;
            $delivered[] = $dataset;
        }

        // P1c-1 (ADR-966.19) : a delivered document inherited the restrictions of the datasets that claim it — they are
        // re-checked at download exactly like a guarded dataset (and their « never about the recipient » fingerprint too)
        $byKey = collect(DataExtractRegistry::datasets())->keyBy('key');
        foreach (array_keys($sink->inherited) as $key) {
            if (! in_array($key, $guarded, true) && isset($byKey[$key])) {
                $guarded[] = $key;
                if (($print = ExposurePolicy::selfFingerprint($byKey[$key], $this->company, $sink->holderId)) !== null) {
                    $selfScopes[$key] = $print;
                }
            }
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

        // the standing exclusions of every archive (stable codes ; texts in the archive language, P1c-3 bis)
        $standing = new ExtractSink(new \ZipArchive);
        $standing->exclude('passwords, two-factor secrets, sessions, API tokens', 'security secrets — never exported', 'security_secrets');
        $standing->exclude('IP addresses and user agents of the audit log', 'technical connection data of individual users', 'audit_connection_data');
        $standing->exclude('previous versions of documents', 'only the current version of each document is exported', 'document_versions');
        $standing->exclude('social declarations (DSN) files', 'available from Payroll › DSN, filed with the authorities', 'dsn_files');
        $standing->exclude('files still in antivirus quarantine', 'not verified', 'quarantined_files');
        $exclusions = array_merge($standing->exclusions, $sink->exclusions);

        $manifest = [
            'format_version' => \App\Core\DataExtract\ExtractManifest::VERSION, // ADR-966.27 : v1 keys unchanged, v2 sections added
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

        $manifest += \App\Core\DataExtract\ExtractManifest::sections($delivered, $sink, [
            'id' => $extractId, 'requested_at' => $export->created_at?->toIso8601String() ?? $startedAt, 'started_at' => $startedAt, 'finished_at' => now()->toIso8601String(),
            'recipient' => $export->recipient_user_id !== null && $export->recipient_user_id !== $export->requested_by_user_id ? 'designated_recipient' : 'owner',
            'timezone' => $manifest['timezone'], 'failed' => array_column($this->errors, 'part'),
        ]);
        // P1c-3 : manifest and readme are archive entries too — hashed with the rest ; SHA256SUMS covers all but itself
        $sink->dataset = null;
        $sink->put('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $sink->put(\App\Core\DataExtract\ExtractManifest::README, \App\Core\DataExtract\ExtractManifest::readme($manifest));
        $zip->addFromString(\App\Core\DataExtract\ExtractManifest::CHECKSUMS, \App\Core\DataExtract\ExtractManifest::checksums($sink->entries));
        $sink->checkpoint(); // ADR-974.2 : before the (blocking) close
        $zip->close();
        $sink->checkpoint(); // and after it : an expiry during the close forbids the publication

        // guarded : the datasets delivered whose delivery depends on the recipient (confidential / sensitive, or a business permission), kept with the export (not in the archive's manifest,
        // unchanged until v2) and re-checked at download (ADR-966.8, ADR-966.10)
        return ['path' => $relative, 'size' => $disk->size($relative), 'manifest' => $manifest, 'guarded' => $guarded, 'self_scopes' => $selfScopes,
            'document_provenance' => self::DOCUMENT_PROVENANCE, 'delivered_documents' => array_keys($sink->delivered)];
    }

    private function attempt(string $part, callable $fn): void
    {
        $this->attempted++;
        try {
            $fn();
        } catch (\App\Core\DataExtract\LeaseLost|\App\Core\DataExtract\LeaseDeadline $e) {
            throw $e; // ADR-974.2 : not a dataset failure — the whole attempt stops
        } catch (\Throwable $e) {
            report($e);
            $this->errors[] = ['part' => $part, 'reason' => 'generation_failed']; // the message may hold internals : not exported
        }
    }
}
