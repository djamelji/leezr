<?php

namespace Tests\Feature;

use App\Core\Automation\ActionExecutor;
use App\Core\Automation\Jobs\ProcessWorkflowJob;
use App\Core\Automation\WorkflowExecutionLog;
use App\Core\Automation\WorkflowRule;
use App\Core\Automation\WorkflowWebhookSecrets;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Security\BlockedDestinationException;
use App\Core\Security\OutboundUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-866 (Workforce 6.0 phase 0) — the Company workflow "webhook" action can no longer reach internal addresses
 * (SSRF): destination policy, DNS check + pinned address, no redirects, metadata endpoints refused, signed body,
 * encrypted secret never serialized, legacy rules blocked without being altered, tenant isolation.
 * No real network call is made: DNS is injected and HTTP is faked.
 */
class Adr866WebhookSsrfTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    /** @var array<string, string[]> */
    private array $dns = [
        'hooks.example.com' => ['93.184.216.34'],
        'evil-internal.example.com' => ['127.0.0.1'],
        'mixed.example.com' => ['93.184.216.34', '10.1.2.3'],
        'meta.example.com' => ['169.254.169.254'],
        'v6.example.com' => ['2606:4700::6810:84e5'],
        'v6local.example.com' => ['fd00::1'],
        'mapped.example.com' => ['::ffff:127.0.0.1'],
    ];

    private Company $a;
    private Company $b;
    private User $ownerA;
    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['security.outbound.allow_http' => false, 'security.outbound.allowed_ports' => [443, 8443], 'security.outbound.denied_hosts' => ['leezr.test']]);
        $this->useDns($this->dns);

        [$this->a, $this->ownerA] = $this->company('a');
        [$this->b, $this->ownerB] = $this->company('b');
    }

    private function useDns(array $map): void
    {
        $this->app->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn (string $h) => $map[$h] ?? []));
    }

    private function company(string $tag): array
    {
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'co-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro']);
        $this->activateCompanyModules($c);
        $this->setUpCompanyRbac($c);
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => 'owner']);

        return [$c, $u];
    }

    private function api(User $u, Company $c)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id]);
    }

    private function rulePayload(string $url): array
    {
        return ['name' => 'Hook', 'trigger_topic' => 'members.changed', 'actions' => [['type' => 'webhook', 'config' => ['url' => $url]]], 'enabled' => true];
    }

    // ── Guard ───────────────────────────────────────────────────────────

    public function test_the_guard_refuses_every_internal_or_tricky_destination(): void
    {
        $guard = app(OutboundUrlGuard::class);
        $refused = [
            'http://hooks.example.com/x' => 'https_required',
            'https://127.0.0.1/x' => 'internal_address',
            'https://localhost/x' => 'internal_address',
            'https://[::1]/x' => 'internal_address',
            'https://0.0.0.0/x' => 'internal_address',
            'https://169.254.169.254/latest/meta-data' => 'internal_address',
            'https://10.0.0.5/' => 'internal_address',
            'https://192.168.1.1/' => 'internal_address',
            'https://172.16.0.1/' => 'internal_address',
            'https://100.64.0.1/' => 'internal_address',
            'https://2130706433/' => 'internal_address',
            'https://0177.0.0.1/' => 'internal_address',
            'https://0x7f.0.0.1/' => 'internal_address',
            'https://[::ffff:127.0.0.1]/' => 'internal_address',
            'https://[fe80::1]/' => 'internal_address',
            'https://evil-internal.example.com/x' => 'internal_address',
            'https://mixed.example.com/x' => 'internal_address',
            'https://meta.example.com/x' => 'internal_address',
            'https://v6local.example.com/x' => 'internal_address',
            'https://mapped.example.com/x' => 'internal_address',
            'https://hooks.example.com:22/x' => 'port_not_allowed',
            'https://hooks.example.com:6379/x' => 'port_not_allowed',
            'https://intranet/x' => 'internal_address',
            'https://api.service.internal/x' => 'internal_address',
            'https://app.leezr.test/x' => 'denied_host',
            'https://unknown-host.example.com/x' => 'unresolvable_host',
            'https://user:pass@hooks.example.com/x' => 'credentials_in_url',
            'not a url' => 'invalid_url',
        ];
        foreach ($refused as $url => $reason) {
            try {
                $guard->check($url);
                $this->fail("Accepted: $url");
            } catch (BlockedDestinationException $e) {
                $this->assertSame($reason, $e->reason, $url);
            }
        }

        $ok = $guard->check('https://hooks.example.com/leezr?x=1');
        $this->assertSame('93.184.216.34', $ok->ip);
        $this->assertSame('hooks.example.com:443:93.184.216.34', $ok->curlResolve());
        $this->assertSame('2606:4700::6810:84e5', $guard->check('https://v6.example.com:8443/h')->ip);
        $this->assertSame('93.184.216.34', $guard->check('https://93.184.216.34/h')->ip);
    }

    // ── Saving a rule ──────────────────────────────────────────────────

    public function test_an_internal_destination_cannot_be_saved(): void
    {
        foreach (['https://169.254.169.254/latest', 'http://hooks.example.com/x', 'https://evil-internal.example.com/x'] as $url) {
            $this->api($this->ownerA, $this->a)->postJson('/api/workflows', $this->rulePayload($url))->assertStatus(422)->assertJsonValidationErrors('actions.0.config.url');
        }
        $this->api($this->ownerA, $this->a)->postJson('/api/workflows', ['name' => 'x', 'trigger_topic' => 'members.changed', 'actions' => [['type' => 'shell', 'config' => []]]])
            ->assertStatus(422)->assertJsonValidationErrors('actions.0.type');
        $this->api($this->ownerA, $this->a)->postJson('/api/workflows', ['name' => 'x', 'trigger_topic' => 'members.changed', 'actions' => [['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/x', 'headers' => ['Host' => 'internal']]]]])
            ->assertStatus(422)->assertJsonValidationErrors('actions.0.config');
        $this->assertSame(0, WorkflowRule::withoutCompanyScope()->count());
    }

    public function test_the_secret_is_shown_once_encrypted_at_rest_never_serialized_and_rotatable(): void
    {
        $res = $this->api($this->ownerA, $this->a)->postJson('/api/workflows', $this->rulePayload('https://hooks.example.com/leezr'))->assertCreated();
        $secret = $res->json('webhook_secrets.0');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertArrayNotHasKey('secret_enc', $res->json('data.actions.0.config'));
        $this->assertSame('••••'.substr($secret, -4), $res->json('data.actions.0.config.secret_hint'));

        $rule = WorkflowRule::withoutCompanyScope()->first();
        $stored = $rule->getAttributes()['actions'];
        $this->assertStringNotContainsString($secret, $stored, 'never stored in clear');
        $this->assertSame($secret, WorkflowWebhookSecrets::decrypt($rule->actions[0]['config']['secret_enc']));

        $index = $this->api($this->ownerA, $this->a)->getJson('/api/workflows')->assertOk();
        $this->assertStringNotContainsString('secret_enc', $index->getContent());
        $this->assertStringNotContainsString($secret, $index->getContent());

        // same URL (masked config sent back) → same secret, nothing shown
        $upd = $this->api($this->ownerA, $this->a)->putJson("/api/workflows/{$rule->id}", ['actions' => $index->json('data.0.actions')])->assertOk();
        $this->assertEquals((object) [], (object) $upd->json('webhook_secrets'));
        $this->assertSame($secret, WorkflowWebhookSecrets::decrypt($rule->fresh()->actions[0]['config']['secret_enc']));
        // client cannot inject its own secret material
        $this->api($this->ownerA, $this->a)->putJson("/api/workflows/{$rule->id}", ['actions' => [['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/leezr', 'secret_enc' => 'x']]]])->assertStatus(422);

        // rotation → new secret shown once, old one no longer valid
        $rot = $this->api($this->ownerA, $this->a)->putJson("/api/workflows/{$rule->id}", ['actions' => [['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/leezr', 'rotate_secret' => true]]]])->assertOk();
        $new = $rot->json('webhook_secrets.0');
        $this->assertNotSame($secret, $new);
        $this->assertSame($new, WorkflowWebhookSecrets::decrypt($rule->fresh()->actions[0]['config']['secret_enc']));
    }

    public function test_another_company_can_neither_read_nor_change_the_rule(): void
    {
        $id = $this->api($this->ownerA, $this->a)->postJson('/api/workflows', $this->rulePayload('https://hooks.example.com/leezr'))->assertCreated()->json('data.id');
        $this->api($this->ownerB, $this->b)->getJson("/api/workflows/{$id}")->assertNotFound();
        $this->api($this->ownerB, $this->b)->putJson("/api/workflows/{$id}", ['actions' => [['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/leezr', 'rotate_secret' => true]]]])->assertNotFound();
        $this->assertSame([], $this->api($this->ownerB, $this->b)->getJson('/api/workflows')->json('data'));
    }

    // ── Sending ─────────────────────────────────────────────────────────

    public function test_a_valid_webhook_is_sent_signed_pinned_without_internal_company_id(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $secret = WorkflowWebhookSecrets::generate();
        $results = ActionExecutor::execute(
            [['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/leezr', 'secret_enc' => WorkflowWebhookSecrets::encrypt($secret)]]],
            ['company_id' => $this->a->id, 'trigger_topic' => 'members.changed', 'payload' => ['member' => 7], 'rule_id' => 1],
        );
        $this->assertSame('success', $results[0]['status']);

        Http::assertSent(function (HttpRequest $r) use ($secret) {
            [$t, $v1] = array_map(fn ($p) => explode('=', $p, 2)[1], explode(',', $r->header('Leezr-Signature')[0]));
            $body = $r->body();
            $data = json_decode($body, true);

            return $r->url() === 'https://hooks.example.com/leezr'
                && hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $v1)
                && ! array_key_exists('company_id', $data)
                && $data['company'] === $this->a->slug
                && $r->header('Leezr-Event-Id')[0] === $data['id'];
        });
    }

    public function test_a_redirect_is_never_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin'])]);
        $results = ActionExecutor::execute([['type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/leezr']]], ['company_id' => $this->a->id, 'rule_id' => 1]);
        $this->assertSame('blocked', $results[0]['status']);
        $this->assertSame('redirect_blocked', $results[0]['reason']);
        Http::assertSentCount(1); // the redirect target was never requested
    }

    public function test_dns_rebinding_between_save_and_send_is_blocked(): void
    {
        $id = $this->api($this->ownerA, $this->a)->postJson('/api/workflows', $this->rulePayload('https://hooks.example.com/leezr'))->assertCreated()->json('data.id');
        $this->useDns(['hooks.example.com' => ['169.254.169.254']]); // the name now points to the metadata endpoint
        Http::fake();

        (new ProcessWorkflowJob($id, 'members.changed', []))->handle();

        Http::assertNothingSent();
        $log = WorkflowExecutionLog::withoutGlobalScopes()->where('workflow_rule_id', $id)->latest('id')->first();
        $this->assertSame('partial', $log->status);
        $this->assertSame('blocked', $log->actions_executed[0]['status']);
    }

    public function test_a_legacy_rule_with_an_internal_url_is_blocked_but_left_intact(): void
    {
        // created before ADR-866, bypassing validation
        $rule = WorkflowRule::withoutCompanyScope()->create(['company_id' => $this->a->id, 'name' => 'old', 'trigger_topic' => 'members.changed', 'actions' => [['type' => 'webhook', 'config' => ['url' => 'http://127.0.0.1:6379/']]], 'enabled' => true]);
        Http::fake();

        (new ProcessWorkflowJob($rule->id, 'members.changed', []))->handle();

        Http::assertNothingSent();
        $fresh = $rule->fresh();
        $this->assertSame('http://127.0.0.1:6379/', $fresh->actions[0]['config']['url'], 'the rule is not altered');
        $this->assertNotEmpty($fresh->actions[0]['config']['secret_enc'], 'a legacy webhook receives its secret');
        $this->assertSame('blocked_destination', WorkflowExecutionLog::withoutGlobalScopes()->where('workflow_rule_id', $rule->id)->first()->actions_executed[0]['error']);
    }

    public function test_other_actions_are_unchanged(): void
    {
        $results = ActionExecutor::execute([['type' => 'log', 'config' => ['message' => 'x']], ['type' => 'send_notification', 'config' => ['title' => 't']]], ['company_id' => $this->a->id, 'rule_id' => 1]);
        $this->assertSame(['success', 'success'], array_column($results, 'status'));
        $this->api($this->ownerA, $this->a)->postJson('/api/workflows', ['name' => 'n', 'trigger_topic' => 'members.changed', 'actions' => [['type' => 'send_notification', 'config' => ['title' => 'Hi']]]])->assertCreated();
    }
}
