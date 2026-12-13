<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.6 (P1c-5.7) — THE private temporary directory of the Data Extract Engine. Never sys_get_temp_dir() : a shared
 * system directory can not be swept safely, and CLI, FPM and workers may not even agree on it. A configured, stable root
 * (data_extract.temp_root), private (0700), outside the public and release directories, counted by the disk capacity
 * checks ; one sub-directory per generation, named after it (its scope), files 0600.
 *
 * Only a generation creates files here — and a generation holds the machine lock (ADR-974.4) : holding the lock proves
 * that nothing here is in use. The download checks (ArchiveConformity) build a sink for the document gate only and never
 * create a file (proved by a test).
 *
 * libzip's own temporaries (`<archive>.XXXXXX`) are written next to the archive, in the attempt directory of the export
 * disk : they are handled there (AttemptDirectory). PHP or system temporaries outside these two places are not the
 * engine's and are never swept.
 */
final class ExtractTemp
{
    /** a scope : the generation it belongs to (e{export}-a{attempt}-{artefact}) or a direct build (d-{uuid}) ; x-{random} otherwise */
    public const SCOPE = '/^(e[0-9]+-a[0-9]+-[0-9a-f]{16}|d-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|x-[0-9a-f]{24})$/';

    /** a private file of a sink */
    public const FILE = '/^[0-9a-f]{24}$/';

    /** the historical private directories (before ADR-974.6) : in sys_get_temp_dir, reported only, never swept */
    public const LEGACY = '/^leezr-extract-[0-9a-f]{24}$/';

    public static function root(): string
    {
        $root = rtrim((string) config('data_extract.temp_root'), '/');
        if ($root === '' || ! str_starts_with($root, '/')) {
            throw new ExtractArchiveFailure('extract : data_extract.temp_root must be an absolute path');
        }

        return $root;
    }

    /** the root, created private when missing */
    public static function ensureRoot(): string
    {
        $root = self::root();
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new ExtractArchiveFailure('extract : temporary root could not be created');
        }
        if (is_link($root)) {
            throw new ExtractArchiveFailure('extract : temporary root must not be a symbolic link');
        }
        @chmod($root, 0700);

        return $root;
    }

    public static function scopeFor(?int $exportId, ?int $attempt, ?string $artefact, ?string $directBuild = null): string
    {
        if ($exportId !== null && $attempt !== null && $artefact !== null) {
            return 'e'.$exportId.'-a'.$attempt.'-'.$artefact;
        }

        return $directBuild !== null ? 'd-'.$directBuild : 'x-'.bin2hex(random_bytes(12));
    }
}
