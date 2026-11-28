<?php

namespace Tests\Feature;

use App\Core\Alerts\PlatformAlert;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\CompanyRuleSources;
use App\Modules\Workforce\Conventions\ConventionChangeImpact;
use App\Modules\Workforce\Conventions\ConventionPropagation;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use App\Modules\Workforce\Conventions\ConventionWatch;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use App\Modules\Workforce\Conventions\Sources\ConventionSource;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-921 — a trade maintains itself and companies inherit validated convention updates without reconfiguring :
 * inherited values follow the referential at their date (nothing asked), own settings are kept and checked, an
 * incompatible own setting is a priority anomaly, the watch is idempotent / retried / supervised. Fixture values are
 * fictitious in the official shape ; « validated » is done by a designated reviewer through the existing review.
 */
class Adr921ConventionAutomationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private ConventionCollective $cc;

    private PlatformUser $jurist;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 09:00:00');
        $this->presenceCompany();
        JobdomainRegistry::sync();
        \App\Core\Jobdomains\JobdomainPresetResolver::clearCache();
        config(['conventions.watch.backoff_seconds' => [0, 0], 'conventions.kali_archive' => null]);
        $this->cc = ConventionCollective::create(['idcc' => '16', 'short_name' => 'Transports routiers', 'full_name' => 'Transports routiers', 'market_key' => 'FR', 'is_active' => true]);
        ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $this->cc->id, 'key' => 'ouvrier', 'label' => 'Ouvriers', 'source' => 'FICTIF']);
        ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $this->cc->id, 'key' => 'cadre', 'label' => 'Cadres', 'source' => 'FICTIF']);
        $this->jurist = $this->operator(['view_markets', 'review_market_rules_legal'], 'jurist');
        $this->validate($this->provision('break_min_minutes', ['amount' => 30], '2026-01-01'));
        $this->co->forceFill(['default_convention_collective_id' => $this->cc->id, 'convention_confirmed_at' => now()])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function provision(string $key, array $value, string $from, ?array $population = null): ConventionCollectiveRule
    {
        $res = ProvisionSubmission::submit($this->cc, ['domain' => 'workforce', 'rule_type' => 'break', 'rule_key' => $key, 'value' => $value, 'population' => $population,
            'effective_from' => $from, 'reference' => 'FICTIF avenant '.$from], 'import:test', null, \App\Core\Rules\RuleReviewStatus::TO_REVIEW);

        return $res['rule'];
    }

    /** the designated reviewer validates through the EXISTING review (pipeline : impacts + presets) */
    private function validate(ConventionCollectiveRule $r): void
    {
        app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $this->cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié sur le texte officiel (test)']);
    }

    private function breaks(string $date): array
    {
        return app(WorkforceRuleResolver::class)->resolveBreakRules($this->co->fresh(), Carbon::parse($date));
    }

    private function impact(): ?ConventionChangeImpact
    {
        return ConventionChangeImpact::where('company_id', $this->co->id)->where('item', 'like', 'provision:break_min_minutes%')->latest('id')->first();
    }

    // ── 3 + 4 : a new version detected and validated ; an INHERITED value follows it at its date, nothing is asked ──
    public function test_inherited_value_follows_the_validated_amendment_at_its_date_without_any_question(): void
    {
        $amendment = $this->provision('break_min_minutes', ['amount' => 35], '2026-09-01');
        app(\App\Modules\Workforce\Conventions\ConventionChangeAnalyzer::class)->analyseOpen(); // what the watch does after each submission
        $this->assertSame('legal_review', $this->impactFor($amendment)?->treatment, 'detected : awaiting the legal review, never applied');
        $this->assertSame(30, (int) $this->breaks('2026-09-02')['min_duration_minutes']['value'], 'unvalidated : the validated value keeps applying');

        $this->validate($amendment);
        $this->assertSame(30, (int) $this->breaks('2026-08-31')['target_duration_minutes']['value']);
        $this->assertSame(35, (int) $this->breaks('2026-09-01')['target_duration_minutes']['value'], 'inherited : 35 from its date, nothing written');
        $i = $this->impactFor($amendment);
        $this->assertSame('automatic', $i->treatment);
        $this->assertSame(0, ConventionChangeImpact::where('company_id', $this->co->id)->whereIn('treatment', ['company_confirmation', 'incompatible'])->count(), 'no confirmation asked');

        app(ConventionPropagation::class)->run(Carbon::parse('2026-08-31'));
        $this->assertSame('proposed', $i->fresh()->status, 'not before its date');
        $stats = app(ConventionPropagation::class)->run(Carbon::parse('2026-09-01'));
        $this->assertSame('applied', $i->fresh()->status);
        $this->assertSame(35, (int) $i->fresh()->detail['applied_value']);
        $this->assertSame(0, app(ConventionPropagation::class)->run(Carbon::parse('2026-09-02'))['applied'], 'idempotent');
        $this->assertGreaterThanOrEqual(1, $stats['applied']);
    }

    // ── 5 : an OWN setting is kept ; compatible → proposal, incompatible → priority anomaly ; provenance is explicit ──
    public function test_own_setting_is_kept_and_checked_and_an_equal_value_is_still_an_own_setting(): void
    {
        $other = $this->presenceCompanyClone();
        app(WorkforceRuleResolver::class)->setBreakRule($this->co, 'target_duration_minutes', 45);
        app(WorkforceRuleResolver::class)->setBreakRule($other, 'target_duration_minutes', 30); // EQUAL to the inherited value : still an own setting

        // the convention's target becomes 35 : both own settings are kept, still compliant → a proposal, nothing changes
        $target = $this->provision('break_target_minutes', ['amount' => 35], '2026-09-01');
        $this->validate($target);
        $this->assertSame('company_confirmation', $this->impactFor($target, $this->co->id)->treatment, '45 kept, proposed');
        $this->assertSame('company_confirmation', $this->impactFor($target, $other->id)->treatment, '30 kept (explicit own setting, not a value comparison)');
        $this->assertSame(45, (int) $this->breaks('2026-09-01')['target_duration_minutes']['value']);

        // the convention's MINIMUM becomes 35 : 30 is now below a mandatory minimum → priority anomaly ; 45 stays fine
        $amendment = $this->provision('break_min_minutes', ['amount' => 35], '2026-09-01');
        $this->validate($amendment);
        $mine = $this->impactFor($amendment, $this->co->id);
        $this->assertNotSame('incompatible', $mine->treatment);
        $this->assertSame(45, (int) $this->breaks('2026-09-01')['target_duration_minutes']['value']);
        $theirs = $this->impactFor($amendment, $other->id);
        $this->assertSame('incompatible', $theirs->treatment, '30 < new minimum 35 : priority anomaly, never shown compliant');
        $this->assertFalse($theirs->detail['compliance']['compatible']);
        $this->assertSame('target_duration_minutes', $theirs->detail['compliance']['rule'], 'the own setting moved by the bound is the one reported');
        $this->assertSame(35, (int) app(WorkforceRuleResolver::class)->resolveBreakRules($other->fresh(), Carbon::parse('2026-09-01'))['target_duration_minutes']['value'], 'engine protection');

        // Home decisions : the incompatibility comes first
        $d = (new \App\Modules\Workforce\Conventions\ConventionChangeDecisions)->decisions(new \App\Core\Home\HomeContext(request(), $other, $this->ownerOf($other), null));
        $this->assertSame('convention_incompatible', $d[0]['type']);
        $this->assertTrue($d[0]['priority']);

        // the company goes back to the recommended value : inherited again, the pending item is applied
        $rules = app(CompanyRuleSources::class);
        $row = collect($rules->list($other, null, null, '2026-09-01')['rules'])->firstWhere('key', 'target_duration_minutes');
        $this->assertSame('overridden', $row['provenance']);
        $this->assertFalse($row['compliant']);
        Carbon::setTestNow('2026-09-01 10:00:00');
        $rules->revert($other, 'target_duration_minutes', null);
        $this->assertSame('inherited', collect($rules->list($other->fresh())['rules'])->firstWhere('key', 'target_duration_minutes')['provenance']);
        $this->assertSame('applied', $theirs->fresh()->status);
    }

    // ── 5b : adopting the convention from the priority decision ends the OWN setting concerned (the target, not the minimum) ──
    public function test_adopting_from_the_incompatibility_ends_the_concerned_own_setting(): void
    {
        app(WorkforceRuleResolver::class)->setBreakRule($this->co, 'target_duration_minutes', 30);
        $this->validate($this->provision('break_min_minutes', ['amount' => 35], '2026-09-01'));
        $i = ConventionChangeImpact::where('company_id', $this->co->id)->where('treatment', 'incompatible')->firstOrFail();
        Carbon::setTestNow('2026-09-05 09:00:00');
        app(\App\Modules\Workforce\Conventions\CompanyConventionChanges::class)->decide($this->co, $i->id, 'accept', null);
        $this->assertFalse(\App\Modules\Workforce\Conventions\ConventionCompliance::overridden($this->co, 'break_target_minutes', Carbon::parse('2026-09-05')), 'own target ended');
        $this->assertSame(35, (int) $this->breaks('2026-09-05')['target_duration_minutes']['value']);
        $this->assertSame('inherited', collect(app(CompanyRuleSources::class)->list($this->co->fresh())['rules'])->firstWhere('key', 'target_duration_minutes')['provenance']);
        $this->assertSame(0, ConventionChangeImpact::where('company_id', $this->co->id)->where('status', 'proposed')->whereIn('treatment', ['incompatible', 'company_confirmation'])->count(), 'nothing left to decide');
    }

    // ── 6 : two categories with different rules ──
    public function test_two_categories_resolve_their_own_provision(): void
    {
        $this->validate($this->provision('break_min_minutes', ['amount' => 40], '2026-09-01', ['categories' => ['ouvrier']]));
        Carbon::setTestNow('2026-09-02 09:00:00');
        $rules = app(CompanyRuleSources::class);
        $ouvrier = collect($rules->list($this->co, null, 'ouvrier')['rules'])->firstWhere('key', 'min_duration_minutes');
        $cadre = collect($rules->list($this->co, null, 'cadre')['rules'])->firstWhere('key', 'min_duration_minutes');
        $this->assertSame(40, (int) $ouvrier['value']);
        $this->assertSame(30, (int) $cadre['value']);
        $this->assertSame('Ouvriers', $ouvrier['scope']['category']);
        $this->assertSame('convention', $ouvrier['source']);
    }

    // ── 7 + 8 : the watch is idempotent, retried, alerts on failure and resumes ──
    public function test_watch_replay_has_no_duplicate_and_a_failure_alerts_then_resolves(): void
    {
        $record = ['idcc' => '16', 'title' => 'Transports routiers', 'source_ref' => 'KALICONT000005635624', 'versions' => [['kind' => 'amendment', 'label' => 'Avenant 120', 'source_ref' => 'KALITEXT000001', 'effective_from' => '2026-09-01']],
            'provisions' => [['domain' => 'workforce', 'rule_type' => 'break', 'rule_key' => 'break_min_minutes', 'value' => ['amount' => 35], 'effective_from' => '2026-09-01', 'reference' => 'Avenant 120 art. 2']]];
        $good = $this->source([$record]);
        $watch = app(ConventionWatch::class);
        $r1 = $watch->run($good, 'FR');
        $this->assertSame('succeeded', $r1->status);
        $counts = fn () => [ConventionCollectiveRule::count(), \App\Modules\Workforce\Conventions\ConventionVersion::count(), \App\Modules\Workforce\Conventions\ConventionChange::count(), ConventionChangeImpact::count()];
        $after1 = $counts();
        $this->assertSame('succeeded', $watch->run($good, 'FR')->status);
        $this->assertSame($after1, $counts(), 'replay : no duplicate');

        $bad = $this->source(null);
        $failed = $watch->run($bad, 'FR');
        $this->assertSame('failed', $failed->status);
        $this->assertSame(3, $failed->stats['catalogue']['attempts'], 'retried with back-off');
        $alert = PlatformAlert::where('type', ConventionWatch::ALERT_TYPE)->first();
        $this->assertSame('active', $alert->status);
        $this->assertSame('succeeded', $watch->run($good, 'FR')->status);
        $this->assertSame('resolved', $alert->fresh()->status, 'the next success resolves the alert');
        $this->assertSame(1, PlatformAlert::where('type', ConventionWatch::ALERT_TYPE)->count(), 'one alert, never a flood');
    }

    // ── 1 + 2 + 9 : a trade prepares itself ; limited operators read it ──
    public function test_a_new_trade_prepares_itself_and_limited_operators_read_it(): void
    {
        config(['conventions.registry.enabled' => true]);
        $this->app->instance(CompanyRegistry::class, new CompanyRegistry('https://registry.test', 0));
        Http::preventStrayRequests();
        Http::fake([
            'https://registry.test/search?q=*' => Http::response(['results' => array_merge(array_fill(0, 8, ['activite_principale' => '49.41A']), array_fill(0, 2, ['activite_principale' => '52.29B']))]),
            'https://registry.test/search?activite_principale=*' => Http::response(['results' => array_fill(0, 24, ['complements' => ['liste_idcc' => ['0016']]])]),
            'https://code.travail.gouv.fr/*' => Http::response([]),
        ]);
        $admin = $this->operator(['manage_jobdomains', 'view_jobdomains'], 'admin2');
        $res = $this->actingAs($admin, 'platform')->postJson('/api/platform/jobdomains', ['key' => 'transport_marchandises', 'label' => 'Transport de marchandises'])->assertOk()->json();
        $this->assertSame('succeeded', $res['preparation']['status']);
        $jd = Jobdomain::where('key', 'transport_marchandises')->firstOrFail();
        $this->assertSame(['49.41A', '52.29B'], $jd->activity_codes['FR'], 'activity codes from the official registry (index)');

        $reader = $this->operator(['view_jobdomains'], 'reader');
        $r = $this->actingAs($reader, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/readiness")->assertOk()->json();
        $this->assertContains('16', collect($r['conventions'])->pluck('idcc')->all(), 'convention observed in the official declarations');
        $this->assertContains('workforce', $r['modules']['start']);
        $this->assertContains('source_unavailable', collect($r['exceptions'])->pluck('kind')->all(), 'no text archive here : said as an exception');
        $this->actingAs($reader, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/prepare")->assertForbidden();
        $this->actingAs($this->jurist, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/readiness")->assertOk();
        $this->actingAs($this->operator(['view_dashboard'], 'other'), 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/readiness")->assertForbidden();
    }

    // ── 10 : what the company sees is what the engine applies ──
    public function test_company_view_matches_the_values_really_applied(): void
    {
        $this->validate($this->provision('break_min_minutes', ['amount' => 35], '2026-09-01'));
        Carbon::setTestNow('2026-09-03 09:00:00');
        $seen = collect(app(CompanyRuleSources::class)->list($this->co)['rules'])->keyBy('key');
        $engine = $this->breaks('2026-09-03');
        foreach (['min_duration_minutes', 'target_duration_minutes'] as $k) {
            $this->assertEquals($engine[$k]['value'], $seen[$k]['value'], $k);
        }
        $config = app(\App\Modules\Workforce\Conventions\CompanyConfigurationResolver::class)->resolve(['company' => $this->co->fresh()]);
        $this->assertEquals(35, $config['breaks']['target_duration_minutes']['value'] ?? $config['breaks']['target_duration_minutes'] ?? null);
        $this->assertSame('inherited', $seen['target_duration_minutes']['provenance']);
    }

    // ── inherited functions follow their classification ; an edited one is kept ──
    public function test_inherited_functions_follow_the_classification_and_edited_ones_are_kept(): void
    {
        $cls = $this->provision('classification', ['levels' => [['coefficient' => '110 L', 'jobs' => ['Préparateur']], ['coefficient' => '115 L', 'jobs' => ['Cariste']]]], '2026-01-01');
        $cls->forceFill(['rule_type' => 'classification', 'domain' => 'workforce_contract'])->save();
        $this->validate($cls);
        foreach (['Préparateur' => '110 L', 'Cariste' => '115 L'] as $t => $c) {
            JobRole::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'title' => $t, 'source' => 'preset', 'metadata' => ['coefficient' => $c, 'origin' => 'convention_classification', 'provenance' => 'inherited']]);
        }
        $edited = JobRole::withoutGlobalScopes()->where('company_id', $this->co->id)->where('title', 'Cariste')->first();
        $edited->update(['title' => 'Cariste']); // no-op
        $edited->forceFill(['metadata' => array_merge($edited->metadata, ['coefficient' => '120 L'])])->save(); // the company changed it
        $this->assertSame('overridden', $edited->fresh()->metadata['provenance']);

        $next = ProvisionSubmission::submit($this->cc, ['domain' => 'workforce_contract', 'rule_type' => 'classification', 'rule_key' => 'classification', 'effective_from' => '2026-09-01',
            'value' => ['levels' => [['coefficient' => '112 L', 'jobs' => ['Préparateur']], ['coefficient' => '118 L', 'jobs' => ['Cariste', 'Agent de quai']]]], 'reference' => 'Avenant classification'],
            'import:test', null, \App\Core\Rules\RuleReviewStatus::TO_REVIEW)['rule'];
        $this->validate($next);
        $i = ConventionChangeImpact::where('company_id', $this->co->id)->where('item', 'functions:'.$next->id)->firstOrFail();
        $this->assertSame('automatic', $i->treatment, 'the company kept its convention functions : nothing asked');
        app(ConventionPropagation::class)->run(Carbon::parse('2026-09-01'));
        $roles = JobRole::withoutGlobalScopes()->where('company_id', $this->co->id)->get()->keyBy('title');
        $this->assertSame('112 L', $roles['Préparateur']->metadata['coefficient'], 'inherited : follows');
        $this->assertSame('120 L', $roles['Cariste']->metadata['coefficient'], 'edited : kept');
        $this->assertTrue($roles->has('Agent de quai'), 'new job of the classification added');
    }

    private function impactFor(ConventionCollectiveRule $rule, ?int $companyId = null): ?ConventionChangeImpact
    {
        return ConventionChangeImpact::where('company_id', $companyId ?? $this->co->id)->where('item', 'like', 'provision:'.$rule->rule_key.'%')
            ->whereIn('convention_change_id', \App\Modules\Workforce\Conventions\ConventionChange::where('convention_collective_rule_id', $rule->id)->pluck('id'))->latest('id')->first();
    }

    private function presenceCompanyClone(): \App\Core\Models\Company
    {
        $c = \App\Core\Models\Company::create(['name' => 'Autre '.uniqid(), 'slug' => 'autre-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR',
            'default_convention_collective_id' => $this->cc->id, 'convention_confirmed_at' => now()]);
        $this->activateCompanyModules($c);

        return $c;
    }

    private function ownerOf(\App\Core\Models\Company $c): \App\Core\Models\User
    {
        return \App\Core\Models\User::factory()->create();
    }

    private function source(?array $records): ConventionSource
    {
        return new class($records) implements ConventionSource
        {
            public function __construct(private readonly ?array $records) {}

            public function name(): string
            {
                return 'test';
            }

            public function available(): array
            {
                return ['ok' => true, 'reason' => null];
            }

            public function fetch(string $marketKey, array $knownIdcc = []): iterable
            {
                if ($this->records === null) {
                    throw new \RuntimeException('official source unreachable (test)');
                }

                return $this->records;
            }
        };
    }
}
