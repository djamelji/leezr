<?php

namespace Tests\Support;

/**
 * P1c-3 (ADR-966.27) — the text of an archive as searched by the « never in the archive » tests : every entry, except
 * what is fingerprints only (SHA256SUMS, the manifest's integrity hashes and sizes, the extraction id), whose hexadecimal
 * and numeric content could match a short searched figure by chance. Nothing else is removed.
 */
final class ArchiveText
{
    /** @param  array<string, string>  $entries */
    public static function of(array $entries): string
    {
        unset($entries['SHA256SUMS']);
        if (isset($entries['manifest.json'])) {
            $m = json_decode($entries['manifest.json'], true);
            unset($m['integrity']['files'], $m['extraction']['id']);
            $entries['manifest.json'] = json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return implode("\n", $entries);
    }
}
