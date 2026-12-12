<?php

namespace Database\Seeders;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * ADR-966.29 (P1c-3 ter) — browser recette of Discipline letters, on an ISOLATED recette base only (leezr_recette_*), never DEV
 * nor production. Entirely fictitious company and people ; the base only : the cases, letters and communications are made in
 *
 * the browser by the HR account, through the real screens. Accounts *@recette-discipline.test, password below (a test value
 * of this seeder, never a real one).
 *
 *  - rh        : HR with every Discipline right (opens, decides, notifies) — conducts the recette ;
 *  - officier  : HR with every Discipline right, and also the SUBJECT of a case (never sees a letter about themself) ;
 *  - manager   : manager seeing every employee and their documents, WITHOUT any Discipline right ;
 *  - salarie   : the employee concerned (sees a letter only once communicated) ;
 *  - owner     : the owner (company archive).
 */
class DisciplineRecetteSeeder extends Seeder
{
    public const PASSWORD = 'Recette-Discipline-2026!';

    public const DOMAIN = 'recette-discipline.test';

    public function run(): void
    {
        $base = (string) DB::connection()->getDatabaseName();
        if (App::environment('production') || ! preg_match('/^leezr_recette_[a-z0-9_]+$/', $base)) {
            $this->command?->error("DisciplineRecetteSeeder runs on an isolated recette base (leezr_recette_*) only — refused on « $base ».");

            return;
        }
        $this->call([SystemSeeder::class, MarketRuleSetSeeder::class, NotificationTopicSeeder::class, DisciplineLetterTemplateSeeder::class]);
        foreach (['discipline_sanctions' => ['sanctions' => [
            ['code' => 'written_warning', 'kind' => 'sanction', 'name' => 'Avertissement', 'gravity' => 1, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
            ['code' => 'blame', 'kind' => 'sanction', 'name' => 'Blâme', 'gravity' => 2, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
            ['code' => 'suspension', 'kind' => 'sanction', 'name' => 'Mise à pied disciplinaire', 'gravity' => 3, 'interview' => 'required', 'notification_modes' => ['registered_mail']],
        ]], 'discipline_prescription' => ['value' => 2, 'unit' => 'month'], 'discipline_procedure_delays' => ['interview_after_convocation' => null,
            'pronounce_min_after_interview' => ['value' => 2, 'unit' => 'working_day', 'basis' => 'ouvrables'], 'pronounce_max_after_interview' => ['value' => 1, 'unit' => 'month'],
            'antecedent_invocable' => ['value' => 3, 'unit' => 'year']]] as $key => $value) {
            // the rules a validated market would carry (fictitious recette base : marked validated here, never on a real market)
            MarketRuleSet::updateOrCreate(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $key, 'effective_from' => '2020-01-01'],
                ['source' => 'law', 'value' => $value, 'review_status' => 'validated', 'reviewed_value' => $value]);
        }

        // No plan nor JobDomain grants Discipline yet (DEV : 0 company has it). On THIS isolated recette base only, the logistics
        // JobDomain assembles it, exactly as the automated Discipline scene does (tests/Support/BuildsDisciplineScene).
        $jd = \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->firstOrFail();
        $jd->update(['default_modules' => array_values(array_unique(array_merge($jd->default_modules ?? [],
            ['workforce', 'workforce_documents', 'workforce_incidents', 'workforce_discipline'])))]);

        $co = Company::create(['name' => '[RECETTE] Discipline', 'slug' => 'recette-discipline-'.now()->format('His'), 'plan_key' => 'business', 'jobdomain_key' => 'logistique',
            'market_key' => 'FR', 'address_country_code' => 'FR']);
        foreach (['core.documents', 'workforce', 'workforce_documents', 'workforce_incidents', 'workforce_discipline'] as $key) {
            $r = ModuleActivationEngine::enable($co, $key);
            $this->command?->line("module $key : ".($r['success'] ? 'ok' : ($r['data']['message'] ?? 'refused')));
        }
        $role = function (string $key, string $name, array $perms, bool $admin) use ($co) {
            $r = CompanyRole::create(['company_id' => $co->id, 'key' => $key, 'name' => $name, 'is_administrative' => $admin]);
            $r->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

            return $r;
        };
        $hr = $role('recette_rh', 'RH Discipline', ['workforce.view', 'workforce.view_all', 'documents.view', 'workforce_documents.view', 'workforce_incidents.declare',
            'workforce_incidents.review', 'workforce_incidents.view', 'workforce_discipline.facts_review', 'workforce_discipline.view', 'workforce_discipline.open',
            'workforce_discipline.decide', 'workforce_discipline.notify', 'workforce_discipline.settings'], true);
        $manager = $role('recette_manager', 'Manager sans Discipline', ['workforce.view', 'workforce.view_all', 'documents.view', 'workforce_documents.view'], true);
        $staff = $role('recette_salarie', 'Salarié', ['workforce_documents.employee'], false);

        $person = function (string $login, string $first, string $last, ?CompanyRole $r, string $number) use ($co) {
            $u = User::create(['first_name' => $first, 'last_name' => $last, 'email' => "$login@".self::DOMAIN, 'password' => Hash::make(self::PASSWORD), 'email_verified_at' => now()]);
            $co->memberships()->create(['user_id' => $u->id, 'role' => $r ? 'user' : 'owner', 'company_role_id' => $r?->id]);
            $e = Employee::create(['company_id' => $co->id, 'first_name' => $first, 'last_name' => $last, 'employee_number' => $number, 'email' => "$login@".self::DOMAIN,
                'status' => 'active', 'hire_date' => '2025-01-06', 'user_id' => $u->id]);
            app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire',
                startDate: '2025-01-06', weeklyHours: 35.0));

            return $u;
        };
        $person('owner', 'Odile', 'Fictive', null, 'RD-000');
        $person('rh', 'Rita', 'Recette', $hr, 'RD-001');
        $person('officier', 'Diane', 'Discipline', $hr, 'RD-002');
        $person('manager', 'Marc', 'Manager', $manager, 'RD-003');
        $person('salarie', 'Sam', 'Salarié', $staff, 'RD-004');
        $this->command?->info("[RECETTE] Discipline #{$co->id} on $base : accounts *@".self::DOMAIN);
    }
}
