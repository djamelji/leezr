<?php

namespace Tests\Feature;

use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Modules\Workforce\Leave\LeavePeriodClosingService;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C5 (ADR-909) — the leave engine : acquisition per month (entry / exit inside the month, suspensions ONLY with a
 * validated rule), balances acquired / pending / taken / available, period closing with the Company's carry-over cap,
 * expiry of unused carried amounts, advance carried as a debt, pending requests blocking, replay without double entry.
 * Entitlements and caps are TEST FIXTURE values (a Company configuration), never legal ones.
 */
class WfLeaveEngineC5Test extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cp(array $extra = []): LeaveType
    {
        return LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 2400,
            'is_paid' => true, 'enabled' => true] + $extra);
    }

    private function bal($e, $t, ?int $y = null): array
    {
        return LeaveLedger::computeBalance($this->co->id, $e->id, $t->id, $y);
    }

    private function acc($e, $t, string $p): int
    {
        return (int) LeaveLedgerEntry::where('employee_id', $e->id)->where('leave_type_id', $t->id)->where('entry_type', 'accrual')->where('period_key', $p)->sum('credit');
    }

    public function test_acquisition_entry_exit_and_suspension_only_with_a_validated_rule(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-05-20 12:00:00'); // people created in May
        $t = $this->cp();
        $full = $this->presenceEmployee('Plein');
        $new = $this->presenceEmployee('Entree');
        $new->update(['hire_date' => '2026-06-16']); // 15 of 30 days
        $sick = $this->presenceEmployee('Arret');
        $mal = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'MAL', 'name' => 'Maladie', 'accrual_mode' => 'none', 'enabled' => true, 'category' => 'sickness']);
        LeaveRequest::create(['company_id' => $this->co->id, 'employee_id' => $sick->id, 'leave_type_id' => $mal->id, 'date_from' => '2026-06-01', 'date_to' => '2026-06-10', 'status' => 'approved', 'days_count_hundredths' => 0]);
        Carbon::setTestNow('2026-07-01 02:00:00'); // ADR-910 R5 : June is credited once over (the monthly run of the 1st)

        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-06');
        $this->assertSame([200, 100, 200], [$this->acc($full, $t, '2026-06'), $this->acc($new, $t, '2026-06'), $this->acc($sick, $t, '2026-06')], 'no validated suspension rule : nothing deducted');
        $this->assertStringContainsString('not_evaluated', LeaveLedgerEntry::where('employee_id', $sick->id)->where('period_key', '2026-06')->value('description'));

        // a validated rule (fixture) : sickness suspends acquisition — 10 of 30 days
        $v = ['categories' => ['sickness']];
        \App\Core\Markets\MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'leave_accrual_suspension', 'value' => $v,
            'effective_from' => '2020-01-01', 'source' => 'test', 'reference' => 'fixture', 'review_status' => 'validated', 'reviewed_value' => $v]);
        LeaveRequest::create(['company_id' => $this->co->id, 'employee_id' => $sick->id, 'leave_type_id' => $mal->id, 'date_from' => '2026-07-01', 'date_to' => '2026-07-31', 'start_time' => '10:00', 'end_time' => '10:15', 'status' => 'approved', 'days_count_hundredths' => 0]);
        LeaveRequest::create(['company_id' => $this->co->id, 'employee_id' => $sick->id, 'leave_type_id' => $mal->id, 'date_from' => '2026-07-21', 'date_to' => '2026-07-30', 'status' => 'approved', 'days_count_hundredths' => 0]);
        // exit inside the month : contract ended on the 15th
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $full->id)->update(['status' => 'terminated', 'end_date' => '2026-07-15']);
        Carbon::setTestNow('2026-08-01 02:00:00');
        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-07');
        $this->assertSame((int) round(200 * 15 / 31), $this->acc($full, $t, '2026-07'), 'exit : covered days only');
        $this->assertSame((int) round(200 * 21 / 31), $this->acc($sick, $t, '2026-07'), '10 suspended days ; a 15-minute absence suspends nothing');
        // replay : no double credit
        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-07');
        $this->assertSame((int) round(200 * 21 / 31), $this->acc($sick, $t, '2026-07'));
    }

    /** ADR-959.5 — acquisition follows the active contract : an unfinalised hire and a person on leave acquire, once. */
    public function test_an_unfinalised_hire_and_a_person_on_leave_acquire_their_days_once(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-05-20 12:00:00');
        $t = $this->cp();
        $hire = $this->presenceEmployee('Embauche');
        $hire->update(['hire_date' => '2026-06-16', 'status' => 'inactive']); // contract active, hiring file not finalised
        $away = $this->presenceEmployee('EnConge');
        $away->update(['status' => 'on_leave']);
        $gone = $this->presenceEmployee('Brouillon');
        $gone->update(['status' => 'inactive']);
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $gone->id)->update(['status' => 'draft']);
        Carbon::setTestNow('2026-07-01 02:00:00');

        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-06');
        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-06'); // replay
        $this->assertSame(100, $this->acc($hire, $t, '2026-06'), 'entry on the 16th : 15 of 30 days, credited once');
        $this->assertSame(200, $this->acc($away, $t, '2026-06'));
        $this->assertSame(0, $this->acc($gone, $t, '2026-06'), 'a draft contract acquires nothing');
    }

    /** ADR-959.6 — a non-statutory type of the reference list acquires nothing until the Company configures it, then from that month. */
    public function test_a_non_statutory_type_acquires_only_once_configured_from_its_month(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-05-20 12:00:00');
        \Database\Seeders\LeaveTypeSeeder::seedForCompany($this->co->id, 'FR');
        $cp = LeaveType::query()->where('company_id', $this->co->id)->where('code', 'annual_leave')->first();
        $rtt = LeaveType::query()->where('company_id', $this->co->id)->where('code', 'rtt')->first();
        $this->assertSame('statutory', $cp->metadata['legal_basis']);
        $this->assertArrayNotHasKey('acquisition', $cp->metadata);
        $this->assertSame('to_configure', \App\Modules\Workforce\Absences\AbsencePolicyReview::state($rtt)['acquisition']['status']);
        $e = $this->presenceEmployee('Rtt');
        Carbon::setTestNow('2026-07-01 02:00:00');
        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-06');
        $this->assertGreaterThan(0, $this->acc($e, $cp, '2026-06'), 'statutory paid leave acquires without any confirmation');
        $this->assertSame(0, $this->acc($e, $rtt, '2026-06'), 'RTT : nothing invented');

        $this->assertSame(0, (int) $rtt->annual_entitlement_hundredths, 'M-D.1 : no figure proposed');
        // the Company confirms RTT in July with its agreement's figure (fictitious 12 days) : acquisition from July,
        // June never credited afterwards
        $rtt->forceFill(['annual_entitlement_hundredths' => 1200])->save();
        \App\Modules\Workforce\Absences\AbsencePolicyReview::confirm($rtt, 1);
        $this->assertSame(['configured', '2026-07'], [$rtt->fresh()->metadata['acquisition']['status'], $rtt->fresh()->metadata['acquisition']['from']]);
        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-06');
        $this->assertSame(0, $this->acc($e, $rtt->fresh(), '2026-06'));
        Carbon::setTestNow('2026-08-01 02:00:00');
        app(AccrueLeaveUseCase::class)->execute($this->co->id, '2026-07');
        $this->assertSame(100, $this->acc($e, $rtt, '2026-07'));

        // ADR-959.7 — another type stated applicable since March, confirmed in August : March..July credited once, nothing else touched
        $other = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'ACC', 'name' => 'Accord', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1200,
            'enabled' => true, 'metadata' => ['legal_basis' => 'collective_agreement', 'acquisition' => ['status' => 'to_configure']]]);
        $cpBefore = LeaveLedgerEntry::where('leave_type_id', $cp->id)->count();
        \App\Modules\Workforce\Absences\AbsencePolicyReview::confirm($other, 1, '2026-03');
        $uc = app(AccrueLeaveUseCase::class);
        $uc->catchUpType($other->fresh());
        $uc->catchUpType($other->fresh()); // replay
        $this->assertSame([100, 100, 100, 100, 100, 0], array_map(fn ($p) => $this->acc($e, $other, $p), ['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08']));
        $this->assertSame(0, $this->acc($e, $other, '2026-02'));
        $this->assertSame($cpBefore, LeaveLedgerEntry::where('leave_type_id', $cp->id)->count(), 'the catch-up touches only that type');
        \App\Modules\Workforce\Absences\AbsencePolicyReview::confirm($o2 = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'FUT', 'name' => 'Futur', 'accrual_mode' => 'monthly',
            'annual_entitlement_hundredths' => 1200, 'enabled' => true, 'metadata' => ['acquisition' => ['status' => 'to_configure']]]), 1, '2027-01');
        $this->assertSame('2026-08', $o2->fresh()->metadata['acquisition']['from'], 'never after today');

        // re-activating the module never rewrites the decision
        \Database\Seeders\LeaveTypeSeeder::seedForCompany($this->co->id, 'FR');
        $this->assertSame('configured', $rtt->fresh()->metadata['acquisition']['status']);
    }

    public function test_closing_carry_over_cap_expiry_debt_and_pending_block(): void
    {
        $this->presenceCompany();
        [$a, $b, $c] = [$this->presenceEmployee('A'), $this->presenceEmployee('B'), $this->presenceEmployee('C')]; // before any accruing type exists
        Carbon::setTestNow('2027-01-05 09:00:00');
        $t = $this->cp(['carry_over_hundredths' => 500, 'carry_over_deadline_month' => 3]);
        $none = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'RTT', 'name' => 'RTT', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1200, 'enabled' => true]);
        $credit = fn ($e, $tt, $n, $k) => LeaveLedger::credit(companyId: $this->co->id, employeeId: $e->id, leaveTypeId: $tt->id, amount: $n, entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026-06', correlationId: 'c', idempotencyKey: $k);
        $credit($a, $t, 1200, 'a'); // 12 days left → 5 carried, 7 expire
        $credit($a, $none, 300, 'n'); // no cap configured : never closed
        $credit($b, $t, 200, 'b');
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $b->id, leaveTypeId: $t->id, amount: 500, entryType: LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2026-08', correlationId: 'c', idempotencyKey: 'bd'); // advance : -3
        $credit($c, $t, 800, 'c');
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $c->id, leaveTypeId: $t->id, amount: 100, entryType: LeaveLedgerEntry::TYPE_RESERVATION, periodKey: '2026-12', correlationId: 'c', idempotencyKey: 'cr'); // pending

        $svc = app(LeavePeriodClosingService::class);
        $sim = $svc->close($this->co->id, 2026, false);
        $this->assertSame(0, LeaveLedgerEntry::where('idempotency_key', 'LIKE', 'close:%')->count(), 'simulation writes nothing');
        $this->assertSame(['RTT'], $sim['skipped_types']);
        $this->assertSame([['employee_id' => $c->id, 'type' => 'CP', 'type_name' => $t->name, 'reason' => 'pending_requests', 'reserved' => 100]], $sim['blocked']); // ADR-910 R7 : the label beside the code

        // B : without VALIDATED rules (reference period, carry-over / expiry) the closing is a preview only — applying is refused
        $this->assertSame(['reference_period_unknown', 'carry_over_rule_unknown'], $sim['gate']['reasons']);
        try {
            $svc->close($this->co->id, 2026, true);
            $this->fail('closed without validated rules');
        } catch (\DomainException) {
        }
        $this->assertSame(0, LeaveLedgerEntry::where('idempotency_key', 'LIKE', 'close:%')->count(), 'refused : nothing removed');
        $rule = fn ($k, $v) => \App\Core\Markets\MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $k, 'value' => $v,
            'effective_from' => '2020-01-01', 'source' => 'test', 'reference' => 'fixture', 'review_status' => 'validated', 'reviewed_value' => $v]);
        $rule('leave_reference_period', ['start_month' => 6, 'start_day' => 1]); // TEST FIXTURE values
        $this->assertSame(['reference_period_not_calendar_year', 'carry_over_rule_unknown'], $svc->close($this->co->id, 2026, false)['gate']['reasons'], 'a non calendar period is never closed by calendar keys');
        \App\Core\Markets\MarketRuleSet::where('rule_key', 'leave_reference_period')->delete();
        $rule('leave_reference_period', ['start_month' => 1, 'start_day' => 1]);
        $rule('leave_carry_over', ['allowed' => true, 'expiry_requires_information' => false]);
        $this->assertSame('applicable', $svc->close($this->co->id, 2026, false)['gate']['status']);
        $svc->close($this->co->id, 2026, true);
        $svc->close($this->co->id, 2026, true); // replay
        $this->assertSame([0, 500], [$this->bal($a, $t, 2026)['available'], $this->bal($a, $t, 2027)['available']], '5 carried, 7 expired');
        $this->assertSame(500, $this->bal($a, $t)['available']);
        $this->assertSame(300, $this->bal($a, $none)['available'], 'a type without cap keeps its balance');
        $this->assertSame([0, -300], [$this->bal($b, $t, 2026)['available'], $this->bal($b, $t, 2027)['available']], 'the advance is carried as a debt');
        $this->assertSame(700, $this->bal($c, $t)['available'], 'blocked : untouched');

        // carried amount partly used before the deadline month (March), the rest expires once March is over
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $a->id, leaveTypeId: $t->id, amount: 200, entryType: LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2027-02', correlationId: 'c', idempotencyKey: 'ad');
        $this->assertSame([], array_filter($svc->expireCarried($this->co->id, 2027, true), fn ($r) => $r['expired'] > 0), 'before the deadline nothing expires');
        Carbon::setTestNow('2027-04-02 09:00:00');
        $svc->expireCarried($this->co->id, 2027, true);
        $svc->expireCarried($this->co->id, 2027, true);
        $this->assertSame(0, $this->bal($a, $t, 2027)['available'], '5 carried − 2 used → 3 expired');
    }
}
