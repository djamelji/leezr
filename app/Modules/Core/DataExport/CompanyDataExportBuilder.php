<?php

namespace App\Modules\Core\DataExport;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
    /**
     * ADR-982 (O1) — 2 : the datasets listed in ArchiveConformity::LEGACY_UNGUARDED are guarded by the application's own
     * permission (recorded in guarded_datasets). An archive without it was built when they were not.
     */
    public const DATASET_RIGHTS = 2;

    public const DOCUMENT_PROVENANCE = 2; // 2 (ADR-966.25) : the delivered documents are recorded, re-checked one by one

    private array $errors = [];

    private int $attempted = 0;

    public function __construct(private readonly Company $company) {}

    /**
     * @return array{path: string, size: int, manifest: array, guarded: list<string>, multi: bool, volumes: list<array>}
     *                                                                                                                   path : the single archive (v2) or index.zip (v3) ; volumes : every published file of the attempt (data volumes, then the index)
     */
    public function build(CompanyDataExport $export, ?\App\Core\DataExtract\ExtractLease $lease = null): array
    {
        $disk = Storage::disk($export->disk);
        $startedAt = now()->toIso8601String();
        $extractId = (string) Str::uuid();
        // ADR-974.2 / 974.4 : the artefacts of an attempt are its own directory — export / attempt / attempt identity ; a
        // direct build (no lease) gets a directory of its own too
        $base = $lease
            ? 'company-exports/'.$this->company->id.'/'.$export->id.'/a'.$lease->attempt.'-'.substr(hash('sha256', $lease->owner), 0, 16)
            : 'company-exports/'.$this->company->id.'/'.$extractId;
        $disk->makeDirectory($base);
        if ($lease) { // ADR-974.6 : the directory's owner, recorded by the engine itself (crossed with the database by the cleanup)
            \App\Core\DataExtract\ExtractOwnership::write($disk->path($base), $this->company->id, $export->id, $lease->attempt, substr(hash('sha256', $lease->owner), 0, 16));
        }
        $cfg = config('company_lifecycle.export');
        $target = (int) ($cfg['volume_target_bytes'] ?? 1 << 30);
        $sink = null;
        $volumes = new \App\Core\DataExtract\ArchiveVolumes($disk->path($base), $target, (int) ($cfg['max_volumes'] ?? 100), (int) ($cfg['max_total_bytes'] ?? PHP_INT_MAX),
            function (int $next, int $need) use (&$sink, $disk, $base) {
                $sink?->checkpoint(); // ADR-974.2 : possession before each new volume
                \App\Core\DataExtract\ExtractCapacity::assert($disk->path($base), $need); // ADR-974.4
            });
        $sink = new ExtractSink($volumes);
        $sink->lease = $lease;
        $sink->partBytes = $target;
        $sink->tempScope = \App\Core\DataExtract\ExtractTemp::scopeFor($lease ? $export->id : null, $lease?->attempt,
            $lease ? substr(hash('sha256', $lease->owner), 0, 16) : null, $lease ? null : $extractId);
        try {
            return $this->produce($export, $volumes, $base, $sink, $extractId, $startedAt);
        } catch (\Throwable $e) {
            // the attempt stops (lost possession, deadline, limit, withdrawal, failure) : its OWN unpublished files are removed
            // — never another attempt's
            $volumes->abandon();
            self::dropOwnedDirectory($disk->path($base)); // its marker last : nothing of the attempt left
            throw $e;
        }
    }

    /** an attempt directory left holding nothing but its ownership marker : both removed (never anything else) */
    public static function dropOwnedDirectory(string $absoluteDir): void
    {
        $left = array_values(array_diff(@scandir($absoluteDir) ?: [], ['.', '..']));
        if ($left === [\App\Core\DataExtract\ExtractOwnership::MARKER] && ! is_link($absoluteDir.'/'.$left[0])) {
            @unlink($absoluteDir.'/'.$left[0]);
        }
        if ($left === [] || $left === [\App\Core\DataExtract\ExtractOwnership::MARKER]) {
            @rmdir($absoluteDir);
        }
    }

    private function produce(CompanyDataExport $export, \App\Core\DataExtract\ArchiveVolumes $volumes, string $base, ExtractSink $sink, string $extractId, string $startedAt): array
    {
        $sink->holderId = ExposurePolicy::holder($export->recipient_user_id, $export->requested_by_user_id)?->id;
        $sink->origin = $export->origin;

        $guarded = [];
        $selfScopes = [];
        $delivered = []; // P1c-3 : the datasets produced for this recipient (never a withheld one) — described by the manifest v2
        foreach (DataExtractRegistry::datasets() as $dataset) {
            // ADR-982 (P2-c) : a personalised archive holds the chosen modules only — the rest is a declared exclusion (the
            // manifest says it was not asked), never a failure, never « partial »
            if (! \App\Modules\Core\DataExport\ExtractSelection::includes($export->selection, $dataset)) {
                $sink->exclude('dataset :key (:sensitivity)', 'not_selected : not part of the modules chosen for this archive', 'dataset_not_selected', ['key' => $dataset->key, 'sensitivity' => $dataset->sensitivity]);

                continue;
            }
            if (ExposurePolicy::isGuarded($dataset) || $export->origin === CompanyDataExport::ORIGIN_MEMBER) { // P2 : a member's request checks every dataset
                // P1b-7 (ADR-966.8) : re-read before EACH locked dataset — a revocation or a lost right during the build counts
                if ($export->exists && $export->refresh()->status !== CompanyDataExport::RUNNING) { // a stored export only (not a direct build)
                    throw new ExportWithdrawn; // build() removes the attempt's files
                }
                if ($refusal = ExposurePolicy::refusal($dataset, $this->company, ExposurePolicy::holder($export->recipient_user_id, $export->requested_by_user_id), $export->origin)) {
                    // a withholding DECIDED by policy is a declared exclusion (like the historical ones), not a delivery failure :
                    // it does not make the archive « partial », and it is never counted as recoverable (ADR-966.9)
                    [$code, $reason] = match ($refusal) {
                        ExposurePolicy::LOCKED => ['locked_by_policy', 'locked_by_policy : not opened by the owner\'s exposure policy'],
                        ExposurePolicy::PERIMETER => ['perimeter_denied', 'perimeter_denied : the recipient does not see the whole company in this domain'],
                        ExposurePolicy::UNDECLARED => ['scope_undeclared', 'scope_undeclared : the dataset does not declare whom its data is about'],
                        ExposurePolicy::INDIVIDUAL => ['individual_scope', 'individual_scope : data of one person, never in a company archive'],
                        ExposurePolicy::OWNER_ONLY => ['owner_only', 'owner_only : no business permission opens it, reserved to the owner'],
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
            throw new \App\Core\DataExtract\AllDatasetsFailed('every dataset failed'); // build() removes the attempt's files
        }
        $missing = $sink->missing;
        foreach ($this->errors as $e) {
            $missing[] = ['part' => $e['part'], 'reason' => $e['reason'], 'count' => null];
        }

        // the standing exclusions of every archive (stable codes ; texts in the archive language, P1c-3 bis)
        $standing = new ExtractSink(new \ZipArchive);
        $standing->exclude('passwords, two-factor secrets, sessions, API tokens', 'security secrets — never exported', 'security_secrets');
        $standing->exclude('IP addresses and user agents of the audit log', 'technical connection data of individual users', 'audit_connection_data');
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

        $context = ['id' => $extractId, 'requested_at' => $export->created_at?->toIso8601String() ?? $startedAt, 'started_at' => $startedAt,
            'recipient' => $export->recipient_user_id !== null && $export->recipient_user_id !== $export->requested_by_user_id ? 'designated_recipient' : 'owner',
            'timezone' => $manifest['timezone'], 'failed' => array_column($this->errors, 'part')];
        $sink->dataset = null;
        $M = \App\Core\DataExtract\ExtractManifest::class;
        $encode = fn (array $m) => json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $done = $volumes->finish(
            // mono : EXACTLY the historical archive (contract v2) — manifest and readme are entries too ; SHA256SUMS covers all but itself
            function (\App\Core\DataExtract\ArchiveVolumes $v) use (&$manifest, $delivered, $sink, $context, $M, $encode) {
                $manifest += $M::sections($delivered, $sink, $context + ['finished_at' => now()->toIso8601String()]);
                $sink->put('manifest.json', $encode($manifest));
                $sink->put($M::README, $M::readme($manifest));
                $v->addString($M::CHECKSUMS, $M::checksums($sink->entries));
                $sink->checkpoint(); // ADR-974.2 : before the (blocking) close
            },
            // multi (v3) : every data volume closed and hashed ; the index holds the global manifest, the readme and the global
            // SHA256SUMS (business files + manifest + readme). index.zip's own fingerprint is recorded outside it (no loop).
            function (\ZipArchive $index, array $closed) use (&$manifest, $delivered, $sink, $context, $M, $encode) {
                $sink->checkpoint();
                $manifest['format_version'] = $M::VERSION_MULTI;
                $manifest += $M::sections($delivered, $sink, $context + ['finished_at' => now()->toIso8601String(), 'version' => $M::VERSION_MULTI]);
                $manifest['volumes'] = [
                    'index' => $M::INDEX,
                    'data' => array_map(fn ($v) => ['number' => $v['number'], 'name' => $v['name'], 'bytes' => $v['bytes'], 'sha256' => $v['sha256'], 'entries' => $v['entries']], $closed),
                    'reconstruction' => \App\Core\DataExtract\ExtractText::t('manifest.reconstruction', 'extract every volume and :index into the same folder', ['index' => $M::INDEX]),
                    'integrity_files' => \App\Core\DataExtract\ArchiveVolumes::INTEGRITY_DIR.'/volume-NNN/{VOLUME.txt,SHA256SUMS}',
                ];
                $manifest['integrity']['covers'] = \App\Core\DataExtract\ExtractText::t('manifest.covers_multi', 'every business file of every volume, plus manifest.json and :readme of the index ; not :sums itself nor the per-volume control files (:dir), which each volume checks on its own', ['readme' => $M::README, 'sums' => $M::CHECKSUMS, 'dir' => \App\Core\DataExtract\ArchiveVolumes::INTEGRITY_DIR]);
                $json = $encode($manifest);
                $readme = $M::readme($manifest);
                $index->addFromString('manifest.json', $json);
                $index->addFromString($M::README, $readme);
                $all = $sink->entries + ['manifest.json' => ['sha256' => hash('sha256', $json)], $M::README => ['sha256' => hash('sha256', $readme)]];
                $index->addFromString($M::CHECKSUMS, $M::checksums($all));
            },
        );
        $sink->checkpoint(); // ADR-974.2 : after the last close — an expiry during it forbids the publication

        $files = array_map(fn ($v) => ['role' => 'data', 'number' => $v['number'], 'name' => $v['name'], 'path' => $base.'/'.$v['name'], 'bytes' => $v['bytes'], 'sha256' => $v['sha256'], 'entries' => $v['entries']], $done['volumes']);
        if ($done['multi']) {
            $files[] = ['role' => 'index', 'number' => 0, 'name' => $done['index']['name'], 'path' => $base.'/'.$done['index']['name'], 'bytes' => $done['index']['bytes'], 'sha256' => $done['index']['sha256'], 'entries' => 3];
        }
        $main = $done['multi'] ? end($files) : $files[0];

        // guarded : the datasets delivered whose delivery depends on the recipient (confidential / sensitive, or a business permission), kept with the export (not in the archive's manifest,
        // unchanged until v2) and re-checked at download (ADR-966.8, ADR-966.10)
        return ['path' => $main['path'], 'size' => $main['bytes'], 'manifest' => $manifest, 'guarded' => $guarded, 'self_scopes' => $selfScopes,
            'document_provenance' => self::DOCUMENT_PROVENANCE, 'dataset_rights' => self::DATASET_RIGHTS, 'delivered_documents' => array_keys($sink->delivered),
            'multi' => $done['multi'], 'volumes' => $files];
    }

    private function attempt(string $part, callable $fn): void
    {
        $this->attempted++;
        try {
            $fn();
        } catch (\App\Core\DataExtract\LeaseLost|\App\Core\DataExtract\LeaseDeadline|\App\Core\DataExtract\ExtractArchiveFailure $e) { // ADR-974.4 : the archive itself failed : fatal
            throw $e; // ADR-974.2 : not a dataset failure — the whole attempt stops
        } catch (\Throwable $e) {
            if (\App\Core\DataExtract\ExtractFailure::lostConnection($e)) {
                throw $e; // ADR-974.5 : the database is gone — an infrastructure failure of the attempt, never one dataset's (a new attempt may succeed)
            }
            report($e);
            $this->errors[] = ['part' => $part, 'reason' => 'generation_failed']; // the message may hold internals : not exported
        }
    }
}
