<?php
// ADR-914 phase A (FA-34) — the fictitious company of the Leezr 4.2 recipes, AUTONOMOUS. The 4.2 recipes (m1 → m10)
// relied on « Audit 842 Services at4f8 » (id 106 in the old clone leezr_audit842), created once by the journeys recipe :
// a fresh clone had no such company and every recipe of the family failed at its fixture. This fixture creates it, when
// missing, through THE Platform creation engine (CreatePlatformCompanyUseCase, ADR-834 — no hand-written rows), then
// lets its administrator sign in with the recipe password. Idempotent. Prints {"company": id}.
// MARKED audit clone only.   php scripts/audit842-company-fixture.php <password-file>
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Platform\Companies\Creation\CreatePlatformCompanyUseCase;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_audit') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) { fwrite(STDERR, "refused: $db\n"); exit(2); }
$name = 'Audit 842 Services at4f8';
$email = 'owner.at4f8@audit842.test';
$company = Company::where('name', $name)->first();
if (! $company) {
    // the family's recipes name this company 106 : on a fresh clone the next id is set to 106 (clone only) ; a clone
    // where 106 is already taken by something else is refused explicitly rather than silently mismatched
    if (DB::table('companies')->where('id', '>=', 106)->exists()) { fwrite(STDERR, "refused: a company >= 106 already exists on this clone (not fresh)\n"); exit(2); }
    DB::statement('ALTER TABLE companies AUTO_INCREMENT = 106');
    $operator = PlatformUser::where('email', 'admin@leezr.com')->firstOrFail();
    $result = app(CreatePlatformCompanyUseCase::class)->execute([
        'idempotency_key' => (string) Str::uuid(),
        'company' => ['name' => $name, 'market_key' => 'FR'], // Beta Services asks no extra company field
        'jobdomain_key' => 'beta-services',
        'subscription' => ['plan_key' => 'pro', 'interval' => 'yearly'],
        'administrator' => ['first_name' => 'Alice', 'last_name' => 'Audit', 'email' => $email],
    ], $operator);
    $company = $result['company'];
}
if ((int) $company->id !== 106) { fwrite(STDERR, "refused: the recipe company is {$company->id}, the 4.2 recipes expect 106\n"); exit(2); }
// the administrator signs in with the recipe password (read from the file, never printed) ; invitation accepted
$user = User::where('email', $email)->firstOrFail();
if (! empty($argv[1]) && is_file($argv[1])) {
    $user->forceFill(['password' => Hash::make(trim(file_get_contents($argv[1]))), 'password_set_at' => now(), 'email_verified_at' => $user->email_verified_at ?? now()])->save();
}
DB::table('memberships')->where('company_id', $company->id)->where('user_id', $user->id)->update(['acceptance_pending_at' => null]);
echo json_encode(['company' => $company->id]), "\n";
