<?php
// ADR-982 (P2) recipe fixture — MARKED recipe clone only (leezr_recipe*, ADR-827), fictitious company 1 « Transports Fictifs 59 » only.
// Nothing is deleted : rows are moved in time or switched, as the old audit842 M8 fixture did.
//   age        : the company's extraction requests are aged past the request cooldown (a new one can be requested)
//   expire <id> : that extraction is moved past its expiry date (simulates the 7-day TTL)
//   suspend    : the company is suspended
//   activate   : the company is active again
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_recipe') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) {
    fwrite(STDERR, "refused: $db\n");
    exit(2);
}
$c = 1;
if (! DB::table('companies')->where('id', $c)->where('name', 'Transports Fictifs 59')->exists()) {
    fwrite(STDERR, "fictitious company 1 not found\n");
    exit(2);
}
$mode = $argv[1] ?? '';
$minutes = (int) config('company_lifecycle.export.cooldown_minutes') + 1;
match ($mode) {
    'age' => DB::table('company_data_exports')->where('company_id', $c)->where('created_at', '>', now()->subMinutes($minutes))
        ->update(['created_at' => now()->subMinutes($minutes)]),
    'expire' => DB::table('company_data_exports')->where('company_id', $c)->where('id', (int) ($argv[2] ?? 0))
        ->update(['expires_at' => now()->subMinute()]),
    'suspend' => DB::table('companies')->where('id', $c)->update(['status' => 'suspended']),
    'activate' => DB::table('companies')->where('id', $c)->update(['status' => 'active']),
    default => (function () use ($mode) { fwrite(STDERR, "unknown mode: $mode\n"); exit(2); })(),
};
echo "$mode done\n";
