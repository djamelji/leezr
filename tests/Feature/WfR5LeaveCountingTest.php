<?php

namespace Tests\Feature;

use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\ReadModels\LeaveBalanceReadModel;
use App\Modules\Workforce\Services\LeaveDeductionCalculator;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-910 R5 — leave counts what the person really works, and only what is over is acquired :
 *  GA-17 a request counts the person's WORKING days (the week's published planning, else the contractual week ; a
 *        public holiday without planning is not counted) — never calendar days ; the legal mode stays a decision (D-2) ;
 *  GA-18 a running or future month is never credited (projection shown apart) ; months are credited in order ; the
 *        monthly run credits the month just over.
 */
class WfR5LeaveCountingTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function suggest($e, string $from, string $to): array
    {
        return app(LeaveDeductionCalculator::class)->suggest($e->currentContract()->first() ?? \App\Core\Workforce\EmploymentContract::where('employee_id', $e->id)->first(), $from, $to);
    }

    public function test_a_request_counts_the_person_s_working_days_never_calendar_days(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $e = $this->presenceEmployee('Conge');
        // GA-17 : Saturday 19 → Monday 21 December, no planning : the contractual week → 1 day (was 3)
        $r = $this->suggest($e, '2026-12-19', '2026-12-21');
        $this->assertSame(100, $r['days_count_hundredths']);
        $this->assertSame(['rest_day', 'rest_day'], array_column($r['basis']['skipped'], 'reason'));
        $this->assertSame('to_validate', $r['basis']['counting_mode'], 'the legal counting mode is not decided here (D-2)');

        // a holiday of the Market's calendar on a day without planning is not counted (Christmas, Friday 25)
        DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => '2026-12-25', 'name' => 'Noël', 'scope' => 'national', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        \App\Core\Markets\PublicHolidays::flush();
        $r = $this->suggest($e, '2026-12-21', '2027-01-03'); // two weeks
        $this->assertSame(900, $r['days_count_hundredths'], '10 working days minus Christmas');
        $this->assertContains(['date' => '2026-12-25', 'reason' => 'public_holiday'], $r['basis']['skipped']);

        // part time from the planning : this week the person works Monday, Wednesday, Saturday
        $p = $this->presenceEmployee('Partiel');
        foreach (['2026-12-07', '2026-12-09', '2026-12-12'] as $d) {
            $this->presenceShift($p, $d, '09:00', '13:00');
        }
        $r = $this->suggest($p, '2026-12-07', '2026-12-13');
        $this->assertSame(300, $r['days_count_hundredths'], 'the planned days only, Saturday included');
        $this->assertSame(['planning'], $r['basis']['methods']);
    }

    public function test_only_months_over_are_acquired_in_order_the_running_month_is_a_projection(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-09-15 10:00:00');
        $cp = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
            'annual_entitlement_hundredths' => 2500, 'enabled' => true, 'is_paid' => true]);
        $e = $this->presenceEmployee('Acquis');
        $use = app(AccrueLeaveUseCase::class);
        foreach (['2027-03' => 'future', '2026-09' => 'running'] as $period => $what) {
            try {
                $use->execute($this->co->id, $period);
                $this->fail("$what month credited");
            } catch (\DomainException $x) {
                $this->assertStringContainsString($period, $x->getMessage());
            }
        }
        $this->assertSame(0, LeaveLedgerEntry::where('employee_id', $e->id)->count(), 'nothing booked in advance');
        $row = collect(LeaveBalanceReadModel::forEmployee($this->co->id, $e->id))->firstWhere('leave_type_id', $cp->id);
        $this->assertSame([208, 0, '2026-09'], [(int) $row['being_acquired'], (int) $row['usable'], $row['being_acquired_month']], 'the running month : a projection, never usable');

        $use->execute($this->co->id, '2026-07');
        try {
            $use->execute($this->co->id, '2026-09'); // still the running month
            $this->fail('running month credited');
        } catch (\DomainException) {
        }
        Carbon::setTestNow('2026-11-02 02:00:00');
        try {
            $use->execute($this->co->id, '2026-10'); // August and September never credited : a gap
            $this->fail('a gap was accepted');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('2026-08', $x->getMessage());
        }
        // Cadrage F P0 — the scheduled accrual follows the activation reasons (ModuleGate), never the company_modules cache
        // alone : the cache says « on » but the leave module has no activation reason → nothing is credited
        $this->assertTrue((bool) \App\Core\Modules\CompanyModule::where('company_id', $this->co->id)->where('module_key', 'workforce_leave')->value('is_enabled_for_company'));
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-08'])->assertSuccessful();
        $this->assertSame(['2026-07'], LeaveLedgerEntry::where('employee_id', $e->id)->pluck('period_key')->all(), 'inactive module : no accrual');
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $this->co->id, 'module_key' => 'workforce_leave', 'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);

        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-08'])->assertSuccessful();
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-09'])->assertSuccessful();
        $this->artisan('leave:accrue', ['--company' => $this->co->id])->assertSuccessful(); // default : October, just over
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10'], LeaveLedgerEntry::where('employee_id', $e->id)->orderBy('period_key')->pluck('period_key')->all());
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-11'])->assertFailed();
        $this->assertSame(4, LeaveLedgerEntry::where('employee_id', $e->id)->count(), 'idempotent, nothing in advance');
    }
}
