<?php

namespace App\Modules\Core\DataExport;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\DataExtract\ExtractMachineLock;
use App\Core\DataExtract\ExtractOwnership;
use App\Core\DataExtract\ExtractTemp;
use App\Core\DataExtract\SafeDirectory;
use App\Core\Storage\StoredFile;
use App\Core\Storage\StoredFileReferences;
use App\Core\Storage\TenantStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-974.6 (P1c-5.7) — THE secure cleanup of the Data Extract artefacts (one engine, run by company-exports:reconcile ;
 * a delivery also runs S1 for its own export once it holds the machine lock). Four sources :
 *  S1  the directories of interrupted attempts recorded in abandoned_artifacts (under the machine lock) ;
 *  S2  the published files of CLOSED extractions (revoked, expired, failed) whose release did not complete, and the
 *      historical single archives no available extraction uses — always through TenantStorage::release() (deleted, then
 *      uncounted ; a business reference is never bypassed) ;
 *  S3  a bounded physical sweep of company-exports/{company}/{export}/a{n}-{artefact} (under the machine lock) : a
 *      directory is removed only when its ownership is demonstrated (database + ownership marker or proven historical
 *      convention) and nothing published, registered or alive uses it ;
 *  S4  a bounded sweep of the engine's private temporary root (under the machine lock).
 * Nothing is ever removed recursively or from a path taken as is from a column (SafeDirectory : one level, expected
 * names, no link followed). When in doubt : keep and report.
 *
 * Outcomes : cleaned (removal and accounting confirmed) · deferred (lock busy, too recent, retry delay running — never a
 * failure) · protected (in use / published) · unproven (not the engine's to judge : kept, counted) · unsafe (ownership or
 * safety not demonstrated : kept, reported at once) · failed (an allowed operation really failed : retried after a capped
 * progressive delay, reported after `report_after_failures`). Dry-run : the same decisions, nothing changed — no
 * deletion, no release, no state, no cursor, no issue row.
 */
final class CompanyDataExportCleaner
{
    public const ATTEMPT_DIR = '#^company-exports/([0-9]+)/([0-9]+)/a([0-9]+)-([0-9a-f]{16})$#';

    public const PUBLISHED_FILE = '#^(company-exports/([0-9]+)/([0-9]+)/a([0-9]+)-([0-9a-f]{16}))/(volume-[0-9]{3}|index)\.zip$#';

    public const LEGACY_FILE = '#^company-exports/([0-9]+)/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.zip$#';

    /** what an attempt directory may hold : its volumes, its index, libzip's temporaries next to them, the marker */
    public const ATTEMPT_FILES = ['/^volume-[0-9]{3}\.zip$/', '/^index\.zip$/', '/^(volume-[0-9]{3}|index)\.zip\.[A-Za-z0-9]{6,}$/', '/^\.leezr-owner\.json$/'];

    private const COUNTERS = ['scanned' => 0, 'candidates' => 0, 'cleaned' => 0, 'deletable' => 0, 'deferred' => 0, 'protected' => 0,
        'unproven' => 0, 'unsafe' => 0, 'failed' => 0, 'bytes_removed' => 0, 'storage_reconciled_bytes' => 0];

    private array $report = [];

    private bool $dry = false;

    private float $deadline = INF;

    private array $cfg;

    public function __construct(private readonly TenantStorage $storage)
    {
        $this->cfg = (array) config('company_lifecycle.export.cleanup', []) + ['batch' => 200, 'sweep_directories' => 200, 'max_seconds' => 60,
            'min_age_seconds' => 3600, 'report_after_failures' => 3, 'retry_base_seconds' => 300, 'retry_cap_seconds' => 21600];
        $this->reset();
    }

