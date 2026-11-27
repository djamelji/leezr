<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\Preset;
use App\Core\Presets\PresetService;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Conventions\CompanyConfigurationResolver;
use App\Modules\Workforce\Conventions\ConventionCatalogueSync;
use App\Modules\Workforce\Conventions\ConventionChange;
use App\Modules\Workforce\Conventions\ConventionChangeAnalyzer;
use App\Modules\Workforce\Conventions\ConventionChangeImpact;
use App\Modules\Workforce\Conventions\ConventionDiscovery;
use App\Modules\Workforce\Conventions\ConventionVersion;
use App\Modules\Workforce\Conventions\Sources\LegifranceKaliSource;
use App\Modules\Workforce\Conventions\Sources\SnapshotFileSource;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-915 — convention-driven configuration engine. FICTITIOUS conventions, codes and values (test fixtures) ;
 * « validated » is set directly in the test database to stand for the legal reviewer, never on real data.
 */
class Adr915ConventionConfigurationEngineTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    /** @var array<string, ConventionCollective> */
    private array $cc = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $ref = 'FICTIF — correspondance publiée (test)';
        $this->cc['transport'] = $this->convention('T915', 'Transport fictif', ['codes' => ['49.41A'], 'reference' => $ref]);
        $this->cc['entrepot'] = $this->convention('E915', 'Entreposage fictif', ['codes' => ['52.29A'], 'reference' => $ref]);
        $this->cc['curated'] = $this->convention('C915', 'Choisie par la Platform', null);
        $this->cc['other'] = $this->convention('S915', 'Santé fictive', ['codes' => ['86.10Z'], 'reference' => $ref]);
        $this->cc['orphan'] = $this->convention('O915', 'Sans critère ni lien', null);
        Jobdomain::where('key', 'logistique')->update([
            'activity_codes' => json_encode(['FR' => ['49.41A', '52.29A']]),
            'convention_refs' => json_encode([['market_key' => 'FR', 'convention_collective_id' => $this->cc['curated']->id]]),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function convention(string $idcc, string $name, ?array $criteria): ConventionCollective
    {
        return ConventionCollective::create(['idcc' => $idcc, 'short_name' => $name, 'full_name' => $name, 'market_key' => 'FR', 'is_active' => true, 'activity_criteria' => $criteria]);
    }

    private function rule(ConventionCollective $cc, string $key, mixed $value, ?array $population = null, bool $validated = true, string $from = '2026-01-01',
        string $domain = 'workforce', string $type = 'working_time'): ConventionCollectiveRule
    {
        $r = ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => $domain, 'rule_type' => $type, 'rule_key' => $key,
            'value' => is_array($value) ? $value : ['amount' => $value], 'population' => $population, 'effective_from' => $from, 'override_mode' => 'replace',
            'source' => 'FICTIF', 'reference' => 'FICTIF art. '.$key, 'review_status' => 'to_review']);
        if ($validated) {
            $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save();
        }

        return $r;
    }

    private function category(ConventionCollective $cc, string $key): ConventionCategory
    {
        return ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $cc->id, 'key' => $key, 'label' => ucfirst($key), 'source' => 'FICTIF']);
    }

    private function family(string $family): void
    {
        Preset::create(['key' => $family.'_v1', 'family_key' => $family, 'kind' => 'planning', 'label' => $family, 'version' => 1, 'status' => 'published',
            'revision' => 1, 'content' => [], 'published_at' => now()]);
    }

    private function company(string $name, ?ConventionCollective $cc, ?string $naf = null): Company
    {
        $c = Company::create(['name' => $name, 'slug' => 'c915-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR', 'naf_code' => $naf]);
        if ($cc) {
            $c->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        }

        return $c;
    }

    private function config(array $ctx): array
    {
        return app(CompanyConfigurationResolver::class)->resolve($ctx);
    }

    private function writeSnapshot(array $conventions): string
    {
        $path = storage_path('framework/testing/conventions-'.uniqid().'.json');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode(['origin' => 'FICTIF extract', 'market_key' => 'FR', 'generated_at' => '2026-11-25', 'conventions' => $conventions]));

        return $path;
    }

    /** rows of every table a read must never touch */
    private function footprint(): array
    {
        return collect(['companies', 'company_policies', 'workforce_employment_contracts', 'company_modules', 'preset_applications', 'convention_collective_rules', 'workforce_leave_types'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => json_encode($r))->implode('|')])->all();
    }

    // ── 1. A JobDomain with several candidate conventions ───────────────────────────────────────────────────

    public function test_a_jobdomain_discovers_several_candidates_and_the_company_confirms_without_any_arbitrary_choice(): void
    {
        $jd = Jobdomain::where('key', 'logistique')->first();
        $ids = array_column(app(ConventionDiscovery::class)->forJobdomain($jd, 'FR'), 'id');
        sort($ids);
        $expected = [$this->cc['transport']->id, $this->cc['entrepot']->id, $this->cc['curated']->id];
        sort($expected);
        $this->assertSame($expected, $ids, 'curated + published activity criteria ; never the unrelated or the unreferenced one');

        $co = $this->company('Transporteur', null, '4941A');
        $before = $this->footprint();
        $d = app(ConventionDiscovery::class)->forCompany($co);
        $this->assertSame($this->cc['transport']->id, $d['single_match'], 'only the code match may be pre-selected');
        $this->assertSame(['activity_code_matches', 'no_criteria', 'activity_code_differs'], array_column($d['candidates'], 'match'));
        foreach ($d['candidates'] as $c) {
            $this->assertDoesNotMatchRegularExpression('/market|jobdomain|preset/i', $c['explanation']);
        }
        $this->assertSame($before, $this->footprint(), 'discovering never chooses nor writes');
        $this->assertNull($co->fresh()->convention_confirmed_at);

        $this->assertNull(app(ConventionDiscovery::class)->forCompany($this->company('Sans code', null))['single_match'], 'no code : nothing pre-selected');

        // the existing company screen gets the candidates, and only the company confirms (existing audited path)
        $this->co->forceFill(['naf_code' => '52.29A'])->save();
        $fw = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/workforce/working-time-setup')->assertOk()->json('framework');
        $this->assertSame($this->cc['entrepot']->id, $fw['single_match']);
        $this->assertCount(3, $fw['candidates']);
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])
            ->postJson('/api/workforce/working-time-setup/convention', ['convention_collective_id' => $this->cc['entrepot']->id])->assertSuccessful();
        $this->assertNotNull($this->co->fresh()->convention_confirmed_at);
    }

    // ── 2. Two companies of the same trade choosing different conventions ───────────────────────────────────

    public function test_two_companies_of_the_same_trade_get_the_configuration_of_their_own_convention(): void
    {
        $this->rule($this->cc['transport'], 'break_min_minutes', 30);
        $this->rule($this->cc['entrepot'], 'break_min_minutes', 45);
        $this->rule($this->cc['transport'], 'extra_leave_days', 2, null, true, '2026-01-01', 'workforce_leave', 'leave');
        $this->family('planning_base');
        $this->family('planning_warehouse');
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'planning', 'family_key' => 'planning_base']);
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'planning', 'family_key' => 'planning_warehouse', 'convention_collective_id' => $this->cc['entrepot']->id]);

        [$coA, $coB] = [$this->company('A', $this->cc['transport']), $this->company('B', $this->cc['entrepot'])];
        $before = $this->footprint();
        $a = $this->config(['company' => $coA]);
        $b = $this->config(['company' => $coB]);
        $this->assertSame($before, $this->footprint(), 'a resolution writes and activates nothing');

        $this->assertSame([30, 45], [$a['breaks']['min_duration_minutes']['value'], $b['breaks']['min_duration_minutes']['value']]);
        $this->assertSame(['convention', 'convention'], [$a['breaks']['min_duration_minutes']['source'], $b['breaks']['min_duration_minutes']['source']]);
        $this->assertSame(['planning_base', 'planning_warehouse'], [$a['preset_families'][0]['family_key'], $b['preset_families'][0]['family_key']]);
        $this->assertSame(['amount' => 2], $a['provisions']['leave'][0]['value']);
        $this->assertArrayNotHasKey('leave', $b['provisions']);
        $this->assertSame($a['modules'], $b['modules'], 'modules follow the trade and the offer, not the convention');

        // the baseline recommendation API is unchanged : conditional links are left to the resolver and survive an edit
        $this->assertSame(['planning_base'], array_column(PresetService::recommendationsFor('logistique', 'FR'), 'family_key'));
        PresetService::setRecommendations('logistique', [['kind' => 'planning', 'family_key' => 'planning_base']]);
        $this->assertSame(1, JobdomainPresetLink::where('convention_collective_id', $this->cc['entrepot']->id)->count());
    }

    // ── 3. Two professional categories with different presets ───────────────────────────────────────────────

    public function test_two_professional_categories_get_different_values_and_presets_and_an_unknown_one_blocks(): void
    {
        $this->category($this->cc['transport'], 'cadre');
        $this->category($this->cc['transport'], 'roulant');
        $this->rule($this->cc['transport'], 'break_min_minutes', 30, ['categories' => ['cadre']]);
        $this->rule($this->cc['transport'], 'break_min_minutes', 45, ['categories' => ['roulant']]);
        $this->rule($this->cc['transport'], 'overtime_premium_rate', ['rate' => 25], ['categories' => ['roulant']], true, '2026-01-01', 'workforce_payroll', 'overtime');
        $this->family('planning_base');
        $this->family('planning_drivers');
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'planning', 'family_key' => 'planning_base']);
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'planning', 'family_key' => 'planning_drivers', 'convention_collective_id' => $this->cc['transport']->id, 'categories' => ['Roulant']]);
        $co = $this->company('Cat', $this->cc['transport']);

        $cadre = $this->config(['company' => $co, 'category' => 'cadre']);
        $roulant = $this->config(['company' => $co, 'category' => 'roulant', 'work_model' => 'horaire', 'time_basis' => 'full_time']);
        $this->assertSame([30, 45], [$cadre['breaks']['min_duration_minutes']['value'], $roulant['breaks']['min_duration_minutes']['value']]);
        $this->assertSame(['planning_base', 'planning_drivers'], [$cadre['preset_families'][0]['family_key'], $roulant['preset_families'][0]['family_key']]);
        $this->assertArrayNotHasKey('overtime', $cadre['provisions'], 'the drivers premium is not the executives\'');
        $this->assertSame(['rate' => 25], $roulant['provisions']['overtime'][0]['value']);
        $this->assertSame(['cadre', 'roulant'], collect($cadre['classifications'])->pluck('key')->sort()->values()->all());

        $unknown = $this->config(['company' => $co, 'category' => 'inconnue']);
        $this->assertFalse($unknown['context']['category_known']);
        $this->assertSame(20, $unknown['breaks']['min_duration_minutes']['value'], 'country rule only');
        $this->assertContains(['section' => 'breaks', 'item' => 'min_duration_minutes', 'reason' => 'population_unverifiable'], $unknown['blocked']);
    }

    // ── 4. A convention changes with a new effective date ───────────────────────────────────────────────────

    public function test_a_new_dated_version_is_synchronised_traced_held_for_review_then_applies_only_from_its_date(): void
    {
        $this->rule($this->cc['transport'], 'break_min_minutes', 30);
        $co = $this->co;
        $co->forceFill(['default_convention_collective_id' => $this->cc['transport']->id, 'convention_confirmed_at' => now()])->save();
        $this->presenceEmployee('Signé');
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $co->id)->first();
        $this->assertNotNull($contract);
        $record = fn (array $provisions, array $versions) => [['idcc' => 'T915', 'title' => 'Transport fictif', 'source_ref' => 'KALICONT-T915', 'source_url' => 'https://example.test/t915',
            'activity_criteria' => ['codes' => ['49.41A'], 'reference' => 'FICTIF — correspondance publiée (test)'], 'versions' => $versions, 'provisions' => $provisions]];
        $base = ['kind' => 'base', 'label' => 'Texte de base', 'source_ref' => 'KALITEXT-1', 'effective_from' => '2020-01-01'];
        $avenant = ['kind' => 'amendment', 'label' => 'Avenant n° 1', 'source_ref' => 'KALITEXT-2', 'effective_from' => '2027-01-01'];
        $new = ['domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'break_min_minutes', 'value' => ['amount' => 35], 'effective_from' => '2027-01-01', 'reference' => 'Avenant n° 1, art. 3'];

        $sync = app(ConventionCatalogueSync::class);
        $run = $sync->run(new SnapshotFileSource($this->writeSnapshot($record([$new], [$base, $avenant]))), 'FR');
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(2, ConventionVersion::where('convention_collective_id', $this->cc['transport']->id)->count());
        $imported = ConventionCollectiveRule::where('rule_key', 'break_min_minutes')->whereDate('effective_from', '2027-01-01')->first();
        $this->assertSame('draft', $imported->effectiveReviewStatus(), 'an imported provision is never validated');
        $this->assertEqualsCanonicalizing(['new_version', 'amendment', 'rule_added'], ConventionChange::pluck('kind')->all());

        // idempotent : the same source again creates nothing
        $sync->run(new SnapshotFileSource($this->writeSnapshot($record([$new], [$base, $avenant]))), 'FR');
        $this->assertSame(3, ConventionChange::count());

        app(ConventionChangeAnalyzer::class)->analyseOpen();
        $added = ConventionChange::where('kind', 'rule_added')->first();
        $this->assertSame('legal_review', ConventionChangeImpact::where('convention_change_id', $added->id)->where('company_id', $co->id)->where('item', 'provision:break_min_minutes')->value('treatment'));
        $this->assertSame('legal_review', ConventionChangeImpact::where('company_id', $co->id)->where('item', 'convention_text')->where('convention_change_id', ConventionChange::where('kind', 'amendment')->value('id'))->value('treatment'));
        $this->assertSame(30, $this->config(['company' => $co, 'date' => '2026-12-31'])['breaks']['min_duration_minutes']['value'], 'before its date : the validated value');
        $after = $this->config(['company' => $co, 'date' => '2027-02-01']);
        // ADR-916 : the unvalidated new version never drops the validated right back to the country rule — the former
        // validated value keeps applying, flagged « pending review » ; the impact carries the date the review is due
        $this->assertSame(30, $after['breaks']['min_duration_minutes']['value']);
        $this->assertContains('superseded_pending_review', $after['breaks']['min_duration_minutes']['blocked']);
        $this->assertSame(35, $after['breaks']['min_duration_minutes']['pending']['value']['amount']);
        $this->assertSame('2027-01-01', ConventionChangeImpact::where('convention_change_id', $added->id)->where('company_id', $co->id)->where('item', 'provision:break_min_minutes')->first()->effective_from->toDateString());

        // the legal reviewer validates : prepared for its date, never before, nothing rewritten
        $imported->forceFill(['review_status' => 'validated', 'reviewed_value' => $imported->value])->save();
        app(ConventionChangeAnalyzer::class)->analyse($added->fresh());
        $impact = ConventionChangeImpact::where('convention_change_id', $added->id)->where('company_id', $co->id)->where('item', 'provision:break_min_minutes')->first();
        $this->assertSame('automatic', $impact->treatment);
        $this->assertSame(35, $impact->detail['prepared']['value']);
        $this->assertSame([30, 35], [$this->config(['company' => $co, 'date' => '2026-12-31'])['breaks']['min_duration_minutes']['value'],
            $this->config(['company' => $co, 'date' => '2027-01-01'])['breaks']['min_duration_minutes']['value']]);
        $this->assertSame('preserved', ConventionChangeImpact::where('convention_change_id', $added->id)->where('company_id', $co->id)->where('item', 'contracts')->value('treatment'));
        $this->assertSame($contract->toArray(), EmploymentContract::withoutGlobalScopes()->where('company_id', $co->id)->first()->toArray(), 'contracts untouched');

        // a different value for a VALIDATED provision is held, never written
        $sync->run(new SnapshotFileSource($this->writeSnapshot($record([['value' => ['amount' => 40]] + $new], [$base, $avenant]))), 'FR');
        $this->assertSame(['amount' => 35], $imported->fresh()->value);
        $this->assertSame('validated_value_kept', ConventionChange::where('kind', 'rule_changed')->latest('id')->first()->after['held']);
    }

    // ── 5. An existing company with customised parameters ───────────────────────────────────────────────────

    public function test_an_existing_company_keeps_its_customised_parameters_and_must_confirm(): void
    {
        $this->co->forceFill(['default_convention_collective_id' => $this->cc['transport']->id, 'convention_confirmed_at' => now()])->save();
        $this->presenceEmployee('Signé');
        app(WorkforceRuleResolver::class)->setWorkTimeRule($this->co, 'overtime_daily_threshold_hours', 9);
        $policy = CompanyPolicy::withoutGlobalScopes()->where('company_id', $this->co->id)->forKey('overtime_daily_threshold_hours')->first()->toArray();

        $rule = $this->rule($this->cc['transport'], 'overtime_daily_threshold_hours', 8, null, true, '2027-01-01');
        $change = ConventionChange::create(['convention_collective_id' => $this->cc['transport']->id, 'convention_collective_rule_id' => $rule->id, 'kind' => 'rule_added',
            'rule_key' => $rule->rule_key, 'effective_from' => '2027-01-01', 'after' => ['value' => $rule->value]]);
        $before = $this->footprint();
        app(ConventionChangeAnalyzer::class)->analyse($change);

        $impact = ConventionChangeImpact::where('convention_change_id', $change->id)->where('company_id', $this->co->id)->where('item', 'provision:overtime_daily_threshold_hours')->first();
        $this->assertSame('company_confirmation', $impact->treatment);
        $this->assertTrue($impact->detail['customised_by_company']);
        $this->assertSame('preserved', ConventionChangeImpact::where('convention_change_id', $change->id)->where('company_id', $this->co->id)->where('item', 'contracts')->value('treatment'));
        $this->assertSame($before, $this->footprint(), 'the analysis writes impacts only');
        $this->assertSame($policy, CompanyPolicy::withoutGlobalScopes()->where('company_id', $this->co->id)->forKey('overtime_daily_threshold_hours')->first()->toArray());
        $this->assertSame(9, (int) $this->config(['company' => $this->co, 'date' => '2027-02-01'])['work_time']['overtime_daily_threshold_hours']['value'], 'the company setting still wins');
    }

    // ── 6. A convention without validated legal referential ─────────────────────────────────────────────────

    public function test_a_convention_without_validated_rules_blocks_and_flags_instead_of_applying(): void
    {
        $this->rule($this->cc['curated'], 'break_min_minutes', 40, null, false);
        $this->rule($this->cc['curated'], 'extra_leave_days', 3, null, false, '2026-01-01', 'workforce_leave', 'leave');
        $co = $this->company('Unvalidated', $this->cc['curated']);

        $c = $this->config(['company' => $co]);
        $this->assertSame(20, $c['breaks']['min_duration_minutes']['value'], 'country rule, the unvalidated provision is not applied');
        $this->assertSame('blocked_not_validated', $c['provisions']['leave'][0]['status']);
        $this->assertNull($c['provisions']['leave'][0]['value']);
        $this->assertSame(['amount' => 3], $c['provisions']['leave'][0]['proposed_value'], 'shown as a proposal, flagged');
        $this->assertSame(['rules_validated' => 0, 'rules_to_review' => 2], array_intersect_key($c['convention'], array_flip(['rules_validated', 'rules_to_review'])));
        $this->assertNotEmpty($c['blocked']);

        $d = collect(app(ConventionDiscovery::class)->forJobdomain(Jobdomain::where('key', 'logistique')->first(), 'FR'))->keyBy('id');
        $this->assertSame('not_validated', $d[$this->cc['curated']->id]['legal_status']);
        $this->assertSame('no_rules', $d[$this->cc['entrepot']->id]['legal_status']);
    }

    // ── synchronisation : conservative, isolated, fail-closed ───────────────────────────────────────────────

    public function test_synchronisation_is_isolated_fail_closed_and_never_invents_a_correspondence(): void
    {
        $this->artisan('conventions:sync')->assertFailed(); // disabled by default
        $this->assertStringNotContainsString('conventions:sync', file_get_contents(base_path('routes/console.php')), 'never in the global scheduler');

        $this->assertSame('refused', app(ConventionCatalogueSync::class)->run(new LegifranceKaliSource([]), 'FR')->status, 'no credentials, no call');
        $this->assertSame('snapshot_missing', app(ConventionCatalogueSync::class)->run(new SnapshotFileSource(null), 'FR')->error);

        // a new convention is catalogued INACTIVE ; a correspondence without its source is dropped
        app(ConventionCatalogueSync::class)->run(new SnapshotFileSource($this->writeSnapshot([
            ['idcc' => 'N915', 'title' => 'Nouvelle fictive', 'source_ref' => 'KALICONT-N915', 'activity_criteria' => ['codes' => ['49.41A']], 'versions' => [], 'provisions' => []],
        ])), 'FR');
        $new = ConventionCollective::where('idcc', 'N915')->first();
        $this->assertFalse($new->is_active);
        $this->assertNull($new->activity_criteria);
        $this->assertNotContains($new->id, array_column(app(ConventionDiscovery::class)->forCompany($this->company('X', null, '4941A'))['candidates'], 'id'));

        // the official adapter, with recorded responses only (live mapping to verify under a separate GO)
        Http::fake(['https://oauth.test/*' => Http::response(['access_token' => 't']),
            'https://api.test/consult/kaliContIdcc' => Http::response(['id' => 'KALICONT-T915', 'titre' => 'Transport fictif', 'dateDebut' => '2020-01-01',
                'textesAttaches' => [['id' => 'KALITEXT-9', 'titre' => 'Avenant n° 9', 'dateDebut' => '2027-03-01']]])]);
        $run = app(ConventionCatalogueSync::class)->run(new LegifranceKaliSource(['oauth_url' => 'https://oauth.test/token', 'api_url' => 'https://api.test',
            'client_id' => 'x', 'client_secret' => 'y', 'market_key' => 'FR']), 'FR');
        $this->assertSame('succeeded', $run->status);
        $this->assertSame('2027-03-01', ConventionVersion::where('source_ref', 'KALITEXT-9')->first()->effective_from->toDateString());
        $this->assertSame(['codes' => ['49.41A'], 'reference' => 'FICTIF — correspondance publiée (test)'], $this->cc['transport']->fresh()->activity_criteria, 'KALI never rewrites criteria');
    }
}
