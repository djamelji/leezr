<?php
// ADR-963 — storage concurrency recipe (worker). One process = one actor, released by a barrier.
require __DIR__.'/boot.php';
use App\Core\Models\Company;
use App\Core\Storage\{StoragePurpose, StoredFile, TenantStorage};
use Illuminate\Support\Facades\Artisan;
[$_, $op, $a, $b, $c, $at] = $argv + [null, null, null, null, null, null];
while (microtime(true) < (float) $at) { usleep(500); }
$s = app(TenantStorage::class);
try {
    match ($op) {
        // slow write : the reservation is held (without a SQL lock) while the bytes are written
        'put' => (function () use ($s, $a, $b, $c) {
            $co = Company::findOrFail((int) $a);
            $f = $s->reserve($co, 'local', "documents/{$co->id}/conc/".uniqid('', true).'.bin', (int) $b, 'documents', StoragePurpose::from($c));
            usleep(200000);
            Illuminate\Support\Facades\Storage::disk('local')->put($f->path, random_bytes((int) $b));
            $s->confirm($f);
        })(),
        'confirm' => $s->confirm(StoredFile::findOrFail((int) $a)),
        // a file replaced IN PLACE (no version kept) by concurrent producers
        'rewrite' => $s->writeContents(Company::findOrFail((int) $a), 'local', $b, random_bytes((int) $c), 'payroll', StoragePurpose::SystemMandatory),
        'recover' => Artisan::call('storage:reservations-recover'),
        'release' => $s->release('local', $a) ?: throw new RuntimeException('not released'),
        'reconcile' => Artisan::call('storage:reconcile', ['--company' => $a, '--apply' => true]),
    };
    echo "OK $op\n";
} catch (\Throwable $e) { echo 'KO '.$op.' '.class_basename($e).': '.mb_substr($e->getMessage(), 0, 90)."\n"; }
