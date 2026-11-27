<?php
// ADR-914 phase A — MARKED clone only (php artisan e2e:php refuses any other base). Complements the ADR-912 personas
// (u-fixture.php) with the profiles that prove « no access because a role is administrative » :
//   u-admin-flag : administrative role, ZERO permission → must see nothing but its own entries ;
//   u-rh-op / u-planning-op : the same permissions as u-rh-nopay / u-planning on a NON-administrative role.
// Fictitious accounts (@leezr-test.invalid). Password read from U_PWFILE, never printed.
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Membership;
use App\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_audit_') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) {
    throw new RuntimeException("refused: $db");
}
$hash = Hash::make(trim(file_get_contents(getenv('U_PWFILE'))));
$owner = User::where('email', 'owner@leezr.test')->firstOrFail();
$companyId = (int) DB::table('memberships')->where('user_id', $owner->id)->where('role', 'owner')->value('company_id');

$personas = [
    'u-admin-flag' => [true, []],
    'u-rh-op' => [false, ['workforce.view', 'workforce.manage', 'workforce.view_all', 'workforce.leave_approve', 'workforce.leave_view_all', 'workforce.leave_manage', 'workforce.contracts', 'documents.view', 'documents.manage']],
    'u-planning-op' => [false, ['workforce.view', 'workforce.planning_view', 'workforce.planning_manage']],
];
$out = [];
foreach ($personas as $key => [$administrative, $perms]) {
    $email = "{$key}@leezr-test.invalid";
    $u = User::firstOrNew(['email' => $email]);
    $u->forceFill(['first_name' => 'Recette', 'last_name' => $key, 'name' => "Recette {$key}", 'password' => $hash, 'password_set_at' => now(), 'email_verified_at' => now()])->save();
    $role = CompanyRole::firstOrCreate(['company_id' => $companyId, 'key' => $key], ['name' => "Recette {$key}", 'is_system' => false, 'is_administrative' => $administrative]);
    $role->forceFill(['is_administrative' => $administrative])->save();
    $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
    Membership::updateOrCreate(['user_id' => $u->id, 'company_id' => $companyId], ['role' => 'user', 'company_role_id' => $role->id]);
    $out[$key] = ['administrative' => $administrative, 'permissions' => count($perms)];
}
echo json_encode(['company_id' => $companyId, 'personas' => $out]), "\n";
