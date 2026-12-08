<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\Shipment;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleRegistry;
use App\Core\Workforce\Employee;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-956 (lot D) — a shipment is assigned to a PERSON (employee, with or without an account ; no account created),
 * the indicators read the person, and `scheduled_at` is the company's wall clock stored as a real instant.
 */
class Adr956ShipmentPersonAndLocalTimeTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        MarketRegistry::sync();
        $this->c = $this->company('adr956');
        $admin = $this->setUpCompanyRbac($this->c);
        $this->manager = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $this->manager->id, 'role' => 'user', 'company_role_id' => $admin->id]);
    }

    private function company(string $slug): Company
    {
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->activateCompanyModules($c);
        foreach (ModuleRegistry::forScope('company') as $key => $m) {
            if ($m->type !== 'core') {
                CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $key], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
            }
        }

        return $c;
    }

    private function employee(string $name, ?int $userId = null, ?Company $c = null, string $status = Employee::STATUS_ACTIVE): Employee
    {
        return Employee::withoutGlobalScopes()->create(['company_id' => ($c ?? $this->c)->id, 'first_name' => $name, 'last_name' => 'D', 'employee_number' => 'E-'.$name,
            'hire_date' => '2026-01-01', 'status' => $status, 'user_id' => $userId]);
    }

    private function api(string $method, string $uri, array $body = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager)->withHeaders(['X-Company-Id' => $this->c->id])->json($method, '/api'.$uri, $body);
    }

    private function shipment(array $over = []): Shipment
    {
        return Shipment::withoutGlobalScopes()->create($over + ['company_id' => $this->c->id, 'created_by_user_id' => $this->manager->id,
            'reference' => 'S-'.uniqid(), 'status' => Shipment::STATUS_PLANNED]);
    }

    public function test_a_driver_without_account_is_assignable_and_counted(): void
    {
        Carbon::setTestNow('2026-12-09 08:00:00');
        $julien = $this->employee('Julien');
        $lucas = $this->employee('Lucas');
        DB::table('workforce_shifts')->insert(['company_id' => $this->c->id, 'employee_id' => $lucas->id, 'date' => '2026-12-09',
            'start_at' => '07:00', 'end_at' => '15:00', 'timezone' => 'Europe/Paris', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);

        $people = $this->api('GET', '/shipments/assignees')->assertOk()->json('people');
        $this->assertSame('e:'.$lucas->id, $people[0]['key'], 'on the planning today first');
        $this->assertTrue($people[0]['on_shift_today']);
        $this->assertFalse(collect($people)->firstWhere('employee_id', $julien->id)['has_account']);

        $s = $this->shipment();
        $this->assertSame(1, Shipment::where('company_id', $this->c->id)->unassigned()->count());
        $res = $this->api('POST', "/shipments/{$s->id}/assign", ['employee_id' => $julien->id])->assertOk();
        $this->assertSame(['Julien D', $julien->id, null, false], array_values(array_intersect_key($res->json('shipment.assigned_to'), array_flip(['display_name', 'employee_id', 'user_id', 'has_account']))));
        $this->assertSame([$julien->id, null], [$s->fresh()->assigned_employee_id, $s->fresh()->assigned_to_user_id], 'no account created');
        $this->assertSame(0, Shipment::where('company_id', $this->c->id)->unassigned()->count());

        $s->update(['status' => Shipment::STATUS_IN_TRANSIT]);
        $this->shipment(['status' => Shipment::STATUS_IN_TRANSIT, 'assigned_employee_id' => $julien->id]);
        $this->assertSame(1, Shipment::distinctDrivers(Shipment::where('company_id', $this->c->id)->where('status', 'in_transit')), 'one person on the road');
        Carbon::setTestNow();
    }

    public function test_a_driver_with_an_account_keeps_his_own_space(): void
    {
        $u = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $u->id, 'role' => 'user']);
        $amina = $this->employee('Amina', $u->id);
        $s = $this->shipment();

        $this->api('POST', "/shipments/{$s->id}/assign", ['employee_id' => $amina->id])->assertOk();
        $this->assertSame($u->id, $s->fresh()->assigned_to_user_id, 'the account follows the person');
        $this->assertSame([$s->id], Shipment::where('company_id', $this->c->id)->forUser($u->id)->pluck('id')->all());
        // an older assignment by person only (account given later) still reaches the driver's space
        $old = $this->shipment(['assigned_employee_id' => $amina->id]);
        $this->assertContains($old->id, Shipment::where('company_id', $this->c->id)->forUser($u->id)->pluck('id')->all());
    }

    public function test_a_former_employee_or_another_company_is_refused(): void
    {
        $s = $this->shipment();
        $this->api('POST', "/shipments/{$s->id}/assign", ['employee_id' => $this->employee('Parti', null, null, Employee::STATUS_TERMINATED)->id])->assertStatus(422);
        $this->api('POST', "/shipments/{$s->id}/assign", ['employee_id' => $this->employee('Ailleurs', null, $this->company('other956'))->id])->assertStatus(422);
        $this->assertNull($s->fresh()->assigned_employee_id);
    }

    public function test_the_scheduled_time_is_the_company_wall_clock(): void
    {
        $id = $this->api('POST', '/shipments', ['destination_address' => 'X', 'scheduled_at' => '2026-12-09T09:00'])->assertStatus(201)->json('shipment.id');
        $this->assertSame('2026-12-09 08:00:00', Shipment::find($id)->getRawOriginal('scheduled_at'), 'winter : Paris = UTC+1');

        $this->api('PUT', "/shipments/{$id}", ['scheduled_at' => '2026-07-09T09:00'])->assertOk();
        $this->assertSame('2026-07-09 07:00:00', Shipment::find($id)->getRawOriginal('scheduled_at'), 'summer : UTC+2');

        $this->api('PUT', "/shipments/{$id}", ['scheduled_at' => '2026-12-09T09:00:00Z'])->assertOk();
        $this->assertSame('2026-12-09 09:00:00', Shipment::find($id)->getRawOriginal('scheduled_at'), 'an explicit instant is kept');
        $this->assertSame('Europe/Paris', $this->api('GET', "/shipments/{$id}")->json('shipment.timezone'));

        // « today » is the company's day : 23:30 Paris on the 9th is NOT the 10th
        Carbon::setTestNow('2026-12-09 22:45:00'); // 23:45 in Paris
        $this->shipment(['scheduled_at' => '2026-12-09 22:30:00']);
        $this->assertSame(1, Shipment::where('company_id', $this->c->id)->scheduledToday($this->c->id)->whereNull('notes')->where('scheduled_at', '2026-12-09 22:30:00')->count());
        Carbon::setTestNow();
    }
}
