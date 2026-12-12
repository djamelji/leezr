<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Acts\ActRecord;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Workforce finalisation Lot 1 (ADR-907) — four distinct dimensions (status, regime, tracking, pay) and the universal
 * acts engine : catalogue, dated rates (person > position > company), declaration, duplicates, decisions never by
 * oneself, contest, cancel, rectification, exports split salaried / independents, tenant isolation.
 */
class WfLot1ActsTest extends TestCase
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

    private function person(string $name, ?string $status = null, ?int $jobRole = null, string $contractType = 'cdi'): Employee
    {
        $u = User::factory()->create();
        $none = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'emp'.uniqid(), 'name' => 'Salarié']);
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $none->id]);
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'L1', 'email' => uniqid().'@co.test', 'status' => 'active',
            'hire_date' => '2026-01-01', 'user_id' => $u->id, 'job_role_id' => $jobRole, 'employee_number' => 'L1-'.$name]);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", ['contract_type' => $contractType, 'start_date' => '2026-01-01', 'work_model_key' => 'horaire', 'weekly_hours' => 35])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();
        if ($status) {
            $this->api()->putJson("/api/workforce/employees/{$e->id}/worker-status", ['worker_status' => $status])->assertOk();
        }

        return $e->fresh();
    }

    private function manager(array $permissions, array $team, bool $administrative = false): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr'.uniqid(), 'name' => 'Manager', 'is_administrative' => $administrative]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $me = Employee::create(['company_id' => $this->co->id, 'first_name' => 'Chef', 'last_name' => 'L1', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'user_id' => $u->id]);
        foreach ($team as $e) {
            $e->forceFill(['manager_id' => $me->id])->save();
        }

        return $u;
    }

    /** A salon / delivery company : catalogue, rates, policies (clock + acts ; acts only). */
    private function setUpCompany(): array
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-01 09:00:00'); // policies set up on 1 November (never retroactive) ; acts lived until the 10th
        app()->setLocale('fr');
        $clock = $this->api()->postJson('/api/workforce/time-policies', ['name' => 'Pointage', 'mode' => 'A', 'as_default' => true, 'validation' => 'manager'])->assertCreated()->json('policy.id');
        $mixed = $this->api()->postJson('/api/workforce/time-policies', ['name' => 'Pointage + actes', 'mode' => 'A', 'acts_tracking' => true, 'validation' => 'manager'])->assertCreated()->json('policy.id');
        $actsOnly = $this->api()->postJson('/api/workforce/time-policies', ['name' => 'Prestations', 'mode' => 'D', 'validation' => 'manager'])->assertCreated()->json('policy.id');
        $cut = $this->api()->postJson('/api/workforce/acts/types', ['name' => 'Coupe', 'unit' => 'coupe'])->assertCreated()->json('type.id');
        $delivery = $this->api()->postJson('/api/workforce/acts/types', ['name' => 'Livraison', 'unit' => 'livraison'])->assertCreated()->json('type.id');
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $cut, 'scope' => 'company', 'amount' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $delivery, 'scope' => 'company', 'amount' => 3, 'effective_from' => '2026-01-01'])->assertCreated();

        return compact('clock', 'mixed', 'actsOnly', 'cut', 'delivery');
    }

    private function assign(int $employeeId, int $policy): void
    {
        $this->api()->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $employeeId, 'policy_id' => $policy, 'effective_from' => now()->toDateString(), 'reason' => 'Recette Lot 1'])->assertSuccessful();
    }

    public function test_status_regime_tracking_and_pay_are_four_distinct_dimensions(): void
    {
        $k = $this->setUpCompany();
        $indep = $this->person('Indé', 'independent', contractType: 'freelance');
        $salaried = $this->person('Sala');
        $this->assign($indep->id, $k['actsOnly']);
        $this->assign($salaried->id, $k['actsOnly']);
        $i = TimePolicyResolver::at($indep->fresh(), '2026-11-10');
        $this->assertSame(['acts', true, 'independent', 'D'], [$i['tracking'], $i['acts'], $i['worker_status'], $i['mode']]);
        $s = TimePolicyResolver::at($salaried->fresh(), '2026-11-10');
        $this->assertSame(['clock', 'A', true], [$s['tracking'], $s['mode'], in_array('acts_only_for_salaried', $s['conflicts'], true)], 'tracking acts never removes the time tracking of a salaried person');
        $this->assertSame('horaire', $salaried->currentContract->work_model_key, 'the regime is untouched');
        // mixed : a salaried person punches AND declares acts (from the 2nd ; a policy is dated)
        Carbon::setTestNow('2026-11-02 09:00:00');
        $this->assign($salaried->id, $k['mixed']);
        $m = TimePolicyResolver::at($salaried->fresh(), '2026-11-10');
        $this->assertSame(['clock', true], [$m['tracking'], $m['acts']]);
        // a status incompatible with the contract is said
        $w = $this->api()->putJson("/api/workforce/employees/{$salaried->id}/worker-status", ['worker_status' => 'contractor'])->assertOk()->json('warnings');
        $this->assertContains('independent_with_employment_contract', $w);
    }

    public function test_dated_rates_person_over_position_over_company_and_priced_at_the_date_of_the_act(): void
    {
        $k = $this->setUpCompany();
        $stylist = JobRole::query()->create(['company_id' => $this->co->id, 'title' => 'Coiffeur']);
        $p = $this->person('Coif', jobRole: $stylist->id);
        $this->assign($p->id, $k['mixed']);
        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $k['cut'], 'scope' => 'job_role', 'scope_id' => $stylist->id, 'amount' => 6, 'effective_from' => '2026-11-05'])->assertCreated();
        $u = User::query()->find($p->user_id);
        $a = $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['cut'], 'date' => '2026-11-02', 'quantity' => 2])->assertCreated()->json('record');
        $this->assertSame([500, 1000], [$a['unit_amount_cents'], $a['total_cents']], 'the company rate in force on 2 November');
        $b = $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['cut'], 'date' => '2026-11-09', 'quantity' => 3])->assertCreated()->json('record');
        $this->assertSame(1800, $b['total_cents'], 'the position rate from 5 November');
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $k['cut'], 'scope' => 'employee', 'scope_id' => $p->id, 'amount' => 7, 'effective_from' => '2026-11-10'])->assertCreated();
        $c = $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['cut'], 'date' => '2026-11-10', 'quantity' => 1])->assertCreated()->json('record');
        $this->assertSame(700, $c['total_cents'], 'the person rate wins');
        // a later company rate closes the open one the day before : history kept
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $k['cut'], 'scope' => 'company', 'amount' => 5.5, 'effective_from' => '2026-12-01'])->assertCreated();
        $this->assertSame('2026-11-30', \App\Modules\Workforce\Acts\ActRate::query()->where('scope', 'company')->where('act_type_id', $k['cut'])->where('amount_cents', 500)->first()->effective_to->toDateString());
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $k['cut'], 'scope' => 'company', 'amount' => 9, 'effective_from' => '2026-11-15'])->assertStatus(422);
    }

    public function test_declare_duplicates_future_untracked_and_decisions_never_by_oneself(): void
    {
        $k = $this->setUpCompany();
        $d = $this->person('Livreur', 'independent', contractType: 'freelance');
        $this->assign($d->id, $k['actsOnly']);
        $other = $this->person('Pointeur'); // clock only, no acts
        Carbon::setTestNow('2026-11-10 09:00:00');
        $mgr = $this->manager(['workforce.view', 'workforce.timesheet_approve_team', 'workforce.time_manage'], [$d]);
        $u = User::query()->find($d->user_id);

        $r = $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-09', 'quantity' => 12, 'reference' => 'TOURNEE-0911'])->assertCreated()->json('record');
        $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-09', 'quantity' => 12, 'reference' => 'TOURNEE-0911'])->assertStatus(422)->assertJsonPath('errors.reference.0', fn ($m) => str_contains($m, 'doublon'));
        $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-11', 'quantity' => 1])->assertStatus(422);
        $this->assertTrue($this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-08', 'quantity' => 4])->assertCreated()->json('possible_duplicate') === false);
        $this->assertTrue($this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-08', 'quantity' => 4])->assertCreated()->json('possible_duplicate'));
        $ou = User::query()->find($other->user_id);
        $this->api($ou)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-09', 'quantity' => 1])->assertStatus(422)->assertJsonStructure(['errors' => ['acts']]);

        // the person never decides ; the manager approves ; the person contests ; the manager rectifies (new record)
        $this->api($u)->postJson("/api/workforce/acts/{$r['id']}/decide", ['approve' => true, 'version' => 0])->assertStatus(403);
        $ok = $this->api($mgr)->postJson("/api/workforce/acts/{$r['id']}/decide", ['approve' => true, 'version' => 0])->assertOk()->json('record');
        $this->assertSame(['approved', null], [$ok['status'], $ok['total_cents']], 'ADR-966.17 : this manager may not read pay');
        $this->assertSame(3600, ActRecord::query()->find($r['id'])->total_cents);
        $this->api($u)->postJson("/api/workforce/me/acts/{$r['id']}/contest", ['reason' => 'J\'ai fait 14 livraisons'])->assertOk()->assertJsonPath('record.status', 'contested');
        $fix = $this->api($mgr)->postJson("/api/workforce/acts/{$r['id']}/rectify", ['quantity' => 14, 'reason' => 'Bons de livraison vérifiés'])->assertOk()->json('record');
        $this->assertSame(['approved', null, $r['id']], [$fix['status'], $fix['total_cents'], $fix['corrects_id']]);
        $this->assertSame(4200, ActRecord::query()->find($fix['id'])->total_cents);
        $this->assertSame('rectified', ActRecord::query()->find($r['id'])->status, 'kept, never deleted');
        // cancel : the person cancels a pending one ; an approved one needs a manager and a reason
        $p2 = $this->api($u)->postJson('/api/workforce/me/acts', ['act_type_id' => $k['delivery'], 'date' => '2026-11-07', 'quantity' => 2])->json('record');
        $this->api($u)->postJson("/api/workforce/me/acts/{$p2['id']}/cancel")->assertOk()->assertJsonPath('record.status', 'cancelled');
        $this->api($u)->postJson("/api/workforce/me/acts/{$fix['id']}/cancel")->assertStatus(422);
        $this->api($mgr)->postJson("/api/workforce/acts/{$fix['id']}/cancel", ['reason' => 'Tournée annulée par le client'])->assertOk()->assertJsonPath('record.status', 'cancelled');
        $this->assertGreaterThanOrEqual(5, \App\Core\Audit\CompanyAuditLog::query()->where('company_id', $this->co->id)->where('action', 'like', 'workforce.act_%')->count());
    }

    public function test_exports_split_salaried_variables_from_services_to_settle_and_tenants_are_isolated(): void
    {
        $k = $this->setUpCompany();
        $indep = $this->person('Indé', 'independent', contractType: 'freelance');
        $sal = $this->person('Sala');
        $this->assign($indep->id, $k['actsOnly']);
        $this->assign($sal->id, $k['mixed']);
        Carbon::setTestNow('2026-11-10 09:00:00');
        foreach ([[$indep, $k['delivery'], 10], [$sal, $k['cut'], 4]] as [$e, $t, $q]) {
            $id = $this->api()->postJson("/api/workforce/employees/{$e->id}/acts", ['act_type_id' => $t, 'date' => '2026-11-05', 'quantity' => $q])->assertCreated()->json('record.id');
            $this->api()->postJson("/api/workforce/acts/{$id}/decide", ['approve' => true, 'version' => 0])->assertOk();
        }
        $pay = $this->api()->getJson('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=payroll&format=json')->assertOk()->json('rows');
        $settle = $this->api()->getJson('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=settlement&format=json')->assertOk()->json('rows');
        $this->assertSame([['L1-Sala', 20.0]], array_map(fn ($r) => [$r['employee_number'], (float) $r['total']], $pay));
        $this->assertSame([['L1-Indé', 30.0]], array_map(fn ($r) => [$r['employee_number'], (float) $r['total']], $settle));
        $csv = $this->api()->get('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=settlement')->assertOk();
        $this->assertStringContainsString('Prestation', $csv->getContent());

        // another company never sees these acts
        $mine = $this->co;
        $this->presenceCompany();
        $id = ActRecord::query()->withoutGlobalScopes()->where('company_id', $mine->id)->value('id');
        $this->api()->postJson("/api/workforce/acts/{$id}/decide", ['approve' => false, 'reason' => 'xxx', 'version' => 1])->assertStatus(404);
        $this->api()->getJson("/api/workforce/employees/{$sal->id}/acts")->assertStatus(404);
    }

    /**
     * ADR-966.17 (D3, owner decision) — the amounts of acts are individual pay. A team manager who may see the acts but not
     * pay keeps the acts, quantities, dates and statuses, never a rate, a unit amount, a total or the compensation type —
     * on the person's panel, the catalogue, decision responses and the CSV / JSON export. The person sees her own amounts ;
     * a reader with workforce.compensation_read sees them all.
     */
    public function test_act_amounts_are_withheld_without_the_right_to_read_pay(): void
    {
        $k = $this->setUpCompany();
        $d = $this->person('Livreur', 'independent', contractType: 'freelance');
        $this->assign($d->id, $k['actsOnly']);
        Carbon::setTestNow('2026-11-10 09:00:00');
        $this->api()->postJson('/api/workforce/acts/rates', ['act_type_id' => $k['delivery'], 'scope' => 'employee', 'scope_id' => $d->id, 'amount' => 4, 'effective_from' => '2026-11-01'])->assertCreated();
        $mgr = $this->manager(['workforce.view', 'workforce.manage', 'workforce.timesheet_approve_team', 'workforce.time_manage'], [$d]);
        $payMgr = $this->manager(['workforce.view', 'workforce.manage', 'workforce.timesheet_approve_team', 'workforce.compensation_read'], [], administrative: true);
        $u = User::query()->find($d->user_id);
        $this->api($mgr)->postJson("/api/workforce/employees/{$d->id}/acts", ['act_type_id' => $k['delivery'], 'date' => '2026-11-08', 'quantity' => 1])->assertCreated()
            ->assertJsonPath('record.total_cents', null)->assertJsonPath('record.priced', true);
        $id = $this->api()->postJson("/api/workforce/employees/{$d->id}/acts", ['act_type_id' => $k['delivery'], 'date' => '2026-11-09', 'quantity' => 12])->assertCreated()
            ->assertJsonPath('record.total_cents', 4800)->json('record.id');
        $this->api($mgr)->postJson("/api/workforce/acts/{$id}/decide", ['approve' => true, 'version' => 0])->assertOk()->assertJsonPath('record.unit_amount_cents', null);

        $panel = $this->api($mgr)->getJson("/api/workforce/employees/{$d->id}/acts?from=2026-11-01&to=2026-11-30")->assertOk()->json();
        $this->assertTrue($panel['amounts_masked']);
        $this->assertSame([12.0, 'approved', null, null, null], [(float) $panel['records'][0]['quantity'], $panel['records'][0]['status'], $panel['records'][0]['unit_amount_cents'], $panel['records'][0]['total_cents'], $panel['records'][0]['currency']]);
        $this->assertSame([], $panel['summary']['total_by_currency']);
        $this->assertNull($panel['summary']['by_type'][0]['total_cents']);
        $this->assertSame(12.0, (float) $panel['summary']['by_type'][0]['quantity'], 'quantities stay');
        $this->assertNull($panel['compensation_type']);
        $rate = collect($panel['types'])->firstWhere('id', $k['delivery'])['rate'];
        $this->assertSame([null, null, true], [$rate['amount_cents'], $rate['scope'], $rate['priced']]);
        $this->assertStringNotContainsString('4800', json_encode($panel), 'no total anywhere in the payload');

        $cat = $this->api($mgr)->getJson('/api/workforce/acts/catalogue')->assertOk()->json();
        $this->assertTrue($cat['amounts_masked']);
        $this->assertSame([null], array_values(array_unique(array_column($cat['rates'], 'amount_cents'))), 'no rate amount, the individual one included');
        $this->api($mgr)->postJson('/api/workforce/acts/rates', ['act_type_id' => $k['cut'], 'scope' => 'company', 'amount' => 8, 'effective_from' => '2026-12-01'])->assertForbidden(); // ADR-966.18 : no right to set pay

        $rows = $this->api($mgr)->getJson('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=settlement&format=json')->assertOk()->assertJsonPath('amounts_masked', true)->json('rows');
        $this->assertSame([['L1-Livreur', 12.0, null, null, null]], array_map(fn ($r) => [$r['employee_number'], (float) $r['quantity'], $r['unit_amount'], $r['total'], $r['currency']], $rows));
        $csv = $this->api($mgr)->get('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=settlement')->assertOk()->getContent();
        $this->assertStringNotContainsString('48', $csv);
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::query()->where('company_id', $this->co->id)->where('action', 'workforce.acts_exported')->get()->contains(fn ($l) => ($l->metadata['amounts_masked'] ?? null) === true));

        // the person sees her own amounts ; a reader of pay sees them all
        $this->api($u)->getJson('/api/workforce/me/acts?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonPath('amounts_masked', false)->assertJsonPath('summary.total_by_currency.EUR', 4800);
        $this->api($payMgr)->getJson("/api/workforce/employees/{$d->id}/acts?from=2026-11-01&to=2026-11-30")->assertOk()->assertJsonPath('amounts_masked', false)->assertJsonPath('records.0.total_cents', 4800);
        $this->assertSame(400, collect($this->api($payMgr)->getJson('/api/workforce/acts/catalogue')->assertOk()->json('rates'))->firstWhere('scope', 'employee')['amount_cents']);
        $this->assertSame(48.0, (float) $this->api($payMgr)->getJson('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=settlement&format=json')->json('rows.0.total'));
        $this->assertSame(48.0, (float) $this->api()->getJson('/api/workforce/acts/export?from=2026-11-01&to=2026-11-30&kind=settlement&format=json')->json('rows.0.total'), 'the owner holds every right');
    }

    /**
     * ADR-966.18 (owner decision) — setting an act rate is a pay decision : workforce.manage alone no longer suffices ;
     * it needs workforce.compensation_manage AND compensation_read, the whole-company perimeter for a collective rate,
     * the person within the perimeter for an individual one, never one's own rate, never another company's people.
     * Declaring, deciding and reading acts are untouched ; stored amounts never change.
     */
    public function test_setting_an_act_rate_needs_the_right_to_manage_pay(): void
    {
        $k = $this->setUpCompany();
        $d = $this->person('Livreur', 'independent', contractType: 'freelance');
        $this->assign($d->id, $k['actsOnly']);
        Carbon::setTestNow('2026-11-10 09:00:00');
        $body = fn (string $scope, ?int $id = null) => ['act_type_id' => $k['delivery'], 'scope' => $scope, 'scope_id' => $id, 'amount' => 9, 'effective_from' => '2026-12-01'];
        $before = \App\Modules\Workforce\Acts\ActRate::query()->count();

        $hr = $this->manager(['workforce.view', 'workforce.manage', 'workforce.time_manage', 'workforce.timesheet_approve_team'], [$d]);
        $this->api($hr)->postJson('/api/workforce/acts/rates', $body('company'))->assertForbidden();
        $this->api($hr)->postJson('/api/workforce/acts/rates', $body('employee', $d->id))->assertForbidden();
        $this->assertSame(['individual' => false, 'collective' => false], $this->api($hr)->getJson('/api/workforce/acts/catalogue')->json('rights'), 'the action is not offered');
        $id = $this->api()->postJson("/api/workforce/employees/{$d->id}/acts", ['act_type_id' => $k['delivery'], 'date' => '2026-11-09', 'quantity' => 2])->assertCreated()->json('record.id');
        $this->api($hr)->postJson("/api/workforce/acts/{$id}/decide", ['approve' => true, 'version' => 0])->assertOk()->assertJsonPath('record.status', 'approved');

        $manageOnly = $this->manager(['workforce.view', 'workforce.manage', 'workforce.compensation_manage'], [], administrative: true);
        $this->api($manageOnly)->postJson('/api/workforce/acts/rates', $body('company'))->assertForbidden();

        $team = $this->manager(['workforce.view', 'workforce.compensation_read', 'workforce.compensation_manage'], [$d], administrative: true);
        $this->api($team)->postJson('/api/workforce/acts/rates', $body('employee', $d->id))->assertForbidden();
        $this->assertSame($before, \App\Modules\Workforce\Acts\ActRate::query()->count(), 'nothing written by a refused call');

        $pay = $this->manager(['workforce.view', 'workforce.manage', 'workforce.compensation_read', 'workforce.compensation_manage'], [], administrative: true);
        $this->assertSame(['individual' => true, 'collective' => true], $this->api($pay)->getJson('/api/workforce/acts/catalogue')->json('rights'));
        $this->api($pay)->postJson('/api/workforce/acts/rates', $body('employee', $d->id))->assertCreated()->assertJsonPath('rate.amount_cents', 900);
        $this->api($pay)->postJson('/api/workforce/acts/rates', $body('company'))->assertCreated();
        $mine = Employee::query()->where('user_id', $pay->id)->value('id');
        $this->api($pay)->postJson('/api/workforce/acts/rates', $body('employee', $mine))->assertForbidden();
        $this->assertSame(300, ActRecord::query()->find($id)->unit_amount_cents, 'an existing act keeps its amount');

        $twinCo = \App\Core\Models\Company::create(['name' => 'Jumelle '.uniqid(), 'slug' => 'twin-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $twin = Employee::withoutGlobalScopes()->create(['company_id' => $twinCo->id, 'first_name' => 'Jumeau', 'last_name' => 'L1', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01'])->id;
        $this->api($pay)->postJson('/api/workforce/acts/rates', $body('employee', $twin))->assertNotFound();
    }
}
