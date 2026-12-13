<?php

namespace Tests\Feature;

use App\Core\DataExtract\ExtractSink;
use Tests\TestCase;
use ZipArchive;

/**
 * ADR-974 (P1c-5.3, step C) — the sink streams its entries : a CSV is never held whole (PHP memory nor libzip's), each
 * entry is fed from a private file (directory 0700, file 0600) that stays until the archive is closed, its digest is the
 * one of the bytes the archive holds, a failing producer adds nothing, and nothing is left behind once the sink is gone.
 * The v2 contract (BOM, « ; », CsvCell guard) is unchanged.
 */
class Adr974ExtractSinkStreamingTest extends TestCase
{
    private string $zipPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zipPath = tempnam(sys_get_temp_dir(), 'adr974sink');
    }

    protected function tearDown(): void
    {
        @unlink($this->zipPath);
        parent::tearDown();
    }

    private function open(): ZipArchive
    {
        $zip = new ZipArchive;
        $zip->open($this->zipPath, ZipArchive::OVERWRITE);

        return $zip;
    }

    /** the private directories of live sinks */
    private static function dirs(): array
    {
        // ADR-974.6 : the private directories live under the engine's own temporary root (no longer the system's)
        return array_values(array_filter(glob(\App\Core\DataExtract\ExtractTemp::root().'/*') ?: [], 'is_dir'));
    }

    public function test_entries_are_streamed_from_private_files_hashed_as_written_and_cleaned_after_the_close(): void
    {
        $before = self::dirs();
        $zip = $this->open();
        $sink = new ExtractSink($zip);
        $rows = (function () {
            for ($i = 0; $i < 30000; $i++) { // > 1 MB of CSV : several buffer flushes
                yield ['a' => "ligne $i", 'b' => $i % 7 === 0 ? '=SUM(A1)' : (string) $i];
            }
        })();
        $sink->csv('data/big.csv', 'audit', ['a', 'b'], $rows);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, str_repeat("x;y\n", 100000));
        $sink->contentFrom('data/from_stream.csv', $stream, ['format' => 'csv', 'rows' => 100000]);
        fclose($stream);
        $sink->put('data/large.json', json_encode(array_fill(0, 40000, 'valeur')));
        $sink->put('data/small.txt', 'petit');

        $dir = array_values(array_diff(self::dirs(), $before));
        $this->assertCount(1, $dir, 'one private directory for the attempt');
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir[0])), -4));
        $files = glob($dir[0].'/*');
        $this->assertCount(3, $files, 'the three large entries are fed from files ; the small one from memory');
        foreach ($files as $f) {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($f)), -4));
        }
        $this->assertTrue($zip->close(), 'libzip reads the files at the close : they are still there');

        $read = new ZipArchive;
        $read->open($this->zipPath);
        foreach (['data/big.csv', 'data/from_stream.csv', 'data/large.json', 'data/small.txt'] as $path) {
            $bytes = $read->getFromName($path);
            $this->assertSame(hash('sha256', $bytes), $sink->entries[$path]['sha256'], "$path : the digest is the one of the archived bytes");
            $this->assertSame(strlen($bytes), $sink->entries[$path]['bytes']);
        }
        $csv = $read->getFromName('data/big.csv');
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'BOM kept');
        $lines = explode("\n", rtrim($csv, "\n"));
        $this->assertCount(30001, $lines);
        $this->assertSame('"ligne 0";\'=SUM(A1)', $lines[1], '« ; » separator and the formula guard (CsvCell) kept');
        $this->assertSame(30000, $sink->files[0]['rows']);
        $read->close();

        unset($sink);
        $this->assertSame($before, self::dirs(), 'files and directory removed once the sink is gone');
    }

    public function test_a_producer_failing_midway_adds_no_entry_and_leaves_nothing(): void
    {
        $before = self::dirs();
        $zip = $this->open();
        $sink = new ExtractSink($zip);
        $rows = (function () {
            for ($i = 0; $i < 50000; $i++) {
                if ($i === 40000) {
                    throw new \RuntimeException('source lost');
                }
                yield ['a' => str_repeat('z', 40)];
            }
        })();
        try {
            $sink->csv('data/broken.csv', 'audit', ['a'], $rows);
            $this->fail('the failure must surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('source lost', $e->getMessage());
        }
        $this->assertArrayNotHasKey('data/broken.csv', $sink->entries);
        $this->assertSame([], $sink->files);
        $sink->put('ok.txt', 'ok');
        $zip->close();
        $read = new ZipArchive;
        $read->open($this->zipPath);
        $this->assertFalse($read->getFromName('data/broken.csv'), 'no partial entry in the archive');
        $read->close();
        unset($sink, $e, $rows); // the exception's trace and the generator reference the sink
        $this->assertSame($before, self::dirs());
    }

    public function test_a_sink_dropped_while_its_archive_is_still_open_leaves_no_dangling_entry(): void
    {
        $before = self::dirs();
        $zip = $this->open();
        $sink = new ExtractSink($zip);
        $sink->csv('data/a.csv', 'audit', ['a'], [['a' => str_repeat('y', 300000)]]);
        unset($sink); // an error escaped before the close : the archive is abandoned
        $this->assertSame($before, self::dirs());
        set_error_handler(fn ($no, $msg) => throw new \ErrorException($msg, 0, $no));
        try {
            $zip->close(); // libzip must not look for the removed files (« Can't open file »)
            $this->addToAssertionCount(1);
        } finally {
            restore_error_handler();
        }
    }

    public function test_a_large_csv_does_not_grow_php_memory_with_its_size(): void
    {
        $zip = $this->open();
        $sink = new ExtractSink($zip);
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $sink->csv('data/huge.csv', 'audit', ['a', 'b', 'c'], (function () {
            for ($i = 0; $i < 200000; $i++) { // ≈ 12 MB of CSV
                yield ['a' => "identifiant-$i", 'b' => 'du texte libre assez long pour peser', 'c' => (string) ($i * 3)];
            }
        })());
        $growth = memory_get_peak_usage() - $base;
        $zip->close();
        $this->assertGreaterThan(10 * 1048576, $sink->entries['data/huge.csv']['bytes']);
        $this->assertLessThan(4 * 1048576, $growth, 'the CSV is never held whole (it was : php://temp then stream_get_contents then addFromString)');
    }
}
