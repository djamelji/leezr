<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Exports\TimeExportService;
use App\Modules\Workforce\Leave\PaidLeaveRules;
use App\Modules\Workforce\Leave\PaidLeaveSetupService;
use App\Modules\Workforce\Services\LeaveDeductionCalculator;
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
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-926 (lot 3 of audit 923) — paid leave in one vocabulary (« ouvrables » / « ouvrés »), no right lost : the rule read
 * from its source in its unit, the equivalence by the organisation, the legal counting (up to the return, part time
 * included), acquisition by the rule (absences reduced or suspended by the validated rule), the explicit and traced
 * conversion of balances, a legacy type unchanged, the chain acquisition → request → approval → debit → balance → export.
 * Validation = a TEST reviewer (never a real legal opinion).
 */
class Adr926PaidLeaveTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private PlatformUser $jurist;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
        $role = PlatformRole::create(['key' => 'jurist926', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $this->jurist = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j926@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->jurist->roles()->attach($role->id);
        DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => '2026-11-11', 'name' => 'Armistice', 'scope' => 'national', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        \App\Core\Markets\PublicHolidays::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** feed the official code and let the test reviewer validate the leave rules */
    private function law(): void
    {
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->whereIn('rule_key', ['annual_leave_days', 'leave_accrual_suspension', 'leave_reference_period'])->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu sur le texte officiel (test)']);
        }
    }

    private function paidLeaveType(?array $setup = null, int $annual = 2500): LeaveType
    {
        return LeaveType::create(['company_id' => $this->co->id, 'code' => 'cp_'.uniqid(), 'name' => 'Congés payés', 'category' => 'paid_leave', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
            'annual_entitlement_hundredths' => $annual, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true, 'counting_unit' => 'days', 'market_key' => 'FR',
            'metadata' => $setup ? ['paid_leave' => $setup] : null]);
    }

    private function partTimer(string $name): Employee
    {
        $e = $this->presenceEmployee($name, null, false);
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 24.0,
            terms: ['time_basis' => 'part_time']));

        return $e->fresh();
    }

    public function test_one_vocabulary_and_the_equivalence_by_the_organisation(): void
    {
        $this->assertSame(['basis' => 'ouvres', 'annual_days' => 25.0, 'days_per_month' => 2.0833], PaidLeaveRules::normalise(['amount' => 25, 'basis' => 'working_days', 'unit' => 'days'], 'market'), 'former Market wording');
        $this->assertSame('ouvrables', PaidLeaveRules::normalise(['days_per_month' => 2.5, 'max_days' => 30, 'unit' => 'working_days'], 'convention')['basis'], 'extracted from « jours ouvrables »');
        $this->assertNull(PaidLeaveRules::normalise(['amount' => 25], 'market'), 'an unknown unit is never guessed');
        $this->assertEqualsWithDelta(25.0, PaidLeaveRules::toBasis(30, 'ouvrables', 'ouvres', 5), 0.001);
        $this->assertEqualsWithDelta(20.0, PaidLeaveRules::toBasis(30, 'ouvrables', 'ouvres', 4), 0.001);
        $this->assertEqualsWithDelta(30.0, PaidLeaveRules::toBasis(25, 'ouvres', 'ouvrables', 5), 0.001);

        $this->assertFalse(PaidLeaveRules::rule($this->co, null, '2026-11-30')['usable'], 'nothing validated : no rule used');
        $this->law();
        $r = PaidLeaveRules::rule($this->co, null, '2026-11-30');
        $this->assertSame(['ouvrables', 30.0, 'market'], [$r['basis'], $r['annual_days'], $r['layer']]);
    }

    public function test_the_legal_counting_up_to_the_return_for_full_and_part_time(): void
    {
        $calc = app(LeaveDeductionCalculator::class);
        $full = $this->presenceEmployee('Plein')->currentContract;
        $o = $this->paidLeaveType(['basis' => 'ouvrables', 'entitlement' => 'inherited']);
        $w = $this->paidLeaveType(['basis' => 'ouvres', 'entitlement' => 'inherited']);
        $legacy = $this->paidLeaveType();
        // Monday 16 → Friday 20 November, back on Monday 23 : the Saturday counts in « ouvrables »
        $this->assertSame(600, $calc->suggest($full, '2026-11-16', '2026-11-20', null, null, $o)['days_count_hundredths']);
        $this->assertSame(500, $calc->suggest($full, '2026-11-16', '2026-11-20', null, null, $w)['days_count_hundredths']);
        $this->assertSame(['to_validate', 500], [$calc->suggest($full, '2026-11-16', '2026-11-20', null, null, $legacy)['basis']['counting_mode'], $calc->suggest($full, '2026-11-16', '2026-11-20', null, null, $legacy)['days_count_hundredths']], 'legacy : unchanged');
        // a public holiday off (11 November) is not counted
        $this->assertSame([500, 400], [$calc->suggest($full, '2026-11-09', '2026-11-13', null, null, $o)['days_count_hundredths'], $calc->suggest($full, '2026-11-09', '2026-11-13', null, null, $w)['days_count_hundredths']]);
        // Thursday → Friday : Thursday, Friday, Saturday
        $this->assertSame(300, $calc->suggest($full, '2026-11-19', '2026-11-20', null, null, $o)['days_count_hundredths']);

        // part time, working Monday → Wednesday : a full week of leave counts like a full-timer's (same right acquired)
        $p = $this->partTimer('Partiel');
        foreach (['2026-11-16', '2026-11-17', '2026-11-18'] as $d) {
            $this->presenceShift($p, $d, '09:00', '17:00');
        }
        $this->assertSame(600, $calc->suggest($p->currentContract, '2026-11-16', '2026-11-20', null, null, $o)['days_count_hundredths']);
        $this->assertSame(500, $calc->suggest($p->currentContract, '2026-11-16', '2026-11-20', null, null, $w)['days_count_hundredths']);
    }

    public function test_acquisition_by_the_rule_with_part_time_and_absences(): void
    {
        $this->law();
        $type = $this->paidLeaveType(['basis' => 'ouvrables', 'entitlement' => 'inherited']);
        $legacy = LeaveType::create(['company_id' => $this->co->id, 'code' => 'rtt', 'name' => 'RTT', 'category' => 'authorized', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY,
            'annual_entitlement_hundredths' => 1200, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true, 'market_key' => 'FR']);
        $sickType = LeaveType::create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'category' => 'sickness', 'accrual_mode' => 'none', 'annual_entitlement_hundredths' => 0, 'requires_approval' => false, 'is_paid' => false, 'enabled' => true]);
        $unpaidType = LeaveType::create(['company_id' => $this->co->id, 'code' => 'unpaid', 'name' => 'Sans solde', 'category' => 'personal', 'accrual_mode' => 'none', 'annual_entitlement_hundredths' => 0, 'requires_approval' => true, 'is_paid' => false, 'enabled' => true]);
        $full = $this->presenceEmployee('Plein');
        $part = $this->partTimer('Partiel');
        $sick = $this->presenceEmployee('Malade');
        $unpaid = $this->presenceEmployee('SansSolde');
        LeaveRequest::create(['company_id' => $this->co->id, 'employee_id' => $sick->id, 'leave_type_id' => $sickType->id, 'date_from' => '2026-09-01', 'date_to' => '2026-09-15', 'status' => 'approved', 'days_count_hundredths' => 1500]);
        LeaveRequest::create(['company_id' => $this->co->id, 'employee_id' => $unpaid->id, 'leave_type_id' => $unpaidType->id, 'date_from' => '2026-09-01', 'date_to' => '2026-09-10', 'status' => 'approved', 'days_count_hundredths' => 1000]);
        $uc = app(AccrueLeaveUseCase::class);
        foreach ([$full, $part, $sick, $unpaid] as $e) {
            $uc->executeForEmployee($this->co->id, $e->id, '2026-09');
        }
        $credit = fn (Employee $e, LeaveType $t) => (int) LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $e->id)->where('leave_type_id', $t->id)->where('period_key', '2026-09')->sum('credit');
        $this->assertSame(250, $credit($full, $type), '2.5 « ouvrables » a month');
        $this->assertSame(250, $credit($part, $type), 'part time acquires the same right');
        $this->assertSame(125 + 100, $credit($sick, $type), 'sickness : 15 normal days + 15 days at 2 ouvrables / month (L3141-5-1)');
        $this->assertSame((int) ceil(250 * 20 / 30), $credit($unpaid, $type), 'unpaid leave : proportional reduction only (L3141-6)');
        $this->assertSame(100, $credit($full, $legacy), 'a legacy type keeps its own figure (12 / 12)');
        $entry = LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $sick->id)->where('leave_type_id', $type->id)->first();
        $this->assertSame(['ouvrables', 'rule', 100], [$entry->metadata['paid_leave']['basis'], $entry->metadata['paid_leave']['origin'], $entry->metadata['paid_leave']['reduced_hundredths']]);

        // the 24-ouvrables cap of the reference period (from 1 June) : already 2350 reduced → only 50 more
        LeaveLedgerEntry::withoutCompanyScope()->where('id', $entry->id)->update(['metadata' => json_encode(['paid_leave' => ['reduced_hundredths' => 2350]]), 'period_key' => '2026-08']);
        LeaveRequest::create(['company_id' => $this->co->id, 'employee_id' => $sick->id, 'leave_type_id' => $sickType->id, 'date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'status' => 'approved', 'days_count_hundredths' => 3100]);
        $uc->executeForEmployee($this->co->id, $sick->id, '2026-10');
        $this->assertSame(50, (int) LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $sick->id)->where('leave_type_id', $type->id)->where('period_key', '2026-10')->sum('credit'));
    }

    public function test_a_validated_more_favourable_convention_applies_by_itself_and_an_own_figure_is_never_below_the_rule(): void
    {
        $this->law();
        $e = $this->presenceEmployee('Conv');
        $type = $this->paidLeaveType(['basis' => 'ouvrables', 'entitlement' => 'inherited']);
        $cc = ConventionCollective::create(['idcc' => '9201', 'short_name' => 'CC 9201', 'full_name' => 'CC 9201', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $r = ProvisionSubmission::submit($cc, ['domain' => 'workforce_leave', 'rule_type' => 'leave', 'rule_key' => 'annual_leave', 'value' => ['days_per_month' => 2.75, 'max_days' => 33, 'unit' => 'working_days'],
            'population' => null, 'effective_from' => '2026-10-01', 'reference' => 'FICTIF congés'], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        $uc = app(AccrueLeaveUseCase::class);
        $uc->executeForEmployee($this->co->id, $e->id, '2026-09');
        app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié (test)']);
        $uc->executeForEmployee($this->co->id, $e->id, '2026-10');
        $by = fn (string $p) => (int) LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $e->id)->where('leave_type_id', $type->id)->where('period_key', $p)->sum('credit');
        $this->assertSame([250, 275], [$by('2026-09'), $by('2026-10')], 'the validated convention applies from its date, by itself ; September unchanged');

        $own = $this->paidLeaveType(['basis' => 'ouvrables', 'entitlement' => 'own'], 2400);
        $uc->executeForEmployee($this->co->id, $e->id, '2026-11');
        $entry = LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $e->id)->where('leave_type_id', $own->id)->first();
        $this->assertSame([275, true], [(int) $entry->credit, $entry->metadata['paid_leave']['below_rule']], 'an own 24 days is below the rule (33) : the rule applies, said');
    }

    public function test_adopting_a_basis_converts_balances_explicitly_and_never_rewrites_history(): void
    {
        $this->law();
        $e = $this->presenceEmployee('Solde');
        $type = $this->paidLeaveType();
        foreach (['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $p) {
            app(AccrueLeaveUseCase::class)->executeForEmployee($this->co->id, $e->id, $p);
        }
        $before = LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'];
        $entries = LeaveLedgerEntry::withoutCompanyScope()->where('leave_type_id', $type->id)->orderBy('id')->get(['id', 'credit', 'debit', 'entry_type'])->toArray();
        $svc = app(PaidLeaveSetupService::class);
        $p = $svc->preview($this->co, $type, 'ouvrables', 'inherited');
        $this->assertTrue($p['conversion_needed']);
        $this->assertSame([$before, (int) ceil($before * 6 / 5)], [$p['balances'][0]['available'], $p['balances'][0]['converted']]);
        try {
            $svc->adopt($this->co, $type, 'ouvrables', 'inherited', false, $this->owner->id);
            $this->fail('a conversion must be confirmed');
        } catch (\DomainException) {
        }
        $this->assertNull(PaidLeaveRules::setup($type->fresh()), 'nothing changed');
        $r = $svc->adopt($this->co, $type, 'ouvrables', 'inherited', true, $this->owner->id);
        $this->assertSame(1, $r['balances_converted']);
        $this->assertSame((int) ceil($before * 6 / 5), LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'], 'same right, in « ouvrables »');
        $this->assertSame($entries, LeaveLedgerEntry::withoutCompanyScope()->where('leave_type_id', $type->id)->where('entry_type', '!=', LeaveLedgerEntry::TYPE_ADJUSTMENT)->orderBy('id')->get(['id', 'credit', 'debit', 'entry_type'])->toArray(), 'history untouched');
        $this->assertSame(1, LeaveLedgerEntry::withoutCompanyScope()->where('leave_type_id', $type->id)->where('entry_type', LeaveLedgerEntry::TYPE_ADJUSTMENT)->count(), 'one explicit, traced adjustment');

        // a current right MORE favourable than the rule (25 ouvrés in a 4-day company, where the rule gives 20) is never lowered
        \App\Core\Policies\CompanyPolicy::create(['company_id' => $this->co->id, 'domain' => \App\Core\Workforce\Services\WorkforceRuleResolver::DOMAIN, 'policy_key' => 'work_days_per_week', 'value' => 4, 'source' => 'admin_manual', 'effective_from' => '2020-01-01']);
        $four = $this->paidLeaveType(null, 2500);
        $this->assertTrue($svc->preview($this->co, $four, 'ouvres', 'inherited')['current_more_favourable']);
        try {
            $svc->adopt($this->co, $four, 'ouvres', 'inherited', true, $this->owner->id);
            $this->fail('a more favourable right is never lowered');
        } catch (\DomainException) {
        }
        $this->assertSame(2500, $svc->preview($this->co, $four, 'ouvres', 'own')['own_annual_hundredths'], 'kept as own : 25');

        // an own figure below the rule is refused
        $this->expectException(\DomainException::class);
        $svc->adopt($this->co, $this->paidLeaveType(null, 1500), 'ouvres', 'own', true, $this->owner->id);
    }

    public function test_acquisition_request_approval_debit_balance_export(): void
    {
        $this->law();
        $e = $this->presenceEmployee('Chaine');
        $type = $this->paidLeaveType(['basis' => 'ouvrables', 'entitlement' => 'inherited']);
        foreach (['2026-06', '2026-07', '2026-08', '2026-09', '2026-10'] as $p) {
            app(AccrueLeaveUseCase::class)->executeForEmployee($this->co->id, $e->id, $p);
        }
        $this->assertSame(1250, LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available']);
        // the form submitted 5 days : the server counts the legal 6 « ouvrables » (Saturday before the return)
        $req = app(RequestLeaveUseCase::class)->execute(employee: $e, leaveTypeId: $type->id, dateFrom: '2026-11-16', dateTo: '2026-11-20', daysCountHundredths: 500);
        $this->assertSame(600, $req->days_count_hundredths);
        $this->assertSame(['ouvrables', 600, 500, '2026-11-23'], [$req->metadata['paid_leave_counting']['basis'], $req->metadata['paid_leave_counting']['computed'], $req->metadata['paid_leave_counting']['submitted'], $req->metadata['paid_leave_counting']['return_day']]);
        app(ApproveLeaveRequestUseCase::class)->execute($req->fresh(), $this->owner->id);
        $this->assertSame(650, LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'], 'debited 6, balance 6.5');
        $rows = (new TimeExportService($this->co, ['from' => '2026-11-01', 'to' => '2026-11-30'], ['leave' => null]))->preview('leaves')['rows'];
        $row = collect($rows)->first(fn ($r) => $r['from'] === '2026-11-16');
        $this->assertSame('ouvrables', $row['days_basis'], 'the export says the unit of its days');
    }

    /** ADR-954.3 (P0) — inheriting a rule still in legal review would acquire nothing : refused, the current right keeps applying */
    public function test_a_rule_in_legal_review_cannot_be_inherited_and_the_current_right_keeps_accruing(): void
    {
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json')); // imported, NOT validated
        $e = $this->presenceEmployee('Attente');
        $type = $this->paidLeaveType(null, 2500); // the seeded shape : its own figure (legacy)
        $svc = app(PaidLeaveSetupService::class);
        $this->assertFalse($svc->preview($this->co, $type, 'ouvres', 'inherited')['rule']['usable']);
        try {
            $svc->adopt($this->co, $type, 'ouvres', 'inherited', true, $this->owner->id);
            $this->fail('inheriting a rule in review must be refused');
        } catch (\DomainException $ex) {
            $this->assertSame(__('leave.paid_leave_rule_not_validated'), $ex->getMessage());
        }
        $this->assertNull(PaidLeaveRules::setup($type->fresh()), 'nothing written');
        app(AccrueLeaveUseCase::class)->executeForEmployee($this->co->id, $e->id, '2026-11');
        $this->assertGreaterThan(0, LeaveLedger::computeBalance($this->co->id, $e->id, $type->id)['available'], 'the current right keeps accruing — never a silent zero');
    }
}
