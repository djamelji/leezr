<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryBreak;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * PAY-FIX-B1 — an unpaid break is NOT worked time : the timesheet line (and everything read from it : overtime,
 * payroll) counts presence minus the completed breaks of the day. Real case of the November 2026 simulation :
 * 454 min of presence with a 45 min lunch = 409 min worked (was 454 → 10.85 h of false overtime over the month).
 */
class PayFixB1UnpaidBreakTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-01 08:00:00');
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        Model::unguard();
        $this->company = Company::create(['name' => 'B1 Co', 'slug' => 'b1-co', 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'market_key' => 'FR']);
        $this->employee = Employee::create(['company_id' => $this->company->id, 'first_name' => 'B', 'last_name' => 'One', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => '2024-01-01']);
        EmploymentContract::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'status' => 'active', 'is_current' => true, 'start_date' => '2024-01-01', 'weekly_hours' => 35]);
        Model::reguard();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entryWithBreak(Employee $emp, string $date, string $in, string $out, string $bFrom, string $bTo): TimeEntry
    {
        Model::unguard();
        $e = TimeEntry::create(['company_id' => $this->company->id, 'employee_id' => $emp->id, 'date' => $date,
            'clock_in' => "{$date} {$in}:00", 'clock_out' => "{$date} {$out}:00", 'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'manual']);
        TimeEntryBreak::create(['company_id' => $this->company->id, 'time_entry_id' => $e->id, 'start_at' => "{$date} {$bFrom}:00", 'end_at' => "{$date} {$bTo}:00",
            'type' => TimeEntryBreak::TYPE_LUNCH, 'duration_minutes' => (int) Carbon::parse("{$date} {$bFrom}")->diffInMinutes(Carbon::parse("{$date} {$bTo}"))]);
        $e->computeTotals();
        $e->save();
        Model::reguard();

        return $e->fresh();
    }

    public function test_454_minutes_of_presence_with_a_45_minute_unpaid_lunch_is_409_worked(): void
    {
        // 07:00 → 14:34 UTC = 454 min of presence ; lunch 11:00 → 11:45 = 45 min
        $e = $this->entryWithBreak($this->employee, '2026-11-02', '07:00', '14:34', '11:00', '11:45');
        $this->assertSame(409, $e->total_worked_minutes);

        $period = app(GenerateTimesheetUseCase::class)->execute($this->company->id, $this->employee->id, '2026-11-02', '2026-11-03');
        $line = $period->lines()->whereDate('date', '2026-11-02')->first();

        $this->assertSame(409, $line->worked_minutes, 'the unpaid break is not worked time');
        $this->assertSame(45, $line->break_minutes);
        $this->assertSame(0, $line->daily_overtime_minutes, '409 < 420 (35 h / 5) : no overtime');
        $this->assertSame(409, (int) $period->fresh()->total_worked_minutes);
    }

    public function test_a_week_of_409_minute_days_has_no_weekly_overtime(): void
    {
        foreach (['02', '03', '04', '05', '06'] as $d) {
            $this->entryWithBreak($this->employee, "2026-11-{$d}", '07:00', '14:34', '11:00', '11:45');
        }
        $period = app(GenerateTimesheetUseCase::class)->execute($this->company->id, $this->employee->id, '2026-11-02', '2026-11-08');

        $this->assertSame(5 * 409, (int) $period->fresh()->total_worked_minutes);
        $this->assertSame(0, (int) $period->fresh()->total_overtime_minutes, '2045 min < 2100 (35 h) : no false overtime');
        $this->assertNull($period->lines()->get()->first(fn ($l) => ($l->metadata['weekly_overtime_minutes'] ?? 0) > 0));
    }

    public function test_a_break_counted_as_working_time_by_the_rules_stays_worked(): void
    {
        app(WorkforceRuleResolver::class)->setBreakRule($this->company, 'included_in_worktime', true);
        $this->entryWithBreak($this->employee, '2026-11-03', '07:00', '14:34', '11:00', '11:45');
        $line = app(GenerateTimesheetUseCase::class)->execute($this->company->id, $this->employee->id, '2026-11-03', '2026-11-04')
            ->lines()->whereDate('date', '2026-11-03')->first();

        $this->assertSame(454, $line->worked_minutes);
        $this->assertSame(45, $line->break_minutes);
    }

    public function test_a_break_across_midnight_is_removed_from_each_day_by_its_real_interval(): void
    {
        // Paris zone : 21:00 → 05:00 local ; break 23:30 → 00:30 local (30 min each side of midnight)
        Model::unguard();
        $e = TimeEntry::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'date' => '2026-11-04',
            'clock_in' => '2026-11-04 20:00:00', 'clock_out' => '2026-11-05 04:00:00', 'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'manual']);
        TimeEntryBreak::create(['company_id' => $this->company->id, 'time_entry_id' => $e->id, 'start_at' => '2026-11-04 22:30:00', 'end_at' => '2026-11-04 23:30:00', 'type' => TimeEntryBreak::TYPE_REST, 'duration_minutes' => 60]);
        Model::reguard();
        $alloc = collect(app(\App\Core\Workforce\Services\AccountingDayAllocator::class)->allocate($e->fresh(), 'Europe/Paris'))->keyBy('date');

        $this->assertSame(['minutes' => 150, 'break_minutes' => 30], array_intersect_key($alloc['2026-11-04'], ['minutes' => 1, 'break_minutes' => 1]));
        $this->assertSame(['minutes' => 270, 'break_minutes' => 30], array_intersect_key($alloc['2026-11-05'], ['minutes' => 1, 'break_minutes' => 1]));
    }
    /** PAY-FIX-B2 — on a 39 h contract the 4 contractual hours of the week are not an overtime finding */
    public function test_a_39h_contract_week_has_no_overtime_finding(): void
    {
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $this->employee->id)->update(['weekly_hours' => 39]);
        foreach (['02', '03', '04', '05', '06'] as $d) { // 07:00 → 15:33 UTC, 45' lunch = 468' (7 h 48)
            $this->entryWithBreak($this->employee, "2026-11-{$d}", '07:00', '15:33', '11:00', '11:45');
        }
        $period = app(GenerateTimesheetUseCase::class)->execute($this->company->id, $this->employee->id, '2026-11-02', '2026-11-08');

        $this->assertSame(5 * 468, (int) $period->fresh()->total_worked_minutes);
        $this->assertSame(0, (int) $period->fresh()->total_overtime_minutes, '39 h worked on a 39 h contract');
    }
    /** PAY-FIX-B5 — a day decided « unjustified absence » is an ABSENCE on the sheet (planned time, unpaid), not a missing punch */
    public function test_an_unjustified_absence_is_an_absence_on_the_timesheet(): void
    {
        \App\Core\Workforce\Shift::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'date' => '2026-11-04',
            'start_at' => '2026-11-04 08:00:00', 'end_at' => '2026-11-04 15:00:00', 'timezone' => 'Europe/Paris', 'status' => 'published']);
        \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->forceCreate(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'local_date' => '2026-11-04', 'dedupe_key' => 'b5-test', 'type' => 'presumed_absence', 'status' => 'confirmed', 'qualification' => 'unjustified_absence', 'detected_at' => now()]);
        $line = app(GenerateTimesheetUseCase::class)->execute($this->company->id, $this->employee->id, '2026-11-04', '2026-11-05')
            ->lines()->whereDate('date', '2026-11-04')->first();

        $this->assertSame([0, 420, 'unjustified_absence', false], [$line->worked_minutes, $line->leave_minutes, $line->leave_type_code, $line->is_leave_day]);
        $this->assertNotContains('missing_time_entry', array_column($line->anomalies ?? [], 'type'));
    }

    /** PAY-FIX-B10 — a shift sent in another zone than its place's (« UTC » for a Paris company) is refused, never stored shifted */
    public function test_a_shift_in_a_zone_other_than_its_place_is_refused(): void
    {
        $create = fn (string $tz) => app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $this->company->id, employeeId: $this->employee->id,
            date: '2026-11-10', startAt: '2026-11-10 08:00:00', endAt: '2026-11-10 15:00:00', timezone: $tz, skipOverstaffing: true);
        try {
            $create('UTC');
            $this->fail('a UTC shift for a Paris workplace must be refused');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Europe/Paris', $e->getMessage());
        }
        $this->assertSame('Europe/Paris', $create('Europe/Paris')->timezone);
    }
}
