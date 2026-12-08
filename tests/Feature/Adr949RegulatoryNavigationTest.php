<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-949 — global search reaches the existing regulatory screens (trades, collective agreements, markets), each group
 * gated by the rights of the screen it opens ; cross links between a trade's conventions and the market rules.
 */
class Adr949RegulatoryNavigationTest extends TestCase
{
    use RefreshDatabase;

    private ConventionCollective $cc;

    private Jobdomain $trade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        $this->trade = Jobdomain::query()->firstOrCreate(['key' => 'logistique'], ['label' => 'Logistique']);
        Jobdomain::query()->firstOrCreate(['key' => 'nettoyage'], ['label' => 'Nettoyage']);
        $this->cc = ConventionCollective::create(['idcc' => '16', 'short_name' => 'Transports routiers', 'full_name' => 'Transports routiers et activités auxiliaires', 'market_key' => 'FR', 'is_active' => true]);
        ConventionCollective::create(['idcc' => '9999', 'short_name' => 'Transports sans convention', 'full_name' => 'Sans convention', 'market_key' => 'FR', 'is_active' => true]);
        Company::create(['name' => 'Acme', 'slug' => 'acme', 'market_key' => 'FR', 'plan_key' => 'starter', 'jobdomain_key' => 'logistique', 'default_convention_collective_id' => $this->cc->id]);
    }

    private function user(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => $key]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', array_merge(['view_dashboard'], $perms))->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'U', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function searchGroups(PlatformUser $u, string $q): \Illuminate\Support\Collection
    {
        return collect($this->actingAs($u, 'platform')->getJson('/api/platform/search?q='.urlencode($q))->assertOk()->json())->keyBy('title');
    }

    public function test_without_trade_or_market_rights_nothing_regulatory_is_found(): void
    {
        $g = $this->searchGroups($this->user([], 'dash'), 'Transports');
        $this->assertFalse($g->has('Collective agreements'));
        $this->assertFalse($g->has('Trades'));
        $this->assertFalse($this->searchGroups($this->user([], 'dash2'), 'FR')->has('Markets'));
    }

    public function test_a_convention_opens_the_conventions_of_the_trade_that_applies_it(): void
    {
        $g = $this->searchGroups($this->user(['review_market_rules_legal'], 'legal'), 'Transports');
        $items = $g->get('Collective agreements')['children'];
        $this->assertCount(1, $items, 'IDCC 9999 is not a convention and is never listed');
        $this->assertSame('IDCC 0016 · Transports routiers', $items[0]['title']);
        $this->assertSame(['name' => 'platform-jobdomains-id-tab', 'params' => ['id' => $this->trade->id, 'tab' => 'rules'], 'query' => ['convention' => $this->cc->id]], $items[0]['url']);

        // stored « 16 », typed in the official form « 0016 »
        $byIdcc = $this->searchGroups($this->user(['view_jobdomains'], 'reader'), '0016')->get('Collective agreements')['children'];
        $this->assertSame($this->cc->id, $byIdcc[0]['url']['query']['convention']);
    }

    public function test_an_unapplied_convention_with_several_trades_leads_to_the_trades_list(): void
    {
        $other = ConventionCollective::create(['idcc' => '3043', 'short_name' => 'Propreté', 'full_name' => 'Entreprises de propreté', 'market_key' => 'FR', 'is_active' => true]);
        $items = $this->searchGroups($this->user(['manage_jobdomains'], 'trades'), 'Propreté')->get('Collective agreements')['children'];
        $this->assertSame(['name' => 'platform-catalog-tab', 'params' => ['tab' => 'jobdomains']], $items[0]['url']);
        $this->assertNotNull($other->id);
    }

    public function test_trades_and_markets_follow_their_own_rights(): void
    {
        $trades = $this->user(['view_jobdomains'], 'tr');
        $this->assertSame(['name' => 'platform-jobdomains-id-tab', 'params' => ['id' => $this->trade->id, 'tab' => 'general']], $this->searchGroups($trades, 'Logist')->get('Trades')['children'][0]['url']);
        $this->assertFalse($this->searchGroups($trades, 'FR')->has('Markets'), 'a trade reader does not discover markets');

        $markets = $this->user(['view_markets'], 'mk');
        $m = $this->searchGroups($markets, 'FR')->get('Markets')['children'];
        $this->assertContains(['name' => 'platform-markets-key', 'params' => ['key' => 'FR']], array_column($m, 'url'));
        $this->assertFalse($this->searchGroups($markets, 'Logist')->has('Trades'), 'a market reader does not discover trades');
    }

    public function test_cross_links_are_wired_with_existing_rights(): void
    {
        $trade = file_get_contents(resource_path('js/pages/platform/jobdomains/[id]/[tab].vue'));
        $this->assertStringContainsString("['manage_markets', 'view_markets', 'publish_market_rules'].some(", $trade);
        $this->assertStringContainsString("name: 'platform-markets-key', params: { key: m }, query: { rule: '' }", $trade);
        $this->assertStringContainsString(':focus="conventionFocus"', $trade);
        $this->assertStringContainsString('query: route.query, hash: route.hash }) // ADR-949', $trade, 'the canonical rewrite keeps ?convention=');
        $legal = file_get_contents(resource_path('js/pages/platform/jobdomains/_ConventionLegal.vue'));
        $this->assertStringContainsString('c.id === props.focus?.conventionId', $legal, 'the searched agreement is listed even outside the trade');
        $this->assertStringContainsString('data-test="ref-cc-outside-trade"', $legal, 'and then flagged as readable, not applicable');

        $market = file_get_contents(resource_path('js/pages/platform/markets/[key].vue'));
        $this->assertStringContainsString("['manage_jobdomains', 'view_jobdomains', 'review_market_rules_legal'].some(", $market);
        $this->assertStringContainsString("name: 'platform-catalog-tab', params: { tab: 'jobdomains' }", $market);
    }
}
