<?php

namespace App\Modules\Core\DataExport\Download;

use App\Core\DataExport\CompanyDataExportVolume;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-974.8 (P1c-5.9) — a published volume opened ONCE and proved before its first byte leaves the server.
 *
 *  1. canonical location : every component under the company's export area is a real directory (never a link), the
 *     file itself a regular file (never a link) — its real path is exactly the expected one ;
 *  2. one handle : the inode opened is the inode checked (fstat against lstat), its size the recorded one ;
 *  3. its full SHA-256, read from that handle, equals the one recorded at publication — then the same handle is
 *     rewound and streamed : a path swapped afterwards changes nothing.
 * A published volume is immutable by protocol (written in its own attempt directory before publication, never opened
 * for writing again ; the cleaner only unlinks, which never alters an open inode) ; the stream still re-hashes what it
 * sends, so a change of that inode during the transfer is detected and recorded (it cannot be recalled).
 *
 * Refusals : `volume_unavailable` (missing, not a regular file, a link, another inode, another size) and
 * `integrity_mismatch` (the content is not the published one). Nothing is ever deleted or repaired here.
 */
final class VolumeFile
{
    /** test seam (P1c-5.9) : runs between the integrity check and the final admission, as a slow check would */
    public static ?\Closure $afterVerification = null;

    /** @param resource $handle */
    private function __construct(public readonly mixed $handle, public readonly int $size, public readonly float $hashSeconds) {}

    /*
     * What CANNOT be read is never taken for what was proven altered (ADR-974.8, browser recipe) : refused, signalled,
     * never recorded as damaged — every check runs again in full at the next attempt. Damage is proven only by a file
     * that is THERE and differs (size, bytes, a link, another inode).
     */
    /** the storage root itself is not there (not mounted, wrong configuration) */
    public const STORAGE_UNAVAILABLE = 'storage_unavailable';

    /** the storage is there, nothing at the published path */
    public const MISSING = 'volume_missing';

    /** the file is there but cannot be read through (permissions, an input/output error, a read cut short) */
    public const UNREADABLE = 'volume_unreadable';

    public const UNREACHABLE = [self::STORAGE_UNAVAILABLE, self::MISSING, self::UNREADABLE];

    /** @return self|string the verified file, or the refusal reason */
    public static function open(CompanyDataExportVolume $volume, int $companyId): self|string
    {
        $disk = Storage::disk($volume->disk ?: 'local');
        $root = realpath($disk->path(''));
        $area = 'company-exports/'.$companyId;
        if (! str_starts_with($volume->path, $area.'/') || str_contains($volume->path, '..') || str_contains($volume->path, '\\')) {
            return 'volume_unavailable';
        }
        if ($root === false) {
            return self::STORAGE_UNAVAILABLE;
        }
        $current = $root;
        $segments = explode('/', $volume->path);
        foreach ($segments as $i => $segment) {
            if ($segment === '' || $segment === '.') {
                return 'volume_unavailable';
            }
            $current .= DIRECTORY_SEPARATOR.$segment;
            $stat = @lstat($current);
            $last = $i === count($segments) - 1;
            if ($stat === false) {
                return self::MISSING;
            }
            if (is_link($current) || ($last ? ! is_file($current) : ! is_dir($current))) {
                return 'volume_unavailable';
            }
        }
        if (realpath($current) !== $current) {
            return 'volume_unavailable';
        }
        $handle = @fopen($current, 'rb');
        if ($handle === false) {
            return self::UNREADABLE;
        }
        $opened = fstat($handle);
        clearstatcache(true, $current);
        $named = @lstat($current);
        if ($opened === false || $named === false) {
            fclose($handle);

            return self::UNREADABLE;
        }
        if ($opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev'] || (int) $opened['size'] !== (int) $volume->size_bytes) {
            fclose($handle);

            return 'volume_unavailable';
        }
        $t = microtime(true);
        $h = hash_init('sha256');
        hash_update_stream($h, $handle);
        $digest = hash_final($h);
        $hashSeconds = microtime(true) - $t;
        if (ftell($handle) !== (int) $volume->size_bytes || ! rewind($handle)) {
            fclose($handle);

            return self::UNREADABLE; // read cut short : what was read proves nothing about what was not
        }
        if (! hash_equals(strtolower((string) $volume->sha256), $digest)) {
            fclose($handle);

            return 'integrity_mismatch';
        }
        if (self::$afterVerification !== null) {
            (self::$afterVerification)($volume);
        }

        return new self($handle, (int) $volume->size_bytes, $hashSeconds);
    }

    /** records what was observed on the volume ; the volume and its file are kept as they are */
    public static function markDamaged(CompanyDataExportVolume $volume, string $reason): void
    {
        CompanyDataExportVolume::whereKey($volume->id)->whereNull('integrity_failed_at')->update(['integrity_failed_at' => now(), 'integrity_reason' => $reason]);
    }
}
