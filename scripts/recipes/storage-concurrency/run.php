<?php
// ADR-963 — MySQL concurrency recipe of the canonical storage. Usage :
//   DB_CONNECTION=mysql DB_DATABASE=leezr_recipe_xxx php scripts/recipes/storage-concurrency/run.php [rounds]
// Real parallel PHP processes released by a barrier ; dedicated fixture companies (never Leezr Logistics) ; private disk
// root under the temp dir. Invariants checked after every scenario ; exit code 1 on any FAIL.
require __DIR__.'/boot.php';
use App\Core\Models\Company;
use App\Core\Storage\{CompanyStorageUsage, StoragePurpose, StoredFile, TenantStorage};
use Illuminate\Support\Facades\{DB, Storage};
$W = __DIR__.'/worker.php';
function race(string $W, array $jobs): array {
    $at = microtime(true) + 2.0; $procs = [];
    foreach ($jobs as $j) { $procs[] = popen('php '.escapeshellarg($W).' '.implode(' ', array_map('escapeshellarg', array_pad(array_map('strval', $j), 4, '-'))).' '.escapeshellarg((string) $at).' 2>&1', 'r'); }
    return array_map(function ($p) { $o = trim(stream_get_contents($p)); pclose($p); return $o; }, $procs);
}
function company(string $slug): Company {
    $co = Company::firstOrCreate(['slug' => $slug], ['name' => 'Recette stockage '.$slug, 'plan_key' => 'starter', 'status' => 'active', 'jobdomain_key' => 'logistique']);
    StoredFile::query()->where('company_id', $co->id)->delete(); CompanyStorageUsage::query()->whereKey($co->id)->delete();
    Storage::disk('local')->deleteDirectory("documents/{$co->id}"); // the recipe's private temp root only
    return $co;
}
/** occupies the space up to $used bytes with one registered file (its recorded size is what counts) */
function fill(Company $co, int $used): void {
    $p = "documents/{$co->id}/fill.bin"; Storage::disk('local')->put($p, 'x');
    $f = app(TenantStorage::class)->adopt($co->id, 'local', $p, 'documents', StoragePurpose::Optional, 'system');
    StoredFile::query()->whereKey($f->id)->update(['size_bytes' => $used]); TenantStorage::recount($co->id, true);
}
$fails = 0; $report = [];
$check = function (string $name, Company $co, array $out, bool $ok) use (&$fails, &$report) {
    [$before, $after] = TenantStorage::recount($co->id, false);
    $u = CompanyStorageUsage::query()->find($co->id);
    $limit = TenantStorage::limitBytes($co);
    $consistent = $u && (int) $u->quota_bytes === $after['quota_bytes'] && (int) $u->reserved_bytes === $after['reserved_bytes'] && (int) $u->total_bytes === $after['total_bytes'];
    $pass = $ok && $consistent;
    $report[$name][] = $pass ? 'PASS' : 'FAIL';
    if (! $pass) { $fails++; echo "FAIL $name co#{$co->id} consistent=".json_encode($consistent).' usage='.json_encode($u?->only(['quota_bytes', 'reserved_bytes', 'total_bytes'])).' registry='.json_encode($after).' '.json_encode($out)."\n"; }
};
$oks = fn (array $o, string $op = '') => count(array_filter($o, fn ($l) => str_starts_with($l, 'OK'.($op ? " $op" : ''))));
$X = 100_000;
$ROUNDS = (int) ($argv[1] ?? 5);
for ($round = 1; $round <= $ROUNDS; $round++) {
    // S1 five concurrent optional uploads, room for exactly two (reservations in progress count)
    $co = company('recette-stockage-s1'); $limit = TenantStorage::limitBytes($co); fill($co, $limit - (int) (2.5 * $X));
    $out = race($W, array_fill(0, 5, ['put', $co->id, $X, 'optional']));
    $check('S1 five uploads, room for two', $co, $out, $oks($out) === 2 && CompanyStorageUsage::find($co->id)->quota_bytes <= $limit);
    // S2 storage full : optional deposits refused, legally due and requested accepted (counted, overage)
    $co = company('recette-stockage-s2'); fill($co, TenantStorage::limitBytes($co));
    $out = race($W, [['put', $co->id, $X, 'optional'], ['put', $co->id, $X, 'optional'], ['put', $co->id, $X, 'legally_due'], ['put', $co->id, $X, 'requested'], ['put', $co->id, $X, 'system_mandatory']]);
    $check('S2 full : mandatory vs optional', $co, $out, $oks($out) === 3 && count(array_filter($out, fn ($l) => str_contains($l, 'StorageQuotaExceeded'))) === 2);
    // S3 reconcile --apply running during uploads : nothing lost, nothing counted twice
    $co = company('recette-stockage-s3');
    $out = race($W, [['put', $co->id, $X, 'optional'], ['put', $co->id, $X, 'optional'], ['reconcile', $co->id], ['put', $co->id, $X, 'optional'], ['reconcile', $co->id]]);
    $check('S3 reconcile during uploads', $co, $out, $oks($out) === 5 && CompanyStorageUsage::find($co->id)->quota_bytes === 3 * $X);
    // S4 abandoned reservation : the late confirmation and the recovery race → counted once, at the real size
    $co = company('recette-stockage-s4');
    $f = app(TenantStorage::class)->reserve($co, 'local', "documents/{$co->id}/late.bin", 500, 'documents', StoragePurpose::Optional);
    Storage::disk('local')->put($f->path, random_bytes(700)); StoredFile::query()->whereKey($f->id)->update(['reserved_until' => now()->subMinute()]);
    $out = race($W, [['confirm', $f->id], ['recover'], ['confirm', $f->id]]);
    $u = CompanyStorageUsage::find($co->id);
    // the upload's own confirmation counts it ; a recovery first registers it out of quota (no document refers to it)
    $check('S4 late confirm vs recovery', $co, $out, $oks($out) === 3 && $u->total_bytes === 700 && in_array($u->quota_bytes, [0, 700], true) && $u->reserved_bytes === 0 && $f->fresh()->status === 'active');
    // S7 a partial write (only the .part sibling) is never confirmed by the recovery
    $co = company('recette-stockage-s7');
    $p = app(TenantStorage::class)->reserve($co, 'local', "documents/{$co->id}/partial.bin", 800, 'documents', StoragePurpose::Optional);
    Storage::disk('local')->put(TenantStorage::partOf($p->path), random_bytes(300)); StoredFile::query()->whereKey($p->id)->update(['reserved_until' => now()->subMinute()]);
    touch(Storage::disk('local')->path(TenantStorage::partOf($p->path)), time() - 3600); // quiet for an hour : its writer is dead
    $out = race($W, [['recover'], ['recover']]);
    $check('S7 partial write never confirmed', $co, $out, StoredFile::query()->whereKey($p->id)->doesntExist() && CompanyStorageUsage::find($co->id)->total_bytes === 0
        && ! Storage::disk('local')->exists(TenantStorage::partOf($p->path)));
    // S8 the same file rewritten in place by 4 concurrent producers : one registry row, counted once, at the size of the
    // bytes actually on disk (net growth, never the sum)
    $co = company('recette-stockage-s8'); $rp = "documents/{$co->id}/segment-rebuilt.pdf";
    $out = race($W, [['rewrite', $co->id, $rp, 1000], ['rewrite', $co->id, $rp, 3000], ['rewrite', $co->id, $rp, 2000], ['rewrite', $co->id, $rp, 4000]]);
    $rows = StoredFile::query()->where('path_hash', StoredFile::hashOf('local', $rp))->get();
    $check('S8 concurrent in-place rewrite', $co, $out, $oks($out) === 4 && $rows->count() === 1 && $rows[0]->status === 'active'
        && (int) $rows[0]->size_bytes === Storage::disk('local')->size($rp) && CompanyStorageUsage::find($co->id)->quota_bytes === (int) $rows[0]->size_bytes);
    // S5 double deletion of the same unreferenced file : uncounted once
    $co = company('recette-stockage-s5');
    $g = app(TenantStorage::class)->putContents($co, 'local', "documents/{$co->id}/del.bin", random_bytes(900), 'documents', StoragePurpose::Optional);
    $out = race($W, [['release', $g->path], ['release', $g->path], ['release', $g->path]]);
    $check('S5 double deletion', $co, $out, CompanyStorageUsage::find($co->id)->quota_bytes === 0 && $g->fresh()->status === 'released' && ! Storage::disk('local')->exists($g->path));
    // S6 tenant isolation : two companies, concurrent uploads, each counter only its own files
    $a = company('recette-stockage-s6a'); $b = company('recette-stockage-s6b');
    $out = race($W, [['put', $a->id, $X, 'optional'], ['put', $b->id, $X, 'optional'], ['put', $a->id, $X, 'optional'], ['put', $b->id, 2 * $X, 'optional']]);
    $check('S6 tenant isolation (A)', $a, $out, CompanyStorageUsage::find($a->id)->quota_bytes === 2 * $X);
    $check('S6 tenant isolation (B)', $b, $out, CompanyStorageUsage::find($b->id)->quota_bytes === 3 * $X);
}
foreach ($report as $name => $r) { printf("%-34s %s\n", $name, count(array_filter($r, fn ($x) => $x === 'PASS')).'/'.count($r).' PASS'); }
exit($fails ? 1 : 0);