    /**
     * One pass. $lock : the machine lock held by the caller (null : busy — S1, S3, S4 are deferred ; S2 needs no lock :
     * a closed extraction's files are no generation's).
     *
     * @return array{dry_run: bool, sources: array<string, array<string, int>>, attention: int, duration_ms: int, legacy_temp?: array}
     */
    public function run(?ExtractMachineLock $lock, bool $dryRun = false): array
    {
        $this->reset();
        $this->dry = $dryRun;
        $start = microtime(true);
        $this->deadline = $start + max(1, (int) $this->cfg['max_seconds']);
        if ($lock !== null) {
            foreach (CompanyDataExport::whereNotNull('abandoned_artifacts')->orderBy('id')->limit((int) $this->cfg['batch'])->get() as $e) {
                $this->abandoned($e);
            }
        } else {
            $this->report['s1']['deferred'] += CompanyDataExport::whereNotNull('abandoned_artifacts')->count();
        }
        $this->closedFiles();
        if ($lock !== null) {
            $this->sweepAttempts();
            $this->sweepTemp();
        } else {
            $this->report['s3']['deferred']++;
            $this->report['s4']['deferred']++;
        }
        $out = ['dry_run' => $dryRun, 'sources' => $this->report, 'attention' => $this->attention(), 'duration_ms' => (int) round((microtime(true) - $start) * 1000)];
        if ($dryRun) {
            $out['legacy_temp'] = $this->legacyTemp(); // report only : never swept
        }

        return $out;
    }

    /** S1 for one extraction (a delivery that just acquired the machine lock) */
    public function cleanAbandoned(CompanyDataExport $export, ExtractMachineLock $proof): int
    {
        $before = $this->report['s1']['cleaned'];
        $this->abandoned($export);

        return $this->report['s1']['cleaned'] - $before;
    }

