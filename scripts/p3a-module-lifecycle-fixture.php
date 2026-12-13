<?php
// P3-a recipe fixture — MARKED recipe clone only (leezr_recipe*, ADR-827), fictitious company 1 « Transports Fictifs 59 » only.
// Nothing is deleted : the commercial state a real customer would have is added (a current subscription, the paid add-on
// of an option already active), or a scheduled date is moved into the past (simulates the end of the period).
//   billing : a current monthly subscription (period : 10 days ago → in 20 days) and the add-on of workforce_payroll
//   due     : the scheduled intents of the company, and the add-on dates they set, are moved one minute into the past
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
match ($mode) {
    'billing' => (function () use ($c) {
        if (! DB::table('subscriptions')->where('company_id', $c)->where('is_current', 1)->exists()) {
            DB::table('subscriptions')->insert(['company_id' => $c, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
                'provider' => 'internal', 'is_current' => 1, 'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
                'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('company_addon_subscriptions')->updateOrInsert(['company_id' => $c, 'module_key' => 'workforce_payroll'],
            ['amount_cents' => 4900, 'currency' => 'EUR', 'interval' => 'monthly', 'activated_at' => now()->subDays(40),
                'deactivated_at' => null, 'created_at' => now(), 'updated_at' => now()]);
    })(),
    'due' => (function () use ($c) {
        foreach (DB::table('module_lifecycle_intents')->where('company_id', $c)->where('status', 'scheduled')->get() as $i) {
            DB::table('company_addon_subscriptions')->where('company_id', $c)->where('deactivated_at', $i->effective_at)
                ->update(['deactivated_at' => now()->subMinute()]);
            DB::table('module_lifecycle_intents')->where('id', $i->id)->update(['effective_at' => now()->subMinute()]);
        }
    })(),
    default => (function () use ($mode) { fwrite(STDERR, "unknown mode: $mode\n"); exit(2); })(),
};
echo "$mode done\n";
