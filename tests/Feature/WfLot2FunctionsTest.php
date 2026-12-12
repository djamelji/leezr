<?php

namespace Tests\Feature;

use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\Shift;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Workforce finalisation Lot 2 (ADR-907) — one person, one file : a driver keeps his main position and becomes an
 * internal trainer (complementary function) ; the planning says which function a shift exercises (morning delivery,
 * afternoon training), hours counted once ; the trainer function removed at a future date ; suspension ; a different
 * tracking profile reported ; rights and tenant isolation.
 */
class WfLot2FunctionsTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id, 'X-Locale' => 'fr']);
    }

    private function setUpDriver(): array
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-02 08:00:00');
        app()->setLocale('fr');
        $driverRole = JobRole::query()->create(['company_id' => $this->co->id, 'title' => 'Chauffeur-livreur']);
        $trainer = JobRole::query()->create(['company_id' => $this->co->id, 'title' => 'Formateur interne']);
        $e = $this->presenceEmployee('Driss');
        $e->forceFill(['job_role_id' => $driverRole->id])->save();

        return [$e->fresh(), $driverRole, $trainer];
    }

    private function shift(Employee $e, string $date, string $from, string $to, ?int $jobRole)
    {
        return $this->api()->postJson('/api/workforce/planning/shifts', ['employee_id' => $e->id, 'date' => $date, 'start_at' => "$date $from:00", 'end_at' => "$date $to:00",
            'timezone' => 'Europe/Paris'] + ($jobRole ? ['job_role_id' => $jobRole] : []));
    }

    public function test_a_complementary_function_keeps_the_main_position_and_the_shift_says_the_function_exercised(): void
    {
        [$e, $driver, $trainer] = $this->setUpDriver();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $driver->id, 'starts_on' => '2026-11-02'])->assertStatus(422);
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-02', 'allowance' => 80, 'reason' => 'Formation des nouveaux livreurs'])->assertCreated();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-10'])->assertStatus(422); // overlap
        $this->assertSame($driver->id, (int) $e->fresh()->job_role_id, 'the main position is kept');
        $this->assertSame(1, Employee::query()->where('first_name', 'Driss')->count(), 'one person, one file');

        // morning delivery (main), afternoon training (complementary) ; hours of each shift counted once
        $this->shift($e, '2026-11-03', '07:00', '12:00', $driver->id)->assertCreated();
        $pm = $this->shift($e, '2026-11-03', '13:00', '16:00', $trainer->id)->assertCreated()->json();
        $this->assertSame($trainer->id, (int) Shift::query()->find($pm['id'])->job_role_id);
        $other = JobRole::query()->create(['company_id' => $this->co->id, 'title' => 'Comptable']);
        $this->shift($e, '2026-11-04', '09:00', '12:00', $other->id)->assertStatus(422);

        $file = $this->api()->getJson("/api/workforce/employees/{$e->id}/functions")->assertOk()->json();
        $planned = collect($file['planned_by_function'])->pluck('minutes', 'title')->all();
        $this->assertSame(['Chauffeur-livreur' => 300, 'Formateur interne' => 180], $planned);
        $this->assertSame(['Chauffeur-livreur', 'Formateur interne'], collect($file['held_today'])->pluck('title')->all());
        $this->assertCount(2, $file['requirements'], 'requirements listed per function (explicit)');
        $held = $this->api()->getJson("/api/workforce/planning/employees/{$e->id}/functions-held?date=2026-11-03")->assertOk()->json('functions');
        $this->assertTrue(collect($held)->firstWhere('job_role_id', $driver->id)['main']);
    }

    public function test_removal_at_a_future_date_suspension_and_history(): void
    {
        [$e, $driver, $trainer] = $this->setUpDriver();
        $id = $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-02'])->assertCreated()->json('function.id');
        $this->api()->postJson("/api/workforce/functions/{$id}/end", ['date' => '2026-11-20'])->assertStatus(422); // reason required
        $this->api()->postJson("/api/workforce/functions/{$id}/end", ['date' => '2026-11-20', 'reason' => 'Fin du programme de formation'])->assertOk();
        $f = collect($this->api()->getJson("/api/workforce/employees/{$e->id}/functions")->json('functions'))->firstWhere('id', $id);
        $this->assertSame(['ending', '2026-11-20'], [$f['state'], substr($f['ends_on'], 0, 10)], 'removal scheduled, the function stays until then');
        $this->shift($e, '2026-11-19', '13:00', '16:00', $trainer->id)->assertCreated();
        $this->shift($e, '2026-11-21', '13:00', '16:00', $trainer->id)->assertStatus(422);
        // suspension : not held while suspended, resumed afterwards ; every action dated in the history
        $this->api()->postJson("/api/workforce/functions/{$id}/suspend", ['reason' => 'Congé du formateur titulaire'])->assertOk();
        $this->shift($e, '2026-11-05', '13:00', '16:00', $trainer->id)->assertStatus(422);
        $this->api()->postJson("/api/workforce/functions/{$id}/resume", ['reason' => 'Reprise'])->assertOk();
        $this->shift($e, '2026-11-05', '13:00', '16:00', $trainer->id)->assertCreated();
        $history = \App\Modules\Workforce\Functions\EmployeeFunction::query()->find($id)->history;
        $this->assertSame(['added', 'end', 'suspend', 'resume'], array_column($history, 'action'));
        Carbon::setTestNow('2026-11-25 08:00:00');
        $f = collect($this->api()->getJson("/api/workforce/employees/{$e->id}/functions")->json('functions'))->firstWhere('id', $id);
        $this->assertSame('ended', $f['state']);
    }

    public function test_a_different_tracking_profile_is_reported_rights_and_tenants(): void
    {
        [$e, $driver, $trainer] = $this->setUpDriver();
        $this->api()->postJson('/api/workforce/time-policies', ['name' => 'Pointage', 'mode' => 'A', 'as_default' => true, 'validation' => 'manager'])->assertCreated();
        $declare = $this->api()->postJson('/api/workforce/time-policies', ['name' => 'Déclaration', 'mode' => 'B', 'validation' => 'manager'])->assertCreated()->json('policy.id');
        $this->api()->postJson('/api/workforce/time-policies/assign', ['scope' => 'job_role', 'scope_id' => $trainer->id, 'policy_id' => $declare, 'effective_from' => '2026-11-02'])->assertSuccessful();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-02'])->assertCreated();
        $file = $this->api()->getJson("/api/workforce/employees/{$e->id}/functions")->json();
        $this->assertSame(['Formateur interne'], collect($file['profile_conflicts'])->pluck('title')->all());
        $this->assertSame('clock', \App\Modules\Workforce\Time\Policies\TimePolicyResolver::at($e->fresh(), '2026-11-03')['tracking'], 'the main position decides the tracking');

        // a member without workforce.manage cannot add ; another company never sees the file
        $u = User::factory()->create();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'v'.uniqid(), 'name' => 'Lecture']);
        $role->syncPermissionsSafe(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->api($u)->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-12-01'])->assertStatus(403);
        $mine = $this->co;
        $this->presenceCompany();
        $this->api()->getJson("/api/workforce/employees/{$e->id}/functions")->assertStatus(404);
    }

    /** P1c-4 (ADR-966.30) — a function's supporting document is a member document of the SAME company, never an arbitrary id */
    public function test_the_supporting_document_belongs_to_the_company(): void
    {
        [$e, , $trainer] = $this->setUpDriver();
        $other = \App\Core\Models\Company::create(['name' => 'Autre', 'slug' => 'autre-fn', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $doc = fn (int $company) => \Illuminate\Support\Facades\DB::table('member_documents')->insertGetId(['company_id' => $company, 'user_id' => $this->owner->id,
            'file_path' => "documents/$company/x.pdf", 'file_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'file_size_bytes' => 1, 'uploaded_by' => $this->owner->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-02', 'document_id' => $doc($other->id)])
            ->assertStatus(422)->assertJsonPath('message', __('functions.bad_document'));
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-02', 'document_id' => 999999])->assertStatus(422);
        $this->api()->postJson("/api/workforce/employees/{$e->id}/functions", ['job_role_id' => $trainer->id, 'starts_on' => '2026-11-02', 'document_id' => $doc($this->co->id)])->assertCreated();
    }
}
