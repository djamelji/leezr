<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Markets\MarketRuleSet;
use App\Modules\Platform\Markets\Rules\MarketRuleProposal;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-897 (Lot 6) — Platform governance : Market rule versions proposed then validated by ANOTHER operator (four-eyes,
 * configurable), distinct read / propose / publish rights, readers never see a Market's companies ; read-only
 * Workforce referentials ; integrations read right with real state and quotas, never a secret ; notification topics
 * install status ; new rights never offered to the historical admin role.
 */
class Adr897PlatformGovernanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function body(int $days = 30, int $in = 10): array
    {
        return ['domain' => 'workforce_time', 'rule_key' => 'time.geo_retention', 'value' => ['days' => $days], 'reference' => 'Délibération (test)', 'effective_from' => now()->addDays($in)->toDateString()];
    }

    public function test_a_rule_version_is_proposed_then_validated_by_another_operator(): void
    {
        $author = $this->operator(['manage_markets', 'publish_market_rules'], 'author');
        $publisher = $this->operator(['publish_market_rules'], 'publisher');
        $reader = $this->operator(['view_markets'], 'reader');
        $url = '/api/platform/markets/FR/rules/proposals';

        $id = $this->actingAs($author, 'platform')->postJson($url, $this->body())->assertCreated()->json('proposal.id');
        $this->assertSame(0, MarketRuleSet::where('source', 'platform')->count(), 'a proposal is not a rule');
        $this->actingAs($author, 'platform')->postJson($url, $this->body(20, 12))->assertStatus(422); // one pending per rule

        // four-eyes : the author can not validate nor reject his own version ; readers can not decide
        $this->actingAs($author, 'platform')->postJson("{$url}/{$id}/approve")->assertForbidden();
        $this->actingAs($author, 'platform')->postJson("{$url}/{$id}/reject", ['reason' => 'non'])->assertForbidden();
        $this->actingAs($reader, 'platform')->postJson("{$url}/{$id}/approve")->assertForbidden();
        $this->actingAs($reader, 'platform')->postJson($url, $this->body())->assertForbidden();
        $this->actingAs($publisher, 'platform')->postJson($url, $this->body())->assertForbidden(); // publishing ≠ preparing

        // the reader sees the rules and the pending proposal, never the Market's companies
        $rules = $this->actingAs($reader, 'platform')->getJson('/api/platform/markets/FR/rules')->assertOk()->json();
        $this->assertSame('pending', $rules['proposals'][0]['status']);
        $this->assertTrue($rules['four_eyes']);
        $this->assertNull($this->actingAs($reader, 'platform')->getJson('/api/platform/markets/FR')->assertOk()->json('companies'));

        // another operator validates : the dated version exists, with its author and validator in the history
        $this->actingAs($publisher, 'platform')->postJson("{$url}/{$id}/approve")->assertOk();
        $this->actingAs($publisher, 'platform')->postJson("{$url}/{$id}/approve")->assertStatus(409);
        $row = MarketRuleSet::where('source', 'platform')->firstOrFail();
        $this->assertSame(30, $row->value['days']);
        $v = collect(collect($this->actingAs($reader, 'platform')->getJson('/api/platform/markets/FR/rules')->json('rules'))->firstWhere('rule_key', 'time.geo_retention')['versions'])->firstWhere('id', $row->id);
        $this->assertSame('author Op', $v['proposed_by_name']);
        $this->assertSame('publisher Op', $v['validated_by_name']);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'market_rule.version_proposed']);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'market_rule.version_published']);
    }

    public function test_reject_needs_a_reason_withdraw_is_the_authors_and_four_eyes_is_configurable(): void
    {
        $author = $this->operator(['manage_markets', 'publish_market_rules'], 'author');
        $other = $this->operator(['manage_markets', 'publish_market_rules'], 'other');
        $url = '/api/platform/markets/FR/rules/proposals';

        $id = $this->actingAs($author, 'platform')->postJson($url, $this->body())->assertCreated()->json('proposal.id');
        $this->actingAs($other, 'platform')->postJson("{$url}/{$id}/reject")->assertStatus(422);
        $this->actingAs($other, 'platform')->postJson("{$url}/{$id}/withdraw")->assertForbidden();
        $this->actingAs($other, 'platform')->postJson("{$url}/{$id}/reject", ['reason' => 'Référence juridique à préciser'])->assertOk()->assertJsonPath('proposal.status', 'rejected');

        $id2 = $this->actingAs($author, 'platform')->postJson($url, $this->body(40, 15))->assertCreated()->json('proposal.id');
        $this->actingAs($author, 'platform')->postJson("{$url}/{$id2}/withdraw")->assertOk()->assertJsonPath('proposal.status', 'withdrawn');

        // a single-operator installation may turn the rule off explicitly
        config(['governance.four_eyes' => false]);
        $id3 = $this->actingAs($author, 'platform')->postJson($url, $this->body(45, 20))->assertCreated()->json('proposal.id');
        $this->actingAs($author, 'platform')->postJson("{$url}/{$id3}/approve")->assertOk();
        $this->assertSame(3, MarketRuleProposal::count());
        $this->assertSame(1, MarketRuleSet::where('source', 'platform')->count());
    }

    public function test_referentials_integrations_and_notifications_are_read_with_their_own_rights(): void
    {
        $ref = $this->operator(['view_workforce_referentials'], 'ref');
        $r = $this->actingAs($ref, 'platform')->getJson('/api/platform/workforce/referentials')->assertOk()->json();
        $this->assertContains('forfait_jours', $r['work_models']);
        $this->assertSame(['A', 'B', 'C', 'D'], $r['time_modes'], 'Lot 1 (ADR-908) : D = services only, for independents');
        $this->assertNotEmpty(collect($r['rules'])->where('rule_key', 'time.mode_c_substitutes'));
        $this->assertFalse($r['carry_over_applied']);
        $this->actingAs($ref, 'platform')->getJson('/api/platform/markets/FR/rules')->assertForbidden(); // referentials ≠ Market rules
        $this->actingAs($ref, 'platform')->getJson('/api/platform/integrations')->assertForbidden();

        $int = $this->operator(['view_integrations'], 'int');
        config(['signature.external' => ['enabled' => true, 'api_base' => 'https://x.test', 'api_key' => 'secret-key-123', 'webhook_secret' => '', 'levels' => ['simple']]]);
        $res = $this->actingAs($int, 'platform')->getJson('/api/platform/integrations')->assertOk();
        $this->assertSame('not_configured', collect($res->json('services'))->firstWhere('key', 'external_signature')['status']);
        $this->assertSame(1200, $res->json('quotas.api_requests_per_minute.business'));
        $this->assertStringNotContainsString('secret-key-123', $res->getContent());
        $this->assertStringNotContainsString('https://x.test', $res->getContent());

        $notif = $this->operator(['manage_notifications'], 'notif');
        $install = $this->actingAs($notif, 'platform')->getJson('/api/platform/notifications/topics')->assertOk()->json('install');
        $this->assertArrayHasKey('missing', $install);

        // none of the new rights is offered automatically to the historical admin role
        $explicit = \App\Platform\RBAC\PlatformPermissionCatalog::notOfferedToAdmin();
        foreach (['view_markets', 'publish_market_rules', 'view_workforce_referentials', 'view_integrations'] as $k) {
            $this->assertContains($k, $explicit);
        }
    }

    /** An environment not yet migrated keeps reading its rules ; preparing a version says why it is unavailable. */
    public function test_rules_stay_readable_before_the_proposals_migration(): void
    {
        \Illuminate\Support\Facades\Schema::drop('market_rule_proposals');
        $op = $this->operator(['manage_markets'], 'mk');
        $this->actingAs($op, 'platform')->getJson('/api/platform/markets/FR/rules')->assertOk()->assertJsonPath('proposals_available', false)->assertJsonPath('proposals', []);
        $this->actingAs($op, 'platform')->postJson('/api/platform/markets/FR/rules/proposals', $this->body())->assertStatus(503);
    }
}
