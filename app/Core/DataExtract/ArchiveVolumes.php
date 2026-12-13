<?php

namespace App\Core\DataExtract;

use ZipArchive;

/**
 * ADR-974.4 (P1c-5.5) — the archive of one build attempt, as standard, independent ZIP volumes.
 *
 * Entries are added to the CURRENT volume ; one that would take it beyond the target size (uncompressed bytes added,
 * a prudent upper bound) first closes it and opens the next — an entry is never split here (a CSV is cut into parts
 * upstream, by the sink). While no volume was ever closed the set is « mono » : its single volume is finished EXACTLY as
 * the historical archive (contract v2). After a first roll it is « multi » : every data volume carries its own
 * _integrity/volume-NNN/{VOLUME.txt,SHA256SUMS} (paths relative to the common extraction root, so `shasum -a 256 -c
 * _integrity/volume-NNN/SHA256SUMS` checks it alone), and an index.zip, written after all data volumes are closed and
 * hashed, holds the global manifest (v3), the readme and the global SHA256SUMS.
 *
 * libzip reads an added file when its archive is CLOSED : the files feeding a volume are deleted only after its close —
 * closing a volume frees its build files (the finished ZIP stays, of course).
 */
final class ArchiveVolumes
{
    public const INTEGRITY_DIR = '_integrity';

    /** @var list<array{number: int, name: string, path: string, bytes: int, sha256: string, entries: int}> closed data volumes */
    public array $closed = [];

    /** @var array<string, int> archive path => volume number : one path, one volume, over the whole set */
    public array $where = [];

    private ?ZipArchive $zip = null;

    private int $number = 0;

    private int $bytes = 0;

    /** @var array<string, array{sha256: string, bytes: int}> entries of the current volume */
    private array $entries = [];

    /** @var list<string> files feeding the current volume (deleted after its close) */
    private array $feeding = [];

    private int $total = 0;

    /** the mono archive's root files are being written : they never open a new volume */
    private bool $finishing = false;

