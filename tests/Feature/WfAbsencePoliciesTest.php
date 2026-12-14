<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Absences\AbsenceFileService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Finalisation 2 (ADR-908) — Company absence types and their policy ; the three independent dimensions of an absence
 * (nature, authorization, justification) ; documents (versions, review, content for the person and HR only) ; extra
 * request by a manager ; deadlines → reminder, LATE (never unjustified) ; extension ; stoppage / AT-MP file ; a Market
 * floor never weakened. Delays used here are COMPANY choices of the test, never legal values.
 */
class WfAbsencePoliciesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id, 'X-Locale' => 'fr']);
    }

    private function company(): void
    {
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Modules\ModuleRegistry::clearCache();
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        app()->setLocale('fr');
    }

    private function type(array $d): LeaveType
    {
        $id = $this->api()->postJson('/api/workforce/leaves/types', $d + ['code' => strtoupper(substr($d['category'], 0, 6)).rand(10, 99), 'accrual_mode' => 'none'])->assertCreated()->json('id');

        return LeaveType::query()->find($id);
    }

    private function person(string $name, ?int $managerId = null): array
    {
        $u = User::factory()->create();
        $none = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'e'.uniqid(), 'name' => 'Salarié']);
        $none->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.leave_request'])->pluck('id')->all());
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $none->id]);

        return [$this->presenceEmployee($name, $managerId, true, $u), $u];
    }

    private function manager(): array
    {
        $u = User::factory()->create();
        $r = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'm'.uniqid(), 'name' => 'Manager', 'is_administrative' => true]);
        $r->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.leave_approve', 'workforce.leave_request'])->pluck('id')->all());
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $r->id]);

        return [$this->presenceEmployee('Chef', null, true, $u), $u];
    }

    private function declare(int $empId, array $d, ?User $by = null)
    {
        return $this->api($by)->postJson("/api/workforce/employees/{$empId}/workday/absence", $d + ['reason' => 'Déclaration de recette']);
    }

    public function test_the_company_catalogue_its_policy_archive_and_durations(): void
    {
        $this->company();
        $t = $this->type(['name' => 'Rendez-vous médical', 'category' => 'medical_appointment', 'durations' => ['partial'], 'justification_policy' => 'optional', 'counting_unit' => 'minutes']);
        $this->assertSame(['medical_appointment', ['partial'], 'optional', 'minutes'], [$t->category, $t->durations, $t->justification_policy, $t->counting_unit]);
        [$e] = $this->person('Ana');
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->declare($e->id, ['date' => '2026-11-23', 'leave_type_id' => $t->id])->assertStatus(422); // a full day is not allowed by this type
        $this->declare($e->id, ['date' => '2026-11-23', 'from' => '10:00', 'to' => '10:15', 'leave_type_id' => $t->id])->assertCreated(); // 15 minutes
        $this->api()->deleteJson("/api/workforce/leaves/types/{$t->id}")->assertOk()->assertJsonPath('archived', true);
        $this->assertNotNull($t->fresh()->archived_at, 'a used type is archived, never deleted');
        $this->declare($e->id, ['date' => '2026-11-24', 'from' => '10:00', 'to' => '10:15', 'leave_type_id' => $t->id])->assertStatus(422);
        $this->api()->getJson('/api/workforce/leaves/type-templates')->assertNotFound(); // ADR-962.69 (C4) : unused endpoint removed (no consumer)
    }

    /** Recipe G — the drawer sends an EMPTY annual entitlement for a type without accrual : it was a 500 (NOT NULL column). */
    public function test_a_type_without_accrual_and_empty_amounts_is_created(): void
    {
        $this->company();
        $this->api()->postJson('/api/workforce/leaves/types', ['code' => 'GRDV', 'name' => 'Rendez-vous', 'accrual_mode' => 'none', 'annual_entitlement_hundredths' => null,
            'carry_over_hundredths' => null, 'category' => 'medical_appointment', 'durations' => ['partial'], 'counting_unit' => 'minutes', 'justification_policy' => 'optional'])
            ->assertCreated()->assertJsonPath('annual_entitlement_hundredths', 0);
    }

    public function test_a_market_floor_is_never_weakened_by_the_company(): void
    {
        $this->company();
        $v = ['sickness' => ['justification' => 'required']]; // TEST FIXTURE value (not a legal one)
        \App\Core\Markets\MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'absence_category_floor', 'value' => $v,
            'effective_from' => '2020-01-01', 'source' => 'test', 'reference' => 'fixture', 'review_status' => 'validated', 'reviewed_value' => $v]);
        $this->api()->postJson('/api/workforce/leaves/types', ['code' => 'MAL', 'name' => 'Maladie', 'accrual_mode' => 'none', 'category' => 'sickness', 'justification_policy' => 'optional'])
            ->assertStatus(422)->assertJsonValidationErrors('justification_policy');
        $t = $this->type(['name' => 'Maladie', 'category' => 'sickness', 'justification_policy' => 'required']);
        $this->assertSame('required', app(AbsenceFileService::class)->policy($t)['justification']);
    }

    // Cadrage F P0 — the scheduled sweep marks nothing late and reminds no one while the Workforce module is inactive
    public function test_the_justification_sweep_skips_a_company_whose_module_is_inactive(): void
    {
        $this->company();
        [$boss, $mgr] = $this->manager();
        [$e] = $this->person('Sami', $boss->id);
        $sick = $this->type(['name' => 'Maladie', 'category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 24]);
        Carbon::setTestNow('2026-11-20 10:00:00');
        $s = LeaveRequest::query()->find($this->declare($e->id, ['date' => '2026-11-24', 'leave_type_id' => $sick->id], $mgr)->json('leave_request_id'));
        $this->assertSame('expected', $s->justification_status);

        $reasons = \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->co->id)->where('module_key', 'workforce')->get();
        \App\Core\Modules\CompanyModuleActivationReason::whereIn('id', $reasons->pluck('id'))->delete();
        Carbon::setTestNow('2026-11-22 10:00:00'); // past the deadline
        $this->artisan('workforce:sweep-absence-justifications')->assertSuccessful();
        $this->assertSame(['expected', null], [$s->fresh()->justification_status, $s->fresh()->justification_reminded_at], 'inactive module : untouched');

        $reasons->each(fn ($r) => \App\Core\Modules\CompanyModuleActivationReason::create($r->only(['company_id', 'module_key', 'reason', 'source_module_key'])));
        $before = \App\Core\Notifications\NotificationEvent::where('topic_key', 'like', 'workforce.absence_justification_%')->count();
        $this->artisan('workforce:sweep-absence-justifications')->assertSuccessful();
        $this->assertSame('late', $s->fresh()->justification_status, 'reactivated : the REAL state is set (still in the absence queue)');
        $this->assertSame($before, \App\Core\Notifications\NotificationEvent::where('topic_key', 'like', 'workforce.absence_justification_%')->count(),
            'ADR-965.1 : a deadline passed during the interruption is not notified after the fact');
        $this->assertSame('2026-11-21 10:00:00', $s->fresh()->justification_due_at->format('Y-m-d H:i:s'), 'original deadline kept');

        // a NEW absence after the resumption follows the normal cycle (notified)
        Carbon::setTestNow('2026-11-23 10:00:00');
        $n = LeaveRequest::query()->find($this->declare($e->id, ['date' => '2026-11-25', 'leave_type_id' => $sick->id], $mgr)->json('leave_request_id'));
        Carbon::setTestNow('2026-11-24 11:00:00');
        $this->artisan('workforce:sweep-absence-justifications')->assertSuccessful();
        $this->assertSame('late', $n->fresh()->justification_status);
        $this->assertGreaterThan($before, \App\Core\Notifications\NotificationEvent::where('topic_key', 'workforce.absence_justification_late')->count());
    }

    public function test_three_dimensions_documents_review_late_and_replacement(): void
    {
        $this->company();
        [$boss, $mgr] = $this->manager();
        [$e, $u] = $this->person('Sami', $boss->id);
        $sick = $this->type(['name' => 'Maladie', 'category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 24, 'extendable' => true]);
        $auth = $this->type(['name' => 'Absence autorisée', 'category' => 'authorized', 'justification_policy' => 'none']);
        Carbon::setTestNow('2026-11-20 10:00:00');
        // authorized without document ; then the manager asks one exceptionally (reason, traced)
        $a = LeaveRequest::query()->find($this->declare($e->id, ['date' => '2026-11-23', 'leave_type_id' => $auth->id], $mgr)->assertCreated()->json('leave_request_id'));
        $this->assertSame(['authorized', 'not_required'], [$a->authorization_status, $a->justification_status]);
        $this->api($mgr)->postJson("/api/workforce/absences/{$a->id}/request-document", ['reason' => 'Absence répétée, merci de fournir une convocation', 'delay_hours' => 48])->assertOk()
            ->assertJsonPath('file.justification', 'expected');
        // sickness : document expected (company delay 24 h), recorded at once
        $s = LeaveRequest::query()->find($this->declare($e->id, ['date' => '2026-11-24', 'leave_type_id' => $sick->id], $mgr)->json('leave_request_id'));
        $this->assertSame(['authorized', 'expected', '2026-11-21 10:00:00'], [$s->authorization_status, $s->justification_status, $s->justification_due_at->format('Y-m-d H:i:s')]);
        // reminder at 3/4 of the delay, LATE at the deadline — never an unjustified absence ; idempotent
        $svc = app(AbsenceFileService::class);
        $this->assertSame(['reminded' => 1, 'late' => 0], array_intersect_key($svc->sweep($this->co, CarbonImmutable::parse('2026-11-21 04:30:00')), ['reminded' => 1, 'late' => 1]) + ['late' => 0]);
        $svc->sweep($this->co, CarbonImmutable::parse('2026-11-21 11:00:00'));
        $this->assertSame(['late', 'authorized'], [$s->fresh()->justification_status, $s->fresh()->authorization_status]);
        $this->assertSame(['reminded' => 0, 'late' => 0], $svc->sweep($this->co, CarbonImmutable::parse('2026-11-21 12:00:00')));
        // sent after the deadline, refused, replaced, accepted ; the manager never reads the content
        Carbon::setTestNow('2026-11-22 09:00:00');
        $d1 = $this->api($u)->post("/api/workforce/absences/{$s->id}/documents", ['file' => UploadedFile::fake()->create('arret.pdf', 30, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('document.id');
        $this->assertSame(['submitted', true], [$s->fresh()->justification_status, $s->fresh()->justification_late_at !== null]);
        $this->api($mgr)->get("/api/workforce/absences/{$s->id}/documents/{$d1}")->assertStatus(403);
        $this->api($u)->get("/api/workforce/absences/{$s->id}/documents/{$d1}")->assertOk();
        $this->api()->postJson("/api/workforce/absences/{$s->id}/documents/{$d1}/review", ['accept' => false, 'reason' => 'Document illisible'])->assertOk()->assertJsonPath('file.justification', 'refused');
        $d2 = $this->api($u)->post("/api/workforce/absences/{$s->id}/documents", ['file' => UploadedFile::fake()->create('arret-lisible.pdf', 30, 'application/pdf'), 'kind' => 'replacement'], ['Accept' => 'application/json'])->json('document.id');
        $this->api()->postJson("/api/workforce/absences/{$s->id}/documents/{$d2}/review", ['accept' => true])->assertOk()->assertJsonPath('file.justification', 'accepted');
        $file = $this->api($u)->getJson("/api/workforce/absences/{$s->id}")->assertOk()->json();
        $this->assertSame(['initial', 'replacement'], array_column($file['documents'], 'kind'));
        $this->assertContains('document_refused', array_column($file['events'], 'event'));
        $this->assertNull($this->api($mgr)->getJson("/api/workforce/absences/{$s->id}")->json('documents.0.name'), 'a manager sees the status, never the file');
        // extension, by the person
        $x = $this->api($u)->postJson("/api/workforce/absences/{$s->id}/extend", ['date_to' => '2026-11-27', 'reason' => 'Prolongation'])->assertCreated()->json('extension');
        $this->assertSame(['2026-11-25', '2026-11-27', $s->id, 'expected'], [$x['date_from'], $x['date_to'], $x['extends'], $x['justification']]);
        $this->assertFalse(\App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('qualification', 'unjustified_absence')->exists());
    }

    public function test_unauthorized_then_regularized_and_the_work_accident_file(): void
    {
        $this->company();
        [$boss, $mgr] = $this->manager();
        [$e, $u] = $this->person('Rami', $boss->id);
        $un = $this->type(['name' => 'Absence non autorisée / à examiner', 'category' => 'unauthorized']);
        $at = $this->type(['name' => 'Accident du travail', 'category' => 'work_accident', 'justification_policy' => 'required']);
        Carbon::setTestNow('2026-11-20 10:00:00');
        $l = LeaveRequest::query()->find($this->declare($e->id, ['date' => '2026-11-23', 'leave_type_id' => $un->id], $mgr)->json('leave_request_id'));
        $this->assertSame('to_review', $l->authorization_status, 'to review, never already « unjustified »');
        $this->api($mgr)->postJson("/api/workforce/absences/{$l->id}/authorization", ['status' => 'authorized', 'reason' => 'Explication reçue, régularisée'])->assertOk()->assertJsonPath('file.authorization', 'authorized');
        $this->api($u)->postJson("/api/workforce/absences/{$l->id}/authorization", ['status' => 'authorized', 'reason' => 'moi-même'])->assertStatus(403);
        $w = LeaveRequest::query()->find($this->declare($e->id, ['date' => '2026-11-24', 'leave_type_id' => $at->id], $mgr)->json('leave_request_id'));
        $this->api()->putJson("/api/workforce/absences/{$w->id}/stoppage", ['accident_date' => '2026-11-24', 'accident_place' => 'Quai de chargement', 'circumstances' => 'Chute d\'un colis',
            'formalities' => ['accident_declaration' => ['status' => 'done', 'done_on' => '2026-11-25', 'reference' => 'Déclaration faite hors Leezr']]])->assertOk();
        $file = $this->api()->getJson("/api/workforce/absences/{$w->id}")->json();
        $this->assertSame(['accident_declaration', 'salary_certificate', 'dsn_event'], $file['stoppage']['formalities']);
        $this->assertNull($file['stoppage']['deadlines']['accident_declaration']['due'], 'no validated Market delay : not determinable, never invented');
        $this->assertSame('done', $file['stoppage']['data']['formalities']['accident_declaration']['status']);
        $this->assertNull($this->api($mgr)->getJson("/api/workforce/absences/{$w->id}")->json('stoppage'), 'the stoppage file is HR only');
    }

    /** ADR-959.7 — configuring a non-statutory type through the drawer : its stated start month, a bounded catch-up of that type only. */
    public function test_configuring_a_non_statutory_type_states_its_start_month_and_catches_up_once(): void
    {
        $this->company();
        Carbon::setTestNow('2026-05-20 12:00:00');
        [$e] = $this->person('Rtt');
        $t = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'RTTX', 'name' => 'RTT', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1200,
            'enabled' => true, 'metadata' => ['legal_basis' => 'collective_agreement', 'acquisition' => ['status' => 'to_configure']]]);
        Carbon::setTestNow('2026-08-10 12:00:00');
        // M-D.1 : the Company states its agreement's figure (fictitious 12 days) — opening without it is refused
        $body = ['category' => 'authorized', 'justification_policy' => 'none', 'durations' => ['full'], 'counting_unit' => 'days', 'annual_entitlement_hundredths' => 1200];
        $this->api()->putJson("/api/workforce/leaves/types/{$t->id}", array_diff_key($body, ['annual_entitlement_hundredths' => 1]) + ['acquisition_from' => '2026-06'])
            ->assertUnprocessable()->assertJsonValidationErrors('annual_entitlement_hundredths');
        $this->api()->putJson("/api/workforce/leaves/types/{$t->id}", $body + ['acquisition_from' => '2026-09'])->assertUnprocessable();
        $this->api()->putJson("/api/workforce/leaves/types/{$t->id}", $body + ['acquisition_from' => '2026-06'])->assertOk();
        $this->assertSame('2026-06', $t->fresh()->metadata['acquisition']['from']);
        $credits = fn () => \App\Core\Workforce\LeaveLedgerEntry::where('employee_id', $e->id)->where('leave_type_id', $t->id)->where('entry_type', 'accrual')->orderBy('period_key')->pluck('period_key')->all();
        $this->assertSame(['2026-06', '2026-07'], $credits(), 'June and July (over) ; August is the running month');
        $this->api()->putJson("/api/workforce/leaves/types/{$t->id}", $body + ['acquisition_from' => '2026-01'])->assertOk(); // a later edit
        $this->assertSame('2026-06', $t->fresh()->metadata['acquisition']['from'], 'the configured start is not rewritten by a policy edit');
        $this->assertSame(['2026-06', '2026-07'], $credits());
    }

    /** M-D.1 — RTT : no figure proposed ; 0 is a decision ; a figure nobody decided is shown « to review », balances untouched */
    public function test_m_d1_an_agreement_type_figure_is_the_companys_decision(): void
    {
        $this->company();
        Carbon::setTestNow('2026-05-20 12:00:00');
        \Database\Seeders\LeaveTypeSeeder::seedForCompany($this->co->id, 'FR');
        $rtt = LeaveType::query()->where('company_id', $this->co->id)->where('code', 'rtt')->firstOrFail();
        $this->assertSame(0, (int) $rtt->annual_entitlement_hundredths, 'no figure proposed by the reference list');
        $this->assertStringNotContainsString('12 jours', (string) $rtt->description);
        $this->assertSame('to_decide', \App\Modules\Workforce\Absences\AbsencePolicyReview::state($rtt)['entitlement']['status']);
        $cp = LeaveType::query()->where('company_id', $this->co->id)->where('code', 'annual_leave')->firstOrFail();
        $this->assertNull(\App\Modules\Workforce\Absences\AbsencePolicyReview::state($cp)['entitlement'], 'a statutory figure is not the Company\'s');

        $body = ['category' => 'authorized', 'justification_policy' => 'none', 'durations' => ['full'], 'counting_unit' => 'days'];
        // 0 is a decision : acquisition open, nothing acquired, the decision recorded
        $this->api()->putJson("/api/workforce/leaves/types/{$rtt->id}", $body + ['annual_entitlement_hundredths' => 0])->assertOk();
        $state = \App\Modules\Workforce\Absences\AbsencePolicyReview::state($rtt->fresh());
        $this->assertSame(['configured', 'decided', 0], [$state['acquisition']['status'], $state['entitlement']['status'], $state['entitlement']['annual_hundredths']]);

        // a new agreement : the figure changes, audited before → after
        $this->api()->putJson("/api/workforce/leaves/types/{$rtt->id}", $body + ['annual_entitlement_hundredths' => 1000])->assertOk();
        $this->assertSame(1000, (int) $rtt->fresh()->annual_entitlement_hundredths);
        $log = \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()->where('action', 'leave_type.entitlement_decided')->latest('id')->firstOrFail();
        $this->assertSame([0, 1000], [$log->metadata['before_hundredths'], $log->metadata['after_hundredths']]);

        // a statutory type's figure stays refused
        $this->api()->putJson("/api/workforce/leaves/types/{$cp->id}", ['annual_entitlement_hundredths' => 9900])->assertUnprocessable();
    }

    public function test_m_d1_a_historical_figure_nobody_decided_is_shown_to_review_and_never_changed(): void
    {
        $this->company();
        $t = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'rtt', 'name' => 'RTT', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1200,
            'is_system' => true, 'enabled' => true, 'metadata' => ['legal_basis' => 'collective_agreement', 'acquisition' => ['status' => 'configured', 'from' => '2026-01']]]);
        $state = \App\Modules\Workforce\Absences\AbsencePolicyReview::state($t);
        $this->assertSame(['to_review', 1200], [$state['entitlement']['status'], $state['entitlement']['annual_hundredths']]);
        $this->assertSame(1200, (int) $t->fresh()->annual_entitlement_hundredths, 'reading never rewrites');
    }

    public function test_m_d1_a_type_confirmed_before_adr_959_6_without_legal_basis_is_recognised(): void
    {
        $this->company();
        $t = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'rtt', 'name' => 'RTT', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1200,
            'is_system' => true, 'market_key' => 'FR', 'enabled' => true, 'metadata' => ['policy' => ['status' => 'confirmed']]]);
        $this->assertSame('to_review', \App\Modules\Workforce\Absences\AbsencePolicyReview::state($t)['entitlement']['status']);
    }

    public function test_m_d2_an_agreement_type_is_closed_only_by_the_companys_stated_end_of_period(): void
    {
        $this->company();
        Carbon::setTestNow('2027-01-05 09:00:00');
        $e = $this->presenceEmployee('Rtt');
        $rtt = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'rtt', 'name' => 'RTT', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1000,
            'is_system' => true, 'market_key' => 'FR', 'enabled' => true, 'metadata' => ['legal_basis' => 'collective_agreement', 'acquisition' => ['status' => 'configured', 'from' => '2026-01']]]);
        \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->co->id, employeeId: $e->id, leaveTypeId: $rtt->id, amount: 600,
            entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026-06', correlationId: 'c', idempotencyKey: 'rtt-a');
        $svc = app(\App\Modules\Workforce\Leave\LeavePeriodClosingService::class);
        $bal = fn (?int $y = null) => \App\Core\Workforce\Services\LeaveLedger::computeBalance($this->co->id, $e->id, $rtt->id, $y)['available'];

        // no stated policy : never closed, nothing lost — even when applying
        $this->assertSame('to_decide', \App\Modules\Workforce\Absences\AbsencePolicyReview::state($rtt)['period_end']['status']);
        $this->assertSame(['RTT'], $svc->close($this->co->id, 2026, false)['skipped_types']);
        $svc->close($this->co->id, 2026, true);
        $this->assertSame(600, $bal(2026));

        // a cap configured before M-D.2 without a recorded decision : shown to review, still not applied
        $rtt->forceFill(['carry_over_hundredths' => 500])->save();
        $this->assertSame('to_review', \App\Modules\Workforce\Absences\AbsencePolicyReview::state($rtt->fresh())['period_end']['status']);
        $this->assertSame(['RTT'], $svc->close($this->co->id, 2026, false)['skipped_types']);

        // the Company states its agreement's end of period : 2 days carried until March — audited
        $this->api()->putJson("/api/workforce/leaves/types/{$rtt->id}", ['period_end' => ['carry_over_hundredths' => 200, 'carry_over_deadline_month' => 3]])->assertOk();
        $state = \App\Modules\Workforce\Absences\AbsencePolicyReview::state($rtt->fresh())['period_end'];
        $this->assertSame(['decided', 200, 3, $this->owner->id], [$state['status'], $state['carry_over_hundredths'], $state['deadline_month'], $state['decided_by']]);
        $log = \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()->where('action', 'leave_type.period_end_decided')->firstOrFail();
        $this->assertSame(['to_review', 200], [$log->metadata['before']['status'], $log->metadata['after']['carry_over_hundredths']]);

        // the Market's paid-leave rules are not validated : the agreement type is closed on the Company's policy all the same
        $sim = $svc->close($this->co->id, 2026, false);
        $this->assertSame('blocked', $sim['gate']['status']);
        $row = collect($sim['rows'])->firstWhere('type', 'rtt');
        $this->assertSame([600, 200, 400, 'company_policy', false], [$row['available'], $row['carried'], $row['expired'], $row['basis'], $row['hypothetical']]);
        $svc->close($this->co->id, 2026, true);
        $svc->close($this->co->id, 2026, true); // replay : nothing more
        $this->assertSame([0, 200], [$bal(2026), $bal(2027)]);
        Carbon::setTestNow('2027-04-02 09:00:00');
        $svc->expireCarried($this->co->id, 2027, true);
        $this->assertSame(0, $bal(2027), 'carried and unused after March : expired, as the agreement states');

        // a statutory type's end of period is never a Company decision
        $cp = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'annual_leave', 'name' => 'Congés payés', 'accrual_mode' => 'monthly',
            'annual_entitlement_hundredths' => 2500, 'is_system' => true, 'market_key' => 'FR', 'enabled' => true, 'metadata' => ['legal_basis' => 'statutory']]);
        $this->api()->putJson("/api/workforce/leaves/types/{$cp->id}", ['period_end' => ['carry_over_hundredths' => 0]])->assertUnprocessable();
    }

    public function test_m_d2_zero_carried_is_a_decision_and_a_statutory_type_stays_behind_the_legal_gate(): void
    {
        $this->company();
        Carbon::setTestNow('2027-01-05 09:00:00');
        $e = $this->presenceEmployee('Zero');
        $rtt = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'rtt', 'name' => 'RTT', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 1000,
            'is_system' => true, 'market_key' => 'FR', 'enabled' => true, 'metadata' => ['legal_basis' => 'collective_agreement', 'acquisition' => ['status' => 'configured', 'from' => '2026-01']]]);
        $cp = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 2400,
            'enabled' => true, 'carry_over_hundredths' => 500]);
        foreach ([[$rtt, 300], [$cp, 900]] as [$t, $n]) {
            \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->co->id, employeeId: $e->id, leaveTypeId: $t->id, amount: $n,
                entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026-06', correlationId: 'c', idempotencyKey: "z-{$t->id}");
        }
        $this->api()->putJson("/api/workforce/leaves/types/{$rtt->id}", ['period_end' => ['carry_over_hundredths' => 0]])->assertOk();
        $svc = app(\App\Modules\Workforce\Leave\LeavePeriodClosingService::class);
        $rows = collect($svc->close($this->co->id, 2026, false)['rows'])->keyBy('type');
        $this->assertSame([0, 300], [$rows['rtt']['carried'], $rows['rtt']['expired']], 'nothing carried : the Company\'s decision');
        $this->assertTrue($rows['CP']['hypothetical'], 'paid leave stays a hypothesis without validated rules');
        try {
            $svc->close($this->co->id, 2026, true);
            $this->fail('a statutory type was closed without validated rules');
        } catch (\DomainException) {
        }
        $this->assertSame(0, \App\Core\Workforce\LeaveLedgerEntry::where('idempotency_key', 'LIKE', 'close:%')->count(), 'refused BEFORE anything is written');
    }
}
