<?php

namespace App\Core\Storage;

use App\Core\Billing\CompanyEntitlements;
use App\Core\Models\Company;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ADR-963 (Lot 5 bis) — the canonical entry point for writing and removing a file attributable to a company.
 *
 * A write is three short steps, never a SQL lock held over the disk or over a heavy processing (PDF, antivirus — done
 * BEFORE by the caller, so the FINAL size is known) :
 *   1. reserve  — under the company's usage row lock : quota check (blockable purposes only) including the other
 *                 reservations in progress, then a `reserved` row (reserved_until) and reserved_bytes += size ;
 *   2. write    — the file is written at its reserved path (no lock) ;
 *   3. confirm  — under the lock : the actual size on disk becomes active and is counted, the reservation released.
 * A failed write cancels the reservation (the partial file at that never-referenced path is removed). A process
 * killed between 2 and 3 leaves an expired reservation : storage:reservations-recover confirms it if the file exists,
 * cancels it otherwise — counted bytes always describe files that are physically there.
 *
 * Removal (release) deletes the physical file and uncounts it ONLY when no business row references it any more and the
 * deletion is confirmed ; a failed deletion keeps it counted ; a second release is a no-op.
 * Lock rule (ADR-962.97) : the usage row is locked FIRST, before any plain read, in every write path.
 */
class TenantStorage
{
    public const RESERVATION_MINUTES = 30;

    /** Reserve → write → confirm a file (upload or a local file produced by a processing). */
    public function putFile(Company $company, string $disk, string $directory, UploadedFile|string $source, string $category,
        StoragePurpose $purpose, ?string $extension = null): StoredFile
    {
        $local = $source instanceof UploadedFile ? $source->getRealPath() : $source;
        $extension ??= $source instanceof UploadedFile ? ($source->guessExtension() ?: $source->getClientOriginalExtension()) : pathinfo($local, PATHINFO_EXTENSION);
        $path = trim($directory, '/').'/'.Str::uuid().($extension ? '.'.strtolower($extension) : '');

        return $this->putFileAt($company, $disk, $path, $source, $category, $purpose);
    }

