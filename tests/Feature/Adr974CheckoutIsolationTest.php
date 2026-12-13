<?php

namespace Tests\Feature;

use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\Process;
use Tests\Support\CheckoutIsolation;
use Tests\TestCase;

/**
 * ADR-974.3 — the isolation check itself : silent on this checkout, and it stops a run that would load another checkout's
 * code (the old « vendor -> main/vendor » worktree) or packages that are not the ones this SHA locks.
 */
class Adr974CheckoutIsolationTest extends TestCase
{
    private function loader(): ClassLoader
    {
        return array_values(ClassLoader::getRegisteredLoaders())[0];
    }

    public function test_this_run_proves_this_checkout(): void
    {
        $this->assertSame([], CheckoutIsolation::check(base_path(), $this->loader()));
        $this->assertStringStartsWith(realpath(base_path()), realpath((new \ReflectionClass(self::class))->getFileName()));
    }

    public function test_a_run_loading_another_checkouts_code_is_refused(): void
    {
        $other = sys_get_temp_dir().'/adr974-other-'.bin2hex(random_bytes(4));
        mkdir($other);
        copy(base_path('composer.lock'), "$other/composer.lock");
        try {
            // seen from « another checkout » : every project namespace, probe and loaded class of this run is foreign
            $v = CheckoutIsolation::check($other, $this->loader(), base_path('vendor'));
            $text = implode("\n", $v);
            foreach (['PSR-4 App\\', 'PSR-4 Tests\\', 'App\\Core\\Models\\Company would load from', 'Tests\\TestCase would load from', 'already loaded from'] as $needle) {
                $this->assertStringContainsString($needle, $text);
            }
        } finally {
            @unlink("$other/composer.lock");
            @rmdir($other);
        }
    }

    public function test_packages_that_this_sha_does_not_lock_are_refused(): void
    {
        $dir = sys_get_temp_dir().'/adr974-lock-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("$dir/composer.lock", json_encode(['packages' => [['name' => 'a/a', 'version' => '1.0.0'], ['name' => 'b/b', 'version' => '2.0.0']], 'packages-dev' => [['name' => 'c/c', 'version' => '3.0.0']]]));
            file_put_contents("$dir/installed.json", json_encode(['packages' => [['name' => 'a/a', 'version' => '1.0.0'], ['name' => 'b/b', 'version' => '2.1.0'], ['name' => 'd/d', 'version' => '4.0.0']]]));
            $this->assertSame([
                'package b/b installed 2.1.0, this checkout locks 2.0.0',
                'package c/c 3.0.0 locked but not installed',
                'package d/d 4.0.0 installed but not in this checkout\'s composer.lock',
            ], CheckoutIsolation::lockMismatches("$dir/composer.lock", "$dir/installed.json"));
            $this->assertSame([], CheckoutIsolation::lockMismatches(base_path('composer.lock'), base_path('vendor/composer/installed.json')), 'this checkout : conform');
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    public function test_the_bootstrap_stops_the_process_before_any_test(): void
    {
        $other = sys_get_temp_dir();
        $run = Process::path(base_path())->run(['php', '-r', 'require "vendor/autoload.php"; require "tests/Support/CheckoutIsolation.php"; Tests\Support\CheckoutIsolation::enforce($argv[1], array_values(Composer\Autoload\ClassLoader::getRegisteredLoaders())[0]); echo "RAN";', $other]);
        $this->assertSame(3, $run->exitCode());
        $this->assertStringNotContainsString('RAN', $run->output());
        $this->assertStringContainsString('Refused (ADR-974.3)', $run->errorOutput());
    }
}
