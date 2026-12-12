<?php

namespace Tests\Feature;

use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-965.3 — the leave-accrual months missed while the module was off : noted « to regularise » (never credited by
 * themselves), previewed by HR with the real computation (nothing written), then credited on the contracts of THAT month
 * or acknowledged without credit, with a mandatory reason ; idempotent ; a closed leave period can only be acknowledged.
 */
class LeaveAccrualRegularisationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private int $ana;

    private int $leo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        CompanyModuleActivationReason::create(['company_id' => $this->co->id, 'module_key' => 'workforce_leave', 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        Carbon::setTestNow('2026-11-15 10:00:00');
        LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => 'monthly',
            'annual_entitlement_hundredths' => 2500, 'enabled' => true, 'is_paid' => true]);
        $this->ana = $this->presenceEmployee('Ana')->id;
        $this->leo = $this->presenceEmployee('Leo')->id;
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-07'])->assertSuccessful();
        // the module was off in August and September ; Leo left on 20 October (his contract covered the missing months)
        EmploymentContract::where('employee_id', $this->leo)->update(['status' => EmploymentContract::STATUS_TERMINATED, 'end_date' => '2026-10-20']);
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-10'])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hr()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => (string) $this->co->id]);
    }

    private function periods(int $employeeId): array
    {
        return LeaveLedgerEntry::where('employee_id', $employeeId)->where('entry_type', 'accrual')->pluck('period_key')->unique()->sort()->values()->all();
    }

    public function test_missing_months_are_noted_never_credited_and_the_current_month_goes_on(): void
    {
        $this->assertSame(['2026-07', '2026-10'], $this->periods($this->ana));
        $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations')->assertOk()
            ->assertJsonPath('months.0.period_key', '2026-08')->assertJsonPath('months.0.status', 'pending')
            ->assertJsonPath('months.1.period_key', '2026-09')->assertJsonCount(2, 'months');
        // the next month follows in order : no new gap
        Carbon::setTestNow('2026-12-02 02:00:00');
        $this->artisan('leave:accrue', ['--company' => $this->co->id])->assertSuccessful();
        $this->assertSame(['2026-07', '2026-10', '2026-11'], $this->periods($this->ana));
        $this->assertSame(2, DB::table('leave_accrual_regularisations')->count());
    }

    public function test_preview_writes_nothing_then_credit_on_the_contracts_of_that_month_once(): void
    {
        $count = LeaveLedgerEntry::count();
        $p = $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2026-08')->assertOk();
        $this->assertSame($count, LeaveLedgerEntry::count(), 'a preview writes nothing');
        $this->assertEqualsCanonicalizing([$this->ana, $this->leo], array_column($p->json('lines'), 'employee_id'), 'Leo, gone since, was under contract in August');
        $this->assertGreaterThan(0, $p->json('lines.0.credit'));

        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit'])->assertStatus(422); // reason mandatory
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Module interrompu, droits vérifiés'])
            ->assertOk()->assertJsonPath('status', 'credited')->assertJsonPath('employees_credited', 2);
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Double clic'])
            ->assertOk()->assertJsonPath('already_decided', true);
        $this->assertSame(['2026-07', '2026-08', '2026-10'], $this->periods($this->ana));
        $this->assertSame(1, LeaveLedgerEntry::where('employee_id', $this->leo)->where('period_key', '2026-08')->count(), 'credited once');
        $this->assertSame($p->json('lines.0.credit'), (int) LeaveLedgerEntry::where('employee_id', $p->json('lines.0.employee_id'))->where('period_key', '2026-08')->value('credit'), 'the preview was the real computation');
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::where('action', 'leave_accrual.regularised')->exists(), 'audited');
    }

    public function test_acknowledge_credits_nothing_and_a_closed_period_can_only_be_acknowledged(): void
    {
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-09', ['decision' => 'acknowledge', 'reason' => 'Acquis hors Leezr (paie externe)'])
            ->assertOk()->assertJsonPath('status', 'acknowledged')->assertJsonPath('employees_credited', 0);
        $this->assertSame(0, LeaveLedgerEntry::where('period_key', '2026-09')->count());

        // the 2026 leave period closed (C5) : August can no longer be credited
        LeaveLedgerEntry::create(['company_id' => $this->co->id, 'employee_id' => $this->ana, 'leave_type_id' => LeaveType::value('id'), 'entry_type' => 'adjustment',
            'credit' => 0, 'debit' => 0, 'balance_after' => 0, 'period_key' => '2026-12', 'idempotency_key' => "close:expire:{$this->ana}:1:2026", 'description' => 'closed', 'correlation_id' => 'test-close',
            'actor_type' => 'system', 'recorded_at' => now()]);
        $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2026-08')->assertOk()->assertJsonPath('period_closed', true)->assertJsonCount(0, 'lines');
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Essai après clôture'])->assertStatus(422);
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'acknowledge', 'reason' => 'Réglé à la clôture'])->assertOk();
    }

    public function test_only_leave_managers_of_the_company(): void
    {
        $member = \App\Core\Models\User::factory()->create();
        $this->co->memberships()->create(['user_id' => $member->id, 'role' => 'user']);
        $this->actingAs($member)->withHeaders(['X-Company-Id' => (string) $this->co->id])->getJson('/api/workforce/leaves/accrual-regularisations')->assertForbidden();
        $this->actingAs($member)->withHeaders(['X-Company-Id' => (string) $this->co->id])
            ->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Tentative membre'])->assertForbidden();
        $this->assertSame('pending', DB::table('leave_accrual_regularisations')->where('period_key', '2026-08')->value('status'));
        $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2031-01')->assertNotFound(); // not a month of this company
    }
}
