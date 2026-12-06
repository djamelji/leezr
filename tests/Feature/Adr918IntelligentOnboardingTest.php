<?php

namespace Tests\Feature;

use App\Core\Companies\CompanyOnboardingChecklist;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Models\Company;
use App\Core\Presets\PresetApplication;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Conventions\CompanyConventionEvidence;
use App\Modules\Workforce\Conventions\ConventionChangeImpact;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-918 — intelligent Company onboarding : activity + company → official lookup → only the necessary confirmations →
 * presets of the CONFIRMED convention (validated provisions, right sub-sector) → a Home with the remaining actions.
 * Fixture provisions are fictitious values in the official shape ; « validated » stands for the legal reviewer.
 */
class Adr918IntelligentOnboardingTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private ConventionCollective $transport;

    private ConventionCollective $food;

    private const SCOPE_LABEL = 'entreprises exerçant des activités de prestations logistiques';

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany(); // platform seed, FR market, rules, a company for the « existing » cases
        JobdomainRegistry::sync();
        \App\Core\Jobdomains\JobdomainPresetResolver::clearCache(); // static caches of earlier tests never leak into the signup
        \App\Core\Modules\Setup\PendingModuleAccess::flush();
        \App\Core\Modules\ModuleRegistry::clearCache();
        config(['conventions.registry.enabled' => true]);
        // ADR-938 : the trade declares its activity (warehousing), on which the transport convention is observed : a real proposal
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['activity_codes' => ['FR' => ['52.10B']]]);
        $this->app->instance(CompanyRegistry::class, new CompanyRegistry('https://registry.test', 0));
        Http::preventStrayRequests();
        Http::fake(['https://api.pwnedpasswords.com/*' => Http::response(''), // password policy check of the signup
            'https://registry.test/search?q=433691862*' => Http::response(['results' => [['siren' => '433691862', 'nom_raison_sociale' => 'LOGISTIQUE TEST', 'activite_principale' => '52.10B',
            'nature_juridique' => '5710', 'nombre_etablissements_ouverts' => 3, 'etat_administratif' => 'A',
            'siege' => ['siret' => '43369186201255', 'numero_voie' => '55', 'type_voie' => 'CHEMIN', 'libelle_voie' => 'DES ENGRENAUDS', 'code_postal' => '13660', 'libelle_commune' => 'ORGON', 'liste_idcc' => ['0016']],
            'complements' => ['liste_idcc' => ['0016', '2216']], 'dirigeants' => [['nom' => 'NEVER RETURNED']]]]])]);

        $this->transport = ConventionCollective::create(['idcc' => '16', 'short_name' => 'Transports routiers et activités auxiliaires du transport', 'full_name' => 'Transports routiers', 'market_key' => 'FR', 'is_active' => true,
            'activity_criteria' => ['codes' => ['52.10B'], 'basis' => 'observed_declarations', 'observed' => ['52.10B' => ['share' => 0.62, 'declared' => 62, 'sample' => 100]], 'reference' => 'registry']]);
        $this->food = ConventionCollective::create(['idcc' => '2216', 'short_name' => 'Commerce de détail et de gros à prédominance alimentaire', 'full_name' => 'Commerce alimentaire', 'market_key' => 'FR', 'is_active' => true]);
        ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $this->transport->id, 'key' => 'ouvrier', 'label' => 'Ouvriers', 'source' => 'FICTIF']);
        $this->rule('classification.prestations_logistiques', 'classification', 'workforce_contract', ['levels' => [['coefficient' => '110 L', 'jobs' => ['Opérateur/emballeur']], ['coefficient' => '115 L', 'jobs' => ['Préparateur de commandes']]]], self::SCOPE_LABEL);
        $this->rule('salary_minimum.prestations_logistiques.hourly', 'salary_minimum', 'workforce_payroll', ['kind' => 'hourly', 'rows' => [['coefficient' => '110 L', 'job' => 'Opérateur/emballeur', 'amounts' => ['12.03']]]], self::SCOPE_LABEL);
        $this->rule('exceptional_leave', 'leave', 'workforce_leave', ['unit' => 'working_days', 'events' => [['event' => 'mariage_de_linteresse', 'label' => "mariage de l'intéressé", 'days' => 4, 'min_seniority_months' => 0]]]);
        $this->rule('notice_period', 'notice_period', 'workforce_contract', ['resignation' => [['duration' => ['value' => 1, 'unit' => 'week']]]], null, false); // not validated
    }

    private function rule(string $key, string $type, string $domain, array $value, ?string $annex = null, bool $validated = true): ConventionCollectiveRule
    {
        $r = ConventionCollectiveRule::create(['convention_collective_id' => $this->transport->id, 'domain' => $domain, 'rule_type' => $type, 'rule_key' => $key, 'value' => $value,
            'population' => ['categories' => ['ouvrier']], 'annex' => $annex, 'effective_from' => '2026-01-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF '.$key, 'review_status' => 'to_review']);
        if ($validated) {
            $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save();
        }

        return $r;
    }

    private function footprint(): array
    {
        return collect(['companies', 'workforce_job_roles', 'workforce_leave_types', 'company_modules', 'preset_applications', 'convention_change_impacts'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    // ── O1 / O2 : lookup, candidates, only the necessary confirmation ────────────────────────────────────────

    public function test_the_lookup_fills_the_company_and_proposes_the_head_office_convention_without_a_global_choice(): void
    {
        $before = $this->footprint();
        $r = $this->postJson('/api/register/lookup', ['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'siret' => '433 691 862 01255'])->assertOk()->json();
        $this->assertSame('found', $r['registry']);
        $this->assertSame(['LOGISTIQUE TEST', '55 CHEMIN DES ENGRENAUDS', '13660', 'ORGON'], [$r['identity']['name'], $r['identity']['address'], $r['identity']['postal_code'], $r['identity']['city']]);
        $this->assertStringNotContainsString('NEVER RETURNED', json_encode($r), 'no personal data of the officers');
        $this->assertSame($this->transport->id, $r['suggested'], 'the head office declares it : the company default');
        $this->assertFalse($r['needs_choice'], 'no separate convention step needed');
        $this->assertSame(['Commerce de détail et de gros à prédominance alimentaire'], $r['establishments'], 'the other declared convention goes to its establishments');
        $this->assertSame('declared_by_head_office', $r['candidates'][0]['match']);
        $this->assertSame($before, $this->footprint(), 'a lookup writes nothing');

        // without the directory : candidates from the activity, nothing invented
        config(['conventions.registry.enabled' => false]);
        $r = $this->postJson('/api/register/lookup', ['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'siret' => '43369186201255', 'activity_code' => '52.10B'])->assertOk()->json();
        $this->assertSame(['unavailable', $this->transport->id], [$r['registry'], $r['suggested']]);
    }

    // ── O3 / O4 : sub-sector before presets, preview without writes nor purchase ────────────────────────────

    public function test_the_preview_asks_the_sub_sector_before_applying_sub_sector_presets_and_never_ticks_a_paid_module(): void
    {
        $before = $this->footprint();
        $p = $this->postJson('/api/register/preview', ['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'starter', 'convention_collective_id' => $this->transport->id])->assertOk()->json();
        $this->assertTrue($p['scope']['required']);
        $this->assertSame([['slug' => 'prestations_logistiques', 'label' => self::SCOPE_LABEL]], $p['scope']['options']);
        $this->assertSame([], $p['functions'], 'sub-sector functions wait for the sub-sector');
        $this->assertSame("mariage de l'intéressé", $p['leave_types'][0]['label'], 'provisions without sub-sector apply');
        $this->assertGreaterThan(0, $p['to_verify'], 'unvalidated items are counted, not applied');

        $p = $this->postJson('/api/register/preview', ['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'starter', 'convention_collective_id' => $this->transport->id,
            'convention_scope' => 'prestations_logistiques'])->assertOk()->json();
        $this->assertFalse($p['scope']['required']);
        $this->assertSame(['Opérateur/emballeur', 'Préparateur de commandes'], array_column($p['functions'], 'title'));
        $this->assertNotContains('activated', array_column($p['modules'], 'offer'));
        $this->assertDoesNotMatchRegularExpression('/jobdomain|preset|market_key/i', json_encode(array_diff_key($p, ['modules' => 1])));
        $this->assertSame($before, $this->footprint(), 'a preview writes nothing');
    }

    // ── O5 : creation with the confirmed convention ──────────────────────────────────────────────────────────

    private function register(array $extra): Company
    {
        $this->postJson('/api/register', ['first_name' => 'Ana', 'last_name' => 'Test', 'email' => uniqid().'@example.test', 'password' => 'P@ssw0rd!Strong', 'password_confirmation' => 'P@ssw0rd!Strong',
            'company_name' => 'Logistique Test', 'jobdomain_key' => 'logistique', 'market_key' => 'FR'] + $extra + ['plan_key' => 'starter'])->assertCreated();

        return Company::query()->where('name', 'Logistique Test')->latest('id')->firstOrFail();
    }

    public function test_a_company_created_with_its_confirmed_convention_receives_its_validated_presets_and_nothing_paid(): void
    {
        $co = $this->register(['convention_collective_id' => $this->transport->id, 'convention_confirmed' => true, 'convention_scope' => 'prestations_logistiques']);
        $this->assertSame([$this->transport->id, 'prestations_logistiques'], [(int) $co->default_convention_collective_id, $co->convention_scope]);
        $this->assertNotNull($co->convention_confirmed_at);
        $this->assertEqualsCanonicalizing(['Opérateur/emballeur', 'Préparateur de commandes'], JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('source', 'preset')
            ->where('preset_item_key', 'like', 'convention:%')->pluck('title')->all());
        $leave = LeaveType::withoutGlobalScopes()->where('company_id', $co->id)->where('code', 'conv_mariage_de_linteresse')->first();
        $this->assertSame(['family_event', 4], [$leave->category, $leave->metadata['conventional_days']['ouvrier'][0]['days']]);
        $this->assertSame(1, PresetApplication::where('company_id', $co->id)->where('kind', 'convention')->count());
        // (the SIRET is not a creation field of this test catalogue : its official declarations are recorded the same way)
        CompanyConventionEvidence::refreshFor($co->forceFill(['siret' => '43369186201255']), app(CompanyRegistry::class));
        $this->assertSame(['16', '2216'], CompanyConventionEvidence::where('company_id', $co->id)->value('declared_idcc'), 'declared conventions recorded for the establishments');
        $paid = collect(\App\Core\Jobdomains\Modernization\VersionedCompanyInitializer::classifyModules(array_keys(\App\Core\Modules\ModuleRegistry::definitions()), 'logistique', 'starter'))
            ->where('class', 'paid_optional')->pluck('key')->all();
        $this->assertSame([], DB::table('company_modules')->where('company_id', $co->id)->where('is_enabled_for_company', true)->whereIn('module_key', $paid)->pluck('module_key')->all(), 'no paid module activated');

        // the Home lists only what remains : the other establishments' convention
        $steps = collect(CompanyOnboardingChecklist::ownerSteps($co->fresh()))->keyBy('key');
        $this->assertTrue($steps['confirm_convention']['completed']);
        $this->assertTrue($steps['convention_scope']['completed']);
        $this->assertFalse($steps['establishment_conventions']['completed']);
        Establishment::withoutGlobalScopes()->create(['company_id' => $co->id, 'name' => 'Entrepôt alimentaire', 'convention_collective_id' => $this->food->id,
            'activity_label' => 'Entreposage alimentaire', 'convention_justification' => 'Activité réelle de l\'établissement']);
        $this->assertTrue(collect(CompanyOnboardingChecklist::ownerSteps($co->fresh()))->firstWhere('key', 'establishment_conventions')['completed']);
    }

    public function test_without_confirmation_nothing_is_recorded_and_the_home_asks_for_it(): void
    {
        $co = $this->register(['convention_collective_id' => $this->transport->id, 'convention_confirmed' => false]);
        $this->assertNull($co->default_convention_collective_id);
        $this->assertSame(0, JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'like', 'convention:%')->count());
        $this->assertFalse(collect(CompanyOnboardingChecklist::ownerSteps($co))->firstWhere('key', 'confirm_convention')['completed']);
    }

    public function test_the_platform_creation_runs_the_same_convention_step_as_the_signup(): void
    {
        $op = $this->operator(['create_companies', 'view_companies'], 'creator');
        $this->actingAs($op, 'platform')->postJson('/api/platform/companies', [
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'company' => ['name' => 'Parité Platform', 'market_key' => 'FR'], 'jobdomain_key' => 'logistique', 'subscription' => ['plan_key' => 'starter'],
            'administrator' => ['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'ada.parite@client.test'],
            'convention' => ['id' => $this->transport->id, 'confirmed' => true, 'scope' => 'prestations_logistiques'],
        ])->assertSuccessful();
        $co = Company::query()->where('name', 'Parité Platform')->firstOrFail();
        $this->assertSame('prestations_logistiques', $co->convention_scope);
        $this->assertEqualsCanonicalizing(['Opérateur/emballeur', 'Préparateur de commandes'], JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'like', 'convention:%')->pluck('title')->all());
        $this->assertSame(1, LeaveType::withoutGlobalScopes()->where('company_id', $co->id)->where('code', 'conv_mariage_de_linteresse')->count());
    }

    // ── ADR-918.1 ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_convention_presets_are_prepared_whatever_the_options_and_module_presets_are_proposed_once_the_module_is_active(): void
    {
        \App\Core\Presets\Preset::create(['key' => 'planning_drivers_v1', 'family_key' => 'planning_drivers', 'kind' => 'planning', 'label' => 'Drivers', 'version' => 1, 'status' => 'published',
            'revision' => 1, 'content' => [], 'requires_modules' => ['workforce_signature'], 'published_at' => now()]);
        \App\Core\Presets\JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'planning', 'family_key' => 'planning_drivers', 'convention_collective_id' => $this->transport->id]);

        $co = $this->register(['convention_collective_id' => $this->transport->id, 'convention_confirmed' => true, 'convention_scope' => 'prestations_logistiques', 'plan_key' => 'business']);
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($co, 'workforce_signature'), 'an option is never activated for the client');
        $this->assertSame(2, JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'like', 'convention:%')->count(), 'prepared whatever the options');
        $summary = PresetApplication::where('company_id', $co->id)->where('kind', 'convention')->value('summary');
        $this->assertSame(['planning_drivers'], $summary['deferred_preset_families'], 'kept for when the module is active');

        // the client activates the option later : the preset is PROPOSED, once, and applied only on acceptance
        // fixture : the module is a priced option of the catalogue, that the client now takes
        \App\Core\Modules\PlatformModule::whereIn('key', ['workforce_documents', 'workforce_signature'])->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 0]], 'is_enabled_globally' => true]);
        \App\Core\Modules\ModuleRegistry::clearCache();
        \App\Core\Modules\ModuleActivationEngine::enable($co->fresh(), 'workforce_documents'); // its dependency first
        $r = \App\Core\Modules\ModuleActivationEngine::enable($co->fresh(), 'workforce_signature'); // the real engine : fires ModuleEnabled
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $this->assertTrue(\App\Core\Modules\ModuleGate::isActive($co, 'workforce_signature'));
        event(new \App\Core\Events\ModuleEnabled($co, 'workforce_signature', false)); // a second activation event
        $impacts = ConventionChangeImpact::where('company_id', $co->id)->where('item', 'preset_families:align')->get();
        $this->assertCount(1, $impacts, 'never the same proposal twice');
        $this->assertSame(0, PresetApplication::where('company_id', $co->id)->where('family_key', 'planning_drivers')->count(), 'nothing written before the decision');
        $owner = \App\Core\Models\User::find($co->memberships()->where('role', 'owner')->value('user_id'));
        $this->actingAs($owner)->withHeaders(['X-Company-Id' => $co->id])->postJson("/api/workforce/convention-changes/{$impacts[0]->id}/decision", ['decision' => 'accept'])->assertOk();
        $this->assertSame(1, PresetApplication::where('company_id', $co->id)->where('family_key', 'planning_drivers')->count());
    }

    public function test_establishment_conventions_are_never_assigned_implicitly(): void
    {
        // two conventions declared by the head office : no default proposed, the client chooses
        Http::fake(['https://registry.test/search?q=552000002*' => Http::response(['results' => [['siren' => '552000002', 'activite_principale' => '52.10B', 'etat_administratif' => 'A',
            'siege' => ['siret' => '55200000200019', 'liste_idcc' => ['0016', '2216']], 'complements' => ['liste_idcc' => ['0016', '2216']]]]])]);
        $r = $this->postJson('/api/register/lookup', ['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'siret' => '55200000200019'])->assertOk()->json();
        $this->assertSame([null, true], [$r['suggested'], $r['needs_choice']]);

        // after a signup, no establishment receives a convention by itself
        $co = $this->register(['convention_collective_id' => $this->transport->id, 'convention_confirmed' => true]);
        CompanyConventionEvidence::refreshFor($co->forceFill(['siret' => '43369186201255']), app(CompanyRegistry::class));
        $this->assertSame(0, Establishment::withoutGlobalScopes()->where('company_id', $co->id)->whereNotNull('convention_collective_id')->count());

        // assigning one is explicit, justified, and its sub-sector must belong to ITS convention
        $owner = \App\Core\Models\User::find($co->memberships()->where('role', 'owner')->value('user_id'));
        \App\Core\Modules\CompanyModule::updateOrCreate(['company_id' => $co->id, 'module_key' => 'workforce'], ['is_enabled_for_company' => true]);
        $api = fn () => $this->actingAs($owner)->withHeaders(['X-Company-Id' => $co->id]);
        $api()->postJson('/api/workforce/establishments', ['name' => 'Entrepôt alimentaire', 'convention_collective_id' => $this->food->id])->assertStatus(422); // no justification
        $api()->postJson('/api/workforce/establishments', ['name' => 'Entrepôt alimentaire', 'convention_collective_id' => $this->food->id, 'activity_label' => 'Entreposage alimentaire',
            'convention_justification' => 'Activité réelle de cet établissement', 'convention_scope' => 'prestations_logistiques'])->assertStatus(422)->assertJsonValidationErrors('convention_scope');
    }

    public function test_unvalidated_rules_are_never_presented_as_compliant(): void
    {
        $p = $this->postJson('/api/register/preview', ['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'starter', 'convention_collective_id' => $this->transport->id,
            'convention_scope' => 'prestations_logistiques'])->assertOk()->json();
        foreach ($p['work'] as $key => $w) {
            $rule = \App\Core\Markets\MarketRuleSet::query()->where('market_key', 'FR')->where('domain', 'workforce')->get()->first(fn ($r) => str_contains($key, 'rest') ? str_starts_with($r->rule_key, 'rest_daily') : true);
            if ($w['from'] === 'country' && $rule && $rule->effectiveReviewStatus() !== 'validated') {
                $this->assertFalse($w['verified'], "{$key} comes from a rule to review");
            }
        }
        $this->assertGreaterThan(0, $p['to_verify']);
        $this->assertNotContains('notice_period', array_column($p['functions'], 'title'));
        // the unvalidated notice is never in what the company receives
        $co = $this->register(['convention_collective_id' => $this->transport->id, 'convention_confirmed' => true, 'convention_scope' => 'prestations_logistiques']);
        $conf = app(\App\Modules\Workforce\Conventions\CompanyConfigurationResolver::class)->resolve(['company' => $co, 'category' => 'ouvrier']);
        $this->assertSame('blocked_not_validated', $conf['provisions']['contract'][0]['status']);
        $this->assertNull($conf['provisions']['contract'][0]['value']);
    }

    // ── O8 : existing companies are only proposed what they lack ─────────────────────────────────────────────

    public function test_an_existing_company_confirming_its_convention_is_only_proposed_the_missing_presets(): void
    {
        $api = fn () => $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
        $before = $this->footprint();
        // ADR-938 : this company has no activity code and its trade proposes nothing → a justified choice
        $api()->postJson('/api/workforce/working-time-setup/convention', ['convention_collective_id' => $this->transport->id, 'justification' => 'Entreposage pour compte de tiers, IDCC 16 déclarée en DSN'])->assertOk();
        $this->assertSame(0, JobRole::withoutGlobalScopes()->where('company_id', $this->co->id)->where('preset_item_key', 'like', 'convention:%')->count(), 'nothing written');
        $this->assertSame($before['workforce_leave_types'], DB::table('workforce_leave_types')->count());

        $setup = $api()->getJson('/api/workforce/convention-setup')->assertOk()->json();
        $this->assertSame([null, 'prestations_logistiques'], [$setup['scope'], $setup['scope_options'][0]['slug']]);
        $api()->putJson('/api/workforce/convention-setup', ['convention_scope' => 'prestations_logistiques'])->assertOk();
        $items = collect($api()->getJson('/api/workforce/convention-changes')->assertOk()->json('items'))->where('decidable', true);
        $this->assertEqualsCanonicalizing(['functions', 'leave_types'], $items->pluck('kind')->unique()->values()->all());

        $leave = $items->firstWhere('kind', 'leave_types');
        $api()->postJson("/api/workforce/convention-changes/{$leave['id']}/decision", ['decision' => 'accept'])->assertOk();
        $this->assertSame(1, LeaveType::withoutGlobalScopes()->where('company_id', $this->co->id)->where('code', 'conv_mariage_de_linteresse')->count());
        $fn = $items->firstWhere('kind', 'functions');
        $api()->postJson("/api/workforce/convention-changes/{$fn['id']}/decision", ['decision' => 'decline'])->assertOk();
        $this->assertSame(0, JobRole::withoutGlobalScopes()->where('company_id', $this->co->id)->where('title', 'Opérateur/emballeur')->count(), 'declined : kept as it was');
        $this->assertSame('declined', ConventionChangeImpact::find($fn['id'])->status);
    }

    // ── O7 : Platform — the JobDomain configures its associations ; the legal referential stays shared ────────

    private function operator(array $perms, string $key): \App\Platform\Models\PlatformUser
    {
        $role = \App\Platform\Models\PlatformRole::firstOrCreate(['key' => $key], ['name' => ucfirst($key)]);
        $role->permissions()->sync(\App\Platform\Models\PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = \App\Platform\Models\PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_platform_configures_the_jobdomain_associations_and_supervises_the_shared_referential(): void
    {
        $jd = \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->first();
        $manager = $this->operator(['manage_jobdomains', 'view_jobdomains'], 'jd_manager');
        $viewer = $this->operator(['view_jobdomains'], 'jd_viewer');
        $this->actingAs($viewer, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/conventions/activity-codes", ['activity_codes' => ['FR' => ['52.10B']]])->assertForbidden();

        $this->actingAs($manager, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/conventions/activity-codes", ['activity_codes' => ['FR' => ['52.10b', '49.41A']]])->assertOk();
        $show = $this->actingAs($manager, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/conventions")->assertOk()->json();
        $this->assertSame(['52.10B', '49.41A'], $show['activity_codes']['FR']);
        $found = collect($show['markets']['FR'])->firstWhere('id', $this->transport->id);
        $this->assertSame(['activity_code'], $found['origins'], 'read from the shared referential, never copied into the JobDomain');
        $this->assertSame(0.62, $found['observed']['5210B']['share']);

        \App\Core\Presets\Preset::create(['key' => 'planning_drivers_v1', 'family_key' => 'planning_drivers', 'kind' => 'planning', 'label' => 'Drivers', 'version' => 1, 'status' => 'published', 'revision' => 1, 'content' => [], 'published_at' => now()]);
        $this->actingAs($manager, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/conventions/links", ['kind' => 'planning', 'family_key' => 'planning_drivers'])->assertStatus(422); // no condition
        $id = $this->actingAs($manager, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/conventions/links", ['kind' => 'planning', 'family_key' => 'planning_drivers',
            'convention_collective_id' => $this->transport->id, 'categories' => ['ouvrier']])->assertCreated()->json('id');
        $this->assertSame('planning_drivers', $this->actingAs($manager, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/conventions")->json('conditional_links.0.family_key'));
        $this->actingAs($manager, 'platform')->deleteJson("/api/platform/jobdomains/{$jd->id}/conventions/links/{$id}")->assertOk();

        $legal = $this->operator(['view_markets'], 'markets_viewer');
        $sup = collect($this->actingAs($legal, 'platform')->getJson('/api/platform/rule-governance/automation')->assertOk()->json('conventions'))->firstWhere('idcc', '16');
        $this->assertSame(['validated' => 1, 'total' => 1], $sup['coverage']['classification']);
        $this->assertSame(['validated' => 0, 'total' => 1], $sup['coverage']['notice_period']);
        $this->actingAs($legal, 'platform')->postJson("/api/platform/rule-governance/conventions/{$this->transport->id}/import-texts")->assertForbidden();
    }
}
