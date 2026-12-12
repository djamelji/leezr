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

    /**
     * ADR-966.13 — who receives the archive (the designated recipient, else the requester) : a provider applies its own
     * module's « never about oneself » rule with it. Never used to grant anything.
     */
    public ?int $holderId = null;

    /** P1c-1 (ADR-966.19) — dataset key => true : the datasets whose restrictions a delivered document inherited (DocumentGate), re-checked at download */
    public array $inherited = [];

    /** @var array<string, true> ADR-966.25 : the documents actually delivered (source#id), re-checked one by one at download */
    public array $delivered = [];

    /** P1c-3 (ADR-966.27) — the dataset being produced (set by the builder) : every entry written is attributed to it */
    public ?string $dataset = null;

    /** @var array<string, array{sha256: string, bytes: int, dataset: ?string}> P1c-3 — every archive entry, hashed as written */
    public array $entries = [];

    /** @var array<string, list<string>> P1c-3 — the stable column keys of each CSV entry, in header order (the manifest describes each file) */
    public array $columnsOf = [];

    /** P1b-4 bis — verified copies : the archive is fed from them, they live until the sink (and so the archive) is done */
    private array $temps = [];

    public function __construct(private readonly ZipArchive $zip) {}

    public function __destruct()
    {
        foreach ($this->temps as $tmp) {
            @unlink($tmp);
        }
    }

    public function json(string $path, string $key, array $data, int $rows = 1): void
    {
        $this->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        if (! array_is_list($data)) {
            $this->columnsOf[$path] = array_keys($data); // P1c-3 bis : the properties of a JSON object are described and typed like columns
        }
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
        $this->put($path, stream_get_contents($out));
        fclose($out);
        $this->columnsOf[$path] = array_values($columns);
        $this->files[] = array_filter(['path' => $path, 'format' => 'csv', 'rows' => $n, 'period' => $period, 'description' => __("companyExport.files.$key")], fn ($v) => $v !== null);
    }

    /** A file whose content the provider wrote itself (e.g. a reused module export) ; $entry is its manifest line. */
    public function content(string $path, string $content, array $entry, ?array $columns = null): void
    {
        self::assertSafe($path);
        $this->put($path, $content);
        if ($columns !== null) {
            $this->columnsOf[$path] = array_values($columns);
        }
        $this->files[] = ['path' => $path] + $entry;
    }

    /** A stored file copied into the archive (absolute path on the private disk, archive-relative target). */
    public function file(string $absolutePath, string $target): void
    {
        self::assertSafe($target);
        $this->zip->addFile($absolutePath, $target);
        $this->entries[$target] = ['sha256' => hash_file('sha256', $absolutePath), 'bytes' => (int) filesize($absolutePath), 'dataset' => $this->dataset];
    }

    /** P1c-3 — an entry written from memory, hashed as written */
    public function put(string $path, string $content): void
    {
        $this->zip->addFromString($path, $content);
        $this->entries[$path] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content), 'dataset' => $this->dataset];
    }

    /**
     * P1b-4 bis — a stored file copied into the archive ONLY if its bytes are the expected ones. The file is copied once,
     * hashed while copying, and the archive takes THAT copy : nothing can be substituted between the check and the copy.
     * Returns the size copied, or null when the content differs from $sha256 (no expected hash : copied as is).
     */
    public function verifiedFile(string $absolutePath, string $target, ?string $sha256): ?int
    {
        self::assertSafe($target);
        $in = fopen($absolutePath, 'rb');
        if ($in === false) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'leezr-extract-');
        $out = fopen($tmp, 'wb');
        $hash = hash_init('sha256');
        $size = 0;
        while (! feof($in) && ($chunk = fread($in, 1 << 20)) !== false && $chunk !== '') {
            hash_update($hash, $chunk);
            fwrite($out, $chunk);
            $size += strlen($chunk);
        }
        fclose($in);
        fclose($out);
        $digest = hash_final($hash);
        if ($sha256 !== null && $sha256 !== '' && ! hash_equals(strtolower($sha256), $digest)) {
            @unlink($tmp);

            return null;
        }
        $this->temps[] = $tmp;
        $this->zip->addFile($tmp, $target);
        $this->entries[$target] = ['sha256' => $digest, 'bytes' => $size, 'dataset' => $this->dataset];

        return $size;
    }

    /** ZIP-slip guard : no absolute path, no « .. » segment (a file NAME may contain dots). */
    private static function assertSafe(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || in_array('..', explode('/', $path), true)) {
            throw new \InvalidArgumentException('unsafe archive path');
        }
    }

    /**
     * A declared exclusion. P1c-3 bis : $what and $reason are the English source (« :name » placeholders filled from $params),
     * written in the archive language ; $code is its stable identifier (never translated).
     */
    public function exclude(string $what, string $reason, ?string $code = null, array $params = []): void
    {
        $this->exclusions[] = array_filter(['code' => $code,
            'what' => $code ? ExtractText::t("exclusions.$code.what", $what, $params) : $what,
            'reason' => $code ? ExtractText::t("exclusions.$code.reason", $reason, $params) : $reason], fn ($v) => $v !== null);
    }

    public function missing(string $part, string $reason, ?int $count): void
    {
        $this->missing[] = ['part' => $part, 'reason' => $reason, 'count' => $count];
    }
}
