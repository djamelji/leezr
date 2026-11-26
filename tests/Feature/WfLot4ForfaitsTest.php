<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Time\Tracking\ForfaitDaysCounter;
use App\Modules\Workforce\Time\Tracking\ForfaitHoursCounter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Workforce finalisation Lot 4 (ADR-907) — packages : the CONTRACTUAL reference period of a days package (balance and
 * overrun computed only against it, and only when the Market establishes the eligibility), workload reviews whose
 * frequency is Market data (none = not determinable, never invented), the hours package counter (volume, period,
 * overrun = a finding to qualify).
 */
class WfLot4ForfaitsTest extends TestCase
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

    private function person(array $terms): Employee
    {
        $u = User::factory()->create();
        $none = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'emp'.uniqid(), 'name' => 'Salarié']);
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $none->id]);
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => 'F', 'last_name' => 'L4', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'user_id' => $u->id]);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", $terms + ['contract_type' => 'cdi', 'start_date' => '2026-01-01', 'time_basis' => 'full_time'])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();

        return $e->fresh();
    }

    public function test_a_days_package_balance_against_its_contractual_reference_period(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-02 09:00:00');
        $declare = $this->api()->postJson('/api/workforce/time-policies', ['name' => 'Déclaration', 'mode' => 'B', 'validation' => 'manager', 'as_default' => true])->assertCreated()->json('policy.id');
        $e = $this->person(['work_model_key' => 'forfait_jours', 'forfait_days' => 218, 'forfait_reference_start' => '06-01', 'weekly_hours' => null]);
        $this->assertSame('06-01', $e->currentContract->forfait_reference_start);
        Carbon::setTestNow('2026-11-06 18:00:00');
        $u = User::query()->find($e->user_id);
        $this->api($u)->postJson('/api/workforce/me/day-declarations/week', ['days' => [['date' => '2026-11-02', 'kind' => 'worked'], ['date' => '2026-11-03', 'kind' => 'half_am'], ['date' => '2026-11-04', 'kind' => 'worked']]])->assertCreated();
        $c = ForfaitDaysCounter::for($e->fresh(), 2026);
        $this->assertSame(['contract', '2026-06-01', '2027-05-31', 'computed', 2.5, 215.5, false],
            [$c['reference'], $c['cap_period']['from'], $c['cap_period']['to'], $c['cap_comparison'], $c['worked_days'], $c['remaining_days'], $c['over_cap']]);
        // the Market eligibility removed : the balance is no longer computed (never a guess)
        MarketRuleSet::query()->where('rule_key', 'time.days_counting')->delete();
        $c = ForfaitDaysCounter::for($e->fresh(), 2026);
        $this->assertSame(['eligibility_unverifiable', null], [$c['cap_comparison'], $c['remaining_days']]);
    }

    public function test_workload_review_frequency_is_market_data_and_findings_raise_alerts(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-02 09:00:00');
        $e = $this->person(['work_model_key' => 'forfait_jours', 'forfait_days' => 218, 'weekly_hours' => null]);
        \App\Core\Workforce\WorkloadReview::query()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'review_date' => '2026-03-15', 'workload' => 'heavy', 'rest_respected' => false, 'balance_ok' => true]);
        $r = ForfaitDaysCounter::review($e);
        $this->assertSame([false, null], [$r['determinable'], $r['next_due']], 'no Market frequency : not determinable');
        $this->assertSame(['workload_heavy', 'rest_not_respected'], $r['alerts']);
        // a frequency published by the Market (TEST FIXTURE value, not a legal one) : the due date follows
        MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce_time', 'rule_key' => 'time.forfait_review_frequency', 'value' => ['months' => 6],
            'effective_from' => '2020-01-01', 'source' => 'test', 'reference' => 'Lot 4 test fixture']);
        $r = ForfaitDaysCounter::review($e);
        $this->assertSame([true, '2026-09-15'], [$r['determinable'], $r['next_due']]);
        $this->assertContains('review_overdue', $r['alerts']);
    }

    public function test_an_hours_package_counts_its_contractual_volume_and_reports_the_overrun(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-20 09:00:00');
        $e = $this->person(['work_model_key' => 'forfait_heures', 'weekly_hours' => 38, 'forfait_hours_volume' => 20, 'forfait_hours_period' => 'month']);
        foreach (['2026-11-03', '2026-11-04', '2026-11-05'] as $d) {
            TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => $d, 'clock_in' => "$d 07:00:00", 'clock_out' => "$d 15:00:00",
                'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 480, 'total_break_minutes' => 0]);
        }
        $c = ForfaitHoursCounter::for($e->fresh());
        $this->assertSame([20.0, 'month', '2026-11-01', 1440, 240, false], [$c['volume_hours'], $c['period'], $c['from'], $c['worked_minutes'], $c['overrun_minutes'], $c['overrun_qualified']]);
        $this->assertSame(240, $this->api()->getJson("/api/workforce/employees/{$e->id}/tracking")->assertOk()->json('hours_counter.overrun_minutes'));
        $none = $this->person(['work_model_key' => 'forfait_heures', 'weekly_hours' => 38]);
        $this->assertFalse(ForfaitHoursCounter::for($none)['computable'], 'no volume recorded : not computed');
    }
}