    /** Same as putFile, at a path the server decides (a producer whose file names carry meaning, e.g. source-0.bin). */
    public function putFileAt(Company $company, string $disk, string $path, UploadedFile|string $source, string $category, StoragePurpose $purpose): StoredFile
    {
        $local = $source instanceof UploadedFile ? $source->getRealPath() : $source;
        // reservation at the declared size of an upload (exact for a real upload), the confirmation measures the disk
        $size = $source instanceof UploadedFile ? max((int) $source->getSize(), (int) @filesize($local)) : (int) filesize($local);
        $file = $this->reserve($company, $disk, $path, $size, $category, $purpose);
        try {
            $stream = fopen($local, 'r');
            $ok = Storage::disk($disk)->writeStream(self::partOf($path), $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (! $ok) {
                throw new RuntimeException('Storage write failed.');
            }
            self::publish($disk, $path);
        } catch (\Throwable $e) {
            $this->cancel($file);
            throw self::writeFailed($e);
        }

        return $this->confirm($file);
    }

    /**
     * Bytes are written to a `.part` sibling then renamed onto the reserved path (a rename on the same local disk is
     * atomic) : the reserved path only ever holds a COMPLETE file, so a recovery never confirms a partial one.
     */
    public static function partOf(string $path): string
    {
        return $path.'.part';
    }

    private static function publish(string $disk, string $path): void
    {
        if (! Storage::disk($disk)->move(self::partOf($path), $path)) {
            throw new RuntimeException('Storage publish failed.');
        }
    }

    /** A failed physical write is the user's 422 « could not be stored » (ADR-810.1), never a 500 ; nothing is counted. */
    private static function writeFailed(\Throwable $e): \Throwable
    {
        if ($e instanceof StorageQuotaExceeded || $e instanceof \Illuminate\Validation\ValidationException) {
            return $e;
        }
        report($e);

        return \Illuminate\Validation\ValidationException::withMessages(['file' => ['The file could not be stored. Please try again.']]);
    }

    /**
     * ADR-963 addendum 2 — writes at a path that may ALREADY hold a registered file the producer replaces WITHOUT keeping
     * it (segment rebuilt in place, regenerated file) : net growth only. The old bytes stay intact until the new ones are
     * complete (written to .part, renamed over under the counter lock) ; the growth of a blockable file is checked
     * against the quota ; nothing is ever counted twice. A path not registered yet is a plain write.
     */
    public function writeContents(Company $company, string $disk, string $path, string $contents, string $category, StoragePurpose $purpose): StoredFile
    {
        $hash = StoredFile::hashOf($disk, $path);
        for ($attempt = 0; ; $attempt++) {
            StoredFile::query()->where('path_hash', $hash)->where('status', 'released')->delete(); // a released identity is reusable
            $status = StoredFile::query()->where('path_hash', $hash)->value('status');
            if ($status === 'active') {
                break; // replacement below
            }
            if ($status === null) {
                try {
                    return $this->putContents($company, $disk, $path, $contents, $category, $purpose);
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    // another producer registered this path meanwhile : this write becomes a replacement of its file
                }
            } elseif ($attempt >= 100) { // another producer's write at this path has been in progress for ~10 s
                throw self::writeFailed(new RuntimeException("Concurrent write in progress at {$path}"));
            } else {
                usleep(100_000); // reserved by a concurrent producer : its confirmation is milliseconds away
            }
        }
        $fs = Storage::disk($disk);
        $tmp = self::partOf($path).'-'.Str::uuid(); // one temporary file PER writer : concurrent writers never mix bytes
        if (! $fs->put($tmp, $contents)) {
            throw self::writeFailed(new RuntimeException('Storage write failed.'));
        }
        $size = strlen($contents);
        $sha = hash('sha256', $contents);
        try {
            return self::tx($company->id, function () use ($company, $disk, $path, $hash, $size, $sha, $purpose, $fs, $tmp) {
                $usage = self::lockUsage($company->id);
                $file = StoredFile::query()->where('path_hash', $hash)->lockForUpdate()->firstOrFail();
                $delta = $size - (int) $file->size_bytes;
                if ($delta > 0 && $purpose->blockable() && $file->counts_quota && config('documents.storage_canonical')) {
                    $limit = self::limitBytes($company);
                    $projected = $usage->quota_bytes + $usage->reserved_bytes + $delta;
                    if ($limit > 0 && $projected > $limit) {
                        throw new StorageQuotaExceeded(StorageQuotaService::describe($company, $usage->quota_bytes, $usage->reserved_bytes, $limit, $projected));
                    }
                }
                if (! $fs->move($tmp, $path)) { // atomic replacement, under the lock : the counter never describes other bytes
                    throw new RuntimeException('Storage publish failed.');
                }
                self::apply($usage, $file, -1);
                $file->fill(['size_bytes' => $size, 'sha256' => $sha])->save();
                self::apply($usage, $file, +1);

                return $file;
            });
        } catch (\Throwable $e) {
            try {
                $fs->delete($tmp);
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /** Reserve → write → confirm in-memory contents (generated files). */
    public function putContents(Company $company, string $disk, string $path, string $contents, string $category, StoragePurpose $purpose): StoredFile
    {
        $file = $this->reserve($company, $disk, $path, strlen($contents), $category, $purpose);
        try {
            if (! Storage::disk($disk)->put(self::partOf($path), $contents)) {
                throw new RuntimeException('Storage write failed.');
            }
            self::publish($disk, $path);
        } catch (\Throwable $e) {
            $this->cancel($file);
            throw self::writeFailed($e);
        }

        return $this->confirm($file);
    }

    public function reserve(Company $company, string $disk, string $path, int $bytes, string $category, StoragePurpose $purpose): StoredFile
    {
        if (! config('documents.storage_canonical') && $purpose->blockable()) {
            // Until the switch the legacy measure decides (one decision point : here), the registry is filled anyway
            $legacy = StorageQuotaService::legacyCheck($company, $bytes);
            if (! $legacy['allowed']) {
                throw new StorageQuotaExceeded($legacy);
            }
        }

        return self::tx($company->id, function () use ($company, $disk, $path, $bytes, $category, $purpose) {
            $usage = self::lockUsage($company->id);

            if (config('documents.storage_canonical') && $purpose->blockable()) {
                $limit = self::limitBytes($company);
                $projected = $usage->quota_bytes + $usage->reserved_bytes + $bytes;
                if ($limit > 0 && $bytes > 0 && $projected > $limit) {
                    throw new StorageQuotaExceeded(StorageQuotaService::describe($company, $usage->quota_bytes, $usage->reserved_bytes, $limit, $projected));
                }
            }

            $file = StoredFile::create([
                'company_id' => $company->id, 'disk' => $disk, 'path' => $path, 'path_hash' => StoredFile::hashOf($disk, $path),
                'size_bytes' => $bytes, 'category' => $category, 'purpose' => $purpose->value, 'counts_quota' => $purpose->countsQuota(),
                'temporary' => $purpose === StoragePurpose::Temporary, 'status' => 'reserved',
                'reserved_until' => now()->addMinutes(self::RESERVATION_MINUTES), 'source' => 'upload',
            ]);
            if ($file->counts_quota) {
                $usage->reserved_bytes += $bytes;
                $usage->save();
            }

            return $file;
        });
    }

    /** The written file becomes counted, at its ACTUAL size on disk. Idempotent. */
    public function confirm(StoredFile $file, string $source = 'upload', ?bool $countsQuota = null): StoredFile
    {
        $actual = Storage::disk($file->disk)->exists($file->path) ? (int) Storage::disk($file->disk)->size($file->path) : null;
        if ($actual === null) {
            throw new RuntimeException("Stored file missing at confirmation: {$file->path}");
        }
        $sha = self::sha256Of($file->disk, $file->path);

        $exceeded = self::tx($file->company_id, function () use (&$file, $actual, $sha, $source, $countsQuota) {
            $usage = self::lockUsage($file->company_id);
            $file = StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($file->status !== 'reserved') {
                return null;
            }
            // a file larger than its reservation never slips past the quota : the growth is checked like a new deposit
            $purpose = StoragePurpose::tryFrom($file->purpose);
            if ($source === 'upload' && $actual > $file->size_bytes && $purpose?->blockable() && config('documents.storage_canonical')) {
                $company = Company::query()->findOrFail($file->company_id);
                $limit = self::limitBytes($company);
                $projected = $usage->quota_bytes + $usage->reserved_bytes + ($actual - $file->size_bytes);
                if ($limit > 0 && $projected > $limit) {
                    return StorageQuotaService::describe($company, $usage->quota_bytes, $usage->reserved_bytes, $limit, $projected);
                }
            }
            if ($file->counts_quota) {
                $usage->reserved_bytes = max(0, $usage->reserved_bytes - $file->size_bytes);
            }
            $file->fill(['size_bytes' => $actual, 'sha256' => $sha, 'status' => 'active', 'reserved_until' => null,
                'source' => $source === 'upload' ? $file->source : $source] + ($countsQuota === false ? ['counts_quota' => false, 'quota_exclusion' => 'unreferenced'] : []))->save();
            self::apply($usage, $file, +1);

            return null;
        });
        if ($exceeded) {
            $this->cancel($file);
            throw new StorageQuotaExceeded($exceeded);
        }

        return $file;
    }

    /** A reservation whose write failed (or never happened) : nothing is counted ; a partial file is removed. */
    public function cancel(StoredFile $file): void
    {
        $cancelled = self::tx($file->company_id, function () use ($file) {
            $usage = self::lockUsage($file->company_id);
            $row = StoredFile::query()->whereKey($file->id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'reserved') {
                return false; // confirmed meanwhile (or already cancelled) : its file is NEVER touched
            }
            if ($row->counts_quota) {
                $usage->reserved_bytes = max(0, $usage->reserved_bytes - $row->size_bytes);
                $usage->save();
            }
            $row->delete();

            return true;
        });
        if ($cancelled) {
            foreach ([self::partOf($file->path), $file->path] as $p) { // our reserved paths, never referenced by a business row
                try {
                    Storage::disk($file->disk)->delete($p);
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * Removes a file no business row references any more : physical deletion first, uncounted only once it is
     * confirmed gone. Returns false when it is still referenced or the deletion failed (then it stays counted).
     * A file absent from the registry (not yet backfilled) is deleted as before and left to the reconciliation.
     */
    public function release(string $disk, string $path): bool
    {
        if (StoredFileReferences::count($path) > 0) {
            return false; // still used by another business row : neither deleted nor uncounted
        }
        $fs = Storage::disk($disk);
        if ($fs->exists($path)) {
            $fs->delete($path);
            if ($fs->exists($path)) {
                Log::channel('stack')->warning('storage release : physical deletion failed, kept counted', ['disk' => $disk, 'path' => $path]);

                return false;
            }
        }

        $file = StoredFile::query()->where('path_hash', StoredFile::hashOf($disk, $path))->first();
        if (! $file || $file->status === 'released') {
            return true;
        }
        self::tx($file->company_id, function () use ($file) {
            $usage = $file->company_id ? self::lockUsage($file->company_id) : null; // a platform file has no counter
            $file = StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($file->status === 'active' && $usage) {
                self::apply($usage, $file, -1);
            }
            $file->fill(['status' => 'released', 'released_at' => now(), 'reserved_until' => null])->save();
        });

        return true;
    }

    /**
     * ADR-963 addendum 2 — a file no business row uses any more but that Leezr KEEPS (withdrawal ADR-771) : out of the
     * commercial quota, still physically counted, attribution kept, never deleted. Refused (false) while another row
     * still references it (it stays chargeable). Idempotent.
     */
    public function retain(string $disk, string $path, string $reason = 'retained'): bool
    {
        if (StoredFileReferences::count($path) > 0) {
            return false;
        }
        $file = StoredFile::query()->where('path_hash', StoredFile::hashOf($disk, $path))->first();
        if (! $file || ! $file->company_id) {
            return false; // not registered yet : the reconciliation registers it, then it is classified
        }

        return self::tx($file->company_id, function () use ($file, $reason) {
            $usage = self::lockUsage($file->company_id);
            $file = StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($file->status !== 'active' || ! $file->counts_quota) {
                return $file->quota_exclusion === $reason;
            }
            $usage->quota_bytes = max(0, $usage->quota_bytes - $file->size_bytes);
            $usage->save();
            $file->fill(['counts_quota' => false, 'quota_exclusion' => $reason])->save();

            return true;
        });
    }

    /**
     * The reverse : a file excluded from the quota (retained / unreferenced) that a business row references again is
     * back in the commercial quota (a withdrawal never buys unlimited active storage). Never blocking : the file is
     * already used ; an overage is shown. Idempotent.
     */
    public function reinstate(StoredFile $file): void
    {
        self::tx($file->company_id, function () use ($file) {
            $usage = self::lockUsage($file->company_id);
            $file = StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($file->status !== 'active' || $file->counts_quota || ! $file->quota_exclusion) {
                return;
            }
            $usage->quota_bytes += $file->size_bytes;
            $usage->save();
            $file->fill(['counts_quota' => true, 'quota_exclusion' => null])->save();
        });
    }

    /**
     * Registers a file ALREADY on disk (backfill, recovered reservation, system producer writing by itself). Never
     * blocks ; idempotent on the physical identity — a file already registered is returned as is (never re-counted,
     * never re-attributed to another company).
     */
    public function adopt(?int $companyId, string $disk, string $path, string $category, StoragePurpose $purpose, string $source = 'backfill'): ?StoredFile
    {
        $fs = Storage::disk($disk);
        if (! $fs->exists($path)) {
            return null;
        }
        $hash = StoredFile::hashOf($disk, $path);
        $size = (int) $fs->size($path);
        $sha = self::sha256Of($disk, $path);

        return self::tx($companyId, function () use ($companyId, $disk, $path, $hash, $size, $sha, $category, $purpose, $source) {
            $usage = $companyId ? self::lockUsage($companyId) : null;
            if ($existing = StoredFile::query()->where('path_hash', $hash)->lockForUpdate()->first()) {
                return $existing;
            }
            $file = StoredFile::create([
                'company_id' => $companyId, 'disk' => $disk, 'path' => $path, 'path_hash' => $hash, 'size_bytes' => $size, 'sha256' => $sha,
                'category' => $category, 'purpose' => $purpose->value, 'counts_quota' => $purpose->countsQuota(),
                'temporary' => $purpose === StoragePurpose::Temporary, 'status' => 'active', 'source' => $source,
            ]);
            if ($usage) {
                self::apply($usage, $file, +1);
            }

            return $file;
        });
    }

    /**
     * ADR-963 addendum 3 — a registered file whose bytes on disk differ from the registry (a replacement renamed in place
     * whose SQL confirmation failed, an interrupted process) : re-measured UNDER the lock and the counter corrected by the
     * difference. Returns the corrected size, or null when nothing differed. Never touches the file.
     */
    public function resync(StoredFile $file): ?int
    {
        return self::tx($file->company_id, function () use ($file) {
            $usage = $file->company_id ? self::lockUsage($file->company_id) : null;
            $file = StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            $fs = Storage::disk($file->disk);
            if ($file->status !== 'active' || ! $fs->exists($file->path)) {
                return null;
            }
            $actual = (int) $fs->size($file->path);
            if ($actual === (int) $file->size_bytes) {
                return null;
            }
            $usage && self::apply($usage, $file, -1);
            $file->fill(['size_bytes' => $actual, 'sha256' => self::sha256Of($file->disk, $file->path)])->save();
            $usage && self::apply($usage, $file, +1);

            return $actual;
        });
    }

    /** Recomputes one company's counter from the registry, under its lock (reconciliation). Returns [before, after]. */
    public static function recount(int $companyId, bool $write): array
    {
        return self::tx($write ? $companyId : null, function () use ($companyId, $write) {
            // preview writes nothing (not even an empty counter row)
            $usage = $write ? self::lockUsage($companyId) : (CompanyStorageUsage::query()->find($companyId) ?? new CompanyStorageUsage(['company_id' => $companyId]));
            $before = $usage->only(['quota_bytes', 'reserved_bytes', 'temporary_bytes', 'total_bytes', 'by_category']);
            $rows = StoredFile::query()->where('company_id', $companyId)->whereIn('status', ['active', 'reserved'])->get();
            $active = $rows->where('status', 'active');
            $after = [
                'quota_bytes' => (int) $active->where('counts_quota', true)->sum('size_bytes'),
                'reserved_bytes' => (int) $rows->where('status', 'reserved')->where('counts_quota', true)->sum('size_bytes'),
                'temporary_bytes' => (int) $active->where('temporary', true)->sum('size_bytes'),
                'total_bytes' => (int) $active->sum('size_bytes'),
                'by_category' => $active->groupBy('category')->map(fn ($g) => (int) $g->sum('size_bytes'))->sortKeys()->all(),
            ];
            if ($write) {
                $usage->fill($after + ['reconciled_at' => now()])->save();
            }

            return [$before, $after];
        });
    }

    public static function limitBytes(Company $company): int
    {
        return CompanyEntitlements::storageQuotaGb($company) * 1024 * 1024 * 1024;
    }

    /**
     * Creates the company's usage row if needed, in its OWN statement, OUTSIDE the storage transaction : an INSERT
     * IGNORE inside it would take a shared lock on the existing row that two concurrent writers would then both try to
     * upgrade (MySQL deadlock — proven by the concurrency recipe).
     */
    public static function ensureUsage(int $companyId): void
    {
        if (! CompanyStorageUsage::query()->whereKey($companyId)->exists()) {
            CompanyStorageUsage::query()->insertOrIgnore(['company_id' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Locks the company's usage row (ensureUsage ran before). ALWAYS the first statement of a storage transaction. */
    public static function lockUsage(int $companyId): CompanyStorageUsage
    {
        return CompanyStorageUsage::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
    }

    /** One storage transaction : the counter row exists first ; a deadlock victim is retried (the closures are idempotent). */
    private static function tx(?int $companyId, \Closure $fn): mixed
    {
        if ($companyId) {
            self::ensureUsage($companyId);
        }

        return DB::transaction($fn, 3);
    }

    private static function apply(CompanyStorageUsage $usage, StoredFile $file, int $sign): void
    {
        $bytes = $sign * (int) $file->size_bytes;
        if ($file->counts_quota) {
            $usage->quota_bytes = max(0, $usage->quota_bytes + $bytes);
        }
        if ($file->temporary) {
            $usage->temporary_bytes = max(0, $usage->temporary_bytes + $bytes);
        }
        $usage->total_bytes = max(0, $usage->total_bytes + $bytes);
        $cats = $usage->by_category ?? [];
        $cats[$file->category] = max(0, (int) ($cats[$file->category] ?? 0) + $bytes);
        ksort($cats);
        $usage->by_category = $cats;
        $usage->save();
    }

    private static function sha256Of(string $disk, string $path): ?string
    {
        try {
            $stream = Storage::disk($disk)->readStream($path);
            if (! $stream) {
                return null;
            }
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $stream);
            fclose($stream);

            return hash_final($ctx);
        } catch (\Throwable) {
            return null;
        }
    }
}
