<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Ai\AiGatewayManager;
use App\Core\Ai\Contracts\AiProviderAdapter;
use App\Core\Ai\DTOs\AiCapability;
use App\Core\Ai\DTOs\AiHealthResult;
use App\Core\Ai\DTOs\AiResponse;
use App\Core\Ai\PlatformAiModule;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Core\Assistant\AiDraft;
use App\Modules\Core\Assistant\AiTool;
use App\Modules\Core\Assistant\AiToolCall;
use App\Modules\Core\Assistant\AiToolRegistry;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/** A scripted provider: records every prompt it receives (to prove minimisation) and answers the planned script. */
class ScriptedAiAdapter implements AiProviderAdapter
{
    public array $prompts = [];

    public function __construct(public array $script) {}

    public function key(): string { return 'fake'; }
    public function capabilities(): array { return [AiCapability::Completion]; }
    public function isAvailable(): bool { return true; }
    public function healthCheck(): AiHealthResult { return new AiHealthResult(true, 'ok'); }
    public function complete(string $prompt, array $options = []): AiResponse
    {
        $this->prompts[] = $prompt;

        return new AiResponse(text: array_shift($this->script) ?? '{"answer":"?"}', provider: 'fake', model: 'scripted');
    }
    public function vision(string $imagePath, string $prompt, array $options = []): AiResponse { return AiResponse::empty('fake'); }
    public function extractText(string $imagePath, array $options = []): AiResponse { return AiResponse::empty('fake'); }
}

/**
 * ADR-872 (Workforce 6.0 phase 6) — AI assistant: not configured without a Platform provider, OFF by default, tools run
 * with the user's rights and perimeter, level 2 = drafts only, minimisation before the provider, budget, standing
 * orders (level 3 only, suspendable), sensitive actions impossible to automate, MCP read/draft only.
 */
