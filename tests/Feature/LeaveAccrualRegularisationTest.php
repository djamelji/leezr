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
        $count = [LeaveLedgerEntry::count(), \App\Core\Audit\CompanyAuditLog::count(), \App\Core\Workforce\LeaveBalanceCache::withoutCompanyScope()->count()];
        $p = $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2026-08')->assertOk();
        $this->assertSame($count, [LeaveLedgerEntry::count(), \App\Core\Audit\CompanyAuditLog::count(), \App\Core\Workforce\LeaveBalanceCache::withoutCompanyScope()->count()],
            'a preview writes nothing at all : no ledger line, no audit (hence no realtime event), no balance cache');
        $this->assertEqualsCanonicalizing([$this->ana, $this->leo], array_column($p->json('lines'), 'employee_id'), 'Leo, gone since, was under contract in August');
        $this->assertGreaterThan(0, $p->json('lines.0.credit'));
        $hash = $p->json('plan_hash');

        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'plan_hash' => $hash])->assertStatus(422); // reason mandatory
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Sans aperçu'])->assertStatus(422); // preview mandatory
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Module interrompu, droits vérifiés', 'plan_hash' => $hash])
            ->assertOk()->assertJsonPath('status', 'credited')->assertJsonPath('employees_credited', 2);
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Double clic', 'plan_hash' => $hash])
            ->assertOk()->assertJsonPath('already_decided', true);
        $this->assertSame(['2026-07', '2026-08', '2026-10'], $this->periods($this->ana));
        $this->assertSame(1, LeaveLedgerEntry::where('employee_id', $this->leo)->where('period_key', '2026-08')->count(), 'credited once');
        $this->assertSame($p->json('lines.0.credit'), (int) LeaveLedgerEntry::where('employee_id', $p->json('lines.0.employee_id'))->where('period_key', '2026-08')->value('credit'), 'the preview was the real computation');
        $this->assertSame('user', LeaveLedgerEntry::where('period_key', '2026-08')->value('actor_type'), 'credited by the HR actor');
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::where('action', 'leave_accrual.regularised')->exists(), 'audited');
    }

    public function test_a_stale_preview_is_refused_and_people_regularised_outside_leezr_are_excluded(): void
    {
        $hash = $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2026-08')->json('plan_hash');
        // Leo's August is credited by another path meanwhile (e.g. a type catch-up) : the plan moved
        $type = LeaveType::value('id');
        \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->co->id, employeeId: $this->leo, leaveTypeId: $type, amount: 208, entryType: 'accrual',
            periodKey: '2026-08', correlationId: 'other', idempotencyKey: "accrual:{$this->leo}:{$type}:2026-08");
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Aperçu périmé', 'plan_hash' => $hash])
            ->assertStatus(409)->assertJsonPath('preview_changed', true);
        $this->assertSame('pending', DB::table('leave_accrual_regularisations')->where('period_key', '2026-08')->value('status'));

        // the new preview shows Leo as already credited ; Ana was regularised in the external payroll : excluded, never credited
        $p = $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2026-08')->assertOk();
        $this->assertTrue(collect($p->json('lines'))->firstWhere('employee_id', $this->leo)['already']);
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Ana réglée en paie externe',
            'plan_hash' => $p->json('plan_hash'), 'excluded_employee_ids' => [$this->ana]])->assertOk()->assertJsonPath('employees_credited', 0)->assertJsonPath('excluded', 1);
        $this->assertSame(0, LeaveLedgerEntry::where('employee_id', $this->ana)->where('period_key', '2026-08')->count());
        $this->assertSame(1, LeaveLedgerEntry::where('employee_id', $this->leo)->where('period_key', '2026-08')->count(), 'never twice');
        $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations')->assertJsonPath('months.1.excluded', 1);
    }

    public function test_the_monthly_accrual_never_credits_a_month_handed_to_hr(): void
    {
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-08'])->assertFailed();
        $this->assertSame([], LeaveLedgerEntry::where('period_key', '2026-08')->pluck('id')->all());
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
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Essai après clôture', 'plan_hash' => str_repeat('a', 64)])->assertStatus(422);
        $this->hr()->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'acknowledge', 'reason' => 'Réglé à la clôture'])->assertOk();
    }

    public function test_only_leave_managers_of_the_company(): void
    {
        $member = \App\Core\Models\User::factory()->create();
        $this->co->memberships()->create(['user_id' => $member->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->co)]);
        $this->actingAs($member)->withHeaders(['X-Company-Id' => (string) $this->co->id])->getJson('/api/workforce/leaves/accrual-regularisations')->assertForbidden();
        $this->actingAs($member)->withHeaders(['X-Company-Id' => (string) $this->co->id])
            ->postJson('/api/workforce/leaves/accrual-regularisations/2026-08', ['decision' => 'credit', 'reason' => 'Tentative membre', 'plan_hash' => str_repeat('a', 64)])->assertForbidden();
        $this->assertSame('pending', DB::table('leave_accrual_regularisations')->where('period_key', '2026-08')->value('status'));
        $this->hr()->getJson('/api/workforce/leaves/accrual-regularisations/2031-01')->assertNotFound(); // not a month of this company
    }
}
