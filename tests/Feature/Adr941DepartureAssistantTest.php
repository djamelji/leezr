<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Modules\Workforce\Departures\DepartureService;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-941 (ADR-937 P2-A) — the « Préparer le départ » assistant : facts asked by motif, decisions still to take,
 * read-only preview (regularisation, notice, financial items without invented amounts, pay basis only with the
 * compensation permission), chosen shift cancellation done at the date only.
 */
class Adr941DepartureAssistantTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Employee $e;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->presenceCompany();
        $this->e = $this->presenceEmployee('Ines');
        $c = $this->e->currentContract;
        $c->currentCompensation
            ? $c->currentCompensation->update(['compensation_type' => 'monthly', 'base_salary_cents' => 250000, 'currency' => 'EUR'])
            : \App\Core\Workforce\CompensationPlan::create(['company_id' => $this->co->id, 'contract_id' => $c->id, 'compensation_type' => 'monthly', 'base_salary_cents' => 250000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'effective_from' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(string $method, string $uri, array $body = [], ?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->json($method, '/api/'.$uri, $body);
    }

    private function preview(array $q, ?User $u = null)
    {
        return $this->api('GET', "workforce/employees/{$this->e->id}/departure/preview?".http_build_query($q), [], $u);
    }

    private function cdd(): Employee
    {
        $e = $this->presenceEmployee('Cedric', null, false);
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdd', workModelKey: 'horaire', startDate: '2026-07-01', weeklyHours: 35.0, endDate: '2027-01-15'));

        return $e;
    }

    public function test_the_facts_asked_depend_on_the_motif(): void
    {
        $this->assertSame(['notified_at' => true], $this->preview(['end_kind' => 'resignation'])->assertOk()->json('fields'));
        $this->assertSame(['interview_at' => true, 'notified_at' => true], $this->preview(['end_kind' => 'dismissal'])->json('fields'));
        $this->assertSame([], $this->preview(['end_kind' => 'end_of_fixed_term'])->json('fields'));
        $base = ['termination_date' => '2027-01-31', 'reason' => 'x'];
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", $base + ['end_kind' => 'resignation'])->assertStatus(422)->assertJsonValidationErrors(['notified_at']);
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", $base + ['end_kind' => 'dismissal', 'notified_at' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors(['interview_at']);
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", $base + ['end_kind' => 'dismissal', 'notified_at' => '2026-12-01', 'interview_at' => '2026-12-05'])->assertStatus(422)->assertJsonValidationErrors(['notified_at']);
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", $base + ['end_kind' => 'end_of_fixed_term'])->assertStatus(422)->assertJsonValidationErrors(['end_kind']); // CDI
    }

    public function test_a_fixed_term_end_asks_nothing_more_and_proposes_the_contract_end(): void
    {
        $c = $this->cdd();
        $r = $this->api('GET', "workforce/employees/{$c->id}/departure/preview?end_kind=end_of_fixed_term")->assertOk()->json();
        $this->assertSame('2027-01-15', $r['suggested_date']);
        $this->assertNull($r['notice']);
        $this->assertContains('end_of_contract_indemnity', array_column($r['finance']['to_compute'], 'key'));
        $this->api('POST', "workforce/employees/{$c->id}/departure", ['end_kind' => 'end_of_fixed_term', 'termination_date' => '2027-01-15', 'reason' => 'Terme du CDD'])->assertOk()
            ->assertJsonPath('departure.validations', [['key' => 'final_pay', 'done' => false]]);
    }

    public function test_a_dismissal_records_its_facts_and_the_decisions_still_to_take(): void
    {
        $r = $this->preview(['end_kind' => 'dismissal', 'termination_date' => '2027-01-31', 'notified_at' => '2026-12-09'])->assertOk()->json();
        $this->assertNotNull($r['notice']);
        $this->assertSame(['dismissal_indemnity', 'notice_indemnity'], array_slice(array_column($r['finance']['to_compute'], 'key'), 2));
        $this->assertFalse($r['finance']['final'], 'never a final pay statement');
        $body = ['end_kind' => 'dismissal', 'termination_date' => '2027-03-31', 'interview_at' => '2026-12-02', 'notified_at' => '2026-12-09', 'reason' => 'Insuffisance'];
        $dep = $this->api('POST', "workforce/employees/{$this->e->id}/departure", $body)->assertOk()->json('departure');
        $this->assertSameJsonContent(['interview_at' => '2026-12-02', 'notified_at' => '2026-12-09'], $dep['details']);
        $this->assertSame([['key' => 'interview_held', 'done' => true], ['key' => 'letter_notified', 'done' => true], ['key' => 'final_pay', 'done' => false]], $dep['validations']);
    }

    public function test_a_conventional_break_stays_pending_until_approval_then_is_corrected_with_a_trace(): void
    {
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", ['end_kind' => 'conventional_break', 'termination_date' => '2027-02-15', 'agreement_signed_at' => '2026-12-08', 'reason' => 'Accord'])
            ->assertOk()->assertJsonPath('departure.validations.0', ['key' => 'homologation', 'done' => false]);
        $this->api('PUT', "workforce/employees/{$this->e->id}/departure", ['homologation_at' => '2027-01-20'])->assertOk()->assertJsonPath('departure.validations.0', ['key' => 'homologation', 'done' => true]);
        $this->assertSame('2026-12-08', $this->e->fresh()->metadata['departure']['details']['agreement_signed_at'], 'facts kept through the correction');
        $this->assertSame(1, DB::table('company_audit_logs')->where('action', 'employee.departure_corrected')->count());
    }

    public function test_the_pay_basis_is_shown_only_with_the_compensation_permission_and_no_amount_is_invented(): void
    {
        $owner = $this->preview(['end_kind' => 'resignation', 'termination_date' => '2027-01-31'])->json('finance');
        $pay = collect($owner['known'])->firstWhere('key', 'pay_basis');
        $this->assertSame(250000, $pay['value']['base_salary_cents']);
        $this->assertSame(['seniority', 'leave_balance', 'pay_basis'], array_column($owner['known'], 'key'));
        $this->assertSame([], array_filter(array_column($owner['to_compute'], 'amount')), 'items to compute carry no amount');

        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'hr941', 'name' => 'HR', 'is_system' => false, 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.manage', 'workforce.view_all'])->pluck('id')->all());
        $hr = User::factory()->create();
        Membership::create(['user_id' => $hr->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $restricted = collect($this->preview(['end_kind' => 'resignation', 'termination_date' => '2027-01-31'], $hr)->assertOk()->json('finance.known'))->firstWhere('key', 'pay_basis');
        $this->assertNull($restricted['value']);
        $this->assertTrue($restricted['restricted']);

        $viewer = User::factory()->create();
        $vr = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'v941', 'name' => 'V', 'is_system' => false, 'is_administrative' => false]);
        $vr->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        Membership::create(['user_id' => $viewer->id, 'company_id' => $this->co->id, 'role' => 'user', 'company_role_id' => $vr->id]);
        $this->preview(['end_kind' => 'resignation'], $viewer)->assertForbidden(); // no HR management right : no assistant
    }

    public function test_the_preview_writes_nothing_and_shift_cancellation_happens_only_at_the_date(): void
    {
        $this->presenceShift($this->e, '2027-01-05', '09:00', '12:00');
        $logs = DB::table('company_audit_logs')->count();
        $stamp = $this->e->fresh()->updated_at;
        $r = $this->preview(['end_kind' => 'other', 'termination_date' => '2026-12-31'])->assertOk()->json('impacts');
        $this->assertSame(1, $r['shifts_after']['count']);
        $this->assertSame($logs, DB::table('company_audit_logs')->count());
        $this->assertEquals($stamp, $this->e->fresh()->updated_at);
        $this->api('POST', "workforce/employees/{$this->e->id}/departure", ['end_kind' => 'other', 'termination_date' => '2026-12-31', 'reason' => 'x', 'cancel_future_shifts' => true])->assertOk();
        $this->assertSame(0, Shift::withoutGlobalScopes()->where('employee_id', $this->e->id)->where('status', 'cancelled')->count(), 'not before the date');
        Carbon::setTestNow('2027-01-01');
        app(DepartureService::class)->applyDue($this->co->id);
        $this->assertSame(1, Shift::withoutGlobalScopes()->where('employee_id', $this->e->id)->where('status', 'cancelled')->count());
        $this->assertSame(1, $this->e->fresh()->metadata['departure']['shifts_cancelled']);
    }
}
