<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentSituation;
use App\Core\Workforce\ExitSettlementItem;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\Services\LeaveLedger;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Workforce\Departures\DepartureService;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-942 (ADR-937 P2-B) — end-of-contract settlement. Reference cases are computed BY HAND from the article texts held in
 * tests/Fixtures/labour-code/fr-2026-12-06.json (R1234-2, R1234-4, L3141-24, L1243-8/10, L1234-5, L1237-13) ; the rules are
 * extracted by the existing law sync and VALIDATED HERE ONLY (test database) — nothing is computed from an unvalidated rule.
 */
class Adr942ExitSettlementTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private const SNAPSHOT = __DIR__.'/../Fixtures/labour-code/fr-2026-12-06.json';

    private Employee $e;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->presenceCompany();
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(self::SNAPSHOT));
        $this->e = $this->employee('Nora', '2014-05-01', 'cdi', 300000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** test-only legal review of the extracted versions (the value reviewed = the value extracted) */
    private function validateLaw(array $keys): void
    {
        foreach (MarketRuleSet::query()->where('market_key', 'FR')->whereIn('rule_key', $keys)->get() as $r) {
            $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value, 'legal_reviewed_at' => now()])->save();
        }
    }

    private function employee(string $first, string $hire, string $type, int $monthly, ?string $end = null): Employee
    {
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $first, 'last_name' => 'X', 'status' => 'active', 'hire_date' => $hire]);
        $c = app(CreateContractUseCase::class)->execute(employee: $e, contractType: $type, workModelKey: 'horaire', startDate: $hire, weeklyHours: 35.0, endDate: $end, baseSalaryCents: $monthly);
        app(ActivateContractUseCase::class)->execute($c);

        return $e->fresh();
    }

    private function api(string $method, string $uri, array $body = [], ?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->json($method, '/api/'.$uri, $body);
    }

    private function depart(Employee $e, array $d)
    {
        return $this->api('POST', "workforce/employees/{$e->id}/departure", $d + ['reason' => 'Recette ADR-942']);
    }

    private function input(Employee $e, string $key, mixed $value, string $reason = 'Bulletins antérieurs à Leezr')
    {
        return $this->api('POST', "workforce/employees/{$e->id}/exit-settlement/inputs", ['key' => $key, 'value' => $value, 'reason' => $reason]);
    }

    private function item(Employee $e, string $key, ?User $u = null): array
    {
        return collect($this->api('GET', "workforce/employees/{$e->id}/exit-settlement", [], $u)->assertOk()->json('settlement.items'))->firstWhere('key', $key);
    }

    public function test_without_validated_rules_nothing_is_computed_only_what_to_instruct(): void
    {
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2027-02-28', 'interview_at' => '2026-11-20', 'notified_at' => '2026-12-01'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', array_fill(0, 12, 300000))->assertOk();
        $d = $this->item($this->e, 'dismissal_indemnity');
        $this->assertSame(['not_computable', null], [$d['state'], $d['gross_cents']]);
        $this->assertContains('rule:dismissal_indemnity_legal', $d['missing']);
        $this->assertSame('to_review', $d['origin']['rule_status'], 'the law is extracted, not validated');
        $this->assertSame('not_computable', $this->item($this->e, 'paid_leave_indemnity')['state']);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/dismissal_indemnity/validate")->assertStatus(422);
    }

    public function test_legal_dismissal_indemnity_reference_case(): void
    {
        // R1234-4 : max(average of the 12 months, a third of the last 3) ; R1234-2 : 1/4 per year up to 10, 1/3 beyond
        // hire 2014-05-01, last day 2027-01-31 (notice worked) → seniority 12 years 9 months = 153 complete months
        // pay : 9 × 3 000 € then 3 × 3 300 € (most recent first below) → average 3 075 € ; third of last 3 = 3 300 € → 3 300 €
        // 3 300 × 1/4 × 120/12 + 3 300 × 1/3 × 33/12 = 8 250 + 3 025 = 11 275,00 €
        $this->validateLaw(['dismissal_indemnity_legal', 'dismissal_notice_min']);
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2027-01-31', 'interview_at' => '2026-11-20', 'notified_at' => '2026-11-30'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', [330000, 330000, 330000, 300000, 300000, 300000, 300000, 300000, 300000, 300000, 300000, 300000])->assertOk();
        $d = $this->item($this->e, 'dismissal_indemnity');
        $this->assertSame(153, $d['justification']['seniority_months']);
        $this->assertSame(['third_of_last_months', 330000, 307500], [$d['justification']['reference']['retained'], $d['justification']['reference']['third_cents'], $d['justification']['reference']['average_cents']]);
        $this->assertSame([1127500, 'computed', []], [$d['gross_cents'], $d['state'], $d['missing']]);
        $this->assertSame('Code du travail', substr((string) $d['origin']['reference'], 0, 15));
    }

    public function test_a_validated_conventional_indemnity_more_favourable_is_retained(): void
    {
        $this->validateLaw(['dismissal_indemnity_legal', 'dismissal_notice_min']);
        // TEST FIXTURE ONLY (not a real convention value) : 3/10 of a month per year from the first year
        $cc = ConventionCollective::create(['idcc' => '9942', 'name' => 'Test 942', 'short_name' => 'Test 942', 'full_name' => 'Convention de test ADR-942', 'is_active' => true]);
        ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'benefit', 'rule_key' => 'dismissal_indemnity_conventional',
            'value' => ['tiers' => [['from_years' => 0, 'to_years' => null, 'numerator' => 3, 'denominator' => 10]]], 'effective_from' => '2020-01-01', 'override_mode' => 'minimum',
            'source' => 'test', 'reference' => 'Fixture ADR-942', 'review_status' => 'validated', 'reviewed_value' => ['tiers' => [['from_years' => 0, 'to_years' => null, 'numerator' => 3, 'denominator' => 10]]]]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2027-01-31', 'interview_at' => '2026-11-20', 'notified_at' => '2026-11-30'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', [330000, 330000, 330000, 300000, 300000, 300000, 300000, 300000, 300000, 300000, 300000, 300000])->assertOk();
        $d = $this->item($this->e, 'dismissal_indemnity');
        // conventional : 3 300 × 3/10 × 153/12 = 12 622,50 € > legal 11 275,00 €
        $this->assertSame([1127500, 1262250, 'conventional'], [$d['justification']['legal_cents'], $d['justification']['conventional_cents'], $d['justification']['retained']]);
        $this->assertSame(1262250, $d['gross_cents']);
    }

    public function test_paid_leave_indemnity_compares_the_tenth_and_the_pay_maintained(): void
    {
        // L3141-24 : 36 000 € gross over the period, 25 days acquired, 10 untaken → 36 000 × 1/10 × 10/25 = 1 440 € ; maintained 1 500 € → 1 500 €
        $this->validateLaw(['paid_leave_indemnity']);
        $cp = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'annual_leave'], ['name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true]);
        LeaveLedger::credit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 2500, entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026', correlationId: 't942a');
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 1500, entryType: LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2026', correlationId: 't942b');
        $this->depart($this->e, ['end_kind' => 'other', 'termination_date' => '2026-12-31'])->assertOk();
        $this->input($this->e, 'leave_reference_gross', 3600000)->assertOk();
        $p = $this->item($this->e, 'paid_leave_indemnity');
        $this->assertSame([144000, 'to_check'], [$p['gross_cents'], $p['state']]);
        $this->assertContains('maintained_pay', $p['missing'], 'never retained without the comparison');
        $this->input($this->e, 'maintained_pay', 150000, 'Salaire maintenu sur 10 jours (planning)')->assertOk();
        $p = $this->item($this->e, 'paid_leave_indemnity');
        $this->assertSame([150000, 'computed', 'maintained_pay'], [$p['gross_cents'], $p['state'], $p['justification']['retained']]);
    }

    public function test_end_of_fixed_term_indemnity_and_its_exceptions(): void
    {
        // L1243-8 : 10 % of the total gross paid (12 000 €) → 1 200 € ; L1243-10 : refused CDI → not due
        $this->validateLaw(['end_of_fixed_term_indemnity']);
        $c = $this->employee('Cyril', '2026-07-01', 'cdd', 200000, '2026-12-31');
        $this->depart($c, ['end_kind' => 'end_of_fixed_term', 'termination_date' => '2026-12-31'])->assertOk();
        $this->assertSame(['to_check', ['fixed_term_exception']], [($i = $this->item($c, 'end_of_fixed_term_indemnity'))['state'], $i['missing']]);
        $this->input($c, 'fixed_term_exception', 'none', 'Aucune exception : pas de CDI proposé')->assertOk();
        $this->assertSame('not_computable', $this->item($c, 'end_of_fixed_term_indemnity')['state'], 'no pay history : never a guessed base');
        $this->input($c, 'total_gross_paid', 1200000)->assertOk();
        $this->assertSame([120000, 'computed'], [($i = $this->item($c, 'end_of_fixed_term_indemnity'))['gross_cents'], $i['state']]);
        $this->input($c, 'fixed_term_exception', 'refused_cdi', 'CDI équivalent proposé le 01/12 et refusé')->assertOk();
        $this->assertSame([0, 'not_due', 'refused_cdi'], [($i = $this->item($c, 'end_of_fixed_term_indemnity'))['gross_cents'], $i['state'], $i['justification']['reason']]);
    }

    public function test_notice_indemnity_when_the_employer_waives_the_notice(): void
    {
        // L1234-1 : ≥ 2 years → 2 months ; L1234-5 : notice not worked at the employer's request → pay until its end
        $this->validateLaw(['dismissal_notice_min', 'notice_indemnity', 'dismissal_indemnity_legal']);
        // notified 2026-11-30, ≥ 2 years → notice until 2027-01-30 ; last day 2026-12-30 → 31/12 → 30/01 = one whole month = 3 000 €
        $r = $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2026-12-30', 'interview_at' => '2026-11-20', 'notified_at' => '2026-11-30', 'notice_decision' => 'waived_by_employer'])->assertOk();
        $this->assertSame('2027-01-30', $r->json('departure.notice.required_end'));
        $n = $this->item($this->e, 'notice_indemnity');
        $this->assertSame([300000, 'computed', []], [$n['gross_cents'], $n['state'], $n['missing']]);
        // ADR-943 : the leave earned on that notice is its own item (the tenth rule is not validated here : not computable)
        $this->assertSame(['not_computable', ['rule:paid_leave_indemnity']], [($l = $this->item($this->e, 'notice_paid_leave'))['state'], $l['missing']]);
        // a partial month needs a pro rata method : not computable until a validated rule or the employer's stated method, never a guessed divisor
        $this->api('PUT', "workforce/employees/{$this->e->id}/departure", ['termination_date' => '2026-12-31'])->assertOk();
        $this->assertSame(['not_computable', ['proration_method']], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['missing']]);
        // ADR-943 : calendar days stated by the employer → 01/01 → 30/01 = 30 of 31 days : 3 000 × 30/31 = 2 903,23 €
        $this->input($this->e, 'proration_method', 'calendar_days', 'Méthode des jours calendaires appliquée par la société')->assertOk();
        $this->assertSame([290323, 'to_check'], [($n = $this->item($this->e, 'notice_indemnity'))['gross_cents'], $n['state']], 'ADR-944 : a method no rule sets → manual verification');
        $g = $this->employee('Gael', '2018-01-01', 'cdi', 250000);
        $this->depart($g, ['end_kind' => 'dismissal', 'termination_date' => '2026-12-12', 'interview_at' => '2026-11-20', 'notified_at' => '2026-12-01', 'notice_decision' => 'gross_misconduct'])->assertOk();
        $this->assertSame(['not_due', 'gross_misconduct'], [($i = $this->item($g, 'notice_indemnity'))['state'], $i['justification']['reason']]);
        $this->assertSame(['not_due', 0], [($i = $this->item($g, 'dismissal_indemnity'))['state'], $i['gross_cents']]);
    }

    public function test_a_mutual_termination_is_never_final_without_the_approval(): void
    {
        $this->validateLaw(['dismissal_indemnity_legal', 'conventional_break']);
        $this->depart($this->e, ['end_kind' => 'conventional_break', 'termination_date' => '2027-01-15', 'agreement_signed_at' => '2026-12-01', 'homologation_at' => '2027-01-15'])
            ->assertStatus(422)->assertJsonValidationErrors(['homologation_at']); // not before the day after the approval
        $this->depart($this->e, ['end_kind' => 'conventional_break', 'termination_date' => '2027-01-15', 'agreement_signed_at' => '2026-12-01'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', array_fill(0, 12, 300000))->assertOk();
        $this->input($this->e, 'agreed_indemnity', 900000, 'Montant de la convention signée')->assertOk();
        $b = $this->item($this->e, 'conventional_break_indemnity');
        // legal minimum : 3 000 × 1/4 × 10 + 3 000 × 1/3 × 32/12 (12 y 8 m) = 7 500 + 2 666,67 = 10 166,67 €  > 9 000 € agreed
        $this->assertSame(1016667, $b['justification']['minimum_cents']);
        $this->assertEqualsCanonicalizing(['homologation', 'below_legal_minimum'], $b['missing']);
        Carbon::setTestNow('2027-01-20');
        app(DepartureService::class)->applyDue($this->co->id);
        $this->assertSame('active', $this->e->fresh()->status, 'never applied on its date alone');
        $this->assertSame(['departing', 'homologation'], [($s = EmploymentSituation::of($this->e->fresh()))['situation'], $s['held'] ?? null]);
    }

    public function test_payroll_protections_validate_transmit_once_never_a_locked_period_nor_a_silent_recompute(): void
    {
        $this->validateLaw(['dismissal_indemnity_legal', 'dismissal_notice_min']);
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2027-01-31', 'interview_at' => '2026-11-20', 'notified_at' => '2026-11-30'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', [330000, 330000, 330000, 300000, 300000, 300000, 300000, 300000, 300000, 300000, 300000, 300000])->assertOk();
        $base = "workforce/employees/{$this->e->id}/exit-settlement";
        $this->api('POST', "$base/items/final_pay/validate")->assertStatus(422); // paid by the pre-payroll : never validated twice
        $this->api('POST', "$base/items/dismissal_indemnity/validate")->assertOk();
        $this->api('POST', "$base/transmit")->assertStatus(422); // no open period
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2027-01-01', 'period_end' => '2027-01-31', 'pay_frequency_scope' => 'monthly',
            'status' => 'draft', 'currency' => 'EUR', 'idempotency_key' => 'p942:'.uniqid()]);
        $t = $this->api('POST', "$base/transmit")->assertOk()->json('transmitted');
        $this->assertSame([$run->id, 1, true], [$t['run_id'], $t['attached'], $t['covers_exit']]);
        $this->api('POST', "$base/transmit")->assertStatus(422); // idempotent : nothing new
        // a validated item is never recomputed silently : new inputs flag it, the amount stays
        $this->input($this->e, 'reference_monthly_pay', array_fill(0, 12, 400000), 'Correction des bulletins')->assertOk();
        $d = $this->item($this->e, 'dismissal_indemnity');
        $this->assertSame([1127500, 'validated', true], [$d['gross_cents'], $d['state'], $d['stale']]);
        // the period is validated : the item is frozen
        $run->forceFill(['status' => 'validated'])->save();
        $this->api('POST', "$base/items/dismissal_indemnity/reopen", ['reason' => 'Bulletins corrigés'])->assertStatus(422);
        $this->assertSame(1, ExitSettlementItem::withoutGlobalScopes()->whereNotNull('payroll_run_id')->count());
        $carried = \App\Modules\Workforce\Departures\Settlement\ExitSettlementService::forRun($this->co->id, $run->id);
        $this->assertSame([['dismissal_indemnity', 1127500, 'gross']], array_map(fn ($i) => [$i['key'], $i['gross_cents'], $i['amount_type']], $carried));
        $this->assertNull($this->api('GET', $base)->json('settlement.net'), 'never a net amount');
    }

    public function test_amounts_are_hidden_without_the_compensation_permission_and_validation_needs_the_payroll_right(): void
    {
        $this->validateLaw(['dismissal_indemnity_legal', 'dismissal_notice_min']);
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2027-01-31', 'interview_at' => '2026-11-20', 'notified_at' => '2026-11-30'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', array_fill(0, 12, 300000))->assertOk();
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr942', 'name' => 'Manager', 'is_system' => false, 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.manage', 'workforce.view_all'])->pluck('id')->all());
        $mgr = User::factory()->create();
        Membership::create(['user_id' => $mgr->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $r = $this->api('GET', "workforce/employees/{$this->e->id}/exit-settlement", [], $mgr)->assertOk()->json();
        $this->assertNull($r['settlement']['provisional_total_cents']);
        $this->assertSame([], array_filter(array_column($r['settlement']['items'], 'gross_cents'), fn ($v) => $v !== null));
        $this->assertNull($r['settlement']['inputs']);
        $this->assertFalse($r['can']['validate']);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/dismissal_indemnity/validate", [], $mgr)->assertForbidden();
        $this->input($this->e, 'reference_monthly_pay', [1], 'x')->assertStatus(422); // a reason is required
    }

    public function test_salary_and_overtime_of_the_exit_month_stay_in_the_pre_payroll_never_counted_twice(): void
    {
        $this->depart($this->e, ['end_kind' => 'other', 'termination_date' => '2026-12-31'])->assertOk();
        $this->assertSame(['to_check', ['payroll_period']], [($f = $this->item($this->e, 'final_pay'))['state'], $f['missing']]);
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'pay_frequency_scope' => 'monthly',
            'status' => 'computed', 'currency' => 'EUR', 'idempotency_key' => 'p942b:'.uniqid()]);
        $ts = \App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $this->e->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'locked']);
        \App\Core\Workforce\PayrollLine::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'payroll_run_id' => $run->id, 'employee_id' => $this->e->id, 'timesheet_period_id' => $ts->id,
            'worked_minutes' => 9600, 'break_minutes' => 0, 'daily_overtime_minutes' => 0, 'weekly_overtime_minutes' => 480, 'total_overtime_minutes' => 480, 'planned_minutes' => 9100,
            'leave_days_hundredths' => 0, 'paid_leave_days_hundredths' => 0, 'unpaid_leave_days_hundredths' => 0, 'leave_minutes' => 0, 'base_salary_cents' => 300000,
            'overtime_rate_bps' => 2500, 'gross_basis_cents' => 324725, 'gross_breakdown' => ['base_salary_cents' => 300000, 'overtime_cents' => 24725, 'gross_basis_cents' => 324725],
            'compensation_snapshot' => ['compensation_type' => 'monthly'], 'timesheet_snapshot' => ['timesheet_period_ids' => [$ts->id]]]);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/compute")->assertOk();
        $f = $this->item($this->e, 'final_pay');
        $this->assertSame(['in_payroll', 324725, 480, $run->id], [$f['state'], $f['gross_cents'], $f['justification']['overtime_minutes'], $f['justification']['run_id']]);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/final_pay/validate")->assertStatus(422); // paid by the pre-payroll : not a settlement item
        $this->assertSame(0, (int) $this->api('GET', "workforce/employees/{$this->e->id}/exit-settlement")->json('settlement.provisional_total_cents'), 'not counted in the exit total');
        // an exit before the period end : the pre-payroll counts the whole month → pro rata to instruct (no guessed method)
        $this->api('PUT', "workforce/employees/{$this->e->id}/departure", ['termination_date' => '2026-12-15'])->assertOk();
        $this->assertSame(['in_payroll', 'exit_month_proration'], [($f = $this->item($this->e, 'final_pay'))['state'], $f['justification']['corrected_by']]);
        $this->assertSame(['not_computable', ['proration_method']], [($p = $this->item($this->e, 'exit_month_proration'))['state'], $p['missing']]);
        // ADR-943 : calendar days → 15 of 31 paid : 3 000 × 15/31 = 1 451,61 € → correction −1 548,39 € (overtime stays in the line)
        $this->input($this->e, 'proration_method', 'calendar_days', 'Méthode des jours calendaires appliquée par la société')->assertOk();
        $this->assertSame([-154839, 'to_check', 15, 31], [($p = $this->item($this->e, 'exit_month_proration'))['gross_cents'], $p['state'], $p['justification']['days_paid'], $p['justification']['days_period']]);
    }

    public function test_items_go_to_the_next_open_period_when_the_exit_period_is_already_validated(): void
    {
        $this->validateLaw(['dismissal_indemnity_legal', 'dismissal_notice_min']);
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2027-01-31', 'interview_at' => '2026-11-20', 'notified_at' => '2026-11-30'])->assertOk();
        $this->input($this->e, 'reference_monthly_pay', array_fill(0, 12, 300000))->assertOk();
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/dismissal_indemnity/validate")->assertOk();
        $locked = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2027-01-01', 'period_end' => '2027-01-31', 'pay_frequency_scope' => 'monthly', 'status' => 'validated', 'currency' => 'EUR', 'idempotency_key' => 'l942:'.uniqid()]);
        $next = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2027-02-01', 'period_end' => '2027-02-28', 'pay_frequency_scope' => 'monthly', 'status' => 'draft', 'currency' => 'EUR', 'idempotency_key' => 'n942:'.uniqid()]);
        $t = $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/transmit")->assertOk()->json('transmitted');
        $this->assertSame([$next->id, false], [$t['run_id'], $t['covers_exit']], 'the validated period is never modified');
        $this->assertSame(0, ExitSettlementItem::withoutGlobalScopes()->where('payroll_run_id', $locked->id)->count());
    }
}
