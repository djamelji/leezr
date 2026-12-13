<?php

namespace App\Core\DataExtract;

use App\Core\Storage\StoredFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * P1b-4 bis (ADR-966) — the ONE rule deciding whether a stored file goes into the archive, shared by every provider with
 * files. A file is included only when it exists, belongs provably to the company, fits the shared size budget and its
 * bytes are the recorded ones (verified on the copy the archive takes). Every other outcome is a distinct status, counted
 * and declared in the manifest — an archive missing files is never presented as complete.
 *
 * Proof of ownership (P1b-4 ter) :
 *  - the path must be canonical (relative, no empty / « . » / « .. » segment, no backslash nor control character) and
 *    resolve to itself inside the disk root — no symbolic link, no way out of the storage : otherwise `unsafe_path` ;
 *  - the provider DECLARES the exact path conventions of its producers, the tenant at a fixed position (« expenses/{company}/ »,
 *    Core knows none) : a path following one of them for ANOTHER company is `foreign_reference`, whatever the registry says ;
 *  - the registry (stored_files) naming another company is `foreign_reference` ;
 *  - registered to this company, or following a convention for this company : proven. Neither : `unproven_ownership`.
 */
final class FileInclusion
{
    public const INCLUDED = 'included';

    public const MISSING = 'missing_file';

    public const ALTERED = 'integrity_mismatch';

    public const FOREIGN = 'foreign_reference';

    public const UNPROVEN = 'unproven_ownership';

    public const UNSAFE = 'unsafe_path';

    public const OVER_BUDGET = 'over_size_budget';

    public const DENIED = 'permission_denied';

    public const POLICY = 'excluded_by_policy';

    /** ADR-974.7 — a file whose recorded SHA-256 is absent, when the provider requires one (a historical version) : never delivered */
    public const UNVERIFIABLE = 'integrity_unverifiable';

    /** ADR-974.7 — a file whose identity cannot be established (two historical versions under one number) : never delivered */
    public const AMBIGUOUS = 'version_numbering_conflict';

    /** P1c-3 (ADR-966.27) — the closed list of statuses a document index can carry */
    public const STATUSES = [self::INCLUDED, self::MISSING, self::ALTERED, self::FOREIGN, self::UNPROVEN, self::UNSAFE, self::OVER_BUDGET, self::DENIED, self::POLICY,
        self::UNVERIFIABLE, self::AMBIGUOUS];

    /** @var array<string, array{target: string, sha256: string, bytes: int}> ADR-974.7 — path → the copy this inclusion delivered */
    private array $delivered = [];

    /** @var array<string, int> */
    private array $counts = [];

    private readonly int $budget;

    /**
     * ADR-974 (P1c-5.3) — the registry owners of the CURRENT batch only (path_hash => company id, null = not registered or
     * no company) : one grouped read per batch instead of one per file. A fact of the registry, never a decision : every
     * other check still runs file by file ; a path outside the batch is read on its own.
     *
     * @var array<string, ?int>|null
     */
    private ?array $owners = null;

    /** @param  list<string>  $conventions  exact path conventions of the provider's producers, « {company} » = the tenant segment */
    public function __construct(private readonly ExtractSink $sink, private readonly int $companyId, private readonly array $conventions, private readonly string $disk = 'local')
    {
        $this->budget = (int) config('company_lifecycle.export.max_document_bytes');
    }

    /** ADR-974 — reads the registry owners of a batch of paths at once (replaces the previous batch : memory bounded by the batch). */
    public function prefetch(iterable $paths): void
    {
        $owners = [];
        foreach ($paths as $path) {
            if (is_string($path) && self::canonical($path)) {
                $owners[StoredFile::hashOf($this->disk, $path)] = null;
            }
        }
        foreach (array_chunk(array_keys($owners), 500) as $chunk) {
            foreach (DB::table('stored_files')->where('disk', $this->disk)->whereIn('path_hash', $chunk)->get(['path_hash', 'company_id']) as $r) {
                $owners[$r->path_hash] = $r->company_id === null ? null : (int) $r->company_id; // path_hash is unique : one row at most
            }
        }
        $this->owners = $owners;
    }

