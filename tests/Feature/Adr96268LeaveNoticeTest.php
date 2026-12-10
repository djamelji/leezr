<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyRole;
use App\Core\Audit\CompanyAuditLog;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Absences\AbsencePolicyReview;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-962.68 — paid leave policy :
 *  P1 the Company's minimal notice to FILE a request (calendar days, 0 = none) : refused when the person asks for
 *     themself too late (whatever the route), allowed for HR / a manager with a warning and an audit ;
 *  P2 an ordinary paid leave is proposed « no supporting document » ; other natures stay a decision.
 */
class Adr96268LeaveNoticeTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;
    private User $owner;
    private User $person;
    private Employee $employee;
    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Notification::fake();
        Carbon::setTestNow('2026-06-15 10:00:00');
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave']]);
        $this->company = Company::create(['name' => 'A', 'slug' => 'c-a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->company);
        foreach (['workforce', 'workforce_leave'] as $m) {
            CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->company->id, 'module_key' => $m], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);

        $staff = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'staff', 'name' => 'Staff', 'is_administrative' => false]);
        $staff->syncPermissionsSafe(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.leave_request'])->pluck('id')->all());
        $this->person = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->person->id, 'role' => 'user', 'company_role_id' => $staff->id]);
        $this->employee = Employee::create(['company_id' => $this->company->id, 'user_id' => $this->person->id, 'first_name' => 'Karim', 'last_name' => 'Mansour',
            'email' => 'karim@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $this->actingAs($this->owner);
        $c = app(CreateContractUseCase::class)->execute(employee: $this->employee, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0, baseSalaryCents: 380000);
        app(ActivateContractUseCase::class)->execute($c);
        LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->delete();
        $this->type = LeaveType::create(['company_id' => $this->company->id, 'code' => 'unpaid', 'name' => 'Congé sans solde', 'accrual_mode' => 'none',
            'annual_entitlement_hundredths' => 0, 'requires_approval' => true, 'is_paid' => false, 'enabled' => true, 'min_notice_days' => 14]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $u)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    private function body(string $from): array
    {
        return ['leave_type_id' => $this->type->id, 'date_from' => $from, 'date_to' => $from, 'days_count_hundredths' => 100];
    }

    public function test_the_person_cannot_request_for_themself_later_than_the_company_notice(): void
    {
        // 10 days ahead, 14 asked : refused with the earliest date, on the personal route AND the shared one
        $this->as($this->person)->postJson('/api/workforce/me/leaves', $this->body('2026-06-25'))->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '14 jours') && str_contains($m, '29 juin 2026'));
        $this->as($this->person)->postJson('/api/workforce/leaves', $this->body('2026-06-25') + ['employee_id' => $this->employee->id])->assertStatus(422);
        $this->assertSame(0, LeaveRequest::withoutGlobalScopes()->where('employee_id', $this->employee->id)->count());

        // exactly 14 days ahead : accepted, no warning
        $ok = $this->as($this->person)->postJson('/api/workforce/me/leaves', $this->body('2026-06-29'))->assertCreated();
        $this->assertNull($ok->json('notice_warning'));
    }

    public function test_hr_may_enter_a_late_request_which_is_flagged_and_audited(): void
    {
        $res = $this->as($this->owner)->postJson('/api/workforce/leaves', $this->body('2026-06-17') + ['employee_id' => $this->employee->id])->assertCreated();
        $this->assertSame(['required_days' => 14, 'given_days' => 2], $res->json('notice_warning'));
        $log = CompanyAuditLog::where('company_id', $this->company->id)->where('action', 'leave.filed_late')->first();
        $this->assertNotNull($log);
        $this->assertSame(14, $log->metadata['required_days']);
        $this->assertSame(2, $log->metadata['given_days']);
    }

    public function test_an_extension_filed_by_the_person_respects_the_notice_a_manager_one_does_not(): void
    {
        $this->type->update(['extendable' => true, 'category' => 'personal']);
        $leave = LeaveRequest::withoutGlobalScopes()->findOrFail($this->as($this->owner)->postJson('/api/workforce/leaves', $this->body('2026-06-16') + ['employee_id' => $this->employee->id])->assertCreated()->json('id'));
        $svc = app(\App\Modules\Workforce\Absences\AbsenceFileService::class);
        try {
            $svc->extend($leave, $this->person, '2026-06-18', 'encore deux jours', false);
            $this->fail('the person\'s own extension is a late request');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('14 jours', $e->getMessage());
        }
        $n = $svc->extend($leave, $this->owner, '2026-06-18', 'prolongation décidée', true);
        $this->assertSame($leave->id, (int) $n->extends_leave_request_id);
    }

    public function test_no_notice_by_default_and_the_setting_is_a_company_policy_field(): void
    {
        $this->type->update(['min_notice_days' => 0]);
        $this->as($this->person)->postJson('/api/workforce/me/leaves', $this->body('2026-06-16'))->assertCreated();

        $this->as($this->owner)->putJson("/api/workforce/leaves/types/{$this->type->id}", ['min_notice_days' => 21])->assertOk();
        $this->assertSame(21, $this->type->fresh()->min_notice_days);
        $this->as($this->owner)->putJson("/api/workforce/leaves/types/{$this->type->id}", ['min_notice_days' => -1])->assertStatus(422);
    }

    public function test_an_ordinary_paid_leave_is_proposed_without_supporting_document(): void
    {
        $paid = LeaveType::create(['company_id' => $this->company->id, 'code' => 'annual_leave', 'name' => 'Congés payés', 'accrual_mode' => 'monthly',
            'annual_entitlement_hundredths' => 2500, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true]);
        $sick = LeaveType::create(['company_id' => $this->company->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'accrual_mode' => 'none',
            'annual_entitlement_hundredths' => 0, 'requires_approval' => true, 'is_paid' => false, 'enabled' => true]);

        $this->assertSame('none', AbsencePolicyReview::state($paid)['proposal']['justification_policy']);
        $this->assertNull(AbsencePolicyReview::state($sick)['proposal']['justification_policy'], 'other natures stay a decision');
        $this->assertNull($paid->fresh()->justification_policy, 'a proposal is never written without confirmation');
    }
}
