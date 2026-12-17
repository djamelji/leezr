<?php
// R2.3 recipe fixture — MARKED recipe/audit clone only (refuses anything else), never the seeders. Creates the accounts a
// recipe needs that the reference seed does not hold. Password read from a file, never printed. Idempotent.
//   php scripts/recipe/r23-fixtures.php <password-file> audit   → pay@ + consultation@ in Leezr Logistics
//   php scripts/recipe/r23-fixtures.php <password-file> offer   → 3 people in « Pending Approval Co » (Starter, 5 seats) : an ops manager, a driver, a driver
//   php scripts/recipe/r23-fixtures.php <password-file> payroll → Q1 : payroll ONLY in Leezr Logistics (no workforce / planning / leave right) :
//                                                                 r23-payroll@ (the payroll bundle) + r23-payprep@ (prepares, never validates)
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
$db = DB::connection()->getDatabaseName();
if (! preg_match('/^leezr_(recipe|audit)_/', $db) || DB::table('_recipe_clone_identity')->value('database_name') !== $db) { fwrite(STDERR, "refused: $db\n"); exit(2); }
$hash = Hash::make(trim(file_get_contents($argv[1])));
$person = function (string $email, string $first, int $companyId, int $roleId) use ($hash) {
    $u = \App\Core\Models\User::firstOrCreate(['email' => $email], ['first_name' => $first, 'last_name' => 'Recette', 'name' => "$first Recette", 'password' => $hash]);
    $u->forceFill(['password' => $hash, 'password_set_at' => now(), 'email_verified_at' => now()])->save();
    \App\Core\Models\Membership::firstOrCreate(['user_id' => $u->id, 'company_id' => $companyId], ['role' => 'user', 'company_role_id' => $roleId]);
};
$role = function (int $companyId, string $key, string $name, array $perms) {
    $r = \App\Company\RBAC\CompanyRole::firstOrCreate(['company_id' => $companyId, 'key' => $key], ['name' => $name, 'is_system' => false, 'is_administrative' => false, 'archetype' => 'management']);
    $r->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
    return $r->id;
};
if (($argv[2] ?? '') === 'audit') {
    $c = DB::table('companies')->where('name', 'Leezr Logistics')->value('id');
    $person('pay@leezr.test', 'Paula', $c, $role($c, 'recette-paie', 'Paie', ['workforce.view', 'workforce.payroll_prepare', 'workforce.payroll_view']));
    $person('consultation@leezr.test', 'Constance', $c, $role($c, 'recette-consultation', 'Consultation', ['workforce.view', 'documents.view', 'shipments.view']));
    echo "audit accounts ok\n";
}
if (($argv[2] ?? '') === 'offer') {
    $c = DB::table('companies')->where('name', 'Pending Approval Co')->value('id');
    $ops = DB::table('company_roles')->where('company_id', $c)->where('key', 'ops_manager')->value('id');
    $driver = DB::table('company_roles')->where('company_id', $c)->where('key', 'driver')->value('id');
    $person('r23-ops@recipe.test', 'Oscar', $c, $ops);
    $person('r23-driver@recipe.test', 'Dina', $c, $driver);
    $person('r23-driver2@recipe.test', 'Dylan', $c, $driver);
    echo 'offer seats '.\App\Company\Security\MemberQuota::used(\App\Core\Models\Company::find($c)).' / '.\App\Company\Security\MemberQuota::limit(\App\Core\Models\Company::find($c))."\n";
}
if (($argv[2] ?? '') === 'payroll') {
    $c = DB::table('companies')->where('name', 'Leezr Logistics')->value('id');
    $person('r23-payroll@recipe.test', 'Pauline', $c, $role($c, 'recette-paie-seule', 'Paie seule', ['workforce.payroll_prepare', 'workforce.payroll_validate', 'workforce.payroll_export', 'workforce.compensation_read']));
    $person('r23-payprep@recipe.test', 'Pierre', $c, $role($c, 'recette-paie-preparation', 'Préparation paie', ['workforce.payroll_prepare', 'workforce.payroll_export', 'workforce.compensation_read']));
    echo "payroll accounts ok\n";
}
