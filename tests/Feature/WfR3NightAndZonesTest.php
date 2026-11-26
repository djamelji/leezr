<?php

namespace Tests\Feature;

use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\ReadModels\PlanningBoardReadModel;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\WorkDay\WorkDayBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-910 R3 (GA-07, GA-08) — an absence is ONE interval of instants in the place's zone :
 *  - a night absence across midnight belongs once to the night shift (day, timesheet), never cut at midnight nor
 *    counted twice ; one starting after midnight still meets the previous day's night shift ;
 *  - availability compares instants : the calendar's UTC times and the posts view's local times give the same answer,
 *    in Paris, Casablanca and La Réunion (a Market zone set for the test), and across the DST night.
 */
class WfR3NightAndZonesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function leaveModule(): void
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Modules\ModuleRegistry::clearCache();
    }

    private function absence($e, string $date, string $from, string $to): void
    {
        $t = LeaveType::query()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'AUT'], ['name' => 'Absence autorisée', 'accrual_mode' => 'none', 'is_paid' => false, 'enabled' => true]);
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])
            ->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => $date, 'from' => $from, 'to' => $to, 'leave_type_id' => $t->id, 'reason' => 'Absence de nuit'])->assertCreated();
    }

    private function day($e, string $date): array
    {
        return app(WorkDayBuilder::class)->build($this->co->id, $e->id, $date);
    }

    public function test_a_night_absence_across_midnight_belongs_once_to_the_night_shift(): void
    {
        $this->presenceCompany();
        $this->leaveModule();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $e = $this->presenceEmployee('Nuit');
        $this->presenceShift($e, '2026-12-08', '22:00', '06:00', 'Europe/Paris', '2026-12-09');
        $this->absence($e, '2026-12-08', '23:00', '02:00');
        $d = $this->day($e, '2026-12-08');
        $this->assertSame([480, 180], [$d['totals']['planned'], $d['totals']['absences']], 'the whole 3 h on the night shift (was 60 min)');
        $this->assertSame([], $this->day($e, '2026-12-09')['absences'], 'never reported again on the next civil day');

        $e3 = $this->presenceEmployee('Lendemain');
        $this->presenceShift($e3, '2026-12-10', '22:00', '06:00', 'Europe/Paris', '2026-12-11');
        \App\Core\Workforce\LeaveRequest::query()->create(['company_id' => $this->co->id, 'employee_id' => $e3->id, 'leave_type_id' => LeaveType::where('code', 'AUT')->value('id'),
            'date_from' => '2026-12-11', 'date_to' => '2026-12-11', 'start_time' => '00:30', 'end_time' => '02:00', 'days_count_hundredths' => 0, 'hours_count_hundredths' => 150, 'status' => 'approved']);
        $this->assertSame(90, $this->day($e3, '2026-12-10')['totals']['absences'], 'an absence after midnight meets the night shift of the previous day');

        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-12-07', '2026-12-13');
        $mins = $ts->lines()->get()->mapWithKeys(fn ($l) => [$l->date->toDateString() => (int) $l->leave_minutes]);
        $this->assertSame([180, 0], [$mins['2026-12-08'], $mins['2026-12-09']], 'counted once on the shift day (was 180 on both days)');
    }

    public static function zones(): array
    {
        return ['Paris' => ['Europe/Paris'], 'Casablanca' => ['Africa/Casablanca'], 'La Réunion' => ['Indian/Reunion']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('zones')]
    public function test_availability_is_the_same_whatever_the_format(string $zone): void
    {
        $this->presenceCompany('FR', $zone);
        $this->leaveModule();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $e = $this->presenceEmployee('Zone');
        $this->presenceShift($e, '2026-12-07', '08:30', '17:00', $zone);
        $this->absence($e, '2026-12-07', '18:00', '19:00');
        $avail = fn (Carbon $a, Carbon $b) => collect(PlanningBoardReadModel::availability($this->co->id, $a, $b))->firstWhere('employee_id', $e->id)['availability'];
        $local = fn (string $t) => Carbon::parse("2026-12-07 $t", $zone);
        $this->assertSame('unavailable', $avail($local('18:00'), $local('19:00')), "$zone : absent on her absence");
        $this->assertSame('unavailable', $avail($local('18:00')->utc(), $local('19:00')->utc()), "$zone : the same instant expressed in UTC");
        $this->assertSame('available', $avail($local('19:00'), $local('20:00')), "$zone : free after it");
        $this->assertSame('busy', $avail($local('11:00')->utc(), $local('12:00')->utc()), "$zone : on her own shift");
        // the HTTP entry : what the screens really send is the WALL clock — naive (posts view) or with the board's nominal
        // « +00:00 » (calendar) — both read in the place's zone, the same answer
        $http = fn (string $a, string $b) => collect($this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])
            ->getJson('/api/workforce/planning/shifts/availability?start='.urlencode($a).'&end='.urlencode($b))->json())->firstWhere('employee_id', $e->id)['availability'] ?? null;
        $this->assertSame(['unavailable', 'unavailable', 'busy'], [$http('2026-12-07T18:00:00', '2026-12-07T19:00:00'), $http('2026-12-07T18:00:00+00:00', '2026-12-07T19:00:00+00:00'), $http('2026-12-07T11:00:00+00:00', '2026-12-07T12:00:00+00:00')]);
    }

    public function test_a_night_absence_across_the_dst_change_counts_real_minutes(): void
    {
        $this->presenceCompany();
        $this->leaveModule();
        Carbon::setTestNow('2026-10-20 10:00:00');
        $e = $this->presenceEmployee('Dst');
        $this->presenceShift($e, '2026-10-24', '22:00', '06:00', 'Europe/Paris', '2026-10-25'); // 25 Oct 03:00 CEST → 02:00 CET
        $this->absence($e, '2026-10-24', '23:00', '02:00');
        $d = $this->day($e, '2026-10-24');
        $this->assertSame([540, 240], [$d['totals']['planned'], $d['totals']['absences']], 'the DST night lasts 9 h ; 23:00 → 02:00 is 4 real hours');
    }

    /** GA-38 — publishing a real week (40 shifts) : the audit target fits its column (MySQL varchar(100) ; SQLite does not enforce it). */
    public function test_a_large_publication_keeps_an_audit_target_that_fits_its_column(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $ids = [];
        foreach (range(1, 8) as $n) {
            $e = $this->presenceEmployee('Lot'.$n);
            foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $d) {
                $ids[] = app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $this->co->id, employeeId: $e->id, date: $d, startAt: "$d 08:00:00", endAt: "$d 15:00:00", timezone: 'Europe/Paris', skipOverstaffing: true)->id;
            }
        }
        app(\App\Modules\Workforce\UseCases\PublishShiftsUseCase::class)->execute($this->co->id, $ids, 'semaine', $this->owner->id, true);
        $audit = \App\Core\Audit\CompanyAuditLog::query()->where('action', 'shifts.published')->latest('id')->first();
        $this->assertLessThanOrEqual(100, strlen($audit->target_id), $audit->target_id);
        $this->assertCount(40, $audit->metadata['shift_ids'], 'every id kept in the metadata');
    }
}