class Adr872AiAssistantTest extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;
    private User $owner;
    private User $karimU;
    private Employee $karim;
    private ScriptedAiAdapter $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market (no silent French fallback any more)
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Notification::fake();
        Carbon::setTestNow('2026-09-28 09:00:00'); // a Monday
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave', 'workforce_planning']]);
        $this->c = Company::create(['name' => 'A', 'slug' => 'ai-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->c);
        foreach (['workforce', 'workforce_leave', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($this->c);
        $this->owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->karimU = $this->member([]);
        $this->actingAs($this->owner);
        $this->karim = Employee::create(['company_id' => $this->c->id, 'user_id' => $this->karimU->id, 'first_name' => 'Karim', 'last_name' => 'Mansour', 'email' => 'karim.secret@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $this->karim, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(array $perms): User
    {
        $role = CompanyRole::create(['company_id' => $this->c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function provider(array $script): void
    {
        $this->ai = new ScriptedAiAdapter($script);
        $manager = new AiGatewayManager($this->app);
        $manager->extend('fake', fn () => $this->ai);
        $this->app->instance(AiGatewayManager::class, $manager);
        PlatformAiModule::where('provider_key', 'fake')->delete();
        PlatformAiModule::query()->update(['is_active' => false]); // only the scripted provider (the seeded local one is unreachable here)
        PlatformAiModule::create(['provider_key' => 'fake', 'name' => 'Fake AI', 'is_installed' => true, 'is_active' => true]);
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->c->id]);
    }

    public function test_not_configured_then_off_by_default_then_ready(): void
    {
        $this->as($this->owner)->getJson('/api/assistant/status')->assertOk()->assertJsonPath('state', 'not_configured');
        $this->as($this->owner)->putJson('/api/assistant/settings', ['enabled' => true])->assertStatus(422); // cannot enable without provider
        $this->as($this->owner)->postJson('/api/assistant/ask', ['question' => 'x'])->assertOk()->assertJsonPath('state', 'not_configured');

        $this->provider([]);
        $this->as($this->owner)->getJson('/api/assistant/status')->assertJsonPath('state', 'disabled'); // OFF by default (D-10)
        $this->as($this->karimU)->putJson('/api/assistant/settings', ['enabled' => true])->assertForbidden(); // only integrations.manage
        $this->as($this->owner)->putJson('/api/assistant/settings', ['enabled' => true, 'monthly_request_cap' => 4])->assertOk()->assertJsonPath('state', 'ready');
        $this->assertDatabaseHas('ai_assistant_settings', ['company_id' => $this->c->id, 'provider_acknowledged' => 'fake']);
    }

    public function test_the_model_plans_leezr_executes_with_the_users_rights_and_minimises(): void
    {
        $this->provider(['{"tool":"time.my_policy","args":{}}', 'Vous pointez à l\'heure (Person-1).', '{"tool":"time.anomalies","args":{}}']);
        $this->as($this->owner)->putJson('/api/assistant/settings', ['enabled' => true]);

        $r = $this->as($this->karimU)->postJson('/api/assistant/ask', ['question' => 'Comment mon temps est-il suivi ?'])->assertOk()->json();
        $this->assertSame('time.my_policy', $r['tool']);
        $this->assertNotEmpty($r['answer']);
        // the employee (no timesheet_view) cannot use a manager tool, even if the model picks it
        $r2 = $this->as($this->karimU)->postJson('/api/assistant/ask', ['question' => 'anomalies ?'])->assertOk()->json();
        $this->assertSame('permission_missing', $r2['refused']);
        $this->assertSame(['ok', 'refused'], AiToolCall::orderBy('id')->pluck('status')->all());

        // minimisation: nothing personal reaches the provider
        TimeEntry::create(['company_id' => $this->c->id, 'employee_id' => $this->karim->id, 'date' => '2026-09-27', 'clock_in' => '2026-09-27 06:00:00', 'status' => 'working', 'source' => 'manual']);
        $this->provider(['{"tool":"time.anomalies","args":{}}', 'Person-1 a un pointage ouvert.']);
        $r3 = $this->as($this->owner)->postJson('/api/assistant/ask', ['question' => 'anomalies ?'])->assertOk()->json();
        $this->assertStringContainsString('Karim Mansour', $r3['answer'], 'names restored locally');
        $sent = implode("\n", $this->ai->prompts);
        $this->assertStringNotContainsString('Karim', $sent, 'pseudonymised before the provider');
        $this->assertStringNotContainsString('karim.secret@co.test', $sent);
        $this->assertSame(2, \App\Core\Ai\AiRequestLog::where('module_key', 'workforce.assistant')->where('metadata->request_id', $r3['request_id'])->count());
    }

    public function test_level_two_only_drafts_and_budget_degrades_cleanly(): void
    {
        $this->provider(['{"tool":"comms.draft","args":{"subject":"Planning","body":"Bonjour","audience":"équipe"}}', 'Brouillon prêt.']);
        $this->as($this->owner)->putJson('/api/assistant/settings', ['enabled' => true, 'monthly_request_cap' => 2]);
        $r = $this->as($this->owner)->postJson('/api/assistant/ask', ['question' => 'Prépare un message'])->assertOk()->json();
        $this->assertSame('draft', AiDraft::findOrFail($r['draft_id'])->status, 'nothing sent');
        $this->assertSame('over_budget', $this->as($this->owner)->postJson('/api/assistant/ask', ['question' => 'encore'])->json('state'));
    }

    public function test_standing_orders_are_level_three_only_capped_and_suspendable(): void
    {
        $this->provider([]);
        $this->as($this->owner)->putJson('/api/assistant/settings', ['enabled' => true]);
        $this->as($this->owner)->postJson('/api/assistant/orders', ['tool' => 'comms.draft', 'max_actions' => 5])->assertStatus(422); // not automatable
        $this->as($this->owner)->postJson('/api/assistant/orders', ['tool' => 'documents.remind_missing', 'max_actions' => 5])->assertCreated();
        $this->artisan('assistant:run-orders')->assertSuccessful();
        $this->assertSame(1, AiToolCall::where('channel', 'order')->where('status', 'ok')->count());
        // a level-3 tool is refused outside an order
        $this->provider(['{"tool":"documents.remind_missing","args":{}}']);
        $this->assertSame('level_not_allowed_on_channel', $this->as($this->owner)->postJson('/api/assistant/ask', ['question' => 'relance'])->json('refused'));
        // suspend → no run
        $this->as($this->owner)->putJson('/api/assistant/settings', ['enabled' => true, 'orders_suspended' => true])->assertOk();
        $this->artisan('assistant:run-orders', ['--force' => true])->assertSuccessful();
        $this->assertSame(1, AiToolCall::where('channel', 'order')->count());
        // sensitive actions can never be tools nor be automated
        $this->expectException(\LogicException::class);
        AiToolRegistry::register(new AiTool('leave.decide', 3, 'workforce.leave_approve', 'workforce_leave', 'x', [], fn () => []));
    }

    public function test_a_sensitive_tool_cannot_be_level_three(): void
    {
        $this->expectException(\LogicException::class);
        AiToolRegistry::register(new AiTool('x.sensitive', 3, null, 'workforce', 'x', [], fn () => [], sensitive: true));
    }

    public function test_mcp_is_read_draft_only_with_the_creator_rights(): void
    {
        $token = $this->as($this->owner)->postJson('/api/integrations/api-clients', ['name' => 'Claude', 'scopes' => ['assistant:read']])->assertCreated()->json('token');
        $this->flushHeaders();
        $rpc = fn (array $m) => $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1] + $m);
        $rpc(['method' => 'initialize', 'params' => []])->assertOk()->assertJsonPath('result.serverInfo.name', 'leezr');
        $names = collect($rpc(['method' => 'tools/list'])->json('result.tools'))->pluck('name')->all();
        $this->assertContains('requests.summary', $names);
        $this->assertNotContains('comms.draft', $names, 'draft tools need assistant:draft');
        $this->assertNotContains('documents.remind_missing', $names, 'level 3 never exposed');
        $this->assertFalse($rpc(['method' => 'tools/call', 'params' => ['name' => 'requests.summary', 'arguments' => []]])->json('result.isError'));
        $this->assertTrue($rpc(['method' => 'tools/call', 'params' => ['name' => 'comms.draft', 'arguments' => ['subject' => 'x']]])->json('result.isError'));
        $this->assertSame(-32601, $rpc(['method' => 'resources/write'])->json('error.code'));
        $this->assertSame(2, AiToolCall::where('channel', 'mcp')->count());
        // revoke → cut at once
        $this->as($this->owner)->postJson('/api/integrations/api-clients/'.\App\Modules\Integrations\Models\ApiClient::first()->id.'/revoke')->assertOk();
        $this->flushHeaders();
        $rpc(['method' => 'tools/list'])->assertStatus(401);
    }
}
