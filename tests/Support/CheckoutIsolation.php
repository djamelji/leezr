<?php

namespace Tests\Support;

use Composer\Autoload\ClassLoader;

/**
 * ADR-974.3 — a test run proves the code of ITS checkout, or does not run.
 *
 * A worktree whose vendor/ was a symbolic link to another checkout's vendor loaded that OTHER checkout's app/, tests/ and
 * factories : Composer derives the project root from its own __DIR__, which PHP resolves to the real path. A green suite
 * then proved code that was not the SHA announced. Checked before any test (tests/bootstrap.php, which loads this file by
 * path, never through the autoloader under suspicion) and again on the booted application (TestCase) :
 *  - the PSR-4 roots and classmap entries of the project's own namespaces, and representative classes, resolve inside it ;
 *  - no project class already declared comes from elsewhere ;
 *  - the installed packages match this checkout's composer.lock (shared third-party packages are fine, if they are the ones
 *    this SHA locks) ;
 *  - the application's base, configuration and migrations paths are this checkout's.
 * Any violation stops the run before the first test.
 */
final class CheckoutIsolation
{
    public const PROJECT_NAMESPACES = ['App\\', 'Database\\Factories\\', 'Database\\Seeders\\', 'Tests\\'];

    public const PROBES = ['App\\Core\\Models\\Company', 'Database\\Factories\\UserFactory', 'Database\\Seeders\\PlatformSeeder', 'Tests\\TestCase'];

    private static bool $applicationChecked = false;

    /** @return list<string> the violations (empty : isolated) */
    public static function check(string $root, ClassLoader $loader, ?string $vendorDir = null): array
    {
        $root = self::real($root);
        $inside = fn (?string $path) => $path !== null && ($p = self::real($path)) !== null && ($p === $root || str_starts_with($p, $root.DIRECTORY_SEPARATOR));
        // a path that does not exist loads nothing (a package's empty PSR-4 declaration, a classmap entry of a file absent here)
        $foreign = fn (string $path) => self::real($path) !== null && ! $inside($path);
        $violations = [];

        foreach ($loader->getPrefixesPsr4() as $prefix => $dirs) {
            if (! in_array($prefix, self::PROJECT_NAMESPACES, true)) {
                continue;
            }
            foreach ($dirs as $dir) {
                if ($foreign($dir) && ! str_contains((string) self::real($dir), DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                    $violations[] = "PSR-4 $prefix resolves to ".(self::real($dir) ?? $dir).' (outside '.$root.')';
                }
            }
        }
        foreach ($loader->getClassMap() as $class => $file) {
            if (self::isProject($class) && $foreign($file)) {
                $violations[] = "classmap $class → ".(self::real($file) ?? $file);
                break; // one is enough to stop ; the PSR-4 lines say where
            }
        }
        foreach (self::PROBES as $class) {
            $file = $loader->findFile($class);
            if (! $file || ! $inside($file)) {
                $violations[] = "$class would load from ".($file ? (self::real($file) ?? $file) : 'nowhere');
            }
        }
        foreach (array_merge(get_declared_classes(), get_declared_traits(), get_declared_interfaces()) as $class) {
            if (self::isProject($class) && ($file = (new \ReflectionClass($class))->getFileName()) && ! $inside($file)) {
                $violations[] = "$class already loaded from ".$file;
            }
        }
        $vendorDir ??= $root.'/vendor';

        return array_merge($violations, self::lockMismatches($root.'/composer.lock', $vendorDir.'/composer/installed.json'));
    }

    /** @return list<string> */
    public static function lockMismatches(string $lockFile, string $installedFile): array
    {
        $lock = json_decode((string) @file_get_contents($lockFile), true);
        $installed = json_decode((string) @file_get_contents($installedFile), true);
        if (! is_array($lock) || ! is_array($installed)) {
            return ["composer.lock or vendor/composer/installed.json unreadable ($lockFile, $installedFile)"];
        }
        $locked = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
            $locked[$p['name']] = $p['version'];
        }
        $have = [];
        foreach ($installed['packages'] ?? $installed as $p) {
            $have[$p['name']] = $p['version'];
        }
        $out = [];
        foreach ($locked as $name => $version) {
            if (! isset($have[$name])) {
                $out[] = "package $name $version locked but not installed";
            } elseif ($have[$name] !== $version) {
                $out[] = "package $name installed {$have[$name]}, this checkout locks $version";
            }
        }
        foreach (array_diff_key($have, $locked) as $name => $version) {
            $out[] = "package $name $version installed but not in this checkout's composer.lock";
        }

        return array_slice($out, 0, 20);
    }

    /** bootstrap : stops the process before any test */
    public static function enforce(string $root, ClassLoader $loader): void
    {
        $violations = self::check($root, $loader);
        if ($violations !== []) {
            fwrite(STDERR, 'Refused (ADR-974.3) : this test run would not prove the code of '.self::real($root)." :\n  - ".implode("\n  - ", $violations)
                ."\nA worktree needs its own vendor/composer, vendor/autoload.php and vendor/bin (packages may be shared if they match composer.lock).\n");
            exit(3);
        }
    }

    /** TestCase : the booted application's own paths, once per process */
    public static function enforceApplication(string $root, string $basePath, string $configPath, string $migrationsPath): void
    {
        if (self::$applicationChecked) {
            return;
        }
        $root = self::real($root);
        foreach (['base' => $basePath, 'config' => $configPath, 'migrations' => $migrationsPath] as $what => $path) {
            $real = self::real($path);
            if ($real === null || ($real !== $root && ! str_starts_with($real, $root.DIRECTORY_SEPARATOR))) {
                fwrite(STDERR, "Refused (ADR-974.3) : the application's $what path is $path, outside $root.\n");
                exit(3);
            }
        }
        self::$applicationChecked = true;
    }

    private static function isProject(string $class): bool
    {
        foreach (self::PROJECT_NAMESPACES as $ns) {
            if (str_starts_with($class, $ns)) {
                return true;
            }
        }

        return false;
    }

    private static function real(string $path): ?string
    {
        $real = realpath($path);

        return $real === false ? null : $real;
    }
}
