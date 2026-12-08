<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-953.1 (lot A) — found by the ADR-953 cockpit audit :
 *  1. closing a forgotten clock-out from « Temps & pointages » stored the typed Paris time as UTC (+1 h winter, +2 h summer)
 *     and the list showed raw UTC times ;
 *  2. an hours-only leave counted the person « absent » for the day while she was present (categories overlapped).
 */
class Adr953TimezoneAndPartialAbsenceTest extends TestCase
{
    use \Tests\Support\SeedsMarketWorkforceRules;
    use \Tests\Support\EnsuresDefaultMarket;
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;

    private function company(string $now): User
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->seedMarketWorkforceRules();
        Notification::fake();
        Carbon::setTestNow($now);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning']]);
        $this->ensureDefaultMarket();
        $this->c = Company::create(['name' => 'A', 'slug' => 'tz-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($this->c);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($this->c);
        $owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAs($owner);

        return $owner;
    }

    private function employee(string $name): Employee
    {
        $e = Employee::create(['company_id' => $this->c->id, 'first_name' => $name, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0));

        return $e;
    }

    private function shift(Employee $e, string $date, string $from, string $to): void
    {
        $s = app(CreateShiftUseCase::class)->execute(companyId: $this->c->id, employeeId: $e->id, date: $date, startAt: "$date $from:00", endAt: "$date $to:00", timezone: 'Europe/Paris', skipOverstaffing: true);
        app(PublishShiftsUseCase::class)->execute($this->c->id, [$s->id]);
    }

    /** @return array{0: TimeEntry, 1: array} the corrected entry and the list row */
    private function closeForgottenClockOut(string $day, string $inUtc, string $typedOut): array
    {
        $nina = $this->employee('Nina');
        $entry = TimeEntry::create(['company_id' => $this->c->id, 'employee_id' => $nina->id, 'date' => $day, 'clock_in' => "$day $inUtc", 'status' => 'working', 'source' => 'manual']);
        $this->withHeaders(['X-Company-Id' => $this->c->id])
            ->putJson("/api/workforce/time-entries/{$entry->id}", ['clock_out' => $typedOut, 'reason' => 'Oubli de sortie'])->assertOk();
        $rows = $this->withHeaders(['X-Company-Id' => $this->c->id])
            ->getJson("/api/workforce/time-entries/company?from=$day&to=$day")->assertOk()->json('data');

        return [$entry->fresh(), collect($rows)->firstWhere('id', $entry->id)];
    }

    public function test_a_typed_departure_is_the_workplace_wall_clock_in_winter(): void
    {
        $this->company('2026-12-09 08:20:00');
        // arrival 07:00 Paris = 06:00 UTC ; the manager types the real departure « 15:00 » (Paris)
        [$entry, $row] = $this->closeForgottenClockOut('2026-12-08', '06:00:00', '2026-12-08T15:00:00');

        $this->assertSame('2026-12-08 14:00:00', $entry->clock_out->utc()->format('Y-m-d H:i:s'), '15:00 Paris in winter = 14:00 UTC (was stored 15:00 UTC)');
        $this->assertSame(480, (int) $entry->total_worked_minutes, '8 h on site, no break punched (was 540 : 9 h)');
        $this->assertSame('07:00', $row['clock_in_formatted'], 'the list shows the Paris time, not UTC 06:00');
        $this->assertSame('15:00', $row['clock_out_formatted']);
        $this->assertSame('Europe/Paris', $row['timezone']);
    }

    public function test_a_typed_departure_is_the_workplace_wall_clock_in_summer(): void
    {
        $this->company('2026-07-09 08:20:00');
        [$entry, $row] = $this->closeForgottenClockOut('2026-07-08', '05:00:00', '2026-07-08T15:00:00');

        $this->assertSame('2026-07-08 13:00:00', $entry->clock_out->utc()->format('Y-m-d H:i:s'), '15:00 Paris in summer = 13:00 UTC');
        $this->assertSame('07:00', $row['clock_in_formatted']);
        $this->assertSame('15:00', $row['clock_out_formatted']);
    }

    public function test_an_explicit_instant_is_kept_as_is(): void
    {
        $this->company('2026-12-09 08:20:00');
        // the HR cockpit correction already sends an instant (instantFromWall → …Z) : unchanged
        [$entry] = $this->closeForgottenClockOut('2026-12-08', '06:00:00', '2026-12-08T14:00:00Z');
        $this->assertSame('2026-12-08 14:00:00', $entry->clock_out->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_partial_leave_is_never_counted_absent_for_the_day(): void
    {
        $this->company('2026-12-09 08:20:00'); // 09:20 Paris
        $type = DB::table('workforce_leave_types')->insertGetId(['company_id' => $this->c->id, 'code' => 'cp953', 'name' => 'Congés payés', 'accrual_mode' => 'none',
            'annual_entitlement_hundredths' => 0, 'carry_over_hundredths' => 0, 'requires_approval' => true, 'is_paid' => true, 'is_system' => false, 'sort_order' => 0, 'enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $leave = fn (Employee $e, ?string $st, ?string $et, string $from, string $to) => DB::table('workforce_leave_requests')->insert(['company_id' => $this->c->id, 'employee_id' => $e->id,
            'leave_type_id' => $type, 'date_from' => $from, 'date_to' => $to, 'start_time' => $st, 'end_time' => $et, 'days_count_hundredths' => $st ? 0 : 100,
            'hours_count_hundredths' => $st ? 200 : null, 'status' => 'approved', 'lock_version' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $lea = $this->employee('Lea');   // 07:00–15:00, absent 07:00–09:00, arrived 09:05
        $hugo = $this->employee('Hugo'); // full-day leave
        $this->shift($lea, '2026-12-09', '07:00', '15:00');
        $leave($lea, '07:00:00', '09:00:00', '2026-12-09', '2026-12-09');
        $leave($hugo, null, null, '2026-12-08', '2026-12-11');
        TimeEntry::create(['company_id' => $this->c->id, 'employee_id' => $lea->id, 'date' => '2026-12-09', 'clock_in' => '2026-12-09 08:05:00', 'status' => 'working', 'source' => 'manual']);

        $d = $this->withHeaders(['X-Company-Id' => $this->c->id])->getJson('/api/workforce/cockpit')->assertOk()->json();
        $this->assertSame([$hugo->id], array_column($d['absent'], 'employee_id'), 'only the full-day leave is « absent »');
        $this->assertSame([$lea->id], array_column($d['partial_absent'], 'employee_id'));
        $this->assertSame(['07:00', '09:00', true], [$d['partial_absent'][0]['from'], $d['partial_absent'][0]['to'], $d['partial_absent'][0]['present']]);
        $this->assertContains($lea->id, array_column($d['present'], 'employee_id'));
        $this->assertSame('present', collect($d['today'])->firstWhere('employee_id', $lea->id)['state'], 'her day row is present, not absent');
        $this->assertEmpty(array_intersect(array_column($d['present'], 'employee_id'), array_column($d['absent'], 'employee_id')), 'present and absent never overlap');
    }
}
