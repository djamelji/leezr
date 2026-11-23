<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/** ADR-881 — the inbox also lists punches to correct (time perimeter) — as links, never decided automatically. */
class Adr881InboxCompletenessTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    public function test_open_punches_appear_as_items_to_correct_for_time_managers_only(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Carbon::setTestNow('2026-09-28 10:00:00');
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $c = Company::create(['name' => 'A', 'slug' => 'ib-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($c);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $this->setUpCompanyRbac($c);
        $owner = User::factory()->create();
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Zoe', 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        TimeEntry::create(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-09-25', 'clock_in' => '2026-09-25 08:00:00', 'status' => 'working', 'source' => 'manual']);
        TimeEntry::create(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-09-28', 'clock_in' => '2026-09-28 08:00:00', 'clock_out' => null, 'status' => 'working', 'source' => 'manual']);

        $items = $this->actingAs($owner)->withHeaders(['X-Company-Id' => $c->id])->getJson('/api/workforce/requests')->assertOk()->json('items');
        $corr = array_values(array_filter($items, fn ($i) => $i['type'] === 'time_correction'));
        $this->assertCount(1, $corr, 'only the punch open for more than 12 h');
        $this->assertArrayNotHasKey('actions', $corr[0], 'a link to the guided correction, never an automatic decision');

        $viewer = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'v', 'name' => 'V']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        $c->memberships()->create(['user_id' => $viewer->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->assertSame([], $this->actingAs($viewer)->withHeaders(['X-Company-Id' => $c->id])->getJson('/api/workforce/requests')->json('items'));
        Carbon::setTestNow();
    }
}