    /**
     * @param  string  $dir  absolute directory of this attempt's volumes (created, private to the attempt)
     * @param  \Closure(int $nextNumber, int $bytesNeeded): void|null  $beforeOpen  possession / capacity check before each new
     *                                                                              volume (its target, or the indivisible entry opening it when larger), a large entry, and the index
     */
    public function __construct(
        public readonly string $dir,
        private readonly int $targetBytes,
        private readonly int $maxVolumes,
        private readonly int $maxTotalBytes,
        private readonly ?\Closure $beforeOpen = null,
    ) {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new ExtractArchiveFailure('extract : volume directory could not be created');
        }
        $this->open($this->targetBytes);
    }

    public function isMulti(): bool
    {
        return $this->closed !== [];
    }

    public function currentNumber(): int
    {
        return $this->number;
    }

    public static function volumeName(int $n): string
    {
        return sprintf('volume-%03d.zip', $n);
    }

    /** a file the volume reads at its close ; $owned : deleted after the close (a build file) */
    public function addFile(string $file, string $path, int $bytes, string $sha256, bool $owned): void
    {
        $this->reserve($path, $bytes);
        if (! $this->zip->addFile($file, $path)) {
            throw new ExtractArchiveFailure("extract : entry could not be added ($path)");
        }
        if ($owned) {
            $this->feeding[] = $file;
        }
        $this->record($path, $bytes, $sha256);
    }

    public function addString(string $path, string $content): void
    {
        $this->reserve($path, strlen($content));
        if (! $this->zip->addFromString($path, $content)) {
            throw new ExtractArchiveFailure("extract : entry could not be added ($path)");
        }
        $this->record($path, strlen($content), hash('sha256', $content));
    }

    /**
     * Mono : the single volume gets the historical root files (manifest, readme, SHA256SUMS written by $finishMono) and is
     * closed. Multi : the last data volume is closed with its integrity files, then the index is written by $writeIndex.
     *
     * @param  \Closure(self): void  $finishMono
     * @param  \Closure(ZipArchive, list<array>): void  $writeIndex  receives the open index and the closed data volumes
     * @return array{multi: bool, volumes: list<array>, index: ?array{name: string, path: string, bytes: int, sha256: string}}
     */
    public function finish(\Closure $finishMono, \Closure $writeIndex): array
    {
        if (! $this->isMulti()) {
            $this->finishing = true;
            $finishMono($this);
            $this->closeCurrent(false);

            return ['multi' => false, 'volumes' => $this->closed, 'index' => null];
        }
        $this->closeCurrent(true);
        if ($this->beforeOpen) {
            ($this->beforeOpen)(0, 16 << 20); // the index : manifest, readme, sums
        }
        $index = new ZipArchive;
        $path = $this->dir.'/index.zip';
        if ($index->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new ExtractArchiveFailure('extract : index could not be created');
        }
        $writeIndex($index, $this->closed);
        if (! $index->close()) {
            throw new ExtractArchiveFailure('extract : index could not be written');
        }

        return ['multi' => true, 'volumes' => $this->closed,
            'index' => ['name' => 'index.zip', 'path' => $path, 'bytes' => (int) filesize($path), 'sha256' => hash_file('sha256', $path)]];
    }

    /** an attempt abandoned : pending entries dropped (libzip never reads a removed file), build files and volumes removed */
    public function abandon(): void
    {
        if ($this->zip !== null) {
            try {
                $this->zip->unchangeAll();
                $this->zip->close();
            } catch (\Throwable) {
                // already closed / never opened
            }
            $this->zip = null;
        }
        foreach ($this->feeding as $f) {
            @unlink($f);
        }
        $this->feeding = [];
        foreach (glob($this->dir.'/*.zip') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function __destruct()
    {
        if ($this->zip !== null) {
            $this->abandon(); // never finished : an error escaped
        }
    }

    private function reserve(string $path, int $bytes): void
    {
        if (isset($this->where[$path])) {
            throw new \LogicException("extract : two entries share the path « $path » (volumes {$this->where[$path]} and {$this->number})");
        }
        if ($this->total + $bytes > $this->maxTotalBytes) {
            throw new ExtractLimitExceeded('max_total_bytes');
        }
        if (! $this->finishing && $this->bytes > 0 && $this->bytes + $bytes > $this->targetBytes) {
            $this->roll($bytes);
        } elseif ($bytes > $this->targetBytes && $this->beforeOpen) {
            ($this->beforeOpen)($this->number, $bytes); // an indivisible entry larger than the target : its own need
        }
    }

    private function record(string $path, int $bytes, string $sha256): void
    {
        $this->entries[$path] = ['sha256' => $sha256, 'bytes' => $bytes];
        $this->where[$path] = $this->number;
        $this->bytes += $bytes;
        $this->total += $bytes;
    }

    private function roll(int $firstEntryBytes): void
    {
        if ($this->number >= $this->maxVolumes) {
            throw new ExtractLimitExceeded('max_volumes');
        }
        $this->closeCurrent(true);
        $this->open(max($this->targetBytes, $firstEntryBytes));
    }

    private function open(int $need): void
    {
        $next = $this->number + 1;
        if ($this->beforeOpen) {
            ($this->beforeOpen)($next, $need);
        }
        $zip = new ZipArchive;
        if ($zip->open($this->dir.'/'.self::volumeName($next), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new ExtractArchiveFailure('extract : volume could not be created');
        }
        $this->zip = $zip;
        $this->number = $next;
        $this->bytes = 0;
        $this->entries = [];
    }

    /** closes the current volume ; $integrity : a multi-volume data volume carries its own control files */
    private function closeCurrent(bool $integrity): void
    {
        if ($integrity) {
            $base = self::INTEGRITY_DIR.sprintf('/volume-%03d', $this->number);
            $this->zip->addFromString("$base/VOLUME.txt", ExtractManifest::volumeText($this->number, count($this->entries)));
            $this->zip->addFromString("$base/SHA256SUMS", ExtractManifest::checksums($this->entries));
        }
        $count = count($this->entries);
        if (! $this->zip->close()) {
            throw new ExtractArchiveFailure('extract : volume could not be written');
        }
        $this->zip = null;
        foreach ($this->feeding as $f) {
            @unlink($f); // read by libzip at the close : no longer needed
        }
        $this->feeding = [];
        $path = $this->dir.'/'.self::volumeName($this->number);
        $this->closed[] = ['number' => $this->number, 'name' => self::volumeName($this->number), 'path' => $path,
            'bytes' => (int) filesize($path), 'sha256' => hash_file('sha256', $path), 'entries' => $count];
    }
}
