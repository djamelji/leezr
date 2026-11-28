<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Leave\PaidLeaveAcquisitionClosing;
use App\Modules\Workforce\Leave\PaidLeaveRules;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-926.1 — the leave engine hardened before lot 4 : the COMPANY's opening days (never a part-timer's own days) give the
 * ouvrés equivalence ; five weeks are acquired and debited the same way full or part time, in both bases ; the internal
 * precision never drifts (25 ouvrés a year = 25.00) ; the legal rounding up to a whole day happens once, at the closing of
 * the acquisition period, by an explicit entry. Historical balances untouched. Validation = a TEST reviewer.
 */
class Adr9261LeaveHardeningTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private const MONTHS = ['2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        $role = PlatformRole::create(['key' => 'jurist9261', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $j = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j9261@test.com', 'password' => 'P@ssw0rd!Strong']);
        $j->roles()->attach($role->id);
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->whereIn('rule_key', ['annual_leave_days', 'leave_reference_period', 'leave_accrual_suspension', 'leave_rounding'])->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($j, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu sur le texte officiel (test)']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function type(string $basis): LeaveType
    {
        return LeaveType::create(['company_id' => $this->co->id, 'code' => 'cp_'.$basis.uniqid(), 'name' => 'CP '.$basis, 'category' => 'paid_leave', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
            'annual_entitlement_hundredths' => 2500, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true, 'counting_unit' => 'days', 'market_key' => 'FR',
            'metadata' => ['paid_leave' => ['basis' => $basis, 'entitlement' => 'inherited']]]);
    }

    private function person(string $name, float $weekly = 35.0, string $hire = '2025-01-01'): Employee
    {
        $e = $this->presenceEmployee($name, null, false);
        $e->forceFill(['hire_date' => $hire])->save();
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: $hire, weeklyHours: $weekly,
            terms: $weekly < 35 ? ['time_basis' => 'part_time'] : []));

        return $e->fresh();
    }

    private function accrueYear(Employee $e): void
    {
        foreach (self::MONTHS as $m) {
            app(AccrueLeaveUseCase::class)->executeForEmployee($this->co->id, $e->id, $m);
        }
    }

    public function test_the_equivalence_uses_the_company_opening_days_never_a_part_timer_own_days(): void
    {
        $part = $this->person('Partiel', 21.0);
        foreach (['2026-11-16', '2026-11-17', '2026-11-18'] as $d) { // the part-timer works 3 days
            $this->presenceShift($part, $d, '09:00', '16:00');
        }
        $this->assertSame(5, PaidLeaveRules::workDays($this->co, $part->currentContract), 'the company works 5 days : 3 individual days never count');
        $this->assertEqualsWithDelta(25.0, PaidLeaveRules::toBasis(30, 'ouvrables', 'ouvres', PaidLeaveRules::workDays($this->co, $part->currentContract)), 0.001);
        CompanyPolicy::create(['company_id' => $this->co->id, 'domain' => WorkforceRuleResolver::DOMAIN, 'policy_key' => 'work_days_per_week', 'value' => 6, 'source' => 'admin_manual', 'effective_from' => '2020-01-01']);
        $this->assertSame(6, PaidLeaveRules::workDays($this->co->fresh(), $part->currentContract));
        $this->assertEqualsWithDelta(30.0, PaidLeaveRules::toBasis(30, 'ouvrables', 'ouvres', 6), 0.001, 'open 6 days : ouvrés = ouvrables');
    }

    public function test_five_weeks_are_acquired_and_debited_the_same_way_full_or_part_time_in_both_bases(): void
    {
        foreach (['ouvrables' => 3000, 'ouvres' => 2500] as $basis => $year) {
            $type = $this->type($basis);
            foreach (['full' => 35.0, 'part' => 21.0] as $kind => $weekly) {
                $e = $this->person("$kind-$basis", $weekly);
                $this->accrueYear($e);
                $this->assertSame($year, LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'], "$basis $kind : 5 weeks acquired, no drift");
                if ($kind === 'part') { // works Monday → Wednesday
                    foreach (['2027-01-04', '2027-01-05', '2027-01-06'] as $d) {
                        $this->presenceShift($e, $d, '09:00', '16:00');
                    }
                }
                // five consecutive weeks : Monday 4 January → Friday 5 February 2027, back on Monday 8
                $req = app(RequestLeaveUseCase::class)->execute(employee: $e, leaveTypeId: $type->id, dateFrom: '2027-01-04', dateTo: '2027-02-05', daysCountHundredths: 1);
                $this->assertSame($year, $req->days_count_hundredths, "$basis $kind : 5 weeks debited exactly");
                app(ApproveLeaveRequestUseCase::class)->execute($req->fresh(), $this->owner->id);
                $this->assertSame(0, LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'], "$basis $kind : five weeks taken, nothing left, nothing lost");
            }
        }
    }

    public function test_the_legal_rounding_happens_once_at_the_closing_and_never_rewrites_history(): void
    {
        $type = $this->type('ouvres');
        $legacy = LeaveType::create(['company_id' => $this->co->id, 'code' => 'cp_legacy', 'name' => 'CP historique', 'category' => 'paid_leave', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
            'annual_entitlement_hundredths' => 2500, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true]);
        $e = $this->person('Arrondi', 35.0, '2025-06-16'); // entered mid-June : 15/30 of June
        $this->accrueYear($e);
        $acquired = LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'];
        $this->assertSame((int) round(2500 * 11 / 12 + 2500 / 12 * 15 / 30), $acquired, 'exact cumulative precision (no per-month rounding drift)');
        $history = LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $e->id)->orderBy('id')->get(['id', 'credit', 'debit'])->toArray();

        $closing = app(PaidLeaveAcquisitionClosing::class);
        $preview = $closing->close($this->co, '2025-06-01', false);
        $row = collect($preview['rows'])->firstWhere('type', $type->code);
        $this->assertSame([$acquired, (int) ceil($acquired / 100) * 100], [$row['acquired'], $row['rounded']]);
        $this->assertNull(collect($preview['rows'])->firstWhere('type', 'cp_legacy'), 'a legacy type is never rounded by this closing');
        $closing->close($this->co, '2025-06-01', true);
        $closing->close($this->co, '2025-06-01', true); // replayed : idempotent
        $this->assertSame((int) ceil($acquired / 100) * 100, LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'], 'rounded up to a whole day (L3141-7)');
        $this->assertSame(1, LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $e->id)->where('entry_type', LeaveLedgerEntry::TYPE_ADJUSTMENT)->count(), 'one explicit entry');
        $this->assertSame($history, LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $e->id)->where('entry_type', '!=', LeaveLedgerEntry::TYPE_ADJUSTMENT)->orderBy('id')->get(['id', 'credit', 'debit'])->toArray(), 'history untouched');
        $this->assertSame(0, LeaveLedger::computeBalance($this->co->id, $e->id, $legacy->id)['available'] % 1, 'legacy balance untouched');

        // a period not over, or rules not validated : preview only, applying refused
        $this->expectException(\DomainException::class);
        $closing->close($this->co, '2026-06-01', true);
    }
}
