<?php

namespace Tests\Support;

use App\Core\DataExtract\ColumnType;
use App\Core\DataExtract\DataExtractRegistry;
use PHPUnit\Framework\Assert;

/**
 * P1c-3 bis (ADR-966.27) — the extraction contract v2, verified on every archive a Data Extract test builds : each CSV file
 * has the columns its manifest describes, every cell satisfies the type its module declared, no column is left
 * undeclared, and SHA256SUMS matches the bytes. Run from each domain test, so every dataset is checked on its own data.
 */
final class ExtractContract
{
    /** @var array<string, int> dataset key => typed cells checked during this test run */
    public static array $checked = [];

    /** @var array<string, int> « source => target » => references resolved in the archive during this test run */
    public static array $resolved = [];

    /** @param  array<string, string>  $files  archive entries */
    public static function assertConforms(array $files): void
    {
        $m = json_decode($files['manifest.json'] ?? 'null', true);
        if (! is_array($m) || ($m['format_version'] ?? 1) < 2) {
            return;
        }
        foreach (array_filter(explode("\n", $files['SHA256SUMS'] ?? '')) as $line) {
            [$hash, $path] = explode('  ', $line, 2);
            Assert::assertSame(hash('sha256', $files[$path] ?? ''), $hash, "SHA256SUMS : $path");
        }
        $registry = collect(DataExtractRegistry::datasets())->keyBy('key');
        $parsed = [];
        $csv = function (string $path) use ($files, &$parsed) {
            return $parsed[$path] ??= self::rows($files[$path]);
        };
        $relations = [];
        foreach ($m['datasets'] as $d) {
            $def = $registry[$d['key']] ?? null;
            Assert::assertNotNull($def, "{$d['key']} : a registered dataset");
            foreach ($d['files'] as $f) {
                if (! isset($f['columns'])) {
                    continue;
                }
                $keys = array_column($f['columns'], 'key');
                if (str_ends_with($f['path'], '.json')) {
                    $object = json_decode($files[$f['path']], true);
                    Assert::assertSame($keys, array_keys($object), "{$f['path']} : properties = described columns");
                    foreach ($object as $key => $value) {
                        $cell = match (true) {
                            $value === null => '', is_array($value) => json_encode($value), is_bool($value) => ($value ? 'yes' : 'no'), default => (string) $value
                        };
                        $spec = $def->typeOf($f['path'], $key);
                        Assert::assertTrue($spec === null || ColumnType::accepts($spec, $cell), "{$f['path']} : $key « ".mb_substr($cell, 0, 80)." » is not $spec");
                        self::$checked[$d['key']] = (self::$checked[$d['key']] ?? 0) + ($cell === '' ? 0 : 1);
                    }

                    continue;
                }
                foreach ($f['columns'] as $j => $c) {
                    if (isset($c['relation'])) {
                        Assert::assertEquals($def->relationOf($f['path'], $c['key'], fn ($p) => collect(array_keys($files))->contains(fn ($e) => \App\Core\DataExtract\DatasetDefinition::pathMatches($p, $e))),
                            $c['relation'] + ['target' => null, 'entity' => null, 'where' => null, 'resolves' => null], "{$f['path']}#{$c['key']} : relation described as declared");
                        if ($c['relation']['target_in_archive'] ?? false) {
                            $relations[] = [$f['path'], $j, $c['key'], $c['references'], $c['relation']['cardinality'], $c['relation']['where'] ?? null, $keys, $c['relation']['resolves']];
                        }
                    }
                }
                $rows = $csv($f['path']);
                Assert::assertSame($keys === [] ? 0 : count($keys), count(array_shift($rows) ?? []), "{$f['path']} : header = described columns");
                Assert::assertCount($f['rows'], $rows, "{$f['path']} : described rows");
                foreach ($rows as $i => $cells) {
                    Assert::assertCount(count($keys), $cells, "{$f['path']} line ".($i + 2).' : cell count');
                    foreach ($keys as $j => $key) {
                        $spec = $def->typeOf($f['path'], $key);
                        if ($spec === null) {
                            continue; // an undeclared column fails the static invariant (DataExtractEngineTest), not here
                        }
                        Assert::assertTrue(ColumnType::accepts($spec, $cells[$j]), "{$f['path']} line ".($i + 2)." : $key « ".mb_substr($cells[$j], 0, 80)." » is not $spec");
                        self::$checked[$d['key']] = (self::$checked[$d['key']] ?? 0) + ($cells[$j] === '' ? 0 : 1);
                    }
                }
            }
        }
        // P1c-3 bis — referential integrity : a value referring to a target present in the archive is one of its keys
        foreach ($relations as [$path, $j, $key, $target, $cardinality, $where, $sourceKeys, $resolves]) {
            [$pattern, $column] = explode('#', $target);
            $qualifier = $where ? array_key_first($where) : null;
            $known = [];
            foreach (array_filter(array_keys($files), fn ($e) => \App\Core\DataExtract\DatasetDefinition::pathMatches($pattern, $e)) as $t) {
                $rows = $csv($t);
                $targetKeys = self::keysOf($m, $t);
                $at = array_search($column, $targetKeys, true);
                Assert::assertNotFalse($at, "$target : the target column exists");
                $qat = $qualifier ? array_search($qualifier, $targetKeys, true) : null;
                foreach (array_slice($rows, 1) as $r) {
                    $known[($qualifier ? $r[$qat].'|' : '').$r[$at]] = true;
                }
            }
            foreach (array_slice($csv($path), 1) as $i => $cells) {
                $values = $cardinality === 'many_to_many' ? array_filter(array_map('trim', explode(',', $cells[$j]))) : array_filter([$cells[$j]], fn ($v) => $v !== '');
                $prefix = $qualifier ? (is_array($where[$qualifier]) ? $cells[array_search($where[$qualifier]['column'], $sourceKeys, true)] : $where[$qualifier]).'|' : '';
                foreach ($values as $v) {
                    if ($resolves === 'unless_withheld' && ! isset($known[$prefix.$v])) {
                        Assert::assertNotEmpty($m['exclusions'] ?? [], "$path line ".($i + 2)." : $key « $prefix$v » unresolved, so something must be declared withheld");

                        continue;
                    }
                    if ($resolves === 'unless_deleted' && ! isset($known[$prefix.$v])) {
                        continue; // a soft reference to a record deleted since (declared by the relation itself)
                    }
                    Assert::assertArrayHasKey($prefix.$v, $known, "$path line ".($i + 2)." : $key « $prefix$v » is not a $target");
                    self::$resolved["$path#$key => $target"] = (self::$resolved["$path#$key => $target"] ?? 0) + 1;
                }
            }
        }
    }

