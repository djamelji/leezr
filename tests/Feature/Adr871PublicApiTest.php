<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Live\LiveDispatcher;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Security\OutboundUrlGuard;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Integrations\Api\PublicId;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-871 (Workforce 6.0 phase 5) — public API v1 and outgoing webhooks: machine identity → company, scopes backed by
 * the creator's current rights, tenant isolation, opaque ids, no sensitive field, idempotent writes through the use
 * cases, problem+json, rate limit, journal; webhooks on the bus (light signed payload, drafts never sent, SSRF guard,
 * retries, dead letter, anti-loop).
 */
class Adr871PublicApiTest extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $a;
    private Company $b;
    private User $ownerA;
    private Employee $karim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market (no silent French fallback any more)
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Notification::fake();
        Carbon::setTestNow('2026-09-28 08:00:00');
        $this->app->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn (string $h) => ['hooks.example.com' => ['93.184.216.34'], 'internal.example.com' => ['10.0.0.5']][$h] ?? []));
        $this->a = $this->company('a');
        $this->b = $this->company('b');
        $this->ownerA = $this->member($this->a, 'owner');
        $this->actingAs($this->ownerA);
        $this->karim = $this->employee($this->a, 'Karim');
        $this->employee($this->b, 'Zoé');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(string $tag): Company
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave', 'workforce_planning']]);
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'api-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($c);
        foreach (['workforce', 'workforce_leave', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function member(Company $c, string $base, ?array $perms = null): User
    {
        $roleId = null;
        if ($base !== 'owner') {
            $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
            $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms ?? [])->pluck('id')->all());
            $roleId = $role->id;
        }
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => $base, 'company_role_id' => $roleId]);

        return $u;
    }

    private function employee(Company $c, string $name): Employee
    {
        $e = Employee::create(['company_id' => $c->id, 'first_name' => $name, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $contract = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0);
        app(ActivateContractUseCase::class)->execute($contract);

        return $e;
    }

    private function leaveType(): \App\Core\Workforce\LeaveType
    {
        $type = \App\Core\Workforce\LeaveType::create(['company_id' => $this->a->id, 'code' => 'cp', 'name' => 'CP', 'is_active' => true]);
        \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->a->id, employeeId: $this->karim->id, leaveTypeId: $type->id, amount: 2500,
            entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026-09', correlationId: (string) \Illuminate\Support\Str::uuid());

        return $type;
    }

    private function token(User $admin, Company $c, array $scopes): string
    {
        return $this->actingAs($admin)->withHeaders(['X-Company-Id' => $c->id])
            ->postJson('/api/integrations/api-clients', ['name' => 'Paie', 'scopes' => $scopes])->assertCreated()->json('token');
    }

    private function bearer(string $t): array
    {
        $this->flushHeaders(); // test headers persist between calls: each API call carries only its own
        return ['Authorization' => 'Bearer '.$t];
    }

    public function test_identity_scopes_tenant_and_sensitive_data(): void
    {
        $token = $this->token($this->ownerA, $this->a, ['employees:read']);
        $this->assertStringStartsWith('lzr_live_', $token);
        $this->assertDatabaseMissing('api_tokens', ['token_hash' => $token]); // hashed only

        $this->getJson('/api/v1/employees')->assertStatus(401)->assertHeader('Content-Type', 'application/problem+json');
        $page = $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees')->assertOk()->json();
        $this->assertCount(1, $page['data'], 'only its own company');
        $emp = $page['data'][0];
        $this->assertStringStartsWith('emp_', $emp['id']);
        $this->assertSame($this->karim->id, PublicId::decode('emp', $emp['id']));
        foreach (['email', 'phone', 'address', 'birth_date', 'iban', 'nir', 'user_id', 'metadata'] as $f) {
            $this->assertArrayNotHasKey($f, $emp, "no personal / sensitive field: {$f}");
        }
        $this->withHeaders($this->bearer($token))->getJson("/api/v1/employees/{$emp['id']}")->assertOk()->assertHeader('ETag');
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees/emp_'.base_convert((string) ($this->karim->id + 1 + 7919), 10, 36).'deadbeef')->assertNotFound();
        // contradictory company header, missing scope, other company's id
        $this->withHeaders($this->bearer($token) + ['X-Company-Id' => (string) $this->b->id])->getJson('/api/v1/employees')->assertStatus(400);
        $this->flushHeaders();
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/absences')->assertForbidden();
        $zoe = Employee::withoutGlobalScopes()->where('company_id', $this->b->id)->first();
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees/'.PublicId::encode('emp', $zoe->id))->assertNotFound();
        // journal: one line per call, no body
        $this->assertGreaterThanOrEqual(5, ApiRequestLog::where('company_id', $this->a->id)->count());
        $this->assertSame(0, ApiRequestLog::where('company_id', $this->b->id)->count());
    }

    public function test_an_admin_never_delegates_more_than_he_holds_and_losing_a_right_drops_the_scope(): void
    {
        $role = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'integ', 'name' => 'Integrateur', 'is_administrative' => true]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['integrations.manage', 'workforce.view'])->pluck('id')->all());
        $admin = User::factory()->create();
        $this->a->memberships()->create(['user_id' => $admin->id, 'role' => 'user', 'company_role_id' => $role->id]);

        $this->actingAs($admin)->withHeaders(['X-Company-Id' => $this->a->id])->postJson('/api/integrations/api-clients', ['name' => 'X', 'scopes' => ['absences:read']])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
        $token = $this->token($admin, $this->a, ['employees:read']);
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees')->assertOk();

        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['integrations.manage'])->pluck('id')->all()); // loses workforce.view
        \App\Core\Models\User::query()->find($admin->id); // fresh request
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees')->assertForbidden();
    }

    public function test_writes_are_idempotent_go_through_the_use_case_and_stay_pending(): void
    {
        $this->leaveType();
        $token = $this->token($this->ownerA, $this->a, ['absences:write', 'absences:read']);
        $body = ['employee_id' => PublicId::encode('emp', $this->karim->id), 'type' => 'cp', 'start_date' => '2026-10-12', 'end_date' => '2026-10-13'];

        $this->withHeaders($this->bearer($token))->postJson('/api/v1/absences', $body)->assertStatus(400); // Idempotency-Key required
        $first = $this->withHeaders($this->bearer($token) + ['Idempotency-Key' => 'k-1'])->postJson('/api/v1/absences', $body)->assertCreated()->json('data');
        $this->assertSame('pending', $first['status'], 'the decision stays human');
        $replay = $this->withHeaders($this->bearer($token) + ['Idempotency-Key' => 'k-1'])->postJson('/api/v1/absences', $body)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->json('data');
        $this->assertSame($first['id'], $replay['id']);
        $this->assertSame(1, LeaveRequest::where('employee_id', $this->karim->id)->count(), 'nothing created twice');
        $this->withHeaders($this->bearer($token) + ['Idempotency-Key' => 'k-1'])->postJson('/api/v1/absences', ['end_date' => '2026-10-14'] + $body)->assertStatus(422);
        $this->withHeaders($this->bearer($token) + ['Idempotency-Key' => 'k-2'])->postJson('/api/v1/absences', ['type' => 'cp'])
            ->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('errors.0.field', 'employee_id');
        $this->assertSame('api:'.\App\Modules\Integrations\Models\ApiClient::first()->id, \App\Core\Live\DomainEvent::where('type', 'leave.requested')->value('origin'), 'origin traced');

        $list = $this->withHeaders($this->bearer($token))->getJson('/api/v1/absences')->assertOk()->json('data');
        $this->assertArrayNotHasKey('reason', $list[0], 'never the reason (may be medical)');
    }

    public function test_rate_limit_and_revocation(): void
    {
        $this->a->update(['plan_key' => 'starter']);
        $token = $this->token($this->ownerA, $this->a, ['employees:read']);
        for ($i = 0; $i < 60; $i++) {
            $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees')->assertOk();
        }
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees')->assertStatus(429)->assertHeader('Retry-After');

        $client = \App\Modules\Integrations\Models\ApiClient::first();
        $this->actingAs($this->ownerA)->withHeaders(['X-Company-Id' => $this->a->id])->postJson("/api/integrations/api-clients/{$client->id}/revoke")->assertOk();
        \Illuminate\Support\Facades\RateLimiter::clear('api-v1:'.$client->id);
        $this->withHeaders($this->bearer($token))->getJson('/api/v1/employees')->assertStatus(401);
    }

    public function test_webhooks_are_light_signed_guarded_retried_and_never_carry_drafts(): void
    {
        Http::fake(['https://hooks.example.com/*' => Http::sequence()->push('', 500)->push('', 200)->whenEmpty(Http::response('', 200))]);
        $admin = $this->actingAs($this->ownerA)->withHeaders(['X-Company-Id' => $this->a->id]);
        $admin->postJson('/api/integrations/webhooks', ['url' => 'https://internal.example.com/x', 'events' => ['leave.requested']])->assertStatus(422)->assertJsonValidationErrors('url');
        $secret = $admin->postJson('/api/integrations/webhooks', ['url' => 'https://hooks.example.com/leezr', 'events' => ['leave.requested', 'shift.created', 'shift.updated']])->assertCreated()->json('secret');
        $this->assertStringStartsWith('whsec_', $secret);

        // a draft shift never leaves Leezr
        app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $this->a->id, employeeId: $this->karim->id, date: '2026-10-01', startAt: '2026-10-01 08:00:00', endAt: '2026-10-01 12:00:00', timezone: 'Europe/Paris');
        // a leave request → one light signed notification (first try 500 → retry scheduled)
        $type = $this->leaveType();
        app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $this->karim, leaveTypeId: $type->id, dateFrom: '2026-10-12', dateTo: '2026-10-12', daysCountHundredths: 100);
        app(LiveDispatcher::class)->dispatchCompany($this->a->id);

        $this->assertSame(1, WebhookDelivery::count(), 'one delivery: the leave, not the draft shift');
        $d = WebhookDelivery::first();
        $this->assertSame(['failed', 1], [$d->status, $d->attempt]);
        Http::assertSent(function ($req) use ($secret) {
            $body = json_decode($req->body(), true);
            [$t, $v1] = explode(',', $req->header('Leezr-Signature')[0]);
            $ok = hash_equals(hash_hmac('sha256', substr($t, 2).'.'.$req->body(), $secret), substr($v1, 3));

            return $ok && $body['type'] === 'leave.requested' && str_starts_with($body['data']['id'], 'abs_') && ! isset($body['data']['employee_id']) && str_starts_with($body['company'], 'cmp_');
        });

        Carbon::setTestNow('2026-09-28 08:02:00');
        $this->artisan('integrations:deliver-webhooks')->assertSuccessful();
        $this->assertSame(['delivered', 2], [$d->fresh()->status, $d->fresh()->attempt]);
        // the same event is never delivered twice to the same subscription
        app(\App\Modules\Integrations\Webhooks\WebhookService::class)->enqueue(\App\Core\Live\DomainEvent::where('type', 'leave.requested')->first());
        $this->assertSame(1, WebhookDelivery::count());
    }

    public function test_openapi_describes_only_real_routes(): void
    {
        $doc = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
        $this->assertSame('3.1.0', $doc['openapi']);
        foreach (array_keys($doc['paths']) as $path) {
            $uri = 'api/v1'.preg_replace('/\{[^}]+\}/', '{id}', $path);
            $this->assertTrue(collect(\Illuminate\Support\Facades\Route::getRoutes())->contains(fn ($r) => $r->uri() === $uri), "documented route exists: {$uri}");
        }
    }

    public function test_universal_connector_and_generic_payroll_provider(): void
    {
        $this->karim->update(['email' => 'karim@co.test']);
        $lea = $this->employee($this->a, 'Léa');
        $lea->update(['email' => 'lea@co.test']);
        $admin = fn () => $this->actingAs($this->ownerA)->withHeaders(['X-Company-Id' => $this->a->id]);

        $admin()->postJson('/api/integrations/connections', ['provider_key' => 'adp', 'label' => 'ADP'])->assertStatus(422); // never claimed
        $res = $admin()->postJson('/api/integrations/connections', ['provider_key' => 'generic_payroll', 'label' => 'Cabinet paie'])->assertCreated()->json();
        $cid = $res['connection']['id'];
        $this->assertStringStartsWith('whin_', $res['inbound_secret']);

        // external ids: preview writes nothing, a name is never matched automatically
        $csv = "external_id;email;last_name\nA-001;karim@co.test;T\nA-002;inconnu@co.test;Martin\n;lea@co.test;T\n";
        $run = $admin()->postJson("/api/integrations/connections/{$cid}/external-ids/preview", ['csv' => $csv])->assertCreated()->json('run');
        $this->assertSame(['create' => 1, 'propose' => 1, 'error' => 1], array_intersect_key($run['counts'], array_flip(['create', 'propose', 'error'])));
        $this->assertSame(0, \App\Modules\Integrations\Models\IntegrationExternalId::count());
        $admin()->postJson("/api/integrations/connections/{$cid}/runs/{$run['id']}/confirm")->assertOk()->assertJsonPath('run.status', 'succeeded');
        $this->assertSame('A-001', \App\Modules\Integrations\Models\IntegrationExternalId::where('resource_id', $this->karim->id)->value('external_id'));

        // a different id for an already linked employee → conflict, nothing overwritten
        $run2 = $admin()->postJson("/api/integrations/connections/{$cid}/external-ids/preview", ['csv' => "external_id,email\nB-999,karim@co.test\n"])->json('run');
        $this->assertTrue($run2['counts']['volume_guard'], '100 % of links would change → explicit confirmation');
        $admin()->postJson("/api/integrations/connections/{$cid}/runs/{$run2['id']}/confirm")->assertStatus(422);
        $admin()->postJson("/api/integrations/connections/{$cid}/runs/{$run2['id']}/confirm", ['acknowledge_volume' => true])->assertOk();
        $this->assertSame('A-001', \App\Modules\Integrations\Models\IntegrationExternalId::where('resource_id', $this->karim->id)->value('external_id'));
        $conflict = \App\Modules\Integrations\Models\IntegrationSyncConflict::where('status', 'open')->firstOrFail();
        $admin()->postJson("/api/integrations/conflicts/{$conflict->id}/resolve", ['resolution' => 'keep_leezr'])->assertOk();

        // payroll variables: approved timesheets only; employee without external id reported, never guessed; idempotent
        foreach ([[$this->karim, 'approved', 9000], [$lea, 'approved', 8000], [$this->karim, 'submitted', 600]] as [$e, $st, $min]) {
            \App\Core\Workforce\TimesheetPeriod::create(['company_id' => $this->a->id, 'employee_id' => $e->id, 'period_start' => $st === 'submitted' ? '2026-09-21' : '2026-09-01',
                'period_end' => $st === 'submitted' ? '2026-09-27' : '2026-09-07', 'status' => $st, 'total_worked_minutes' => $min, 'total_overtime_minutes' => 0]);
        }
        $r = $admin()->post("/api/integrations/connections/{$cid}/payroll-export", ['period' => '2026-09']);
        $r->assertOk()->assertHeader('X-Leezr-Missing-External-Ids', '1')->assertHeader('X-Leezr-Run-Status', 'partial');
        $lines = explode("\n", trim($r->getContent()));
        $this->assertSame('matricule;periode;heures_travaillees;heures_supplementaires;jours_absence;codes_absence;frais', $lines[0]);
        $this->assertSame('A-001;2026-09;150,00;0,00;0;;0,00', $lines[1], 'only the APPROVED timesheet (submitted one excluded)');
        $this->assertCount(2, $lines, 'Léa has no external id: reported, not exported');
        $runId = $r->headers->get('X-Leezr-Run');
        $this->assertSame($runId, $admin()->post("/api/integrations/connections/{$cid}/payroll-export", ['period' => '2026-09'])->headers->get('X-Leezr-Run'), 'replay = same run');

        // inbound: signature, dedupe, origin connection (never echoed back)
        $url = '/api/public/integrations/'.\App\Modules\Integrations\Api\PublicId::encode('con', $cid).'/events';
        $body = json_encode(['id' => 'evt-1', 'type' => 'payslips.available']);
        $t = time();
        $sig = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $res['inbound_secret']);
        $this->flushHeaders();
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_LEEZR_SIGNATURE' => 't='.$t.',v1='.str_repeat('0', 64)], $body)->assertStatus(401);
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_LEEZR_SIGNATURE' => $sig], $body)->assertStatus(202);
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_LEEZR_SIGNATURE' => $sig], $body)->assertOk()->assertJsonPath('outcome', 'duplicate_ignored');
        $this->assertSame('connection:'.$cid, \App\Core\Live\DomainEvent::where('type', 'integration.inbound')->value('origin'));
        // other company never sees the connection
        $this->actingAs($this->member($this->b, 'owner'))->withHeaders(['X-Company-Id' => $this->b->id])->getJson("/api/integrations/connections/{$cid}")->assertNotFound();
    }

    public function test_platform_sees_the_real_provider_state_and_counters_only(): void
    {
        $this->token($this->ownerA, $this->a, ['employees:read']);
        $role = \App\Platform\Models\PlatformRole::create(['key' => 'ops871', 'name' => 'Ops']);
        $role->permissions()->sync(\App\Platform\Models\PlatformPermission::whereIn('key', ['manage_automations'])->pluck('id')->all());
        $ops = \App\Platform\Models\PlatformUser::create(['first_name' => 'Ops', 'last_name' => 'User', 'email' => 'ops871@test.com', 'password' => 'P@ssw0rd!Strong']);
        $ops->roles()->attach($role->id);
        $res = $this->actingAs($ops, 'platform')->getJson('/api/platform/integrations')->assertOk()->json();
        $providers = collect($res['providers'])->keyBy('key');
        $this->assertSame('available', $providers['generic_payroll']['status']);
        $this->assertSame('partner_access_required', $providers['adp']['status'], 'never claimed without partner access');
        $this->assertSame(1, $res['counters']['active_service_accounts']);
        $this->assertStringNotContainsString('Karim', json_encode($res), 'no HR data on the Platform side');

        $other = \App\Platform\Models\PlatformUser::create(['first_name' => 'No', 'last_name' => 'Right', 'email' => 'no871@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->actingAs($other, 'platform')->getJson('/api/platform/integrations')->assertForbidden();
    }
}
