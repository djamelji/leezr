<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-930 (lot 7 of audit 923) — ONE trade screen : activity → convention → category / job → sub-sector / territory → the
 * full configuration as the engines resolve it, for conventions 16, 2216, 1090 and 2683, driving vs sedentary staff and
 * different categories ; the legal reviewer reaches the provision to verify from its row ; the former three views and
 * seven sections are gone from the screen (settings and exceptions in a drawer). Validation = a TEST reviewer ; the
 * equivalence durations are FICTITIOUS test values.
 */
class Adr930JobdomainConfiguratorTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Jobdomain $jd;

    private PlatformUser $jurist;

    private array $cc = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        JobdomainRegistry::sync();
        $this->jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        $this->jurist = $this->operator(['view_markets', 'review_market_rules_legal'], 'jurist');
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu (test)']);
        }
        foreach (['16' => 'Transports routiers', '2216' => 'Commerce alimentaire', '1090' => 'Services de l\'automobile', '2683' => 'Portage de presse'] as $idcc => $name) {
            $this->cc[$idcc] = ConventionCollective::create(['idcc' => (string) $idcc, 'short_name' => $name, 'full_name' => $name, 'market_key' => 'FR', 'is_active' => true]);
        }
        ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $this->cc['16']->id, 'key' => 'ouvrier', 'label' => 'Ouvriers', 'source' => 'FICTIF']);
        ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $this->cc['16']->id, 'key' => 'cadre', 'label' => 'Cadres', 'source' => 'FICTIF']);
        $eq = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'weekly_hours_equivalence', 'scope' => 'national', 'effective_from' => '2020-01-01', 'source' => 'platform',
            'reference' => 'FICTIF (test) équivalences', 'review_status' => RuleReviewStatus::TO_REVIEW,
            'value' => ['regimes' => [['conventions' => ['16'], 'staff_groups' => ['roulant'], 'driving_jobs' => ['courte_distance'], 'weekly_hours' => 39]]]]);
        app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $eq->id, ['decision' => 'validated', 'note' => 'Valeurs de test']);
        $this->provision('1090', 'workforce_payroll', 'overtime_premium', ['relative_to' => 'legal_duration', 'tiers' => [['first_hours' => 8, 'rate_percent' => 25], ['rate_percent' => 50]]], true);
        $this->provision('2216', 'workforce_leave', 'annual_leave_seniority', ['tiers' => [['min_years' => 10, 'days' => 1]], 'basis' => 'ouvrables', 'prorata' => true, 'before_rounding' => true], true);
        $this->provision('16', 'workforce_payroll', 'overtime_premium', ['tiers' => [['from_hour' => 40, 'to_hour' => 47, 'rate_percent' => 25]]], false);
        $this->provision('16', 'workforce', 'annual_leave', ['days_per_month' => 2.5, 'max_days' => 30, 'unit' => 'working_days'], true, ['categories' => ['cadre']]);
    }

    private function provision(string $idcc, string $domain, string $key, array $value, bool $validate, ?array $population = null): void
    {
        $r = ProvisionSubmission::submit($this->cc[$idcc], ['domain' => $domain, 'rule_type' => 'working_time', 'rule_key' => $key, 'value' => $value, 'population' => $population, 'effective_from' => '2020-01-01',
            'reference' => "KALI (test) $idcc $key"], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        if ($validate) {
            app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $this->cc[$idcc]->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié (test)']);
        }
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function config(array $q, ?PlatformUser $as = null): array
    {
        return $this->actingAs($as ?? $this->operator(['view_jobdomains'], 'r'.uniqid()), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/reference-configuration?".http_build_query($q + ['market_key' => 'FR']))->assertOk()->json();
    }

    private function row(array $c, string $key): ?array
    {
        return collect($c['groups'])->flatten(1)->firstWhere('key', $key);
    }

    public function test_one_selection_gives_the_full_configuration_for_each_convention(): void
    {
        $c1090 = $this->config(['convention_id' => $this->cc['1090']->id]);
        $this->assertSame(['convention', 'applied', 'payroll'], [$this->row($c1090, 'overtime_scale')['source'], $this->row($c1090, 'overtime_scale')['status'], $this->row($c1090, 'overtime_scale')['controls'][0]]);
        foreach (['working_time', 'overtime', 'night', 'sunday_holiday', 'leave', 'contracts', 'pay', 'classification'] as $g) {
            $this->assertArrayHasKey($g, $c1090['groups'], "$g is part of the configuration");
        }
        $this->assertSame('applied', $this->row($this->config(['convention_id' => $this->cc['2216']->id]), 'annual_leave_seniority')['status'], 'the validated seniority days of IDCC 2216');
        $c2683 = $this->config(['convention_id' => $this->cc['2683']->id]);
        $this->assertSame(['law', 'applied'], [$this->row($c2683, 'overtime_scale')['source'], $this->row($c2683, 'overtime_scale')['status']], 'no provision : the validated law');
        // IDCC 16 : its overtime provision is not validated → unknown, with the reviewer's access to THAT provision
        $o = $this->row($this->config(['convention_id' => $this->cc['16']->id]), 'overtime_scale');
        $this->assertSame('to_review', $o['status']);
        $this->assertSame(['kind' => 'convention', 'convention_id' => $this->cc['16']->id, 'rule_key' => 'overtime_scale'], $o['review']);
    }

    public function test_driving_and_sedentary_staff_and_categories_change_what_the_company_receives(): void
    {
        $base = ['convention_id' => $this->cc['16']->id, 'category' => 'ouvrier'];
        $this->assertSame(['staff_groups' => ['roulant'], 'driving_jobs' => ['courte_distance']], array_intersect_key($this->config($base)['dimensions'], array_flip(['staff_groups', 'driving_jobs'])),
            'only the choices that change the configuration are offered');
        $thr = fn (array $q) => $this->row($this->config($base + $q), 'weekly_hours_legal');
        $this->assertSame([35, 'applied'], [(int) $thr(['staff_group' => 'sedentaire'])['value']['amount'], $thr(['staff_group' => 'sedentaire'])['status']]);
        $this->assertSame([39, 'applied'], [(int) $thr(['staff_group' => 'roulant', 'driving_job' => 'courte_distance'])['value']['amount'], $thr(['staff_group' => 'roulant', 'driving_job' => 'courte_distance'])['status']]);
        $this->assertSame('to_decide', $thr(['staff_group' => 'roulant'])['status'], 'a driver without job : to decide, never 35 h assumed');
        // a provision for « cadres » only : the category changes the source of the paid-leave right
        $this->assertSame('convention', $this->row($this->config(['convention_id' => $this->cc['16']->id, 'category' => 'cadre']), 'annual_leave')['source']);
        $this->assertSame('law', $this->row($this->config($base), 'annual_leave')['source']);
    }

    public function test_the_legal_reviewer_reads_the_configuration_and_writes_nothing_of_the_trade(): void
    {
        $c = $this->config(['convention_id' => $this->cc['16']->id], $this->jurist);
        $this->assertNotEmpty(collect($c['groups'])->flatten(1)->filter(fn ($r) => isset($r['review'])));
        $this->actingAs($this->jurist, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk();
        $this->actingAs($this->jurist, 'platform')->putJson("/api/platform/jobdomains/{$this->jd->id}/conventions/activity-codes", ['activity_codes' => ['FR' => []]])->assertForbidden();
        $this->actingAs($this->operator(['view_dashboard'], 'nobody'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/reference-configuration")->assertForbidden();
    }

    public function test_the_trade_page_is_one_screen_without_the_former_views(): void
    {
        $page = file_get_contents(resource_path('js/pages/platform/jobdomains/[id]/[tab].vue'));
        $this->assertStringContainsString('<JobdomainConfigurator', $page);
        $this->assertStringNotContainsString('data-test="jd-tabs"', $page, 'no tab layer');
        $this->assertStringNotContainsString('JobdomainOverview', $page);
        $this->assertStringNotContainsString('JobdomainAutomatic', $page);
        $this->assertStringNotContainsString('JobdomainStartPreview', $page, 'one preview : the configurator');
        $this->assertStringContainsString('VNavigationDrawer', $page, 'settings and exceptions on demand');
        foreach (['_JobdomainOverview.vue', '_JobdomainAutomatic.vue', '_JobdomainStartPreview.vue', '_JobdomainReferenceConfig.vue'] as $gone) {
            $this->assertFileDoesNotExist(resource_path('js/pages/platform/jobdomains/'.$gone));
        }
    }
}