    /** open issues that need a human : any unsafe finding, a failure repeated report_after_failures times — unless acknowledged */
    public function attention(): int
    {
        return DB::table('data_extract_cleanup_issues')->whereNull('resolved_at')->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->where('state', 'unsafe')->orWhere('failures', '>=', (int) $this->cfg['report_after_failures']))->count();
    }

    // ── S1 ────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function abandoned(CompanyDataExport $export): void
    {
        $fs = Storage::disk($export->disk);
        foreach ((array) ($export->abandoned_artifacts ?? []) as $dir) {
            $r = &$this->report['s1'];
            $r['scanned']++;
            $r['candidates']++;
            if (! is_string($dir) || ! preg_match(self::ATTEMPT_DIR, $dir, $m) || (int) $m[1] !== $export->company_id || (int) $m[2] !== $export->id
                || (int) $m[3] < 1 || (int) $m[3] > (int) $export->attempt) {
                // a reference the engine could not have written : never followed — forgotten, reported
                $this->unsafe('s1', 'export:'.$export->id.':'.substr(hash('sha256', (string) json_encode($dir)), 0, 16), $export, 'reference_invalid');
                $this->forget($export, $dir);

                continue;
            }
            if ($this->deferredByDelay('s1', $dir)) {
                continue;
            }
            if ($this->inUse($dir, $export->disk)) {
                $this->unsafe('s1', $dir, $export, 'published_reference'); // an abandoned attempt that published : contradictory — kept

                continue;
            }
            if ($export->status === CompanyDataExport::RUNNING && (int) $m[3] === (int) $export->attempt && $export->lease_expires_at?->isFuture()) {
                $r['deferred']++; // the current attempt, alive

                continue;
            }
            $this->removeAttempt('s1', $fs->path(''), $dir, $m, $export, fn () => $this->forget($export, $dir));
        }
    }

    private function forget(CompanyDataExport $export, mixed $dir): void
    {
        if ($this->dry) {
            return;
        }
        DB::transaction(function () use ($export, $dir) {
            $row = CompanyDataExport::whereKey($export->id)->lockForUpdate()->first(['id', 'abandoned_artifacts']);
            $left = array_values(array_filter((array) ($row?->abandoned_artifacts ?? []), fn ($d) => $d !== $dir));
            CompanyDataExport::whereKey($export->id)->update(['abandoned_artifacts' => $left ? json_encode($left) : null]);
        });
    }

    // ── S2 ────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function closedFiles(): void
    {
        $closed = [CompanyDataExport::REVOKED, CompanyDataExport::EXPIRED, CompanyDataExport::FAILED];
        $volumes = CompanyDataExportVolume::whereNull('released_at')
            ->whereIn('company_data_export_id', CompanyDataExport::whereIn('status', $closed)->select('id'))
            ->orderBy('id')->limit((int) $this->cfg['batch'])->get();
        foreach ($volumes as $v) {
            if (microtime(true) > $this->deadline) {
                break;
            }
            $this->releaseVolume($v, $closed);
        }
        // registered archives of the engine that no available extraction uses : historical single archives, or a published
        // file whose volume row was never written (crash) — ownership from the registry + the path convention
        $files = StoredFile::query()->where('category', 'exports')->where('status', 'active')->where('path', 'like', 'company-exports/%')
            ->orderBy('id')->limit((int) $this->cfg['batch'])->get();
        foreach ($files as $f) {
            if (microtime(true) > $this->deadline) {
                break;
            }
            $this->releaseRegistered($f, $closed);
        }
    }

    private function releaseVolume(CompanyDataExportVolume $v, array $closed): void
    {
        $r = &$this->report['s2'];
        $r['scanned']++;
        $subject = 'volume:'.$v->id;
        $export = CompanyDataExport::find($v->company_data_export_id);
        if (! $export || ! in_array($export->status, $closed, true)) {
            $r['protected']++;

            return;
        }
        $r['candidates']++;
        if ($this->deferredByDelay('s2', $subject)) {
            return;
        }
        if (! preg_match(self::PUBLISHED_FILE, (string) $v->path, $m) || (int) $m[2] !== $export->company_id || (int) $m[3] !== $export->id
            || (int) $m[4] !== (int) $v->attempt || $v->disk !== $export->disk) {
            $this->unsafe('s2', $subject, $export, 'identity_mismatch');

            return;
        }
        if (! $this->releasable($v->disk, $v->path, $export->company_id, 's2', $subject, $export)) {
            return;
        }
        if ($this->dry) {
            $r['deletable']++;

            return;
        }
        if ($this->release($v->disk, $v->path, 's2', $subject, $export)) {
            CompanyDataExportVolume::whereKey($v->id)->whereNull('released_at')->update(['released_at' => now()]);
            $this->dropIfOnlyMarker($v->disk, $m[1]);
        }
    }

    private function releaseRegistered(StoredFile $f, array $closed): void
    {
        $r = &$this->report['s2'];
        $r['scanned']++;
        $subject = 'stored:'.$f->id;
        if ($this->publishedByAvailable($f->path)) {
            $r['protected']++;

            return;
        }
        if (preg_match(self::PUBLISHED_FILE, $f->path, $m)) {
            $export = CompanyDataExport::find((int) $m[3]);
            if ($export && (! in_array($export->status, $closed, true) || CompanyDataExportVolume::where('path', $f->path)->whereNull('released_at')->exists())) {
                $r['protected']++; // in use, or released through its volume row (above)

                return;
            }
            if (! $export || (int) $m[2] !== $export->company_id || (int) $m[2] !== (int) $f->company_id) {
                $r['candidates']++;
                $this->unsafe('s2', $subject, null, 'owner_unproven', (int) $f->company_id);

                return;
            }
        } elseif (preg_match(self::LEGACY_FILE, $f->path, $m)) {
            // a historical single archive : its extraction cleared the path when it closed — none available uses it, it
            // belongs to the company the registry and the path agree on, and it is older than any availability
            $ttl = (int) config('company_lifecycle.export.ttl_days', 7);
            if ((int) $m[1] !== (int) $f->company_id || $f->created_at === null || $f->created_at->gt(now()->subDays($ttl + 1))) {
                $r['protected']++;

                return;
            }
            $export = null;
        } else {
            $r['unproven']++;

            return;
        }
        $r['candidates']++;
        if ($this->deferredByDelay('s2', $subject)) {
            return;
        }
        if (! $this->releasable($f->disk, $f->path, (int) $f->company_id, 's2', $subject, $export)) {
            return;
        }
        if ($this->dry) {
            $r['deletable']++;

            return;
        }
        $this->release($f->disk, $f->path, 's2', $subject, $export, (int) $f->company_id);
    }

    /** the checks before any release : the registry agrees, no business row uses it, no available extraction serves it */
    private function releasable(string $disk, string $path, int $companyId, string $source, string $subject, ?CompanyDataExport $export): bool
    {
        $file = StoredFile::query()->where('path_hash', StoredFile::hashOf($disk, $path))->first();
        if ($file && ($file->category !== 'exports' || (int) $file->company_id !== $companyId)) {
            $this->unsafe($source, $subject, $export, 'registry_mismatch', $companyId);

            return false;
        }
        if (StoredFileReferences::count($path) > 0) {
            $this->unsafe($source, $subject, $export, 'business_reference', $companyId); // never bypassed

            return false;
        }
        if ($this->publishedByAvailable($path)) {
            $this->report[$source]['protected']++;

            return false;
        }

        return true;
    }

    /** TenantStorage::release : deleted, then uncounted (idempotent ; an already missing file is reconciled) */
    private function release(string $disk, string $path, string $source, string $subject, ?CompanyDataExport $export, ?int $companyId = null): bool
    {
        $fs = Storage::disk($disk);
        $existed = $fs->fileExists($path) ? (int) $fs->size($path) : 0; // a directory in its place is no file (its release fails)
        $before = StoredFile::query()->where('path_hash', StoredFile::hashOf($disk, $path))->first(['id', 'status', 'size_bytes']);
        try {
            $ok = $this->storage->release($disk, $path);
        } catch (\Throwable $x) {
            report($x);
            $ok = false;
        }
        if (! $ok) {
            $this->fail($source, $subject, $export, $fs->exists($path) ? 'unlink_failed' : 'release_failed', $companyId);

            return false;
        }
        $this->report[$source]['cleaned']++;
        $this->report[$source]['bytes_removed'] += $existed;
        if ($before && $before->status === 'active') {
            $this->report[$source]['storage_reconciled_bytes'] += (int) $before->size_bytes;
        }
        $this->resolve($subject);

        return true;
    }

    private function publishedByAvailable(string $path): bool
    {
        return CompanyDataExport::whereIn('status', CompanyDataExport::AVAILABLE)->where('path', $path)->exists()
            || CompanyDataExportVolume::where('path', $path)->whereNull('released_at')
                ->whereIn('company_data_export_id', CompanyDataExport::whereIn('status', CompanyDataExport::AVAILABLE)->select('id'))->exists();
    }

    /** a published attempt directory whose files were all released : its marker alone is left — removed, then the directory */
    private function dropIfOnlyMarker(string $disk, string $dir): void
    {
        $root = Storage::disk($disk)->path('');
        $seen = SafeDirectory::inspect($root, $dir, ['/^\.leezr-owner\.json$/']);
        if ($seen['state'] === 'ok' && ! $this->inUse($dir, $disk)) {
            SafeDirectory::remove($root, $dir, $seen);
        }
    }

    // ── S3 ────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function sweepAttempts(): void
    {
        $r = &$this->report['s3'];
        $cursor = $this->cursor('s3');
        [$cDisk, $cCompany, $cExport] = array_pad(explode('|', (string) $cursor->position), 3, null);
        $budget = max(1, (int) $this->cfg['sweep_directories']);
        $disks = CompanyDataExport::query()->distinct()->pluck('disk')->push('local')->unique()->sort()->values();
        foreach ($disks as $disk) {
            if ($cDisk !== null && $cDisk !== '' && strcmp($disk, $cDisk) < 0) {
                continue;
            }
            $root = Storage::disk($disk)->path('');
            foreach ($this->numericDirs($root.'company-exports', 's3') as $company) {
                if ($disk === $cDisk && $cCompany !== null && $company < (int) $cCompany) {
                    continue;
                }
                foreach ($this->numericDirs($root.'company-exports/'.$company, 's3', true) as $exportId) {
                    if ($disk === $cDisk && $company === (int) $cCompany && $exportId <= (int) $cExport) {
                        continue;
                    }
                    if ($budget <= 0 || microtime(true) > $this->deadline) {
                        $this->advance('s3', $cursor, $disk.'|'.$company.'|'.($exportId - 1));

                        return;
                    }
                    $budget -= $this->sweepExport($root, $disk, $company, $exportId);
                    $this->rmdirIfEmpty($root, 'company-exports/'.$company.'/'.$exportId);
                }
                $this->rmdirIfEmpty($root, 'company-exports/'.$company);
            }
        }
        $this->advance('s3', $cursor, null); // a full cycle
    }

    /** @return int the attempt directories inspected */
    private function sweepExport(string $root, string $disk, int $company, int $exportId): int
    {
        $r = &$this->report['s3'];
        $base = 'company-exports/'.$company.'/'.$exportId;
        $n = 0;
        foreach (@scandir($root.$base) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $dir = $base.'/'.$name;
            $r['scanned']++;
            if (! preg_match(self::ATTEMPT_DIR, $dir, $m)) {
                $r['unproven']++; // not an attempt directory : not the engine's to judge

                continue;
            }
            $n++;
            $export = CompanyDataExport::find($exportId);
            if ($export && in_array($dir, (array) ($export->abandoned_artifacts ?? []), true)) {
                continue; // S1's
            }
            if ($this->inUse($dir, $disk)) {
                $r['protected']++;

                continue;
            }
            if ($export && ((int) $export->company_id !== $company || (int) $m[3] > (int) $export->attempt)) {
                $r['candidates']++;
                $this->unsafe('s3', $dir, $export, $export->company_id !== $company ? 'company_mismatch' : 'attempt_unknown');

                continue;
            }
            if ($export && in_array($export->status, [CompanyDataExport::RUNNING, CompanyDataExport::PENDING], true) && (int) $m[3] === (int) $export->attempt) {
                $r['protected']++; // the current attempt (its reconciliation decides)

                continue;
            }
            $r['candidates']++;
            if ($this->deferredByDelay('s3', $dir)) {
                continue;
            }
            $this->removeAttempt('s3', $root, $dir, $m, $export, null, true);
        }

        return max(1, $n);
    }

    // ── S4 ────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function sweepTemp(): void
    {
        $r = &$this->report['s4'];
        $root = ExtractTemp::root();
        $cursor = $this->cursor('s4');
        $real = realpath($root);
        if ($real === false || is_link($root)) {
            if (is_link($root)) {
                $this->unsafe('s4', 'temp_root', null, 'symlink');
            }
            $this->advance('s4', $cursor, null);

            return;
        }
        $names = array_values(array_filter(@scandir($real) ?: [], fn ($n) => $n !== '.' && $n !== '..' && strcmp($n, (string) $cursor->position) > 0));
        $budget = max(1, (int) $this->cfg['sweep_directories']);
        foreach ($names as $name) {
            if ($budget-- <= 0 || microtime(true) > $this->deadline) {
                $this->advance('s4', $cursor, $prev ?? $cursor->position);

                return;
            }
            $prev = $name;
            $r['scanned']++;
            if (! preg_match(ExtractTemp::SCOPE, $name)) {
                $r['candidates']++;
                $this->unsafe('s4', 'tmp:'.$name, null, 'unexpected_entry'); // the root is the engine's alone : anything else is reported

                continue;
            }
            $r['candidates']++;
            if ($this->deferredByDelay('s4', 'tmp:'.$name)) {
                continue;
            }
            $seen = SafeDirectory::inspect($real, $name, [ExtractTemp::FILE]);
            if ($seen['state'] === 'absent') {
                continue;
            }
            if ($seen['state'] === 'unsafe') {
                $this->unsafe('s4', 'tmp:'.$name, null, $seen['reason']);

                continue;
            }
            if ($seen['mtime'] > time() - (int) $this->cfg['min_age_seconds']) {
                $r['deferred']++;

                continue;
            }
            if ($this->dry) {
                $r['deletable']++;

                continue;
            }
            $done = SafeDirectory::remove($real, $name, $seen);
            $r['bytes_removed'] += $done['bytes'];
            if ($done['removed']) {
                $r['cleaned']++;
                $this->resolve('tmp:'.$name);
            } else {
                $this->fail('s4', 'tmp:'.$name, null, $done['reason']);
            }
        }
        $this->advance('s4', $cursor, null);
    }

    /** the historical private directories (sys_get_temp_dir, before ADR-974.6) : counted for the report, never touched */
    private function legacyTemp(): array
    {
        $count = 0;
        $read = 0;
        if ($h = @opendir(sys_get_temp_dir())) {
            while (($n = readdir($h)) !== false && $read++ < 100000) {
                if (preg_match(ExtractTemp::LEGACY, $n)) {
                    $count++;
                }
            }
            closedir($h);
        }

        return ['directories' => $count, 'action' => 'report_only'];
    }

    // ── shared ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * An attempt directory, ownership demonstrated : the name (exact pattern), the database (S1 : recorded by the engine ;
     * S3 : an existing extraction of the same company whose attempt counter reached it, or — extraction gone — a marker
     * agreeing with the name), the marker never contradicting the name, nothing published or registered inside, old enough.
     */
    private function removeAttempt(string $source, string $root, string $dir, array $m, ?CompanyDataExport $export, ?\Closure $then, bool $aged = false): void
    {
        $r = &$this->report[$source];
        $seen = SafeDirectory::inspect($root, $dir, self::ATTEMPT_FILES);
        if ($seen['state'] === 'absent') {
            if (! $this->dry && $then) {
                $then(); // already gone (an interrupted pass) : only the reference is left to forget
            }
            $r['cleaned'] += $then ? 1 : 0;

            return;
        }
        if ($seen['state'] === 'unsafe') {
            $this->unsafe($source, $dir, $export, $seen['reason']);

            return;
        }
        $marker = ExtractOwnership::read(rtrim($root, '/').'/'.$dir);
        if ($marker === false) {
            $this->unsafe($source, $dir, $export, 'marker_unreadable');

            return;
        }
        if (is_array($marker) && ! ExtractOwnership::matches($marker, (int) $m[1], (int) $m[2], (int) $m[3], $m[4])) {
            $this->unsafe($source, $dir, $export, 'marker_mismatch');

            return;
        }
        if ($export === null && $marker === null) {
            $this->unsafe($source, $dir, null, 'owner_unproven', (int) $m[1]); // no extraction, no marker : kept

            return;
        }
        if ($aged && $seen['mtime'] > time() - (int) $this->cfg['min_age_seconds']) {
            $r['deferred']++;

            return;
        }
        if ($this->dry) {
            $r['deletable']++;

            return;
        }
        $done = SafeDirectory::remove($root, $dir, $seen);
        $r['bytes_removed'] += $done['bytes'];
        if (! $done['removed']) {
            $this->fail($source, $dir, $export, $done['reason'], (int) $m[1]);

            return;
        }
        if ($then) {
            $then();
        }
        $r['cleaned']++;
        $this->resolve($dir);
    }

    /** a published (unreleased) volume or a registered file lives in this directory */
    private function inUse(string $dir, string $disk): bool
    {
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $dir).'/%';

        return CompanyDataExportVolume::where('path', 'like', $like)->whereNull('released_at')->exists()
            || StoredFile::query()->where('disk', $disk)->where('path', 'like', $like)->where('status', 'active')->exists();
    }

    /** @return list<int> numeric sub-directory names, ascending (anything else : unproven, or a historical archive left to S2) */
    private function numericDirs(string $absolute, string $source, bool $legacyFilesAllowed = false): array
    {
        if (is_link($absolute) || ! is_dir($absolute)) {
            return [];
        }
        $out = [];
        foreach (@scandir($absolute) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $full = $absolute.'/'.$n;
            if (preg_match('/^[0-9]+$/', $n) && is_dir($full) && ! is_link($full)) {
                $out[] = (int) $n;
            } elseif (! ($legacyFilesAllowed && preg_match('/^[0-9a-f-]{36}\.zip$/', $n))) {
                $this->report[$source]['unproven']++;
            }
        }
        sort($out);

        return $out;
    }

    private function rmdirIfEmpty(string $root, string $relative): void
    {
        $full = rtrim($root, '/').'/'.$relative;
        if (! $this->dry && ! is_link($full) && is_dir($full) && count(@scandir($full) ?: []) === 2) {
            @rmdir($full);
        }
    }

    private function cursor(string $name): object
    {
        return DB::table('data_extract_cleanup_cursors')->where('name', $name)->first()
            ?? (object) ['name' => $name, 'position' => null, 'cycle' => 0, 'cycle_started_at' => null];
    }

    private function advance(string $name, object $cursor, ?string $position): void
    {
        if ($this->dry) {
            return;
        }
        $cycle = (int) $cursor->cycle + ($position === null ? 1 : 0);
        DB::table('data_extract_cleanup_cursors')->updateOrInsert(['name' => $name], ['position' => $position, 'cycle' => $cycle,
            'cycle_started_at' => $position === null || $cursor->position === null ? now() : $cursor->cycle_started_at, 'updated_at' => now()]);
    }

    private function deferredByDelay(string $source, string $subject): bool
    {
        $next = DB::table('data_extract_cleanup_issues')->where('subject_hash', hash('sha256', $subject))->whereNull('resolved_at')->value('next_attempt_at');
        if ($next !== null && now()->lt($next)) {
            $this->report[$source]['deferred']++;

            return true;
        }

        return false;
    }

    private function fail(string $source, string $subject, ?CompanyDataExport $export, string $reason, ?int $companyId = null): void
    {
        $this->report[$source]['failed']++;
        $this->issue($source, $subject, $export, 'failed', $reason, $companyId);
    }

    private function unsafe(string $source, string $subject, ?CompanyDataExport $export, string $reason, ?int $companyId = null): void
    {
        $this->report[$source]['unsafe']++;
        $this->issue($source, $subject, $export, 'unsafe', $reason, $companyId);
    }

    private function issue(string $source, string $subject, ?CompanyDataExport $export, string $state, string $reason, ?int $companyId): void
    {
        if ($this->dry) {
            return;
        }
        $hash = hash('sha256', $subject);
        $row = DB::table('data_extract_cleanup_issues')->where('subject_hash', $hash)->first();
        $failures = ($row && $row->resolved_at === null ? (int) $row->failures : 0) + ($state === 'failed' ? 1 : 0);
        $delay = $state === 'unsafe' ? (int) $this->cfg['retry_cap_seconds']
            : min((int) $this->cfg['retry_cap_seconds'], (int) $this->cfg['retry_base_seconds'] * 2 ** max(0, $failures - 1));
        $due = $state === 'unsafe' || $failures >= (int) $this->cfg['report_after_failures'];
        $open = $row && $row->resolved_at === null;
        // an acknowledgement covers THIS finding only : the same state and reason ; anything else is new, reported again
        $acknowledged = $open && $row->acknowledged_at !== null && $row->state === $state && $row->reason === mb_substr($reason, 0, 40) ? $row->acknowledged_at : null;
        $reported = $open && ($row->acknowledged_at === null || $acknowledged !== null) ? $row->reported_at : null;
        DB::table('data_extract_cleanup_issues')->updateOrInsert(['subject_hash' => $hash], [
            'source' => $source, 'subject' => mb_substr($subject, 0, 255), 'company_id' => $export?->company_id ?? $companyId, 'export_id' => $export?->id,
            'state' => $state, 'reason' => mb_substr($reason, 0, 40), 'failures' => $failures,
            'first_seen_at' => $row && $row->resolved_at === null ? $row->first_seen_at : now(), 'last_seen_at' => now(),
            'next_attempt_at' => now()->addSeconds($delay), 'reported_at' => $reported ?? ($due ? now() : null), 'acknowledged_at' => $acknowledged, 'resolved_at' => null,
        ]);
        if ($due && $reported === null) {
            // reported once, when it becomes due (structured, no personal data) ; the task's health carries it until resolved
            Log::warning('data-extract.cleanup.attention', ['source' => $source, 'state' => $state, 'reason' => $reason, 'failures' => $failures,
                'company_id' => $export?->company_id ?? $companyId, 'export_id' => $export?->id]);
        }
    }

    private function resolve(string $subject): void
    {
        if (! $this->dry) {
            DB::table('data_extract_cleanup_issues')->where('subject_hash', hash('sha256', $subject))->whereNull('resolved_at')->update(['resolved_at' => now()]);
        }
    }

    private function reset(): void
    {
        $this->report = ['s1' => self::COUNTERS, 's2' => self::COUNTERS, 's3' => self::COUNTERS, 's4' => self::COUNTERS];
    }
}
