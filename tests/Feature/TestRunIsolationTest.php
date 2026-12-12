<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * ADR-966.29 (P1c-3 ter) — two PHPUnit runs at the same time in the same worktree never share their storage, their faked
 * disks or their Redis keys, and the end of one never deletes the files of the other (tests/bootstrap.php).
 */
class TestRunIsolationTest extends TestCase
{
    public function test_two_concurrent_runs_never_share_storage_nor_delete_each_others_files(): void
    {
        $dir = sys_get_temp_dir().'/leezr-isolation-'.uniqid();
        mkdir($dir);
        $runs = [];
        foreach (['A', 'B'] as $i => $token) {
            usleep($i * 800_000); // B starts while A is between its writes and its checks
            $runs[$token] = Process::path(base_path())->timeout(120)
                ->env(['PROBE_TOKEN' => "token-$token", 'PROBE_REPORT' => "$dir/$token", 'TEST_RUN_ID' => false, 'LARAVEL_STORAGE_PATH' => false, 'REDIS_PREFIX' => false])
                ->start([PHP_BINARY, 'vendor/bin/phpunit', 'tests/Isolation/StorageProbeTest.php']);
        }
        foreach ($runs as $token => $run) {
            $result = $run->wait();
            $this->assertTrue($result->successful(), "run $token : ".$result->output().$result->errorOutput());
        }
        [$a, $b] = [explode(PHP_EOL, file_get_contents("$dir/A")), explode(PHP_EOL, file_get_contents("$dir/B"))];
        $this->assertNotSame($a[0], $b[0], 'two storage trees');
        $this->assertNotSame($a[1], $b[1], 'two Redis prefixes');
        $this->assertDirectoryDoesNotExist($a[0], 'each run removes its own tree at exit');
        $this->assertDirectoryDoesNotExist($b[0]);
        $this->assertDirectoryExists(storage_path('app/private'), 'and never the tree of the run still going (this one)');
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
}
