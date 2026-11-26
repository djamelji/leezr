<?php
// Finalisation Lot 1 — RECIPE FIXTURE (marked clone only, via `php artisan e2e:php`). FICTITIOUS people of company 1 :
//  - Ilyes Indépendant : livreur indépendant (contrat « freelance »), compte de recette ;
//  - Nina Coiffure : coiffeuse salariée, rémunérée à l'acte (contrat horaire 35 h, rémunération « piece »), compte de recette ;
//  - Thomas Bernard (1219, existant) : rémunération fixe + actes (contrat horaire 35 h, rémunération « mixed »).
// Statuses, policies, act types, rates, acts and decisions are made IN THE INTERFACE by the recipe, never here.
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$co = 1;
$pw = trim(file_get_contents(getenv('L1_PWFILE')));
$person = function (string $first, string $last, string $email, string $type, string $pay) use ($co, $pw) {
    $uid = DB::table('users')->where('email', $email)->value('id') ?? DB::table('users')->insertGetId(['first_name' => $first, 'last_name' => $last, 'name' => "$first $last",
        'email' => $email, 'password' => Hash::make($pw), 'password_set_at' => now(), 'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $role = DB::table('company_roles')->where('company_id', $co)->where('key', 'recette-salarie')->value('id') ?? DB::table('company_roles')->where('company_id', $co)->where('key', 'driver')->value('id'); // the employee role of salarie@ (no management right)
    DB::table('memberships')->updateOrInsert(['company_id' => $co, 'user_id' => $uid], ['role' => 'user', 'company_role_id' => $role, 'created_at' => now(), 'updated_at' => now()]);
    $e = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'user_id' => $uid], ['first_name' => $first, 'last_name' => $last, 'email' => $email,
        'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => 'L1-'.strtoupper(substr($first, 0, 3))]);
    if (! $e->currentContract) {
        $c = app(CreateContractUseCase::class)->execute(employee: $e, contractType: $type, workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0, compensationType: $pay);
        app(ActivateContractUseCase::class)->execute($c);
    }

    return $e->fresh();
};
$ilyes = $person('Ilyes', 'Indépendant', 'ilyes.l1@leezr-test.invalid', 'freelance', 'piece');
$nina = $person('Nina', 'Coiffure', 'nina.l1@leezr-test.invalid', 'cdi', 'piece');
$thomas = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail(1219);
if (! $thomas->currentContract) {
    $c = app(CreateContractUseCase::class)->execute(employee: $thomas, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0, baseSalaryCents: 280000, compensationType: 'mixed');
    app(ActivateContractUseCase::class)->execute($c);
}
// Thomas : his existing compensation (monthly) becomes « fixed + acts » (clone only ; the base is kept)
CompensationPlan::withoutGlobalScopes()->where('company_id', $co)->where('contract_id', $thomas->fresh()->currentContract->id)->update(['compensation_type' => 'mixed']);
foreach ([$nina, $ilyes] as $e) {
    CompensationPlan::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'contract_id' => $e->currentContract->id], ['compensation_type' => 'piece', 'base_salary_cents' => 0, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'effective_from' => '2026-01-01']);
}
echo json_encode(['ilyes' => $ilyes->id, 'nina' => $nina->id, 'thomas' => $thomas->id, 'thomas_pay' => CompensationPlan::withoutGlobalScopes()->where('contract_id', $thomas->fresh()->currentContract->id)->value('compensation_type')]), "\n";
