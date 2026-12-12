<?php
// P1-0 — read-only facts per table : owning model/module, tenant attachment, FKs, polymorphic pairs, JSON, file refs
require 'vendor/autoload.php'; $a = require 'bootstrap/app.php'; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$db = DB::connection()->getDatabaseName();
$cols = collect(DB::select('select table_name t, column_name c, data_type d from information_schema.columns where table_schema = ? order by ordinal_position', [$db]))->groupBy('t');
$fks = collect(DB::select('select table_name t, column_name c, referenced_table_name r from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null', [$db]))->groupBy('t');
// models → table
$models = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $src = file_get_contents($f->getPathname());
    if (! preg_match('/^namespace\s+([^;]+);/m', $src, $ns) || ! preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)\s+extends\s+(Model|Pivot|Authenticatable|\\\\?Illuminate[\w\\\\]*Model)\b/m', $src, $cl)) continue;
    if (str_contains($cl[0], 'abstract')) continue;
    $class = $ns[1].'\\'.$cl[1];
    try { $m = new $class; $models[$m->getTable()][] = ['class' => $class, 'path' => str_replace(base_path().'/', '', $f->getPathname()),
        'morph' => preg_match_all('/morphTo\(|morphMany\(|morphOne\(/', $src), 'scoped' => str_contains($src, 'BelongsToCompany')]; } catch (Throwable $e) {}
}
$tenant = [];
foreach ($cols as $t => $c) if ($c->contains('c', 'company_id')) $tenant[$t] = 'company_id';
do { $n = 0; foreach ($fks as $t => $list) foreach ($list as $f) if (! isset($tenant[$t]) && isset($tenant[$f->r]) && ! in_array($f->r, ['users'], true)) { $tenant[$t] = "fk {$f->c}→{$f->r}"; $n++; } } while ($n);
$out = [];
foreach ($cols as $t => $c) {
    $names = $c->pluck('c')->all();
    $poly = []; foreach ($names as $n) if (str_ends_with($n, '_type') && in_array(substr($n, 0, -5).'_id', $names, true)) $poly[] = substr($n, 0, -5);
    $owner = $models[$t][0] ?? null;
    $mod = $owner ? (preg_match('#app/Modules/([^/]+)/([^/]+)#', $owner['path'], $m) ? $m[1].'/'.$m[2] : (preg_match('#app/Core/([^/]+)#', $owner['path'], $m) ? 'Core/'.$m[1] : dirname($owner['path']))) : null;
    $out[$t] = ['tenant' => $tenant[$t] ?? null, 'model' => $owner['class'] ?? null, 'module' => $mod, 'scoped' => $owner['scoped'] ?? false,
        'cols' => count($names), 'json' => $c->where('d', 'json')->pluck('c')->values()->all(), 'poly' => $poly,
        'fks' => collect($fks[$t] ?? [])->map(fn ($f) => "{$f->c}→{$f->r}")->values()->all(),
        'files' => array_values(array_filter($names, fn ($n) => preg_match('/(stored_file_id|file_path|^path$|_path$|storage_key|disk)/', $n))),
        'secretish' => array_values(array_filter($names, fn ($n) => preg_match('/(secret|token|password|api_key|private_key|hash$|credentials|signing)/', $n))),
        'time' => array_values(array_filter($names, fn ($n) => in_array($n, ['date', 'date_from', 'period_key', 'starts_at', 'started_at', 'occurred_at', 'issued_at', 'created_at'], true)))];
}
file_put_contents($argv[1], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
echo count($out), ' tables, ', count(array_filter($out, fn ($r) => $r['tenant'])), ' tenant, ', count(array_filter($out, fn ($r) => $r['model'])), " with a model\n";
