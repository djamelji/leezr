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
 * Proof of ownership : the file registry (stored_files) first ; a file it does not know must carry the company id as one of
 * the first three segments of its path (the convention of every tenant producer : documents/{company}/…,
 * documents/generated/{company}/…, documents/signed/{company}/…, payslip-imports/{company}/…). Otherwise it is not shipped.
 */
final class FileInclusion
{
    public const INCLUDED = 'included';

    public const MISSING = 'missing_file';

    public const ALTERED = 'integrity_mismatch';

    public const FOREIGN = 'foreign_reference';

    public const UNPROVEN = 'unproven_ownership';

    public const OVER_BUDGET = 'over_size_budget';

    public const DENIED = 'permission_denied';

    public const POLICY = 'excluded_by_policy';

    /** @var array<string, int> */
    private array $counts = [];

    private readonly int $budget;

    public function __construct(private readonly ExtractSink $sink, private readonly int $companyId, private readonly string $disk = 'local')
    {
        $this->budget = (int) config('company_lifecycle.export.max_document_bytes');
    }

    /** @return string the status ; the file is in the archive at $target only when it is INCLUDED */
    public function include(string $path, ?string $sha256, string $target): string
    {
        $disk = Storage::disk($this->disk);
        if (in_array('..', explode('/', $path), true) || ! $disk->exists($path)) {
            return $this->count(self::MISSING);
        }
        $owner = DB::table('stored_files')->where('path_hash', StoredFile::hashOf($this->disk, $path))->value('company_id');
        if ($owner !== null && (int) $owner !== $this->companyId) {
            return $this->count(self::FOREIGN);
        }
        if ($owner === null && ! in_array((string) $this->companyId, array_slice(explode('/', ltrim($path, '/')), 0, 3), true)) {
            return $this->count(self::UNPROVEN);
        }
        if ($this->sink->fileBytes + $disk->size($path) > $this->budget) {
            return $this->count(self::OVER_BUDGET);
        }
        $copied = $this->sink->verifiedFile($disk->path($path), $target, $sha256);
        if ($copied === null) {
            return $this->count(self::ALTERED);
        }
        $this->sink->fileBytes += $copied;

        return $this->count(self::INCLUDED);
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
            $this->sink->exclude("$n $label(s)", "beyond the size budget of one archive — listed in $index, ask support for a complement");
        }
        foreach ([self::OVER_BUDGET, self::MISSING, self::ALTERED, self::FOREIGN, self::UNPROVEN, self::DENIED, self::POLICY] as $status) {
            if ($n = $this->counts[$status] ?? 0) {
                $this->sink->missing($part, $status, $n);
            }
        }
    }

    private function count(string $status): string
    {
        $this->counts[$status] = ($this->counts[$status] ?? 0) + 1;

        return $status;
    }
}
