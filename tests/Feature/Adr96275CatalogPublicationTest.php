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
 * ADR-962.75 — the system catalog proposal can actually be approved (future date of effect) ; an invalid catalog is
 * refused before proposal or publication with the list of its invalid entries (never normalised later).
 */
class Adr96275CatalogPublicationTest extends TestCase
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

    public function test_the_system_proposal_is_approvable_and_published_to_review(): void
    {
        (require database_path('migrations/2026_12_31_000091_adr96271_propose_absence_type_catalog.php'))->up();
        $p = MarketRuleProposal::query()->where('rule_key', 'absence_type_catalog')->firstOrFail();
        $this->assertTrue($p->effective_from->isFuture());
        $this->actingAs($this->operator(['publish_market_rules'], 'pub'), 'platform')
            ->postJson("/api/platform/markets/FR/rules/proposals/{$p->id}/approve")->assertOk();
        $row = MarketRuleSet::query()->withoutGlobalScopes()->where('rule_key', 'absence_type_catalog')->firstOrFail();
        $this->assertNotSame('validated', $row->effectiveReviewStatus(), 'published, still to be legally reviewed');
        $this->assertNull(\App\Modules\Workforce\Leave\ReferenceLeaveTypeProvisioner::validatedCatalog('FR', $row->effective_from->toDateString()), 'not consumed before legal review');
    }

    public function test_a_stale_system_proposal_is_moved_to_a_future_date(): void
    {
        (require database_path('migrations/2026_12_31_000091_adr96271_propose_absence_type_catalog.php'))->up();
        MarketRuleProposal::query()->where('rule_key', 'absence_type_catalog')->update(['effective_from' => now()->toDateString()]);
        (require database_path('migrations/2026_12_31_000092_adr96275_catalog_proposal_future_date.php'))->up();
        $this->assertTrue(MarketRuleProposal::query()->where('rule_key', 'absence_type_catalog')->first()->effective_from->isFuture());
    }

    public function test_an_invalid_catalog_is_refused_with_its_entries(): void
    {
        $as = $this->actingAs($this->operator(['manage_markets'], 'mk'), 'platform');
        $ok = ['code' => 'annual_leave', 'name' => 'Congés payés', 'category' => 'paid_leave', 'accrual_mode' => 'monthly', 'legal_basis' => 'statutory', 'applicability' => 'always'];
        $body = ['domain' => 'workforce', 'rule_key' => 'absence_type_catalog', 'reference' => 'test', 'effective_from' => now()->addDays(10)->toDateString()];
        $r = $as->postJson('/api/platform/markets/FR/rules/proposals', $body + ['value' => ['types' => [$ok, ['code' => 'x y'] + $ok, ['code' => 'rtt', 'category' => 'invented'] + $ok, $ok]]])->assertStatus(422);
        $msg = $r->json('errors.value.0');
        foreach (['#2 (x y) : code', '#3 (rtt) : category', '#4 (annual_leave) : duplicate'] as $part) {
            $this->assertStringContainsString($part, $msg);
        }
        $as->postJson('/api/platform/markets/FR/rules/proposals', $body + ['value' => ['types' => [$ok]]])->assertCreated();
    }
}
