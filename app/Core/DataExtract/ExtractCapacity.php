<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.4 (P1c-5.5) — free space before each step of a generation that can need a lot of it (before the claim, each
 * new volume, a large indivisible entry, the index). A check, NOT a reservation : other processes (database, logs,
 * backups, uploads) may still fill the disk — every write and every ZIP close is therefore checked too (ENOSPC fails
 * the attempt, nothing is published).
 *
 * The need of the next volume : the build files feeding it (in the temporary directory) AND the ZIP libzip writes at its
 * close (on the export disk) coexist until the close — counted twice when both are on the same file system, once on
 * each otherwise ; plus libzip's overhead and the configured margin.
 */
final class ExtractCapacity
{
    /** a controlled injection for tests (never fill a real disk) : fn (string $dir): float|false */
    public static ?\Closure $freeSpace = null;

    /** @throws ExtractLimitExceeded insufficient_disk */
    public static function assert(string $exportDir, int $bytes): void
    {
        $margin = (int) config('company_lifecycle.export.disk_margin_bytes', 0);
        $bytes = (int) ceil($bytes * 1.01) + 65536; // libzip : headers, central directory, an incompressible entry stored
        $exportDir = self::existing($exportDir); // a directory not created yet : measured on its nearest existing parent
        $temp = self::existing(ExtractTemp::root()); // ADR-974.6 : the engine's private temporary root
        $needs = self::sameFileSystem($exportDir, $temp)
            ? [$exportDir => 2 * $bytes + $margin]
            : [$exportDir => $bytes + $margin, $temp => $bytes + $margin];
        foreach ($needs as $dir => $need) {
            $free = self::$freeSpace ? (self::$freeSpace)($dir) : @disk_free_space($dir);
            if ($free === false) {
                throw new ExtractLimitExceeded('insufficient_disk'); // unknown capacity : never assumed sufficient
            }
            if ($free < $need) {
                throw new ExtractLimitExceeded('insufficient_disk');
            }
        }
    }

    private static function existing(string $dir): string
    {
        while (! is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return $dir;
    }

    private static function sameFileSystem(string $a, string $b): bool
    {
        $sa = @stat($a);
        $sb = @stat($b);

        return $sa === false || $sb === false || $sa['dev'] === $sb['dev']; // unknown : counted as shared (prudent)
    }
}
