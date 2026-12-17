<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * MF-2 (M-E J-03) — a BACKDATED contract : the monthly runs could not see its first months. They are never credited
 * automatically : HR sees them « to take over » and decides explicitly (days per type, or nothing), once, audited ;
 * the person is told, in her words, that HR is taking her rights over.
 */
class MF2LeaveRightsTakeOverTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private int $cp;

    private User $user;

    private Employee $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        $this->activateCompanyModules($this->co);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        Carbon::setTestNow('2026-11-15 10:00:00');
        $this->cp = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => 'monthly',
            'annual_entitlement_hundredths' => 2500, 'enabled' => true, 'is_paid' => true])->id;
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'employee-'.uniqid(), 'name' => 'Employee']);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.leave_request'])->pluck('id')->all());
        $this->user = User::factory()->create();
        Membership::create(['user_id' => $this->user->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $role->id]);
        // recorded on 15 November, starting on 1 January : January → October were never seen by a monthly run
        $this->ana = $this->presenceEmployee('Ana', user: $this->user);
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

    private function me()
    {
        return $this->actingAs($this->user)->withHeaders(['X-Company-Id' => (string) $this->co->id]);
    }

    private function ledger(): int
    {
        return LeaveLedgerEntry::where('employee_id', $this->ana->id)->count();
    }

    public function test_a_backdated_contract_is_shown_to_take_over_and_nothing_is_credited(): void
    {
        $this->hr()->getJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover")->assertOk()
            ->assertJsonPath('pending.from', '2026-01')->assertJsonPath('pending.to', '2026-10')
            ->assertJsonCount(10, 'pending.months')->assertJsonPath('pending.types.0.id', $this->cp);
        $this->assertSame(0, $this->ledger(), 'never credited by itself');

        // the person is told (months only, no amount), in her words
        $this->me()->getJson('/api/workforce/me')->assertOk()
            ->assertJsonPath('leave_rights_pending', ['from' => '2026-01', 'to' => '2026-10']);
        // HR sees it on the person's file
        $alerts = \App\Modules\Workforce\ReadModels\EmployeeFileReadModel::overview($this->co, $this->ana->fresh(), false)['alerts'];
        $this->assertContains('leave_rights_to_take_over', array_column($alerts, 'key'));
    }

    public function test_hr_takes_over_days_once_with_a_reason_and_it_is_audited(): void
    {
        $this->hr()->postJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover", ['lines' => [['leave_type_id' => $this->cp, 'amount_hundredths' => 1850]], 'reason' => 'Relevé employeur précédent'])
            ->assertCreated()->assertJsonPath('decision', 'credited');
        $e = LeaveLedgerEntry::where('employee_id', $this->ana->id)->sole();
        $this->assertSame(['adjustment', 1850, 'rights_takeover'], [$e->entry_type, (int) $e->credit, $e->metadata['source']]);
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->co->id, 'action' => 'workforce.leave.rights_taken_over', 'target_id' => (string) $this->ana->id]);

        // decided : no longer pending, a second decision is refused and writes nothing
        $this->hr()->getJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover")->assertOk()->assertJsonPath('pending', null);
        $this->hr()->postJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover", ['lines' => [['leave_type_id' => $this->cp, 'amount_hundredths' => 100]], 'reason' => 'encore'])
            ->assertStatus(422);
        $this->assertSame(1, $this->ledger());
        $this->me()->getJson('/api/workforce/me')->assertOk()->assertJsonPath('leave_rights_pending', null);
    }

    public function test_nothing_to_take_over_is_an_explicit_decision_without_credit(): void
    {
        $this->hr()->postJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover", ['lines' => [], 'reason' => 'Soldé par l\'ancien employeur'])
            ->assertCreated()->assertJsonPath('decision', 'nothing');
        $this->assertSame(0, $this->ledger());
        $this->assertSame('nothing', EmploymentContract::where('employee_id', $this->ana->id)->where('is_current', true)->sole()->metadata['leave_rights_takeover']['decision']);
        // a reason always
        $bob = $this->presenceEmployee('Bob');
        $this->hr()->postJson("/api/workforce/employees/{$bob->id}/leave-rights-takeover", ['lines' => []])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_only_the_months_no_run_could_see_and_not_yet_credited(): void
    {
        // a contract recorded BEFORE it started is the monthly run's business, never a take-over
        Carbon::setTestNow('2025-12-20 10:00:00');
        $early = $this->presenceEmployee('Eve');
        Carbon::setTestNow('2026-11-15 10:00:00');
        $this->hr()->getJson("/api/workforce/employees/{$early->id}/leave-rights-takeover")->assertOk()->assertJsonPath('pending', null);

        // a month credited meanwhile (a manual run) is no longer to take over
        $this->artisan('leave:accrue', ['--company' => $this->co->id, '--period' => '2026-10'])->assertSuccessful();
        $this->hr()->getJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover")->assertOk()
            ->assertJsonPath('pending.to', '2026-09')->assertJsonCount(9, 'pending.months');
    }

    public function test_only_hr_decides_and_only_in_its_company(): void
    {
        $this->me()->getJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover")->assertForbidden();
        $this->me()->postJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover", ['lines' => [['leave_type_id' => $this->cp, 'amount_hundredths' => 2500]], 'reason' => 'moi-même'])->assertForbidden();
        $this->assertSame(0, $this->ledger());

        $other = $this->co;
        $this->presenceCompany(); // a second company (leave module on) : its HR never reaches Ana
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        $this->activateCompanyModules($this->co);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => (string) $this->co->id])
            ->getJson("/api/workforce/employees/{$this->ana->id}/leave-rights-takeover")->assertNotFound();
        $this->co = $other;
    }

    public function test_the_person_without_contract_is_answered_in_her_words(): void
    {
        EmploymentContract::where('employee_id', $this->ana->id)->update(['status' => EmploymentContract::STATUS_TERMINATED, 'is_current' => false, 'end_date' => '2026-10-31']);
        $r = $this->me()->postJson('/api/workforce/me/leaves', ['leave_type_id' => $this->cp, 'date_from' => '2026-12-01', 'date_to' => '2026-12-01', 'days_count_hundredths' => 100])
            ->assertStatus(422);
        $this->assertSame(__('leave.self_no_active_contract'), $r->json('message'));
        // and nothing is shown « being acquired » for her : no contract, no projected right
        $this->assertSame([], array_filter(array_column($this->me()->getJson('/api/workforce/me')->json('leave_balances'), 'being_acquired')));
        $this->me()->postJson('/api/workforce/me/leaves/deduction-preview', ['date_from' => '2026-12-01', 'date_to' => '2026-12-01'])
            ->assertStatus(422)->assertJsonPath('message', __('leave.self_no_active_contract'));
    }

    /**
     * LEAVE-LOCK-ORDER-01 — the decision follows WorkforceLockOrder (employee → … → contract) : the ledger insert takes a
     * shared foreign-key lock on the employee row, so the employee must be locked BEFORE the contract — otherwise a decision
     * concurrent with an exit (employee locked, then its contracts) deadlocks (MySQL 1213, reproduced on a clone).
     * The trace records, in execution order : E (locking read / update of the employee), C (locking read / update of a
     * contract), L (ledger insert). Works on SQLite (lock marked in a SQL comment) and MySQL / MariaDB (native FOR UPDATE).
     */
    public function test_the_decision_locks_the_employee_before_the_contract(): void
    {
        $conn = \Illuminate\Support\Facades\DB::connection();
        $grammar = $conn->getQueryGrammar();
        if ($conn->getDriverName() === 'sqlite') {
            $conn->setQueryGrammar(new class($conn) extends \Illuminate\Database\Query\Grammars\SQLiteGrammar
            {
                protected function compileLock(\Illuminate\Database\Query\Builder $query, $value)
                {
                    return $value === true ? '/* FOR UPDATE */' : '';
                }
            });
        }
        $trace = [];
        $on = true;
        $conn->listen(function ($q) use (&$trace, &$on) {
            if (! $on) {
                return;
            }
            $sql = trim($q->sql);
            $locking = (bool) preg_match('/(\/\* FOR UPDATE \*\/|\bfor update)\s*$/i', $sql);
            if (($locking && preg_match('/^select\s.*?\sfrom\s+["`]workforce_employees["`]/is', $sql)) || preg_match('/^update\s+["`]workforce_employees["`]/i', $sql)) {
                $trace[] = 'E';
            } elseif (($locking && preg_match('/^select\s.*?\sfrom\s+["`]workforce_employment_contracts["`]/is', $sql)) || preg_match('/^update\s+["`]workforce_employment_contracts["`]/i', $sql)) {
                $trace[] = 'C';
            } elseif (preg_match('/^insert\s+into\s+["`]workforce_leave_ledger_entries["`]/i', $sql)) {
                $trace[] = 'L';
            }
        });
        try {
            $out = \App\Modules\Workforce\Leave\LeaveRightsTakeOver::decide($this->ana->fresh(), [$this->cp => 1850], 'Relevé employeur précédent', (int) $this->owner->id);
        } finally {
            $on = false;
            $conn->setQueryGrammar($grammar);
        }

        $this->assertSame('credited', $out['decision']);
        $t = implode(',', $trace);
        $e = array_search('E', $trace, true);
        $c = array_search('C', $trace, true);
        $l = array_search('L', $trace, true);
        $this->assertNotFalse($e, "the employee row is locked — trace {$t}");
        $this->assertNotFalse($c, "the contract row is locked — trace {$t}");
        $this->assertNotFalse($l, "the ledger is written — trace {$t}");
        $this->assertLessThan($c, $e, "employee before contract (WorkforceLockOrder) — trace {$t}");
        $this->assertLessThan($l, $e, "employee before the ledger insert (FK shared lock) — trace {$t}");
    }
}
