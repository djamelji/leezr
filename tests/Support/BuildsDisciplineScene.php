<?php

namespace Tests\Support;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Markets\MarketRuleSet;
use App\Core\Markets\PublicHolidays;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineFact;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** ADR-962.82/83 — a company with the Discipline module, HR (two), a case conductor, an employee ; validated rules on demand. */
trait BuildsDisciplineScene
{
    use BuildsPresenceCompany;

    protected User $hr;

    protected User $hr2;

    protected User $salU;

    protected User $mgr;

    protected Employee $sal;

    protected const CATALOG = ['sanctions' => [
        ['code' => 'written_warning', 'kind' => 'sanction', 'name' => 'Avertissement', 'gravity' => 1, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
        ['code' => 'blame', 'kind' => 'sanction', 'name' => 'Blâme', 'gravity' => 2, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
        ['code' => 'suspension', 'kind' => 'sanction', 'name' => 'Mise à pied disciplinaire', 'gravity' => 3, 'interview' => 'required', 'notification_modes' => ['registered_mail']],
    ]];

    protected const DELAYS = ['interview_after_convocation' => null, 'pronounce_min_after_interview' => ['value' => 2, 'unit' => 'working_day', 'basis' => 'ouvrables'],
        'pronounce_max_after_interview' => ['value' => 1, 'unit' => 'month'], 'antecedent_invocable' => ['value' => 3, 'unit' => 'year']];

    protected function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id, 'Accept' => 'application/json']);
    }

    protected function role(string $key, array $perms, bool $admin = false): CompanyRole
    {
        $r = CompanyRole::create(['company_id' => $this->co->id, 'key' => $key, 'name' => $key, 'is_administrative' => $admin]);
        $r->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

        return $r;
    }

    protected function scene(bool $fourEyes = false): void
    {
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline']]);
        foreach (['workforce_incidents', 'workforce_discipline'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $all = ['workforce.view', 'workforce_incidents.declare', 'workforce_incidents.review', 'workforce_incidents.view', 'workforce_discipline.facts_review',
            'workforce_discipline.view', 'workforce_discipline.open', 'workforce_discipline.decide', 'workforce_discipline.notify', 'workforce_discipline.settings'];
        $rh = $this->role('rh', $all, true);
        $this->hr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hr->id, 'role' => 'user', 'company_role_id' => $rh->id]);
        $this->presenceEmployee('RH', null, true, $this->hr);
        $this->hr2 = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hr2->id, 'role' => 'user', 'company_role_id' => $rh->id]);
        $this->presenceEmployee('RH2', null, true, $this->hr2);
        $this->mgr = User::factory()->create(); // conducts cases, decides nothing
        $this->co->memberships()->create(['user_id' => $this->mgr->id, 'role' => 'user', 'company_role_id' => $this->role('conduct', ['workforce.view', 'workforce_discipline.view', 'workforce_discipline.open'], true)->id]);
        $this->presenceEmployee('Conduite', null, true, $this->mgr);
        $this->salU = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->salU->id, 'role' => 'user', 'company_role_id' => $this->role('staff', [])->id]);
        $this->sal = $this->presenceEmployee('Sal', null, true, $this->salU);
        $this->rule('discipline_sanctions', self::CATALOG);
        $this->api($this->hr)->putJson('/api/workforce/discipline/settings', ['four_eyes' => $fourEyes, 'scale' => [
            ['code' => 'written_warning', 'enabled' => true], ['code' => 'blame', 'label' => 'Blâme écrit', 'enabled' => true], ['code' => 'suspension', 'enabled' => true]]])->assertOk();
    }

    protected function rule(string $key, array $value): void
    {
        $attrs = ['source' => 'law', 'value' => $value, 'review_status' => 'validated', 'reviewed_value' => $value];
        $existing = MarketRuleSet::query()->where('market_key', 'FR')->where('domain', 'workforce')->where('rule_key', $key)->whereDate('effective_from', '2020-01-01')->first();
        $existing ? $existing->update($attrs) // idempotent : a second company reuses it
            : MarketRuleSet::create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $key, 'effective_from' => '2020-01-01'] + $attrs);
    }

    protected function holidays(array $extra = []): void
    {
        foreach (['2026-01-01' => 'Jour de l\'an', '2026-12-25' => 'Noël', '2027-01-01' => 'Jour de l\'an'] + $extra as $d => $n) {
            DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => $d, 'name' => $n, 'scope' => 'national', 'created_at' => now(), 'updated_at' => now()]);
        }
        PublicHolidays::flush();
    }

    /** @param  ?array{0: string, 1: string}  $dates  occurred_on, known_on */
    protected function caseWith(string $path, ?string $planned, ?array $dates = null): int
    {
        [$occurred, $known] = $dates ?? ['2026-12-01', '2026-12-02'];
        $id = $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => $this->sal->id, 'category' => 'safety', 'occurred_on' => $occurred,
            'known_on' => $known, 'title' => 'Casque absent', 'description' => 'Vu par le chef.', 'employee_summary' => 'Casque non porté le 1er décembre.'])->assertCreated()->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();
        $fact = DisciplineFact::where('source_type', 'work_incident')->where('source_id', $id)->sole();

        return $this->api($this->hr)->postJson('/api/workforce/discipline-cases', ['employee_id' => $this->sal->id, 'fact_ids' => [$fact->id], 'path' => $path,
            'planned_sanction' => $planned, 'summary' => 'Sécurité.'])->assertCreated()->json('case.id');
    }

    protected function letter(): UploadedFile
    {
        return UploadedFile::fake()->create('avertissement.pdf', 20, 'application/pdf');
    }
}
