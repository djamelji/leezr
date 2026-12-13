<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.6 (P1c-5.7) — the private ownership marker the engine writes when it creates an attempt directory : which
 * extraction, company and attempt the directory belongs to, the artefact identity (the directory suffix — a hash of the
 * lease owner, never the owner itself : it can not be used to acquire or renew a lease) and the storage format version.
 * No personal data, no secret.
 *
 * It is never an authorisation on its own : the cleanup crosses it with the directory name, the database (export,
 * attempt counter, published volumes, registered files) and the machine lock. A marker contradicting the name is an
 * anomaly (kept and reported).
 */
final class ExtractOwnership
{
    public const MARKER = '.leezr-owner.json';

    public const FORMAT = 1;

    public static function write(string $absoluteDir, int $companyId, int $exportId, int $attempt, string $artefact): void
    {
        $file = $absoluteDir.'/'.self::MARKER;
        $json = json_encode(['format' => self::FORMAT, 'company' => $companyId, 'export' => $exportId, 'attempt' => $attempt,
            'artefact' => $artefact, 'created_at' => now()->toIso8601String()]);
        if (@file_put_contents($file, $json, LOCK_EX) !== strlen($json) || ! @chmod($file, 0600)) {
            throw new ExtractArchiveFailure('extract : ownership marker could not be written');
        }
    }

    /** null : no marker ; false : unreadable or malformed ; else its identity */
    public static function read(string $absoluteDir): array|false|null
    {
        $file = $absoluteDir.'/'.self::MARKER;
        if (! file_exists($file) && ! is_link($file)) {
            return null;
        }
        if (is_link($file) || ! is_file($file) || filesize($file) > 4096) {
            return false;
        }
        $m = json_decode((string) @file_get_contents($file), true);
        if (! is_array($m) || ($m['format'] ?? null) !== self::FORMAT) {
            return false;
        }
        foreach (['company', 'export', 'attempt'] as $k) {
            if (! is_int($m[$k] ?? null)) {
                return false;
            }
        }

        return is_string($m['artefact'] ?? null) && preg_match('/^[0-9a-f]{16}$/', $m['artefact']) ? $m : false;
    }

    /** the marker agrees with the identity the directory name gives */
    public static function matches(array $marker, int $companyId, int $exportId, int $attempt, string $artefact): bool
    {
        return $marker['company'] === $companyId && $marker['export'] === $exportId && $marker['attempt'] === $attempt && $marker['artefact'] === $artefact;
    }
}
