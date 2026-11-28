<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Policies\CompanyPolicy;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\CompanyConfiguration;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-931 (lot 8 of audit 923) — « Votre configuration » : ONE list for the company, fed by its trade and confirmed
 * convention as the engines resolve them ; its lawful own settings kept on the same rows, an unlawful one said, inherited
 * values following a newly validated provision by themselves at its date ; the former second list is gone.
 */
class Adr931CompanyConfigurationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private PlatformUser $jurist;

    private ConventionCollective $cc;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        $role = PlatformRole::create(['key' => 'jurist931', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $this->jurist = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j931@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->jurist->roles()->attach($role->id);
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu (test)']);
        }
        $this->cc = ConventionCollective::create(['idcc' => '9931', 'short_name' => 'CC test', 'full_name' => 'CC test', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $this->cc->id, 'convention_confirmed_at' => now()])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(array $c, string $key): ?array
    {
        return collect($c['groups'])->flatten(1)->firstWhere('key', $key);
    }

    private function own(string $key, mixed $value): void
    {
        CompanyPolicy::create(['company_id' => $this->co->id, 'domain' => WorkforceRuleResolver::DOMAIN, 'policy_key' => $key, 'value' => $value, 'source' => 'admin_manual', 'effective_from' => '2020-01-01']);
    }

    public function test_one_list_with_the_company_own_settings_on_the_same_rows(): void
    {
        $this->own('daily_rest_min_hours', 12); // more protective than 11 h : lawful, kept
        $this->own('weekly_hours_max', 50);     // above the 48 h ceiling : not compliant
        $c = app(CompanyConfiguration::class)->build($this->co->fresh(), null, null);
        $rest = $this->row($c, 'daily_rest_min_hours');
        $this->assertSame([12.0, 'overridden', true], [(float) $rest['value'], $rest['customisation']['provenance'], $rest['customisation']['compliant']]);
        $max = $this->row($c, 'weekly_hours_max');
        $this->assertFalse($max['customisation']['compliant'], 'an unlawful own setting is said, never presented as compliant');
        $this->assertSame(48.0, (float) $max['value'], 'the legal ceiling applies');
        $this->assertSame([2, 1], [$c['summary']['customised'], $c['summary']['not_compliant']]);
        $this->assertArrayNotHasKey('customisation', $this->row($c, 'rest_weekly_min') ?? $this->row($c, 'weekly_rest_min_hours'), 'inherited rows carry nothing more');
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => (string) $this->co->id])->getJson('/api/workforce/convention-setup/compliance')->assertOk()->assertJsonStructure(['groups', 'summary', 'establishments', 'categories']);
    }

    public function test_inherited_values_follow_a_newly_validated_provision_by_themselves_and_own_settings_stay(): void
    {
        $this->own('daily_rest_min_hours', 13);
        $r = ProvisionSubmission::submit($this->cc, ['domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'break_min_minutes', 'value' => ['amount' => 30], 'effective_from' => '2027-01-01',
            'reference' => 'KALI (test) pause'], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $this->cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié (test)']);
        $before = app(CompanyConfiguration::class)->build($this->co->fresh(), null, null);
        $this->assertSame(20, (int) $this->row($before, 'min_duration_minutes')['value']);
        Carbon::setTestNow('2027-01-02 09:00:00');
        $after = app(CompanyConfiguration::class)->build($this->co->fresh(), null, null);
        $this->assertSame([30, 'convention'], [(int) $this->row($after, 'min_duration_minutes')['value'], $this->row($after, 'min_duration_minutes')['source']], 'inherited : follows at its date, nothing copied');
        $this->assertSame(13.0, (float) $this->row($after, 'daily_rest_min_hours')['value'], 'the lawful own setting is kept');
    }

    public function test_the_former_second_list_is_gone(): void
    {
        $page = file_get_contents(resource_path('js/pages/company/workforce/settings/[tab].vue'));
        $this->assertStringNotContainsString('ConventionRuleSources', $page);
        $this->assertFileDoesNotExist(resource_path('js/pages/company/workforce/settings/_ConventionRuleSources.vue'));
        $this->assertStringContainsString('<ConventionCompliance :can-manage="canManage" />', $page);
    }
}
