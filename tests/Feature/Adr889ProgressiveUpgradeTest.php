<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\System\SchemaGate;
use App\Core\Workforce\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-889 (Lot 0) — an environment whose Workforce 6.0 migrations are pending must not break historical endpoints:
 * explicit states (« unavailable » transport, built-in time rule marked `schema_pending`, 503 « mise à niveau en
 * attente »), never a SQL 500 ; and a database error never reaches the user as raw SQL.
 */
class Adr889ProgressiveUpgradeTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $c;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['broadcasting.default' => 'null', 'realtime.driver' => 'null']);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $this->c = Company::create(['name' => 'PU', 'slug' => 'pu-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->c);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->c->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $admin = $this->setUpCompanyRbac($this->c);
        $this->owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
        Employee::withoutGlobalScopes()->create(['company_id' => $this->c->id, 'user_id' => $this->owner->id, 'first_name' => 'O', 'last_name' => 'W',
            'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => 'PU1']);
        SchemaGate::flush();
    }

    protected function tearDown(): void
    {
        SchemaGate::flush();
        parent::tearDown();
    }

    private function api(string $uri)
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->c->id])->getJson($uri);
    }

    public function test_migrated_schema_answers_normally_and_tells_the_client_whether_sse_runs(): void
    {
        $cfg = $this->api('/api/live/config')->assertOk()->json();
        $this->assertSame('polling', $cfg['transport']);
        $this->assertFalse($cfg['sse'], 'REALTIME_DRIVER=null : the client must not open the SSE stream');
        $this->assertFalse($this->api('/api/workforce/me')->assertOk()->json('time_policy.schema_pending'));
        $this->api('/api/workforce/cockpit')->assertOk();
        $this->api('/api/workforce/requests')->assertOk();
        $this->api('/api/assistant/status')->assertOk();
    }

    public function test_pending_migrations_give_explicit_states_instead_of_sql_errors(): void
    {
        foreach (['company_event_sequences', 'workforce_time_policy_assignments', 'workforce_day_declarations', 'ai_tool_calls', 'ai_assistant_settings'] as $t) {
            Schema::disableForeignKeyConstraints();
            Schema::drop($t);
            Schema::enableForeignKeyConstraints();
        }
        SchemaGate::flush();

        $cfg = $this->api('/api/live/config')->assertOk()->json();
        $this->assertSame(['unavailable', 'schema_pending'], [$cfg['transport'], $cfg['reason']]);
        $this->api('/api/live/events')->assertStatus(503)->assertJsonPath('code', 'schema_pending');

        // historical portal endpoint: the built-in rule (what was true before policies existed), flagged
        $me = $this->api('/api/workforce/me')->assertOk()->json('time_policy');
        $this->assertSame(['builtin', 'A', true], [$me['origin'], $me['mode'], $me['schema_pending']]);

        foreach (['/api/workforce/cockpit', '/api/workforce/requests', '/api/assistant/status'] as $uri) {
            $r = $this->api($uri)->assertStatus(503)->assertJsonPath('code', 'schema_pending');
            $this->assertStringNotContainsString('SQLSTATE', $r->getContent(), $uri);
        }
    }

    public function test_a_database_error_is_never_shown_as_raw_sql(): void
    {
        Route::middleware('api')->get('/api/_adr889/broken', fn () => \Illuminate\Support\Facades\DB::select('select * from table_that_does_not_exist'));
        $r = $this->getJson('/api/_adr889/broken')->assertStatus(500);
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        $this->assertStringNotContainsString('table_that_does_not_exist', $r->getContent());
        $this->assertNotEmpty($r->json('reference'));
    }
}
