<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Markets\MarketRuleSet;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-880 — Platform governance: Market rules published as new dated versions (never editing the past); outbox counters. */
class Adr880PlatformGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_market_rules_get_new_versions_never_a_rewrite_of_the_past(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        $ops = $this->operator(['manage_markets'], 'mk');
        $as = $this->actingAs($ops, 'platform');

        $rules = $as->getJson('/api/platform/markets/FR/rules')->assertOk()->json('rules');
        $geo = collect($rules)->firstWhere('rule_key', 'time.geo_retention');
        $this->assertSame('in_force', $geo['versions'][0]['state']);

        $body = ['domain' => 'workforce_time', 'rule_key' => 'time.geo_retention', 'value' => ['days' => 45], 'reference' => 'Délibération CNIL (test)'];
        $url = '/api/platform/markets/FR/rules/proposals'; // ADR-897 : proposed, then validated by another operator
        $as->postJson($url, $body + ['effective_from' => now()->toDateString()])->assertStatus(422); // not retroactive, not today
        $as->postJson($url, ['value' => ['weeks' => 6]] + $body + ['effective_from' => now()->addDays(10)->toDateString()])->assertStatus(422); // structure kept
        $as->postJson($url, ['rule_key' => 'time.invented'] + $body + ['effective_from' => now()->addDays(10)->toDateString()])->assertStatus(422);
        $as->postJson('/api/platform/markets/FR/rules/simulate', $body + ['effective_from' => now()->addDays(10)->toDateString()])->assertOk()->assertJsonPath('replaces.days', 60);
        $id = $as->postJson($url, $body + ['effective_from' => now()->addDays(10)->toDateString()])->assertCreated()->json('proposal.id');
        $this->actingAs($this->operator(['publish_market_rules'], 'pub'), 'platform')->postJson("{$url}/{$id}/approve")->assertOk();

        $this->assertSame(60, MarketRuleSet::where('rule_key', 'time.geo_retention')->where('source', '!=', 'platform')->first()->value['days'], 'the existing version is untouched');
        $versions = collect($as->getJson('/api/platform/markets/FR/rules')->json('rules'))->firstWhere('rule_key', 'time.geo_retention')['versions'];
        $this->assertSame(['scheduled', 'in_force'], array_column($versions, 'state'));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'market_rule.version_published']);

        $this->actingAs($this->operator(['view_modules'], 'other'), 'platform')->getJson('/api/platform/markets/FR/rules')->assertForbidden();
    }

    public function test_outbox_supervision_is_counters_only_and_replay_needs_governance(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $viewer = $this->operator(['realtime.metrics.view'], 'rtv');
        $res = $this->actingAs($viewer, 'platform')->getJson('/api/platform/realtime/outbox')->assertOk()->json();
        $this->assertSame(['transport', 'pending', 'oldest_pending_seconds', 'events_24h', 'companies_24h', 'consumers'], array_keys($res));
        $this->actingAs($viewer, 'platform')->postJson('/api/platform/realtime/outbox/replay')->assertForbidden();
        $this->actingAs($this->operator(['realtime.metrics.view', 'realtime.governance'], 'rtg'), 'platform')->postJson('/api/platform/realtime/outbox/replay')->assertOk();
    }
}
