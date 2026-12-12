<?php

namespace App\Core\DataExtract;

use App\Core\Exports\CsvCell;
use ZipArchive;

/**
 * P1a — where providers write : the archive and its manifest entries. Same primitives as the historical builder (CSV
 * UTF-8 + BOM « ; », CsvCell guard, JSON pretty-printed, files added from the private disk), so the archive is identical.
 */
final class ExtractSink
{
    public array $files = [];

    public array $exclusions = [];

    /** ADR-846 : company data that SHOULD be in the archive but is not — makes the export partial */
    public array $missing = [];

    /** P1b-4 — bytes of stored files already copied into the archive : providers with files share ONE size budget. */
    public int $fileBytes = 0;

    public function __construct(private readonly ZipArchive $zip) {}

    public function json(string $path, string $key, array $data, int $rows = 1): void
    {
        $this->zip->addFromString($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->files[] = ['path' => $path, 'format' => 'json', 'rows' => $rows, 'description' => __("companyExport.files.$key")];
    }

    /** @param iterable<array> $rows */
    public function csv(string $path, string $key, array $columns, iterable $rows, ?array $period = null): void
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(fn ($c) => __("companyExport.columns.$c"), $columns), ';');
        $n = 0;
        foreach ($rows as $row) {
            fputcsv($out, CsvCell::row(array_map(fn ($c) => $row[$c] ?? '', $columns)), ';'); // ADR-964.5 : CSV formula injection guard
            $n++;
        }
        rewind($out);
        $this->zip->addFromString($path, stream_get_contents($out));
        fclose($out);
        $this->files[] = array_filter(['path' => $path, 'format' => 'csv', 'rows' => $n, 'period' => $period, 'description' => __("companyExport.files.$key")], fn ($v) => $v !== null);
    }

    /** A file whose content the provider wrote itself (e.g. a reused module export) ; $entry is its manifest line. */
    public function content(string $path, string $content, array $entry): void
    {
        self::assertSafe($path);
        $this->zip->addFromString($path, $content);
        $this->files[] = ['path' => $path] + $entry;
    }

    /** A stored file copied into the archive (absolute path on the private disk, archive-relative target). */
    public function file(string $absolutePath, string $target): void
    {
        self::assertSafe($target);
        $this->zip->addFile($absolutePath, $target);
    }

    /** ZIP-slip guard : no absolute path, no « .. » segment (a file NAME may contain dots). */
    private static function assertSafe(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || in_array('..', explode('/', $path), true)) {
            throw new \InvalidArgumentException('unsafe archive path');
        }
    }

    public function exclude(string $what, string $reason): void
    {
        $this->exclusions[] = ['what' => $what, 'reason' => $reason];
    }

    public function missing(string $part, string $reason, ?int $count): void
    {
        $this->missing[] = ['part' => $part, 'reason' => $reason, 'count' => $count];
    }
}
