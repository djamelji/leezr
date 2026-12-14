<?php

namespace Tests\Feature;

use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Shift;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * M-D.1 (2026-12-14) — road crew : the common-law duration limits the TRM regime derogates from are not shown as certain
 * infringements (Leezr does not cover that regime, ADR-957.4) ; the coverage limit is said ; nothing is disabled and a
 * sedentary person keeps the full control. No legal value : the limits are the test database's.
 */
class MD1RoadCrewPlanningTest extends TestCase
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

    private function person(string $name, ?string $staffGroup = null): Employee
    {
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'MD1', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", ['contract_type' => 'cdi', 'start_date' => '2026-01-01', 'work_model_key' => 'horaire', 'weekly_hours' => 35])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();
        if ($staffGroup) { // the population the Company declared on the contract
            $meta = (array) (EmploymentContract::withoutGlobalScopes()->find($c['id'])->metadata ?? []);
            $meta['population'] = ['staff_group' => $staffGroup];
            DB::table((new EmploymentContract)->getTable())->where('id', $c['id'])->update(['metadata' => json_encode($meta)]);
        }

        return $e;
    }

    private function long(Employee $e, string $date): int
    {
        return Shift::withoutGlobalScopes()->forceCreate(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => $date, 'start_at' => "$date 07:00:00",
            'end_at' => "$date 18:30:00", 'timezone' => 'Europe/Paris', 'status' => Shift::STATUS_DRAFT])->id; // 11 h 30 in one day
    }

    public function test_a_common_law_daily_maximum_is_not_a_certain_infringement_for_road_crew(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-25 10:00:00');
        app()->setLocale('fr');

        $office = $this->person('Bureau');
        $driver = $this->person('Conducteur', 'roulant');

        // the sedentary person : unchanged, still blocked at publication
        $this->api()->postJson('/api/workforce/planning/shifts/publish', ['shift_ids' => [$this->long($office, '2026-12-15')]])->assertStatus(422);

        // the road-crew person : computed and SHOWN, as a warning whose applicability is not established
        $id = $this->long($driver, '2026-12-15');
        $board = $this->api()->getJson('/api/workforce/planning/compliance?from=2026-12-14&to=2026-12-20')->assertOk();
        $person = collect($board->json('employees'))->firstWhere('employee_id', $driver->id) ?? collect($board->json('employees'))->first(fn ($p) => collect($p['findings'])->contains(fn ($f) => in_array($id, $f['shift_ids'], true)));
        $this->assertNotNull($person);
        $f = collect($person['findings'])->firstWhere('check', 'daily_max');
        $this->assertNotNull($f, 'still computed and shown — nothing disabled');
        $this->assertSame('warning', $f['severity']);
        $this->assertSame('not_established_road_crew', $f['rule']['applicability']);
        $this->assertStringContainsString('Personnel roulant', $f['message']);
        $this->assertContains('road_crew_regime', array_column($person['unverifiable'], 'key'), 'the coverage limit is said');
        $this->assertNotSame('violation', $person['checks']['daily_max'] ?? null);
        $this->assertNotSame('compliant', $person['status'] ?? null);

        $this->api()->postJson('/api/workforce/planning/shifts/publish', ['shift_ids' => [$id]])->assertSuccessful();
    }
}
