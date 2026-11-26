<?php
// Global Workforce audit — MARKED clone only (php artisan e2e:php refuses any other base). Gives the recipe password to
// two FICTITIOUS accounts already present in the clone so they can be used as personas : the days-package employee and
// the multi-function employee. Nothing else is written. Password read from GA_PWFILE, never printed.
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_audit_') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) {
    throw new RuntimeException("refused: $db");
}
$hash = Hash::make(trim(file_get_contents(getenv('GA_PWFILE'))));
$n = DB::table('users')->whereIn('email', ['lucie.290594@leezr-test.invalid', 'collab99150@test.leezr'])
    ->update(['password' => $hash, 'password_set_at' => now(), 'email_verified_at' => DB::raw('COALESCE(email_verified_at, NOW())')]);
echo json_encode(['personas_updated' => $n]).PHP_EOL;
