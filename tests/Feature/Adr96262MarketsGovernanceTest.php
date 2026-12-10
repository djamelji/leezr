<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.62 (H5.3c) — the markets list is read with the same rights as a market file (view_markets / manage_markets /
 * publish_market_rules) ; every administration operation stays manage_markets ; view_markets grants nothing on the
 * catalogue (organisation presets).
 */
class Adr96262MarketsGovernanceTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
    }

    public function test_a_market_reader_lists_and_reads_markets_but_administers_nothing(): void
    {
        foreach (['view_markets' => 'reader', 'publish_market_rules' => 'publisher'] as $perm => $key) {
            $as = $this->actingAs($this->operator([$perm], $key), 'platform');
            $as->getJson('/api/platform/markets')->assertOk()->assertJsonFragment(['key' => 'FR']);
            $as->getJson('/api/platform/markets/FR')->assertOk();
            $as->getJson('/api/platform/markets/export')->assertForbidden();
            $as->postJson('/api/platform/markets', ['key' => 'ZZ', 'name' => 'Zed'])->assertForbidden();
            $id = Market::where('key', 'FR')->value('id');
            $as->putJson("/api/platform/markets/{$id}/toggle-active")->assertForbidden();
            $as->putJson("/api/platform/markets/{$id}/set-default")->assertForbidden();
            $as->postJson('/api/platform/markets/import-preview', [])->assertForbidden();
            // the catalogue stays behind its own rights
            $as->getJson('/api/platform/organization-presets')->assertForbidden();
        }
    }

    public function test_without_any_market_right_the_list_is_refused(): void
    {
        $this->actingAs($this->operator(['view_billing'], 'billing'), 'platform')->getJson('/api/platform/markets')->assertForbidden();
    }

    public function test_the_manager_keeps_the_administration(): void
    {
        $as = $this->actingAs($this->operator(['manage_markets'], 'manager'), 'platform');
        $as->getJson('/api/platform/markets')->assertOk();
        $as->getJson('/api/platform/markets/export')->assertOk();
    }
}
