<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Documents\GeneratedDocument;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\ExitSettlementItem;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\Services\LeaveLedger;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Database\Seeders\ExitDocumentTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-943 (ADR-937 P2-B finishing + P3) — reference cases computed BY HAND from the article texts held in
 * tests/Fixtures/labour-code/fr-2026-12-06.json ; the extracted rules are VALIDATED HERE ONLY (test database, never a real
 * legal validation). Holidays are test data of the FR Market calendar (25/12/2026, 01/01/2027).
 */
class Adr943ExitCycleTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private const SNAPSHOT = __DIR__.'/../Fixtures/labour-code/fr-2026-12-06.json';

    private Employee $e;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        Storage::fake('local');
        $this->presenceCompany();
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(self::SNAPSHOT));
        $this->seed(ExitDocumentTemplateSeeder::class);
        foreach (['2026-12-25' => 'Noël', '2027-01-01' => 'Jour de l\'an'] as $d => $n) {
            DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => $d, 'name' => $n, 'scope' => 'national', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }
        \App\Core\Markets\PublicHolidays::flush(); // the calendar is memoised per process
        $this->e = $this->employee('Nora', '2014-05-01', 'cdi', 300000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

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
        return $this->api('POST', "workforce/employees/{$e->id}/departure", $d + ['reason' => 'Recette ADR-943']);
    }

    private function input(Employee $e, string $key, mixed $value, string $reason = 'Donnée confirmée par la RH')
    {
        return $this->api('POST', "workforce/employees/{$e->id}/exit-settlement/inputs", ['key' => $key, 'value' => $value, 'reason' => $reason]);
    }

    private function item(Employee $e, string $key): ?array
    {
        return collect($this->api('GET', "workforce/employees/{$e->id}/exit-settlement")->assertOk()->json('settlement.items'))->firstWhere('key', $key);
    }

    private function doc(Employee $e, string $kind, ?User $u = null): array
    {
        return collect($this->api('GET', "workforce/employees/{$e->id}/exit-documents", [], $u)->assertOk()->json('documents.documents'))->firstWhere('kind', $kind);
    }

    /** a pre-payroll line of a monthly period (gross, status, optional anomalies) */
    private function line(Employee $e, string $start, int $gross, string $status, array $anomalies = []): PayrollRun
    {
        $end = Carbon::parse($start)->endOfMonth()->toDateString();
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $this->co->id)->whereDate('period_start', $start)->first()
            ?? PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => $start, 'period_end' => $end, 'pay_frequency_scope' => 'monthly',
                'status' => $status, 'currency' => 'EUR', 'idempotency_key' => 'p943:'.uniqid()]);
        $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'period_start' => $start, 'period_end' => $end, 'status' => 'locked']);
        PayrollLine::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'payroll_run_id' => $run->id, 'employee_id' => $e->id, 'timesheet_period_id' => $ts->id,
            'worked_minutes' => 9100, 'break_minutes' => 0, 'daily_overtime_minutes' => 0, 'weekly_overtime_minutes' => 0, 'total_overtime_minutes' => 0, 'planned_minutes' => 9100,
            'leave_days_hundredths' => 0, 'paid_leave_days_hundredths' => 0, 'unpaid_leave_days_hundredths' => 0, 'leave_minutes' => 0, 'base_salary_cents' => 300000,
            'overtime_rate_bps' => 2500, 'gross_basis_cents' => $gross, 'gross_breakdown' => ['base_salary_cents' => 300000, 'gross_basis_cents' => $gross],
            'compensation_snapshot' => ['compensation_type' => 'monthly', 'base_salary_cents' => 300000], 'timesheet_snapshot' => ['timesheet_period_ids' => [$ts->id]], 'anomalies' => $anomalies]);

        return $run;
    }

    // ── P2-B finishing ──

    public function test_exit_month_pro_rata_by_working_days_with_the_market_holidays(): void
    {
        // December 2026 : 23 weekdays − 25/12 = 22 working days ; paid 01→15/12 = 11 → 3 000 × 11/22 = 1 500 € → correction −1 500,00 €
        $this->line($this->e, '2026-12-01', 300000, 'computed');
        $this->depart($this->e, ['end_kind' => 'other', 'termination_date' => '2026-12-15'])->assertOk();
        $this->input($this->e, 'proration_method', 'working_days', 'Jours ouvrés réels, pratique de la société')->assertOk();
        $p = $this->item($this->e, 'exit_month_proration');
        $this->assertSame([-150000, 'to_check', 11, 22, 'manual'], [$p['gross_cents'], $p['state'], $p['justification']['days_paid'], $p['justification']['days_period'], $p['justification']['method_source']]);
        $this->input($this->e, 'proration_method', 'bogus', 'Valeur inconnue')->assertStatus(422);
        // the Market has no calendar for that year : never a guessed holiday list
        DB::table('market_public_holidays')->delete();
        \App\Core\Markets\PublicHolidays::flush();
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/compute")->assertOk();
        $this->assertSame(['not_computable', ['holiday_calendar']], [($p = $this->item($this->e, 'exit_month_proration'))['state'], $p['missing']]);
    }

    /** ADR-944 — a method only the employer stated : manual verification, then the reconciliation of the two totals */
    public function test_employer_stated_method_needs_a_manual_check_and_the_totals_reconcile(): void
    {
        $run = $this->line($this->e, '2026-12-01', 300000, 'computed');
        $this->depart($this->e, ['end_kind' => 'other', 'termination_date' => '2026-12-15'])->assertOk();
        $this->input($this->e, 'proration_method', 'working_days', 'Jours ouvrés réels, pratique de la société')->assertOk();
        $p = $this->item($this->e, 'exit_month_proration');
        // ADR-944 : the employer's method is not presented as compliant — validated only after an explicit manual verification
        $this->assertSame('method_not_set_by_rule', $p['justification']['manual_check']['reason']);
        $url = "workforce/employees/{$this->e->id}/exit-settlement";
        $this->api('POST', "$url/items/exit_month_proration/validate")->assertStatus(422)->assertJsonValidationErrors('manual_check');
        $this->api('POST', "$url/items/exit_month_proration/validate", ['manual_check_confirmed' => true])->assertOk();
        $h = ExitSettlementItem::withoutGlobalScopes()->where('item_key', 'exit_month_proration')->latest('id')->first()->history;
        $this->assertTrue(end($h)['manual_check_confirmed']);
        // the reconciliation : the whole month stays in the pre-payroll (3 000) ; the regularisation (−1 500) is the only exit sum
        $r = $this->api('GET', $url)->assertOk()->json('settlement.reconciliation');
        $this->assertSame([300000, -150000, 150000, -150000, 0, true], [$r['pre_payroll_month_cents'], $r['regularisation_cents'], $r['month_due_cents'], $r['exit_sums_cents'], $r['paid_basis_cents'], $r['counted_once']]);
        $this->assertSame($r['exit_sums_cents'], $this->api('GET', $url)->json('settlement.provisional_total_cents'));
        $this->api('POST', "$url/transmit")->assertOk();
        $run->forceFill(['status' => 'exported'])->save();
        $r = $this->api('GET', $url)->json('settlement.reconciliation');
        $this->assertSame([-150000, 150000, true], [$r['transmitted_cents'], $r['paid_basis_cents'], $r['month_exported']], 'paid basis = month + regularisation, each once');
        // a validated convention / market rule setting the method : an amount computed as such
    }

    public function test_incomplete_notice_months_leave_on_notice_and_seniority_suspensions(): void
    {
        $this->validateLaw(['dismissal_notice_min', 'notice_indemnity', 'dismissal_indemnity_legal', 'paid_leave_indemnity']);
        $unpaid = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'code' => 'unpaid_943', 'name' => 'Congé sans solde', 'accrual_mode' => 'none', 'is_paid' => false, 'category' => 'personal']);
        LeaveRequest::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $this->e->id, 'leave_type_id' => $unpaid->id, 'date_from' => '2020-03-01', 'date_to' => '2020-03-31',
            'days_count_hundredths' => 2200, 'status' => 'approved']);
        // notified 16/11/2026, ≥ 2 years → notice until 16/01/2027 ; last day 15/12, waived by the employer
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2026-12-15', 'interview_at' => '2026-11-06', 'notified_at' => '2026-11-16', 'notice_decision' => 'waived_by_employer'])->assertOk();
        $this->assertSame(['not_computable', ['proration_method']], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['missing']]);
        // working days : 16→31/12 = 11 of 22 → 1 500 € ; 01→16/01/2027 = 10 of 20 (01/01 is a holiday) → 1 500 € ; total 3 000 €
        $this->input($this->e, 'proration_method', 'working_days', 'Jours ouvrés réels, pratique de la société')->assertOk();
        $n = $this->item($this->e, 'notice_indemnity');
        $this->assertSame([300000, 'to_check'], [$n['gross_cents'], $n['state']], json_encode($n));
        $this->assertSame([[11, 22, 150000], [10, 20, 150000]], array_map(fn ($s) => [$s['days'], $s['month_days'], $s['cents']], $n['justification']['segments']));
        // the paid leave earned on that notice : the validated tenth of the notice indemnity → 300,00 €
        $this->assertSame([30000, 'to_check', 'notice_indemnity'], [($l = $this->item($this->e, 'notice_paid_leave'))['gross_cents'], $l['state'], $l['justification']['manual_check']['derived_from']]);
        // a suspension (31 days of unpaid leave) : excluded from the eligibility (L1234-11) ; the amount waits for the HR answer
        $this->input($this->e, 'reference_monthly_pay', array_fill(0, 12, 300000))->assertOk();
        $d = $this->item($this->e, 'dismissal_indemnity');
        $this->assertSame([149, 31, ['suspensions_in_amount']], [$d['justification']['eligibility_months'], $d['justification']['suspension_days'], $d['missing']]);
        // excluded : 151 months → 3 000 × 1/4 × 10 + 3 000 × 1/3 × 31/12 = 7 500 + 2 583,33 = 10 083,33 €
        $this->input($this->e, 'suspensions_in_amount', 'exclude', 'Congé sans solde non assimilé (convention muette)')->assertOk();
        $this->assertSame([1008333, 151, 'computed'], [($d = $this->item($this->e, 'dismissal_indemnity'))['gross_cents'], $d['justification']['seniority_months'], $d['state']]);
        // included : 152 months → 7 500 + 3 000 × 1/3 × 32/12 = 10 166,67 €
        $this->input($this->e, 'suspensions_in_amount', 'include', 'Accord d\'entreprise : période assimilée')->assertOk();
        $this->assertSame(1016667, $this->item($this->e, 'dismissal_indemnity')['gross_cents']);
    }

    /** ADR-945 — an uncovered notice without a decision is never assumed worked */
    public function test_an_uncovered_notice_without_a_decision_is_not_computable(): void
    {
        $this->validateLaw(['dismissal_notice_min', 'notice_indemnity']);
        // the departure flow already refuses an exit before the notice end without the decision ; the engine never assumes it either
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2026-12-15', 'interview_at' => '2026-11-06', 'notified_at' => '2026-11-16'])->assertStatus(422);
    }

    public function test_a_notice_shortened_at_the_employee_request_is_not_paid(): void
    {
        $this->validateLaw(['dismissal_notice_min', 'notice_indemnity']);
        $this->depart($this->e, ['end_kind' => 'dismissal', 'termination_date' => '2026-12-31', 'interview_at' => '2026-11-06', 'notified_at' => '2026-11-16', 'notice_decision' => 'agreed_by_both'])->assertOk();
        $this->assertSame(['to_check', ['notice_requester']], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['missing']]);
        $this->input($this->e, 'notice_requester', 'employee', 'Demande écrite du salarié du 20/11')->assertOk();
        $this->assertSame(['not_due', 'employee_request', 0], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['justification']['reason'], $n['gross_cents']]);
    }

    public function test_paid_leave_split_by_reference_period_with_the_gross_from_the_pre_payroll(): void
    {
        $this->validateLaw(['paid_leave_indemnity', 'leave_reference_period']);
        $cp = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'annual_leave'], ['name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true]);
        LeaveLedger::credit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 2500, entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2025', correlationId: 't943a');
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 2000, entryType: LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2025', correlationId: 't943b');
        LeaveLedger::credit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 1750, entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026', correlationId: 't943c');
        // previous period 01/06/2025 → 31/05/2026 : 12 × 3 000 € ; current 01/06 → 31/12/2026 : 7 × 3 000 € (December = the exit month line)
        for ($m = Carbon::parse('2025-06-01'); $m->lt('2026-12-01'); $m->addMonth()) {
            $this->line($this->e, $m->toDateString(), 300000, 'exported');
        }
        $this->line($this->e, '2026-12-01', 300000, 'computed');
        $this->depart($this->e, ['end_kind' => 'other', 'termination_date' => '2026-12-31'])->assertOk();
        $p = $this->item($this->e, 'paid_leave_indemnity');
        $seg = collect($p['justification']['segments'])->keyBy('period');
        // current : 21 000 × 1/10 × 17,5/17,5 = 2 100 € ; previous (5 days carried of 25) : 36 000 × 1/10 × 5/25 = 720 € → 2 820 €
        $this->assertSame([2100000, 'payroll_lines', 210000], [$seg['current']['gross']['cents'], $seg['current']['gross']['source'], $seg['current']['tenth_cents']]);
        $this->assertSame([3600000, 500, 2500, 72000], [$seg['previous']['gross']['cents'], $seg['previous']['days_hundredths'], $seg['previous']['acquired_hundredths'], $seg['previous']['tenth_cents']]);
        $this->assertSame([282000, 'to_check', ['maintained_pay']], [$p['gross_cents'], $p['state'], $p['missing']]);
        $this->input($this->e, 'maintained_pay', 250000, 'Salaire maintenu sur 22,5 jours')->assertOk();
        $this->assertSame([282000, 'computed', 'tenth'], [($p = $this->item($this->e, 'paid_leave_indemnity'))['gross_cents'], $p['state'], $p['justification']['retained']]);
    }

    public function test_compensatory_rest_from_the_pre_payroll_quota_counter_and_the_rest_taken(): void
    {
        $this->line($this->e, '2026-11-01', 300000, 'exported', [['type' => 'overtime_quota_exceeded', 'severity' => 'info', 'rest_minutes' => 600]]);
        $this->depart($this->e, ['end_kind' => 'resignation', 'notified_at' => '2026-12-01', 'termination_date' => '2026-12-31'])->assertOk();
        $this->assertSame(['not_computable', ['rule:overtime_annual_quota']], [($r = $this->item($this->e, 'compensatory_rest'))['state'], $r['missing']]);
        $this->validateLaw(['overtime_annual_quota', 'compensatory_rest_indemnity']);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/compute")->assertOk();
        $this->assertEqualsCanonicalizing(['compensatory_rest_taken_minutes', 'hourly_rate'], ($r = $this->item($this->e, 'compensatory_rest'))['missing']);
        $this->assertSame(600, $r['justification']['earned_minutes']);
        // 10 h earned, 2 h taken, 20 €/h → 8 h × 20 € = 160,00 €
        $this->input($this->e, 'compensatory_rest_taken_minutes', 120, 'Repos pris le 20/11 (2 h)')->assertOk();
        $this->input($this->e, 'hourly_rate', 2000, 'Taux horaire du bulletin de novembre')->assertOk();
        $this->assertSame([16000, 'computed', 480], [($r = $this->item($this->e, 'compensatory_rest'))['gross_cents'], $r['state'], $r['justification']['left_minutes']]);
    }

    public function test_fixed_term_base_includes_the_exit_month_from_the_pre_payroll(): void
    {
        // 01/06 → 30/11/2026 at 2 000 € : June–October exported + the November line (exit month) = 12 000 € → 10 % = 1 200,00 €
        $this->validateLaw(['end_of_fixed_term_indemnity']);
        $c = $this->employee('Chloe', '2026-06-01', 'cdd', 200000, '2026-11-30');
        for ($m = Carbon::parse('2026-06-01'); $m->lt('2026-11-01'); $m->addMonth()) {
            $this->line($c, $m->toDateString(), 200000, 'exported');
        }
        $this->depart($c, ['end_kind' => 'end_of_fixed_term', 'termination_date' => '2026-11-30'])->assertOk();
        $this->input($c, 'fixed_term_exception', 'none', 'Aucun CDI proposé')->assertOk();
        $this->assertSame(['not_computable', ['total_gross_paid']], [($i = $this->item($c, 'end_of_fixed_term_indemnity'))['state'], $i['missing']], 'the exit month is not prepared yet');
        $this->line($c, '2026-11-01', 200000, 'computed');
        $this->api('POST', "workforce/employees/{$c->id}/exit-settlement/compute")->assertOk();
        $this->assertSame([120000, 'computed', 1200000], [($i = $this->item($c, 'end_of_fixed_term_indemnity'))['gross_cents'], $i['state'], $i['justification']['base_cents']]);
    }

    // ── P3 : exit documents ──

    private function personWithAccount(Employee $e): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'staff943'.uniqid(), 'name' => 'Staff', 'is_system' => false, 'is_administrative' => false]);
        Membership::create(['user_id' => $u->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $e->forceFill(['user_id' => $u->id])->save();

        return $u;
    }

    public function test_work_certificate_prepared_corrected_validated_handed_and_archived_without_blocking_the_departure(): void
    {
        $u = $this->personWithAccount($this->e);
        $this->depart($this->e, ['end_kind' => 'resignation', 'notified_at' => '2026-12-01', 'termination_date' => '2026-12-15', 'access_policy' => 'keep_until', 'access_until' => '2027-03-31'])->assertOk();
        $base = "workforce/employees/{$this->e->id}/exit-documents";
        // ADR-944 : without the validated rule the document is still prepared, under « manual verification required »
        $this->assertSame([true, null], [($d = $this->doc($this->e, 'work_certificate'))['legal']['manual_check'], $d['legal']['reference']]);
        $this->assertNotContains('rule:exit_documents', $d['missing']);
        $this->validateLaw(['exit_documents']);
        $this->assertFalse($this->doc($this->e, 'work_certificate')['legal']['manual_check']);
        $d = $this->doc($this->e, 'work_certificate');
        $this->assertSame('missing_info', $d['state']);
        $this->assertContains('jobs', $d['missing'], 'no job title known : never invented');
        $this->api('POST', "$base/work_certificate/generate")->assertStatus(422);
        $this->api('POST', "$base/work_certificate/corrections", ['field' => 'jobs_text', 'value' => 'Préparateur de commandes du 1 mai 2014 au 15 décembre 2026', 'reason' => 'Intitulé du contrat papier'])->assertOk();
        $this->api('POST', "$base/work_certificate/corrections", ['field' => 'place', 'value' => 'Lyon', 'reason' => 'Siège de la société'])->assertOk();
        $this->api('POST', "$base/work_certificate/corrections", ['field' => 'gross', 'value' => '1', 'reason' => 'Champ non autorisé'])->assertStatus(422);
        $this->assertSame('to_prepare', $this->doc($this->e, 'work_certificate')['state']);
        $html = $this->api('GET', "$base/work_certificate/preview")->assertOk()->json('html');
        $this->assertStringContainsString('Certificat de travail', $html);
        $this->assertStringContainsString('du 1 mai 2014 au 15 décembre 2026', $html);
        $this->api('POST', "$base/work_certificate/generate")->assertOk();
        $this->api('POST', "$base/work_certificate/generate")->assertOk(); // same data : never a duplicate version
        $d = $this->doc($this->e, 'work_certificate');
        $this->assertSame(['ready_to_check', 1], [$d['state'], count($d['versions'])]);
        $v1 = $d['versions'][0]['generated_document_id'];
        $this->assertSame('work_certificate', GeneratedDocument::withoutGlobalScopes()->find($v1)->metadata['exit_document']['kind'], 'the existing document engine and registry');
        // the person does not see a draft
        $mine = fn () => collect($this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id])->getJson("/api/workforce/me/documents")->assertOk()->json('documents'))->pluck('id')->all();
        $this->assertNotContains($v1, $mine());
        $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id])->get("/api/workforce/me/generated-documents/{$v1}/download")->assertNotFound();
        $this->api('POST', "$base/work_certificate/hand-over", ['date' => '2026-12-10', 'method' => 'hand'])->assertStatus(422); // validate first
        $this->api('POST', "$base/work_certificate/validate")->assertOk();
        $this->assertContains($v1, $mine());
        // a correction after validation : a NEW version, the validated one stays archived (and visible to the person)
        $this->api('POST', "$base/work_certificate/corrections", ['field' => 'place', 'value' => 'Villeurbanne', 'reason' => 'Adresse de l\'établissement'])->assertOk();
        $d = $this->doc($this->e, 'work_certificate');
        $this->assertSame(['to_prepare', true], [$d['state'], $d['outdated']]);
        $this->api('POST', "$base/work_certificate/generate")->assertOk();
        $this->api('POST', "$base/work_certificate/validate")->assertOk();
        $this->api('POST', "$base/work_certificate/hand-over", ['date' => '2026-12-10', 'method' => 'hand', 'note' => 'Remis en main propre'])->assertOk();
        $d = $this->doc($this->e, 'work_certificate');
        $this->assertSame(['handed_over', 2, [true, true]], [$d['state'], count($d['versions']), array_column($d['versions'], 'released')]);
        $this->assertSame(2, GeneratedDocument::withoutGlobalScopes()->where('subject_type', 'employee')->where('subject_id', $this->e->id)->count(), 'nothing destroyed');
        // the departure is applied at its date whatever the documents : the follow-up is separate
        Carbon::setTestNow('2026-12-20 09:00:00');
        app(\App\Modules\Workforce\Departures\DepartureService::class)->applyDue();
        $this->assertSame('former', \App\Core\Workforce\EmploymentSituation::of($this->e->fresh())['situation']);
        $this->assertCount(2, array_intersect($mine(), array_column($d['versions'], 'generated_document_id')), 'the former employee reads her documents during her personal access');
    }

    public function test_settlement_receipt_lists_only_sums_paid_and_stays_confidential(): void
    {
        $this->validateLaw(['exit_documents', 'paid_leave_indemnity', 'overtime_annual_quota', 'compensatory_rest_indemnity']);
        $cp = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'annual_leave'], ['name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true]);
        LeaveLedger::credit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 1000, entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026', correlationId: 't943r1');
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 1000, entryType: LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2026', correlationId: 't943r2');
        $run = $this->line($this->e, '2026-12-01', 324725, 'computed');
        $this->depart($this->e, ['end_kind' => 'resignation', 'notified_at' => '2026-12-01', 'termination_date' => '2026-12-31'])->assertOk();
        // ADR-945 : no notice duration known for this resignation → never assumed « worked » : checked by hand, then validated
        $this->assertSame(['to_check', 'notice_duration_unknown'], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['justification']['manual_check']['reason']]);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/notice_indemnity/validate")->assertStatus(422);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/notice_indemnity/validate", ['manual_check_confirmed' => true])->assertOk();
        $base = "workforce/employees/{$this->e->id}/exit-documents";
        $this->api('POST', "$base/settlement_receipt/corrections", ['field' => 'place', 'value' => 'Lyon', 'reason' => 'Siège de la société'])->assertOk();
        $d = $this->doc($this->e, 'settlement_receipt');
        // the pre-payroll is provisional until exported, and the payment date is a fact HR states
        $this->assertEqualsCanonicalizing(['payroll_not_exported', 'payment_date'], $d['missing'], json_encode($d['missing']));
        $run->forceFill(['status' => 'exported'])->save();
        // ADR-944 : exported = sent to the payroll software, not a payment ; nothing to confirm before a declared payment
        $this->assertSame('exported', $this->doc($this->e, 'settlement_receipt')['payment']['status']);
        $this->api('POST', "$base/settlement_receipt/payment-confirmation", ['reference' => 'VIR-2027-0105', 'debited_on' => '2026-12-05'])->assertStatus(422);
        $this->api('POST', "$base/settlement_receipt/corrections", ['field' => 'payment_date', 'value' => '2027-01-05', 'reason' => 'Virement du 05/01 (relevé)'])->assertOk();
        $this->assertSame('to_prepare', $this->doc($this->e, 'settlement_receipt')['state']);
        $html = $this->api('GET', "$base/settlement_receipt/preview")->assertOk()->json('html');
        $this->assertStringContainsString('3 247,25 €', $html);
        $this->assertStringContainsString('dans les 6 mois', $html);
        $this->assertStringNotContainsString('Indemnité compensatrice de congés payés', $html, 'nothing not due is listed');
        // a manager without the compensation permission : the state, never the content
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr943', 'name' => 'Manager', 'is_system' => false, 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.manage', 'workforce.view_all'])->pluck('id')->all());
        $mgr = User::factory()->create();
        Membership::create(['user_id' => $mgr->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->assertSame([true, null], [($r = $this->doc($this->e, 'settlement_receipt', $mgr))['restricted'], $r['corrections']]);
        $this->api('GET', "$base/settlement_receipt/preview", [], $mgr)->assertForbidden();
        $this->api('POST', "$base/settlement_receipt/generate", [], $mgr)->assertForbidden();
        $this->api('POST', "$base/settlement_receipt/generate")->assertOk();
        $gid = $this->doc($this->e, 'settlement_receipt')['versions'][0]['generated_document_id'];
        $this->assertTrue(\App\Modules\Workforce\Documents\Security\GeneratedDocumentAccess::embedsCompensation(GeneratedDocument::withoutGlobalScopes()->find($gid)), 'registry : pay permission');
        $this->api('POST', "$base/settlement_receipt/validate")->assertOk();
        $this->api('POST', "$base/settlement_receipt/hand-over", ['date' => '2026-12-10', 'method' => 'post'])->assertOk(); // no signature condition
        $this->assertSame(['handed_over', 'declared', null], [($d = $this->doc($this->e, 'settlement_receipt'))['state'], $d['payment']['status'], $d['payment']['confirmation']]);
        // confirmed only by a recorded bank reconciliation (reference + debit date), by the payroll validation right ; the receipt is not reopened
        $this->api('POST', "$base/settlement_receipt/payment-confirmation", ['reference' => 'VIR-2027-0105', 'debited_on' => '2026-12-05'], $mgr)->assertForbidden();
        $this->api('POST', "$base/settlement_receipt/payment-confirmation", ['reference' => 'VIR-2027-0105', 'debited_on' => '2099-01-01'])->assertStatus(422);
        $this->api('POST', "$base/settlement_receipt/payment-confirmation", ['reference' => 'VIR-2026-1205', 'debited_on' => '2026-12-05'])->assertOk();
        $d = $this->doc($this->e, 'settlement_receipt');
        $this->assertSame(['handed_over', 'confirmed', 'VIR-2026-1205'], [$d['state'], $d['payment']['status'], $d['payment']['confirmation']['reference']]);
        $this->assertNull($this->doc($this->e, 'settlement_receipt', $mgr)['payment'], 'no payment detail without the pay permission');
    }

    /** ADR-944 — no validated legal rule : prepared and handed under « manual verification required », nothing guessed */
    public function test_documents_without_a_validated_rule_need_an_explicit_manual_verification(): void
    {
        $this->validateLaw(['paid_leave_indemnity', 'overtime_annual_quota', 'compensatory_rest_indemnity']); // the settlement rules only — never `exit_documents`
        $cp = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'annual_leave'], ['name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true]);
        LeaveLedger::credit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 1000, entryType: LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026', correlationId: 't944r1');
        LeaveLedger::debit(companyId: $this->co->id, employeeId: $this->e->id, leaveTypeId: $cp->id, amount: 1000, entryType: LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2026', correlationId: 't944r2');
        $run = $this->line($this->e, '2026-12-01', 300000, 'computed');
        $this->depart($this->e, ['end_kind' => 'resignation', 'notified_at' => '2026-12-01', 'termination_date' => '2026-12-31'])->assertOk();
        // ADR-945 : no notice duration known for this resignation → never assumed « worked » : checked by hand, then validated
        $this->assertSame(['to_check', 'notice_duration_unknown'], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['justification']['manual_check']['reason']]);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/notice_indemnity/validate")->assertStatus(422);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/notice_indemnity/validate", ['manual_check_confirmed' => true])->assertOk();
        $base = "workforce/employees/{$this->e->id}/exit-documents";
        $this->api('POST', "$base/work_certificate/corrections", ['field' => 'jobs_text', 'value' => 'Préparateur de commandes', 'reason' => 'Intitulé du contrat papier'])->assertOk();
        $this->api('POST', "$base/work_certificate/corrections", ['field' => 'place', 'value' => 'Lyon', 'reason' => 'Siège de la société'])->assertOk();
        $this->api('POST', "$base/work_certificate/generate")->assertOk();
        $this->assertSame(['ready_to_check', true], [($d = $this->doc($this->e, 'work_certificate'))['state'], $d['legal']['manual_check']]);
        $this->api('POST', "$base/work_certificate/validate")->assertStatus(422)->assertJsonValidationErrors('manual_check');
        $this->api('POST', "$base/work_certificate/validate", ['manual_check_confirmed' => true])->assertOk();
        $this->api('POST', "$base/work_certificate/hand-over", ['date' => '2026-12-06', 'method' => 'hand'])->assertOk();
        $d = $this->doc($this->e, 'work_certificate');
        $this->assertSame('handed_over', $d['state']);
        $this->assertContains('validated', array_column($d['history'], 'action'));
        // the receipt : the rule-driven mention (denunciation period) is left out, never guessed
        $run->forceFill(['status' => 'exported'])->save();
        $this->api('POST', "$base/settlement_receipt/corrections", ['field' => 'place', 'value' => 'Lyon', 'reason' => 'Siège de la société'])->assertOk();
        $this->api('POST', "$base/settlement_receipt/corrections", ['field' => 'payment_date', 'value' => '2026-12-31', 'reason' => 'Virement de fin de mois'])->assertOk();
        $html = $this->api('GET', "$base/settlement_receipt/preview")->assertOk()->json('html');
        $this->assertStringContainsString('3 000,00 €', $html);
        $this->assertStringNotContainsString('dénoncé', $html);
    }

    public function test_france_travail_preparation_sheet_and_official_certificate_never_a_claimed_transmission(): void
    {
        $this->validateLaw(['exit_documents']);
        $this->depart($this->e, ['end_kind' => 'resignation', 'notified_at' => '2026-12-01', 'termination_date' => '2026-12-31'])->assertOk();
        // ADR-945 : no notice duration known for this resignation → never assumed « worked » : checked by hand, then validated
        $this->assertSame(['to_check', 'notice_duration_unknown'], [($n = $this->item($this->e, 'notice_indemnity'))['state'], $n['justification']['manual_check']['reason']]);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/notice_indemnity/validate")->assertStatus(422);
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-settlement/items/notice_indemnity/validate", ['manual_check_confirmed' => true])->assertOk();
        $base = "workforce/employees/{$this->e->id}/exit-documents";
        foreach (['jobs_text' => 'Préparateur de commandes du 1 mai 2014 au 31 décembre 2026', 'place' => 'Lyon'] as $f => $v) {
            $this->api('POST', "$base/unemployment_certificate/corrections", ['field' => $f, 'value' => $v, 'reason' => 'Donnée du dossier papier'])->assertOk();
        }
        $html = $this->api('GET', "$base/unemployment_certificate/preview")->assertOk()->json('html');
        $this->assertStringContainsString('n\'est pas l\'attestation officielle', html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('Démission', $html);
        $this->api('POST', "$base/unemployment_certificate/generate")->assertOk();
        $this->assertSame(['ready_to_check', ['official_document']], [($d = $this->doc($this->e, 'unemployment_certificate'))['state'], $d['requires']]);
        $this->api('POST', "$base/unemployment_certificate/validate")->assertStatus(422);
        $this->api('POST', "$base/unemployment_certificate/official", ['file' => UploadedFile::fake()->createWithContent('attestation.pdf', "%PDF-1.4\nAE\n%%EOF")])->assertOk();
        $d = $this->doc($this->e, 'unemployment_certificate');
        $this->assertSame('attestation.pdf', $d['official']['file_name']);
        $this->api('POST', "$base/unemployment_certificate/validate")->assertOk();
    }

    public function test_another_company_never_reaches_the_exit_documents(): void
    {
        $this->validateLaw(['exit_documents']);
        $this->depart($this->e, ['end_kind' => 'resignation', 'notified_at' => '2026-12-01', 'termination_date' => '2026-12-31'])->assertOk();
        $mine = $this->co;
        $other = $this->presenceCompany();
        $this->api('GET', "workforce/employees/{$this->e->id}/exit-documents")->assertNotFound();
        $this->api('POST', "workforce/employees/{$this->e->id}/exit-documents/work_certificate/generate")->assertNotFound();
        $this->assertNotSame($mine->id, $other->id);
    }
}
