<?php
// CU (ADR-907) — recipe fixture on a MARKED clone only (php artisan e2e:php) : three companies created through THE Platform
// creation engine (CreatePlatformCompanyUseCase, the same as the wizard) — Restaurant (FR, JobDomain `restauration`),
// Hair salon (FR, `coiffure`), Services (GB, `beta-services`) — the two JobDomains having been created by a Platform
// administrator in the browser beforehand (never automatically). Each gets employees under different regimes and a
// « Journée 09:00–17:00 » template ; the logistics company gets a 22:00–06:00 night template (DST night 24→25 Oct).
// Passwords of the new administrators = the recipe secret (env CU_PW_FILE), clone only.
use App\Core\Workforce\Employee;
use App\Core\Workforce\ScheduleTemplate;
use App\Modules\Platform\Companies\Creation\CreatePlatformCompanyUseCase;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;

$actor = \App\Platform\Models\PlatformUser::query()->where('email', 'admin@leezr.com')->firstOrFail();
$secret = trim(file_get_contents(getenv('CU_PW_FILE')));
$out = [];
foreach ([
    ['tag' => 'resto', 'name' => 'Bistrot Universel', 'market' => 'FR', 'jd' => 'restauration'],
    ['tag' => 'coiffure', 'name' => 'Salon Universel', 'market' => 'FR', 'jd' => 'coiffure'],
    ['tag' => 'gb', 'name' => 'Universal Services Ltd', 'market' => 'GB', 'jd' => 'beta-services'],
] as $c) {
    $email = "cu-{$c['tag']}@leezr.invalid";
    $company = \App\Core\Models\Company::query()->where('name', $c['name'])->first();
    $refused = null;
    if (! $company) {
        $payload = fn (array $modules) => [
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'company' => ['name' => $c['name'], 'market_key' => $c['market'], 'billing_same_as_company' => true],
            'jobdomain_key' => $c['jd'],
            'module_keys' => $modules,
            'subscription' => ['plan_key' => 'business', 'interval' => 'monthly', 'override' => ['type' => 'trial', 'reason' => 'Recette CU sur clone marqué', 'trial_days' => 14]],
            'administrator' => ['first_name' => 'Admin', 'last_name' => strtoupper($c['tag']), 'email' => $email],
        ];
        try {
            $res = app(CreatePlatformCompanyUseCase::class)->execute($payload(['workforce', 'workforce_planning', 'workforce_leave']), $actor);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // the product refuses Workforce for a Market without validated referentials : recorded, then the company is
            // created without it (the refusal is the expected product behaviour)
            $refused = collect($e->errors())->flatten()->implode(' | ');
            $res = app(CreatePlatformCompanyUseCase::class)->execute($payload([]), $actor);
        }
        $company = $res['company'];
    }
    $active = \App\Core\Modules\CompanyModule::query()->where('company_id', $company->id)->where('is_enabled_for_company', true)->pluck('module_key')->all();
    if (! in_array('workforce', $active, true)) {
        $r = \App\Core\Modules\ModuleActivationEngine::enable($company, 'workforce');
        $refused = $r['success'] ? $refused : (($refused ? $refused.' · ' : '').'activation : '.($r['data']['reason'] ?? 'refused'));
        if (! $r['success']) {
            // RECIPE FIXTURE (clone only, outside the product path) : the product refuses Workforce for a Market without
            // validated referentials (kept, doc 40) ; the rows are written here ONLY to exercise the universal core.
            foreach (['workforce', 'workforce_planning'] as $m) {
                \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $company->id, 'module_key' => $m], ['is_enabled_for_company' => true]);
            }
        }
    }
    \App\Core\Models\User::query()->where('email', $email)->update(['password' => \Illuminate\Support\Facades\Hash::make($secret), 'password_set_at' => now()]);
    $emps = [];
    foreach ([['Plein', 35.0], ['Partiel', 24.0]] as [$label, $hours]) {
        $e = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'first_name' => $label, 'last_name' => strtoupper($c['tag'])],
            ['status' => 'active', 'hire_date' => '2026-01-05', 'email' => strtolower("{$label}.{$c['tag']}@leezr.invalid")]);
        if (! \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->exists()) {
            $ct = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-05', weeklyHours: $hours);
            app(ActivateContractUseCase::class)->execute($ct);
        }
        $emps[$label] = $e->id;
    }
    ScheduleTemplate::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'name' => 'Journée 09:00–17:00'], ['start_time' => '09:00', 'end_time' => '17:00', 'color' => '#3b82f6']);
    $out[$c['tag']] = ['company_id' => $company->id, 'market' => $company->market_key, 'jobdomain' => $company->jobdomain_key, 'workforce_refused' => $refused,
        'currency' => \App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->where('company_id', $company->id)->value('currency'), 'employees' => $emps];
}
$logi = \App\Core\Models\Company::query()->where('jobdomain_key', 'logistique')->orderBy('id')->first();
ScheduleTemplate::withoutGlobalScopes()->firstOrCreate(['company_id' => $logi->id, 'name' => 'Nuit 22:00–06:00'], ['start_time' => '22:00', 'end_time' => '06:00', 'color' => '#6366f1']);
ScheduleTemplate::withoutGlobalScopes()->firstOrCreate(['company_id' => $logi->id, 'name' => 'Journée 09:00–17:00'], ['start_time' => '09:00', 'end_time' => '17:00', 'color' => '#3b82f6']);
$out['logistique'] = ['company_id' => $logi->id];
echo json_encode($out, JSON_UNESCAPED_UNICODE)."\n";
