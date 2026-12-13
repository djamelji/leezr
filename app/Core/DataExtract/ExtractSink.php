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

    /** P2 — the extraction's origin (CompanyDataExport::ORIGIN_*) : a member's own request withholds what no permission opens */
    public ?string $origin = null;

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

    /** ADR-974 (P1c-5.3) — the private directory (0700) of this attempt : every streamed entry and verified copy lives in it */
    private ?string $dir = null;

    /** an entry of at most this size is handed to the archive from memory ; above, it is streamed through a private file */
    private const IN_MEMORY_MAX = 262144;

    /** ADR-974.2 (P1c-5.4b) — the possession of the build this sink writes for (null : a direct build, tests) */
    public ?ExtractLease $lease = null;

    /**
     * ADR-974.4 (P1c-5.5) — the archive written : one ZipArchive (a direct build, tests : the historical single archive) or
     * the attempt's ArchiveVolumes (volumes rolled at the target size ; a CSV beyond the target is cut into parts).
     */
    public function __construct(private readonly ZipArchive|ArchiveVolumes $zip) {}

    /** ADR-974.4 — a CSV beyond this many bytes is cut into parts (the volume target) ; null : never cut */
    public ?int $partBytes = null;

    /** ADR-974.6 — the generation these private files belong to (their directory under ExtractTemp::root()) */
    public ?string $tempScope = null;

    /** ADR-974.7 — the SHA-256 of the bytes the last verifiedFile() actually copied (null : nothing copied) */
    public ?string $lastDigest = null;

    /**
     * ADR-974.7 — source → id → what the files dataset decided for a document (its archive path, empty when not
     * delivered, and its status), read by its metadata dataset.
     *
     * @var array<string, array<int, array{path: string, status: string}>>
     */
    public array $deliveries = [];

    /** ADR-974.2 — cooperative possession check (cheap : SQL at most once per renewal interval). @throws LeaseLost|LeaseDeadline */
    public function checkpoint(): void
    {
        $this->lease?->checkpoint();
    }

    /**
     * The files the archive is fed from are deleted only here : libzip reads them when the archive is CLOSED, so they must
     * stay, unchanged, until then (the builder closes the archive before the sink goes).
     */
    public function __destruct()
    {
        if ($this->temps !== [] && $this->zip instanceof ZipArchive) {
            // an archive still OPEN when its sink goes is abandoned (an error escaped before the close) : its pending entries are
            // dropped first, so libzip never tries to read the files removed below when the archive object itself goes
            try {
                $this->zip->unchangeAll();
            } catch (\ValueError) {
                // closed (the normal case) or never opened : nothing pending
            }
        }
        foreach ($this->temps as $tmp) {
            @unlink($tmp);
        }
        if ($this->dir !== null) {
            @rmdir($this->dir);
        }
    }

    /** A new private file (0600) in the attempt's private directory (0700). */
    private function privateFile(): string
    {
        if ($this->dir === null) {
            // ADR-974.6 : the engine's own private root, one directory per generation — created only when a file is needed
            // (a sink used for the document gate alone, at download, never creates one)
            $scope = $this->tempScope !== null && preg_match(ExtractTemp::SCOPE, $this->tempScope) ? $this->tempScope : ExtractTemp::scopeFor(null, null, null);
            $dir = ExtractTemp::ensureRoot().'/'.$scope;
            if (! @mkdir($dir, 0700) && ! (is_dir($dir) && ! is_link($dir))) {
                throw new ExtractArchiveFailure('extract : private directory could not be created');
            }
            chmod($dir, 0700); // whatever the umask
            $this->dir = $dir;
        }
        $file = $this->dir.'/'.bin2hex(random_bytes(12));
        if (@touch($file) === false || ! chmod($file, 0600)) {
            throw new ExtractArchiveFailure('extract : private file could not be created');
        }
        $this->temps[] = $file;

        return $file;
    }

    /**
     * ADR-974 — an entry streamed to a private file : $write receives an append function ; the bytes are hashed as they
     * are written (the digest is the one of the bytes the archive takes) and the archive is fed from the file (no copy
     * of the entry in PHP memory nor in libzip's). Nothing is added if $write throws.
     */
    private function stream(string $path, \Closure $write): void
    {
        $file = $this->privateFile();
        $out = fopen($file, 'wb');
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            $write(function (string $chunk) use ($out, $hash, &$bytes) {
                if ($chunk === '') {
                    return;
                }
                hash_update($hash, $chunk);
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new ExtractArchiveFailure('extract : write failed');
                }
                $bytes += strlen($chunk);
            });
        } finally {
            fclose($out);
        }
        $this->addOwned($file, $path, $bytes, hash_final($hash));
    }

    /** ADR-974.4 — a build file handed to the archive (to the current volume, which deletes it after its close) */
    private function addOwned(string $file, string $path, int $bytes, string $sha256): void
    {
        if ($this->zip instanceof ArchiveVolumes) {
            $this->zip->addFile($file, $path, $bytes, $sha256, true);
            $this->temps = array_values(array_diff($this->temps, [$file])); // the volume owns it now
        } elseif (! $this->zip->addFile($file, $path)) {
            throw new ExtractArchiveFailure("extract : entry could not be added ($path)");
        }
        $this->entries[$path] = ['sha256' => $sha256, 'bytes' => $bytes, 'dataset' => $this->dataset];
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
        if ($this->partBytes !== null && $this->zip instanceof ArchiveVolumes) {
            $this->csvParts($path, $key, $columns, $rows, $period);

            return;
        }
        $n = 0;
        // ADR-974 (P1c-5.3) : streamed — the CSV is formatted through a small buffer (≤ ~1 MB), never held whole
        $this->stream($path, function (\Closure $append) use ($columns, $rows, &$n) {
            $buffer = fopen('php://memory', 'w+');
            $flush = function () use ($buffer, $append) {
                rewind($buffer);
                $append(stream_get_contents($buffer));
                ftruncate($buffer, 0);
                rewind($buffer);
            };
            try {
                fwrite($buffer, "\xEF\xBB\xBF");
                fputcsv($buffer, array_map(fn ($c) => __("companyExport.columns.$c"), $columns), ';');
                foreach ($rows as $row) {
                    fputcsv($buffer, CsvCell::row(array_map(fn ($c) => $row[$c] ?? '', $columns)), ';'); // ADR-964.5 : CSV formula injection guard
                    $n++;
                    if ($n % 1000 === 0) {
                        $this->checkpoint(); // ADR-974.2 : possession checked within a long dataset
                    }
                    if (ftell($buffer) >= 1048576) {
                        $flush();
                    }
                }
                $flush();
            } finally {
                fclose($buffer);
            }
        });
        $this->columnsOf[$path] = array_values($columns);
        $this->files[] = array_filter(['path' => $path, 'format' => 'csv', 'rows' => $n, 'period' => $period, 'description' => __("companyExport.files.$key")], fn ($v) => $v !== null);
    }

    /**
     * ADR-974.4 (P1c-5.5) — a CSV that may be cut into parts : each part is a complete CSV (BOM, the same header, whole
     * rows, CsvCell guard), at most partBytes (a part is closed BEFORE the row that would exceed it ; a single row larger
     * than the limit is a part of its own). One part : the historical name. Several : name.part-0001.csv…, each described
     * (of, index, count, rows) ; a part is handed to the volumes as soon as it is complete.
     */
    private function csvParts(string $path, string $key, array $columns, iterable $rows, ?array $period): void
    {
        $header = "\xEF\xBB\xBF".self::csvLine(array_map(fn ($c) => __("companyExport.columns.$c"), $columns));
        $description = __("companyExport.files.$key");
        $done = []; // completed parts : [file, bytes, sha256, rows]
        $named = []; // parts already handed over (multi-part)
        $part = null;
        $open = function () use (&$part, $header) {
            $file = $this->privateFile();
            $part = ['file' => $file, 'out' => fopen($file, 'wb'), 'hash' => hash_init('sha256'), 'bytes' => 0, 'rows' => 0];
            $this->appendPart($part, $header);
        };
        $close = function () use (&$part, &$done) {
            fclose($part['out']);
            $done[] = ['file' => $part['file'], 'bytes' => $part['bytes'], 'sha256' => hash_final($part['hash']), 'rows' => $part['rows']];
            $part = null;
        };
        $handOver = function (int $index) use (&$done, &$named, $path, $columns) {
            $p = $done[$index];
            $name = self::partName($path, $index + 1);
            $this->addOwned($p['file'], $name, $p['bytes'], $p['sha256']);
            $this->columnsOf[$name] = array_values($columns);
            $named[$index] = $name;
        };
        $open();
        $n = 0;
        foreach ($rows as $row) {
            $line = self::csvLine(CsvCell::row(array_map(fn ($c) => $row[$c] ?? '', $columns))); // ADR-964.5
            if ($part['rows'] > 0 && $this->partBytes < $part['bytes'] + strlen($line)) {
                $close();
                $handOver(count($done) - 1); // from now on the CSV has parts : each is handed over when complete
                $open();
            }
            $this->appendPart($part, $line);
            $part['rows']++;
            $n++;
            if ($n % 1000 === 0) {
                $this->checkpoint();
            }
        }
        $close();
        if (count($done) === 1) {
            $p = $done[0];
            $this->addOwned($p['file'], $path, $p['bytes'], $p['sha256']);
            $this->columnsOf[$path] = array_values($columns);
            $this->files[] = array_filter(['path' => $path, 'format' => 'csv', 'rows' => $n, 'period' => $period, 'description' => $description], fn ($v) => $v !== null);

            return;
        }
        $handOver(count($done) - 1);
        foreach ($done as $i => $p) {
            $this->files[] = array_filter(['path' => $named[$i], 'format' => 'csv', 'rows' => $p['rows'], 'period' => $period, 'description' => $description,
                'part' => ['of' => $path, 'index' => $i + 1, 'count' => count($done), 'total_rows' => $n]], fn ($v) => $v !== null);
        }
    }

    private function appendPart(array &$part, string $bytes): void
    {
        hash_update($part['hash'], $bytes);
        if (fwrite($part['out'], $bytes) !== strlen($bytes)) {
            throw new ExtractArchiveFailure('extract : write failed');
        }
        $part['bytes'] += strlen($bytes);
    }

    /** one CSV line exactly as fputcsv writes it (« ; » separator) */
    private static function csvLine(array $fields): string
    {
        static $buf = null;
        $buf ??= fopen('php://memory', 'w+');
        ftruncate($buf, 0);
        rewind($buf);
        fputcsv($buf, $fields, ';');
        rewind($buf);

        return stream_get_contents($buf);
    }

    /** time.csv → time.part-0001.csv (the directory kept) */
    public static function partName(string $path, int $index): string
    {
        $dot = strrpos($path, '.');
        $slash = strrpos($path, '/');
        $stem = ($dot !== false && ($slash === false || $dot > $slash)) ? substr($path, 0, $dot) : $path;
        $ext = ($dot !== false && ($slash === false || $dot > $slash)) ? substr($path, $dot) : '';

        return sprintf('%s.part-%04d%s', $stem, $index, $ext);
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

    /** ADR-974 — like content(), from a readable stream the provider wrote (copied by chunks, never read whole). */
    public function contentFrom(string $path, $stream, array $entry, ?array $columns = null): void
    {
        self::assertSafe($path);
        rewind($stream);
        $this->stream($path, function (\Closure $append) use ($stream) {
            while (! feof($stream) && ($chunk = fread($stream, 1 << 20)) !== false && $chunk !== '') {
                $this->checkpoint();
                $append($chunk);
            }
        });
        if ($columns !== null) {
            $this->columnsOf[$path] = array_values($columns);
        }
        $this->files[] = ['path' => $path] + $entry;
    }

    /** A stored file copied into the archive (absolute path on the private disk, archive-relative target). */
    public function file(string $absolutePath, string $target): void
    {
        self::assertSafe($target);
        $sha = hash_file('sha256', $absolutePath);
        $bytes = (int) filesize($absolutePath);
        if ($this->zip instanceof ArchiveVolumes) {
            $this->zip->addFile($absolutePath, $target, $bytes, $sha, false); // a stored file : never deleted
        } else {
            $this->zip->addFile($absolutePath, $target);
        }
        $this->entries[$target] = ['sha256' => $sha, 'bytes' => $bytes, 'dataset' => $this->dataset];
    }

    /** P1c-3 — an entry written from memory, hashed as written */
    public function put(string $path, string $content): void
    {
        if (strlen($content) > self::IN_MEMORY_MAX) { // ADR-974 : a large entry is not left in libzip's memory until the close
            $this->stream($path, fn (\Closure $append) => $append($content));

            return;
        }
        if ($this->zip instanceof ArchiveVolumes) {
            $this->zip->addString($path, $content);
        } else {
            $this->zip->addFromString($path, $content);
        }
        $this->entries[$path] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content), 'dataset' => $this->dataset];
    }

    /**
     * P1b-4 bis — a stored file copied into the archive ONLY if its bytes are the expected ones. The file is copied once,
     * hashed while copying, and the archive takes THAT copy : nothing can be substituted between the check and the copy.
     * Returns the size copied, or null when the content differs from $sha256 (no expected hash : copied as is).
     */
    public function verifiedFile(string $absolutePath, string $target, ?string $sha256, ?int $expectedBytes = null): ?int
    {
        $this->lastDigest = null;
        self::assertSafe($target);
        $this->checkpoint(); // ADR-974.2 : per document copy
        $in = fopen($absolutePath, 'rb');
        if ($in === false) {
            return null;
        }
        $tmp = $this->privateFile(); // ADR-974 : in the attempt's private directory (0700), the file 0600
        $out = fopen($tmp, 'wb');
        $hash = hash_init('sha256');
        $size = 0;
        while (! feof($in) && ($chunk = fread($in, 1 << 20)) !== false && $chunk !== '') {
            hash_update($hash, $chunk);
            if (fwrite($out, $chunk) !== strlen($chunk)) { // ADR-974.4 : ENOSPC / incomplete write — never a truncated copy
                fclose($in);
                fclose($out);
                throw new ExtractArchiveFailure('extract : write failed');
            }
            $size += strlen($chunk);
        }
        fclose($in);
        fclose($out);
        $digest = hash_final($hash);
        if (($sha256 !== null && $sha256 !== '' && ! hash_equals(strtolower($sha256), $digest)) || ($expectedBytes !== null && $expectedBytes !== $size)) {
            @unlink($tmp); // ADR-974.7 : the recorded size is checked on the copied bytes too, before anything enters the archive

            return null;
        }
        $this->addOwned($tmp, $target, $size, $digest);
        $this->lastDigest = $digest; // ADR-974.7 : the digest of the bytes actually copied (never the recorded one)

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
