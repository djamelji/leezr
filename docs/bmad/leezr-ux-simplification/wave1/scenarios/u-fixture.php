<?php
// ADR-912 wave 1 recipe — MARKED clone only (php artisan e2e:php refuses any other base). Builds the personas of the
// permission matrix from EXPLICIT permissions (never a predefined role name) in the owner's company, plus two Platform
// operators with a narrow set. Fictitious accounts (@leezr-test.invalid). Password read from U_PWFILE, never printed.
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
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
    'u-admin-all' => ['all' => true],
    'u-planning' => ['workforce.view', 'workforce.planning_view', 'workforce.planning_manage'],
    'u-rh-nopay' => ['workforce.view', 'workforce.manage', 'workforce.view_all', 'workforce.leave_approve', 'workforce.leave_view_all', 'workforce.leave_manage', 'workforce.contracts', 'documents.view', 'documents.manage'],
    'u-pay-read' => ['workforce.view', 'workforce.payroll_prepare', 'workforce.timesheet_view'],
    'u-abs-noconf' => ['workforce.view', 'workforce.leave_approve', 'workforce.leave_view_all', 'workforce.leave_manage', 'documents.view'],
    'u-emp-mgr' => ['workforce.view', 'workforce.leave_request', 'workforce.leave_approve', 'workforce.timesheet_view', 'workforce.timesheet_approve_team'],
];
$out = [];
foreach ($personas as $key => $perms) {
    $email = "{$key}@leezr-test.invalid";
    $u = User::firstOrNew(['email' => $email]);
    $u->forceFill(['first_name' => 'Recette', 'last_name' => $key, 'name' => "Recette {$key}", 'password' => $hash, 'password_set_at' => now(), 'email_verified_at' => now()])->save();
    $role = CompanyRole::firstOrCreate(['company_id' => $companyId, 'key' => $key], ['name' => "Recette {$key}", 'is_system' => false, 'is_administrative' => true]);
    $ids = isset($perms['all']) ? CompanyPermission::pluck('id')->all() : CompanyPermission::whereIn('key', $perms)->pluck('id')->all();
    $role->permissions()->sync($ids);
    Membership::updateOrCreate(['user_id' => $u->id, 'company_id' => $companyId], ['role' => 'user', 'company_role_id' => $role->id]);
    $out[$key] = count($ids);
}

// the employee who also manages : an employee record linked to the account, manager of two colleagues
$mgrUser = User::where('email', 'u-emp-mgr@leezr-test.invalid')->first();
$self = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('user_id', $mgrUser->id)->first()
    ?? Employee::withoutGlobalScopes()->create(['company_id' => $companyId, 'user_id' => $mgrUser->id, 'first_name' => 'Recette', 'last_name' => 'EmpMgr',
        'email' => $mgrUser->email, 'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => 'REC-EMPMGR']);
$reports = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'active')->whereNull('user_id')->whereKeyNot($self->id)->orderBy('id')->limit(2)->pluck('id');
Employee::withoutGlobalScopes()->whereIn('id', $reports)->update(['manager_id' => $self->id]);
$out['emp_mgr_reports'] = $reports->all();

// Platform : an operator limited to companies, another to modules without finance (explicit permissions)
$platform = [
    'p-companies' => fn ($k) => str_contains($k, 'compan'),
    'p-modules' => fn ($k) => str_contains($k, 'module') && ! str_contains($k, 'billing') && ! str_contains($k, 'financ'),
];
foreach ($platform as $key => $match) {
    $keys = DB::table('platform_permissions')->pluck('key')->filter($match)->values();
    $pu = \App\Platform\Models\PlatformUser::firstOrNew(['email' => "{$key}@leezr-test.invalid"]);
    $pu->forceFill(['first_name' => 'Recette', 'last_name' => $key, 'password' => $hash])->save();
    $role = \App\Platform\Models\PlatformRole::firstOrCreate(['key' => "recette-{$key}"], ['name' => "Recette {$key}"]);
    $role->permissions()->sync(DB::table('platform_permissions')->whereIn('key', $keys)->pluck('id')->all());
    $pu->roles()->sync([$role->id]);
    $out[$key] = $keys->all();
}
echo json_encode(['company_id' => $companyId, 'personas' => $out]).PHP_EOL;
