<?php
// LEAVE-LOCK-ORDER-01 recipe — boots the checkout this file lives in, ONLY against a marked recipe clone (leezr_recipe_*).
$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! str_starts_with((string) DB::connection()->getDatabaseName(), 'leezr_recipe_') || ! DB::getSchemaBuilder()->hasTable('_recipe_clone_identity')) {
    fwrite(STDERR, "refused: not a marked recipe clone\n");
    exit(3);
}
function t0(): float { static $t; return $t ??= microtime(true); }
function out(string $who, string $msg): void { fwrite(STDOUT, sprintf("%s %.2f %s\n", $who, microtime(true) - t0(), $msg)); }
/** Sleep once, the first time a statement matching $needle runs (the transaction then holds its locks). */
function sleepOnce(string $who, array $needles, int $seconds, string $label): void
{
    $done = false;
    DB::listen(function ($q) use (&$done, $who, $needles, $seconds, $label) {
        foreach ($needles as $n) { if (! str_contains($q->sql, $n)) { return; } }
        if (! $done) { $done = true; out($who, "$label, sleeping {$seconds}s"); sleep($seconds); }
    });
}
