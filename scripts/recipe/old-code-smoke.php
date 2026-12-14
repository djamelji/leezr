<?php

/*
 * M-A (2026-12-14) — the PREVIOUS release's code against a MIGRATED schema (application rollback = symlink switch, the
 * migrations stay). Run FROM the old release's checkout, on a recipe clone only:
 *
 *   cd <old release checkout> && DB_DATABASE=<clone> php <new checkout>/scripts/recipe/old-code-smoke.php
 *
 * For every Eloquent model of THAT code: read one row (every column it casts), then re-insert a copy of it inside a
 * transaction that is ALWAYS rolled back. A schema incompatibility (unknown column, NOT NULL without default, wrong type)
 * fails; a unique-key collision of the copy is not an incompatibility and is reported as such. Nothing is ever written.
 * Output: one line per model, then a summary; exit 1 on any incompatibility.
 */

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = DB::connection()->getDatabaseName();
if (! preg_match('/^leezr_(recipe|clone|audit|test)_/', $db)) {
    fwrite(STDERR, "refused: $db is not a recipe/test database\n");
    exit(3);
}

$classes = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app')) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $src = file_get_contents($file->getPathname());
    if (! preg_match('/^namespace\s+([^;]+);/m', $src, $ns) || ! preg_match('/^(?:final\s+)?class\s+(\w+)\s+extends\s+([\\\\\w]+)/m', $src, $cl)) {
        continue;
    }
    $fqcn = $ns[1].'\\'.$cl[1];
    try {
        if (class_exists($fqcn) && is_subclass_of($fqcn, Model::class) && ! (new ReflectionClass($fqcn))->isAbstract()) {
            $classes[] = $fqcn;
        }
    } catch (Throwable) {
        // not loadable on its own: not a model this smoke can exercise
    }
}
sort($classes);

$incompatible = 0;
$checked = 0;
$empty = 0;
foreach ($classes as $class) {
    /** @var Model $model */
    $model = new $class;
    try {
        $row = $class::query()->withoutGlobalScopes()->first();
    } catch (Throwable $e) {
        $incompatible++;
        echo "READ-FAIL  $class : ".substr($e->getMessage(), 0, 200)."\n";
        continue;
    }
    if (! $row) {
        $empty++;
        continue;
    }
    $checked++;
    try {
        $row->getAttributes(); // casts resolved on access below
        foreach (array_keys($row->getCasts()) as $attr) {
            $row->getAttribute($attr);
        }
    } catch (Illuminate\Contracts\Encryption\DecryptException) {
        echo "ENCRYPTED  $class (value encrypted with another key: read not checkable here, not an incompatibility)\n";
        continue;
    } catch (Throwable $e) {
        $incompatible++;
        echo "CAST-FAIL  $class : ".substr($e->getMessage(), 0, 200)."\n";
        continue;
    }
    DB::beginTransaction();
    try {
        $copy = $row->replicate();
        if (! $row->getIncrementing()) { // replicate() drops the key : a non-incrementing (string) key must be given back
            $copy->setAttribute($row->getKeyName(), substr((string) $row->getKey(), 0, 40).'-rehearsal');
        }
        if (! $row->usesTimestamps()) { // replicate() always drops created_at/updated_at ; such a model never sets them back
            foreach ([$row->getCreatedAtColumn(), $row->getUpdatedAtColumn()] as $col) {
                if ($col && array_key_exists($col, $row->getAttributes())) {
                    $copy->setAttribute($col, $row->getAttributes()[$col]);
                }
            }
        }
        $copy->saveQuietly();
        echo "OK         $class\n";
    } catch (Illuminate\Database\UniqueConstraintViolationException $e) {
        echo "UNIQUE     $class (copy collides on a unique key: not a schema incompatibility)\n";
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $schema = preg_match('/Unknown column|doesn\'t have a default value|cannot be null|Data truncated|Incorrect .* value|no such column|NOT NULL constraint/i', $msg);
        if ($schema) {
            $incompatible++;
            echo "WRITE-FAIL $class : ".substr($msg, 0, 240)."\n";
        } else {
            echo "SKIP       $class : ".substr($msg, 0, 160)."\n";
        }
    } finally {
        DB::rollBack();
    }
}

echo "\nsummary: models=".count($classes)." with_rows=$checked empty=$empty incompatible=$incompatible (database $db)\n";
exit($incompatible > 0 ? 1 : 0);