    /**
     * @param  ?int  $bytes  ADR-974.7 — the recorded size, when the provider has one : the copied bytes must match it
     * @param  bool  $requireHash  ADR-974.7 — no recorded SHA-256 : never delivered (a hash computed today proves nothing of the past)
     * @return string the status ; the file is in the archive at $target only when it is INCLUDED
     */
    public function include(string $path, ?string $sha256, string $target, ?int $bytes = null, bool $requireHash = false): string
    {
        $this->sink->checkpoint(); // ADR-974.2 : possession checked per document (cheap between renewals)
        if ($requireHash && ($sha256 === null || ! preg_match('/^[0-9a-f]{64}$/i', $sha256))) {
            return $this->count(self::UNVERIFIABLE);
        }
        $disk = Storage::disk($this->disk);
        if (! self::canonical($path)) {
            return $this->count(self::UNSAFE);
        }
        if (! $disk->exists($path) || ! is_file($disk->path($path))) {
            return $this->count(self::MISSING); // nothing, or not a regular file (a directory…)
        }
        $root = realpath($disk->path(''));
        if ($root === false || realpath($disk->path($path)) !== $root.'/'.$path) {
            return $this->count(self::UNSAFE); // a symbolic link somewhere, or a way out of the storage root
        }
        $tenant = $this->conventionTenant($path);
        if ($tenant !== null && $tenant !== $this->companyId) {
            return $this->count(self::FOREIGN); // the path itself names another company : no registry entry can override it
        }
        $hash = StoredFile::hashOf($this->disk, $path);
        $owner = $this->owners !== null && array_key_exists($hash, $this->owners) ? $this->owners[$hash]
            : DB::table('stored_files')->where('disk', $this->disk)->where('path_hash', $hash)->value('company_id');
        if ($owner !== null && (int) $owner !== $this->companyId) {
            return $this->count(self::FOREIGN);
        }
        if ($owner === null && $tenant === null) {
            return $this->count(self::UNPROVEN);
        }
        if ($this->sink->fileBytes + $disk->size($path) > $this->budget) {
            return $this->count(self::OVER_BUDGET);
        }
        $copied = $this->sink->verifiedFile($disk->path($path), $target, $sha256, $bytes);
        if ($copied === null) {
            return $this->count(self::ALTERED);
        }
        $this->sink->fileBytes += $copied;
        $this->delivered[$path] = ['target' => $target, 'sha256' => (string) $this->sink->lastDigest, 'bytes' => $copied];

        return $this->count(self::INCLUDED);
    }

    /**
     * ADR-974.7 — the copy of $path this inclusion already delivered (its archive path, the digest of the bytes actually
     * copied, their size), or null. A provider may point another reference to it ONLY after validating that reference
     * on its own (its authorisation, its recorded digest and size against the delivered bytes) : never an inheritance.
     *
     * @return array{target: string, sha256: string, bytes: int}|null
     */
    public function deliveredCopy(string $path): ?array
    {
        return $this->delivered[$path] ?? null;
    }

    /** ADR-974.7 — another reference validated against a delivered copy : counted as included, nothing copied again */
    public function includedAgain(): string
    {
        return $this->count(self::INCLUDED);
    }

    /** ADR-974.7 — a recorded digest or size that differs from the bytes already delivered for the same path */
    public function altered(): string
    {
        return $this->count(self::ALTERED);
    }

    /** A file the provider withholds itself (permission, owner's policy on sensitive data) : counted like the others. */
    public function withhold(string $status): string
    {
        return $this->count($status);
    }

    /** Declares every non-included outcome in the manifest, for $part (order : budget first, as the historical archive). */
    public function declare(string $part, string $label, string $index): void
    {
        if ($n = $this->counts[self::OVER_BUDGET] ?? 0) {
            $this->sink->exclude(':count :label(s)', 'beyond the size budget of one archive — listed in :index, ask support for a complement', 'size_budget',
                ['count' => $n, 'label' => ExtractText::t("files.$part", $label), 'index' => $index]);
        }
        foreach ([self::OVER_BUDGET, self::MISSING, self::ALTERED, self::FOREIGN, self::UNPROVEN, self::UNSAFE, self::DENIED, self::POLICY, self::UNVERIFIABLE, self::AMBIGUOUS] as $status) {
            if ($n = $this->counts[$status] ?? 0) {
                $this->sink->missing($part, $status, $n);
            }
        }
    }

    private static function canonical(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** The company a declared convention assigns the path to (tenant segment at its fixed position, digits only), or null. */
    private function conventionTenant(string $path): ?int
    {
        $segments = explode('/', $path);
        foreach ($this->conventions as $convention) {
            $pattern = explode('/', trim($convention, '/'));
            if (count($segments) <= count($pattern)) {
                continue; // the file itself must lie below the convention
            }
            $tenant = null;
            foreach ($pattern as $i => $part) {
                if ($part === '{company}' && preg_match('/^[1-9][0-9]*$/', $segments[$i])) {
                    $tenant = (int) $segments[$i];
                } elseif ($part !== $segments[$i]) {
                    continue 2;
                }
            }
            if ($tenant !== null) {
                return $tenant;
            }
        }

        return null;
    }

    private function count(string $status): string
    {
        $this->counts[$status] = ($this->counts[$status] ?? 0) + 1;

        return $status;
    }
}
