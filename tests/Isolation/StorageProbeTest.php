<?php

namespace Tests\Isolation;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-966.29 — the probe started twice at the same time by TestRunIsolationTest (not part of the default suites) : it writes
 * on a faked disk and on the real local disk, waits while the other run fakes and cleans its own, then finds its bytes intact.
 */
class StorageProbeTest extends TestCase
{
    public function test_my_files_survive_another_run(): void
    {
        $mine = (string) getenv('PROBE_TOKEN');
        $this->assertNotSame('', $mine);
        Storage::disk('local')->put('probe.txt', $mine);
        Storage::fake('public');
        Storage::disk('public')->put('probe.txt', $mine);
        $this->assertStringContainsString('/framework/testing/runs/', storage_path(), 'a per-run storage tree');
        file_put_contents((string) getenv('PROBE_REPORT'), storage_path().PHP_EOL.config('database.redis.options.prefix'));
        usleep(2_500_000); // the other run starts, fakes the same disks and writes its own token meanwhile
        Storage::fake('local'); // what a test of the other run does : it must never reach this run's files…
        Storage::disk('local')->put('other.txt', 'x');
        $this->assertSame($mine, Storage::disk('public')->get('probe.txt'), 'the faked disk of this run is intact');
    }
}