    /**
     * P1c-3 bis — an exclusion is identified by its stable code (its texts are in the archive language) : one whose code starts
     * with $code and whose texts mention every value given (the parameters — keys, counts — are never translated).
     */
    /**
     * P1c-6 (ADR-980) — a JSON column met unknown keys : the archive says HOW MANY, never their names (a key may itself be
     * personal) ; the name only reaches the technical log.
     */
    public static function assertUnclassified(array $manifest, string $label, string $key): void
    {
        $found = array_values(array_filter($manifest['exclusions'], fn ($e) => ($e['code'] ?? '') === 'unclassified_keys' && str_starts_with($e['what'], "$label : ")));
        Assert::assertCount(1, $found, "unclassified keys of $label declared once");
        Assert::assertMatchesRegularExpression('/ : [1-9]\d* /', $found[0]['what'], 'a count');
        Assert::assertStringNotContainsString(substr($key, strrpos('.'.$key, '.')), json_encode($manifest['exclusions'], JSON_UNESCAPED_UNICODE), "never the key's name : $key");
    }

    public static function assertExcluded(array $manifest, string $code, string ...$mentions): void
    {
        $found = array_filter($manifest['exclusions'], fn ($e) => str_starts_with($e['code'] ?? '', $code)
            && array_reduce($mentions, fn ($ok, $m) => $ok && str_contains($e['what'].' '.$e['reason'], $m), true));
        Assert::assertNotEmpty($found, "exclusion $code mentioning ".implode(', ', $mentions).' in '.json_encode(array_column($manifest['exclusions'], 'code')));
    }

    /**
     * ADR-966.29 — a JSON cell compared by its content : same values, same lists in the same order, object keys in any order
     * (a MySQL JSON column normalises the order of the keys ; SQLite keeps the written one).
     */
    public static function assertSameJson(string $expected, string $actual, string $message = ''): void
    {
        $sorted = function ($v) use (&$sorted) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sorted, $v);
            array_is_list($v) || ksort($v);

            return $v;
        };
        Assert::assertNotNull(json_decode($actual), "$message : valid JSON");
        Assert::assertSame($sorted(json_decode($expected, true)), $sorted(json_decode($actual, true)), $message);
    }

    /** @return list<string> the column keys the manifest describes for one archive file */
    private static function keysOf(array $m, string $path): array
    {
        foreach ($m['datasets'] as $d) {
            foreach ($d['files'] as $f) {
                if ($f['path'] === $path) {
                    return array_column($f['columns'] ?? [], 'key');
                }
            }
        }

        return [];
    }

    /** @return list<list<string>> rows of a CSV entry (header first), multi-line cells included */
    public static function rows(string $content): array
    {
        $fp = fopen('php://memory', 'w+');
        fwrite($fp, preg_replace('/^\xEF\xBB\xBF/', '', $content));
        rewind($fp);
        $rows = [];
        while (($cells = fgetcsv($fp, null, ';', '"', '')) !== false) {
            if ($cells !== [null]) {
                $rows[] = array_map(fn ($c) => (string) $c, $cells);
            }
        }
        fclose($fp);

        return $rows;
    }
}
