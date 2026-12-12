<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Conventions\ActivityCorrespondenceBuilder;
use App\Modules\Workforce\Conventions\CompanyConfigurationResolver;
use App\Modules\Workforce\Conventions\CompanyConventionEvidence;
use App\Modules\Workforce\Conventions\ConventionChange;
use App\Modules\Workforce\Conventions\ConventionChangeImpact;
use App\Modules\Workforce\Conventions\ConventionDiscovery;
use App\Modules\Workforce\Conventions\ConventionExtraction;
use App\Modules\Workforce\Conventions\ConventionPresetSnapshot;
use App\Modules\Workforce\Conventions\ConventionTextSync;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Sources\CdtnAgreementDirectory;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use App\Modules\Workforce\Counting\CountingRules;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-916 — convention automation. Official formats are reproduced (registry and CDTN responses as returned by the live
 * APIs, a KALI archive excerpt with the official layout and short passages of IDCC 16) ; « validated » is given by a
 * designated legal reviewer through the existing review path, never by the automation.
 */
class Adr916ConventionAutomationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private string $kali;

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-27 10:00:00');
        Jobdomain::where('key', 'logistique')->update(['activity_codes' => json_encode(['FR' => ['49.41A', '52.10B', '53.20Z']])]);
        config(['conventions.registry.enabled' => true]); // ADR-918 : outbound lookups are off unless enabled
        Http::preventStrayRequests();
        Http::fake([
            'https://registry.test/search?q=*' => Http::response(['results' => [['siren' => '552000001', 'activite_principale' => '52.10B',
                'complements' => ['liste_idcc' => ['0016', '9999']], 'siege' => ['liste_idcc' => ['0016']]]]]),
            'https://registry.test/search?activite_principale=49.41A*' => Http::response(['results' => $this->sample(['0016' => 24, '1980' => 1], 25)]),
            'https://registry.test/search?activite_principale=52.10B*' => Http::response(['results' => $this->sample(['0016' => 15, '2216' => 7, '9999' => 3], 25)]),
            'https://registry.test/search?activite_principale=53.20Z*' => Http::response(['results' => $this->sample(['0016' => 3], 5)]),
            'https://cdtn.test/api/idcc?q=16' => Http::response(['hits' => ['hits' => [['_source' => ['num' => 16, 'title' => 'Convention collective nationale des transports routiers et activités auxiliaires du transport du 21 décembre 1950',
                'shortTitle' => 'Transports routiers et activités auxiliaires du transport', 'url' => 'https://www.legifrance.gouv.fr/affichIDCC.do?idConvention=KALICONT000005635624', 'effectif' => 679524]]]]]),
            'https://cdtn.test/api/idcc?q=2216' => Http::response(['hits' => ['hits' => [['_source' => ['num' => 2216, 'title' => 'Convention collective nationale du commerce de détail et de gros à prédominance alimentaire',
                'shortTitle' => 'Commerce de détail et de gros à prédominance alimentaire', 'url' => 'https://www.legifrance.gouv.fr/affichIDCC.do?idConvention=KALICONT000005635085', 'effectif' => 1]]]]]),
            'https://cdtn.test/*' => Http::response(['hits' => ['hits' => []]]),
        ]);
        $this->app->instance(CompanyRegistry::class, new CompanyRegistry('https://registry.test', 0));
        $this->app->instance(CdtnAgreementDirectory::class, new CdtnAgreementDirectory('https://cdtn.test'));
        $this->kali = $this->kaliArchive();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sample(array $counts, int $size): array
    {
        $out = [];
        foreach ($counts as $idcc => $n) {
            for ($i = 0; $i < $n; $i++) {
                $out[] = ['siren' => (string) (100000000 + count($out)), 'complements' => ['liste_idcc' => [(string) $idcc]]];
            }
        }
        while (count($out) < $size) {
            $out[] = ['siren' => (string) (100000000 + count($out)), 'complements' => ['liste_idcc' => []]];
        }

        return $out;
    }

    private function feedCorrespondences(): array
    {
        return app(ActivityCorrespondenceBuilder::class)->build(Jobdomain::where('key', 'logistique')->first(), 'FR', 1, 0.10, 20);
    }

    private function cc16(): ConventionCollective
    {
        return ConventionCollective::where('idcc', '16')->firstOrFail();
    }

    private function reviewer(): PlatformUser
    {
        $role = PlatformRole::firstOrCreate(['key' => 'legal'], ['name' => 'Legal']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $u = PlatformUser::firstOrCreate(['email' => 'legal@test.com'], ['first_name' => 'Legal', 'last_name' => 'Reviewer', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->syncWithoutDetaching([$role->id]);

        return $u;
    }

    private function validate(ConventionCollectiveRule $r): void
    {
        $this->actingAs($this->reviewer(), 'platform')->postJson("/api/platform/rule-governance/conventions/{$r->convention_collective_id}/rules/{$r->id}/legal-review",
            ['decision' => 'validated', 'note' => 'Article vérifié (test du mécanisme)', 'source_checked' => true])->assertOk();
    }

    private function api()
    {
        return $this->actingAs($this->owner, 'web')->withHeaders(['X-Company-Id' => $this->co->id]); // the reviewer acted on the platform guard just before
    }

    // ── 1. JobDomain → conventions fed from official data ───────────────────────────────────────────────────

    public function test_the_jobdomain_correspondence_is_fed_from_declared_conventions_with_official_identity_and_evidence(): void
    {
        $r = $this->feedCorrespondences();
        $this->assertSame('succeeded', $r['status']);
        $cc = $this->cc16();
        $this->assertSame('Convention collective nationale des transports routiers et activités auxiliaires du transport du 21 décembre 1950', $cc->full_name, 'official title');
        $this->assertSame('KALICONT000005635624', $cc->source_ref);
        $this->assertSame('observed_declarations', $cc->activity_criteria['basis']);
        $this->assertEqualsCanonicalizing(['49.41A', '52.10B'], $cc->activity_criteria['codes']);
        $this->assertSameJsonContent(['share' => 0.96, 'declared' => 24, 'sample' => 25], $cc->activity_criteria['observed']['49.41A']);
        $this->assertSame(['52.10B'], ConventionCollective::where('idcc', '2216')->first()->activity_criteria['codes'], '28 % of 52.10B');
        $this->assertNull(ConventionCollective::where('idcc', '1980')->first(), '4 % : below the threshold, never proposed');
        $this->assertSame(0, ConventionCollective::whereIn('idcc', ['9999', '9998'])->count(), '« no convention » markers are not conventions');
        $this->assertSame('insufficient_sample', collect($r['report'])->firstWhere('code', '53.20Z')['status']);

        $changes = ConventionChange::count();
        $this->feedCorrespondences();
        $this->assertSame($changes, ConventionChange::count(), 'idempotent');

        // a company of the trade : the clear majority is pre-selected, never confirmed, with its evidence in plain words
        $co = Company::create(['name' => 'T', 'slug' => 't-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR', 'naf_code' => '49.41A']);
        $d = app(ConventionDiscovery::class)->forCompany($co);
        $this->assertSame($cc->id, $d['single_match']);
        $this->assertSame('activity_code_observed', $d['candidates'][0]['match']);
        $this->assertStringContainsString('96 %', $d['candidates'][0]['explanation']);
        $this->assertNull($co->fresh()->convention_confirmed_at);
    }

    public function test_the_convention_a_company_declares_is_its_first_candidate_and_is_never_confirmed_for_it(): void
    {
        $this->co->forceFill(['siret' => '55200000100017', 'naf_code' => '52.10B'])->save();
        $r = CompanyConventionEvidence::refreshFor($this->co, app(CompanyRegistry::class), app(CdtnAgreementDirectory::class));
        $this->assertSame(['16'], $r['declared'], 'the « no convention » marker is dropped');
        $this->feedCorrespondences();
        $d = app(ConventionDiscovery::class)->forCompany($this->co->fresh());
        $this->assertSame(['declared_by_company', $this->cc16()->id], [$d['candidates'][0]['match'], $d['single_match']]);
        $this->assertNull($this->co->fresh()->convention_confirmed_at);
    }

    // ── 2-3. Extraction from the official text, submitted to the legal review, never validated ──────────────

    public function test_official_articles_are_extracted_grounded_and_submitted_to_review_never_validated(): void
    {
        $this->feedCorrespondences();
        $cc = $this->cc16();
        $import = app(ConventionTextSync::class)->run($cc, new KaliArchiveReader($this->kali), '2026-11-27');
        $this->assertSame(['succeeded', 3, 3], [$import['status'], $import['articles'], $import['new']]);

        $invented = fn () => [['domain' => 'workforce_leave', 'rule_type' => 'leave', 'rule_key' => 'ai.bonus', 'value' => ['days' => 9], 'excerpts' => ['9 jours de congé offerts'], 'confidence' => 0.5, 'extractor' => 'ai_v1']];
        $stats = app(ProvisionExtractionService::class)->extract($cc, null, $invented);
        $this->assertSame(3, $stats['rejected_ungrounded'], 'an excerpt absent from the article is rejected (one per article)');
        $this->assertSame(0, ConventionCollectiveRule::where('rule_key', 'ai.bonus')->count());

        $rules = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->get();
        $this->assertTrue($rules->every(fn ($r) => $r->effectiveReviewStatus() === 'to_review'), 'submitted to the legal review, none validated');
        $leave = $rules->firstWhere('rule_key', 'exceptional_leave');
        $this->assertSame(['categories' => ['ouvrier']], $leave->population, 'category from the annex');
        $this->assertSame(['mariage_de_linteresse', 4, 0], [$leave->value['events'][0]['event'], $leave->value['events'][0]['days'], $leave->value['events'][0]['min_seniority_months']]);
        $this->assertSame([[2, 0], [3, 3]], collect($leave->value['events'])->where('event', 'deces_du_conjoint')->map(fn ($e) => [$e['days'], $e['min_seniority_months']])->values()->all(), 'the 3-months block is kept apart');
        $notice = $rules->firstWhere('rule_key', 'notice_period');
        $this->assertSame([0, 6, 1, 'week'], [$notice->value['dismissal'][0]['seniority_from_months'], $notice->value['dismissal'][0]['seniority_to_months'],
            $notice->value['dismissal'][0]['duration']['value'], $notice->value['dismissal'][0]['duration']['unit']]);
        $wage = $rules->firstWhere('rule_key', 'salary_minimum.prestations_logistiques.hourly');
        $this->assertSame('entreprises exerçant des activités de prestations logistiques', $wage->annex);
        $this->assertSame(['110 L', 'Opérateur/emballeur', ['12.03', '12.08']], [$wage->value['rows'][0]['coefficient'], $wage->value['rows'][0]['job'], $wage->value['rows'][0]['amounts']]);
        $this->assertNotNull($rules->firstWhere('rule_key', 'classification.prestations_logistiques'));
        $this->assertSame(['ouvrier'], ConventionCategory::where('convention_collective_id', $cc->id)->pluck('key')->all());
        $ex = ConventionExtraction::where('convention_collective_rule_id', $leave->id)->first();
        $this->assertStringContainsString('mariage de l\'intéressé : 4 jours', $ex->excerpt, 'the reviewer reads the exact excerpt');

        // the reviewer's list shows the provenance
        $list = $this->actingAs($this->reviewer(), 'platform')->getJson('/api/platform/rule-governance/conventions')->assertOk()->json('conventions');
        $this->assertNotNull(collect(collect($list)->firstWhere('idcc', '16')['rules'])->firstWhere('rule_key', 'exceptional_leave')['extraction']['excerpt']);

        // a later wording of the text (new wage agreement) is a dated change
        app(ConventionTextSync::class)->run($cc, new KaliArchiveReader($this->kaliArchive(extraWage: true)), '2026-11-27');
        $this->assertSame('2027-04-01', ConventionChange::where('kind', 'amendment')->latest('id')->first()->effective_from->toDateString());
    }

    // ── 4-5. After validation : presets refreshed, companies see and decide, customisations kept ────────────

    public function test_after_validation_presets_are_refreshed_and_the_company_decides_what_concerns_it(): void
    {
        $this->feedCorrespondences();
        $cc = $this->cc16();
        // ADR-918 : the sub-sector is known (wage tables and classification are limited to « prestations logistiques »)
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now(), 'convention_scope' => 'prestations_logistiques'])->save();
        $this->presenceEmployee('Signé');
        app(ConventionTextSync::class)->run($cc, new KaliArchiveReader($this->kali), '2026-11-27');
        app(ProvisionExtractionService::class)->extract($cc);

        // validated leave : applies by itself, presets compiled for the category, nothing to decide
        $leave = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->where('rule_key', 'exceptional_leave')->first();
        $this->validate($leave);
        $snap = ConventionPresetSnapshot::where('convention_collective_id', $cc->id)->where('category_key', 'ouvrier')->first();
        $this->assertSame('applicable', $snap->content['provisions']['leave'][0]['status']);
        $this->assertSame('automatic', ConventionChangeImpact::where('company_id', $this->co->id)->where('item', 'like', 'provision:exceptional_leave%')->latest('id')->value('treatment'));
        $this->assertSame('preserved', ConventionChangeImpact::where('company_id', $this->co->id)->where('item', 'contracts')->latest('id')->value('treatment'));

        // validated classification : functions proposed, created only on the company's confirmation
        $class = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->where('rule_key', 'classification.prestations_logistiques')->first();
        $this->validate($class);
        $items = collect($this->api()->getJson('/api/workforce/convention-changes')->assertOk()->json('items'));
        $fn = $items->firstWhere('kind', 'functions');
        $this->assertTrue($fn['decidable']);
        $this->assertSame(__('conventions.kinds.functions'), $fn['title']); // plain words, in the request locale
        $this->assertDoesNotMatchRegularExpression('/classification\.|provision:|rule_key/i', json_encode($items->pluck('title')));
        $this->assertSame(0, JobRole::withoutGlobalScopes()->where('company_id', $this->co->id)->where('title', 'Opérateur/emballeur')->count());
        $decisions = collect($this->api()->getJson('/api/decisions')->assertOk()->json('items'))->where('type', 'convention_change');
        $this->assertCount(1, $decisions, 'one decision for the HR manager');
        $this->api()->postJson("/api/workforce/convention-changes/{$fn['id']}/decision", ['decision' => 'accept'])->assertOk()->assertJsonPath('status', 'accepted');
        $this->assertSame(1, JobRole::withoutGlobalScopes()->where('company_id', $this->co->id)->where('title', 'Opérateur/emballeur')->count());
        $this->api()->postJson("/api/workforce/convention-changes/{$fn['id']}/decision", ['decision' => 'accept'])->assertStatus(422);

        // the configuration of the population now carries the functions of the validated classification
        $conf = app(CompanyConfigurationResolver::class)->resolve(['company' => $this->co, 'category' => 'ouvrier']);
        $this->assertContains('Préparateur de commandes', array_column($conf['convention_functions'], 'title'));
    }

    public function test_a_customised_company_keeps_its_setting_unless_it_adopts_the_convention_from_its_date(): void
    {
        $cc = ConventionCollective::create(['idcc' => '9161', 'short_name' => 'Fictive', 'full_name' => 'Fictive', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        app(WorkforceRuleResolver::class)->setWorkTimeRule($this->co, 'overtime_daily_threshold_hours', 9);
        $rule = ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'overtime_daily_threshold_hours',
            'value' => ['amount' => 8], 'effective_from' => '2027-01-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF art. 1', 'review_status' => 'to_review']);
        $this->validate($rule);

        $item = collect($this->api()->getJson('/api/workforce/convention-changes')->json('items'))->first(fn ($i) => $i['kind'] === 'provision' && $i['decidable']);
        $this->assertTrue($item['customised']);
        $this->assertSame(9, (int) app(CompanyConfigurationResolver::class)->resolve(['company' => $this->co, 'date' => '2027-02-01'])['work_time']['overtime_daily_threshold_hours']['value'], 'kept until it decides');

        // another company cannot decide it ; a viewer without a configuring right cannot read the list
        $this->api()->postJson('/api/workforce/convention-changes/999999/decision', ['decision' => 'accept'])->assertNotFound();

        $this->api()->postJson("/api/workforce/convention-changes/{$item['id']}/decision", ['decision' => 'accept'])->assertOk();
        $policy = CompanyPolicy::withoutGlobalScopes()->where('company_id', $this->co->id)->forKey('overtime_daily_threshold_hours')->first();
        $this->assertSame('2026-12-31', $policy->effective_until->toDateString(), 'its own setting ends the day before, never rewritten backwards');
        $this->assertSame([9, 8], [(int) app(CompanyConfigurationResolver::class)->resolve(['company' => $this->co, 'date' => '2026-12-15'])['work_time']['overtime_daily_threshold_hours']['value'],
            (int) app(CompanyConfigurationResolver::class)->resolve(['company' => $this->co, 'date' => '2027-01-15'])['work_time']['overtime_daily_threshold_hours']['value']]);
    }

    public function test_only_who_configures_reads_the_changes_and_only_a_manager_decides(): void
    {
        $member = function (array $perms) {
            $u = \App\Core\Models\User::factory()->create();
            $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'r'.uniqid(), 'name' => 'R', 'is_administrative' => true]);
            $role->syncPermissionsSafe(\App\Company\RBAC\CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
            $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

            return $u;
        };
        $viewer = $member(['workforce.view']);
        $manager = $member(['workforce.view', 'workforce.manage']);
        $as = fn ($u) => $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id]); // default guard : each request resolves its own user
        $as($viewer)->getJson('/api/workforce/convention-changes')->assertForbidden();
        $as($viewer)->postJson('/api/workforce/convention-changes/1/decision', ['decision' => 'accept'])->assertForbidden();
        $as($manager)->getJson('/api/workforce/convention-changes')->assertOk();
        $as($manager)->postJson('/api/workforce/convention-changes/999999/decision', ['decision' => 'accept'])->assertNotFound(); // never another company's
    }

    // ── 6. A pending new version never silently drops a validated right ─────────────────────────────────────

    public function test_a_pending_new_version_keeps_the_validated_value_in_every_engine_and_says_so(): void
    {
        $cc = ConventionCollective::create(['idcc' => '9162', 'short_name' => 'Fictive', 'full_name' => 'Fictive', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $old = ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'daily_rest_min_hours',
            'value' => ['amount' => 12], 'effective_from' => '2026-01-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF art. 2', 'review_status' => 'to_review']);
        $old->forceFill(['review_status' => 'validated', 'reviewed_value' => $old->value])->save();
        ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'daily_rest_min_hours',
            'value' => ['amount' => 11], 'effective_from' => '2026-06-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF avenant', 'review_status' => 'to_review']);

        $rest = app(CompanyConfigurationResolver::class)->resolve(['company' => $this->co])['work_time']['daily_rest_min_hours'];
        $this->assertSame([12, 'convention'], [(int) $rest['value'], $rest['source']], 'no silent fall back to the national rule');
        $this->assertContains('superseded_pending_review', $rest['blocked']);
        $count = CountingRules::read($this->co, null, '2026-11-27', 'daily_rest_min_hours');
        $this->assertSame(['validated_pending_new_version', true], [$count['status'], $count['usable']]);
        $this->assertSame('2026-06-01', $count['pending']['effective_from']);
    }

    // ── KALI archive excerpt in the official layout (short passages of IDCC 16) ─────────────────────────────

    private function kaliArchive(bool $extraWage = false): string
    {
        $root = storage_path('framework/testing/kali-'.uniqid()).'/global';
        $texts = [['KALITEXT000005678895', 'Annexe I : Ouvriers', 'Textes Attachés', 'KALISCTA000005723300', 'Chapitre Ier : Dispositions communes', [
            ['KALIARTI000005849384', '8', '1991-12-06', 'CONGES_EXCEPTIONNELS', "En dehors des congés de paternité prévus par la loi, des congés exceptionnels payés seront accordés aux ouvriers dans la limite de la perte de salaire effectif, dans les conditions suivantes :<br/><br/>A. - Sans condition d'ancienneté :<br/><br/>- mariage de l'intéressé : 4 jours ;<br/><br/>- décès du conjoint : 2 jours ;<br/><br/>B. - Sous réserve d'avoir 3 mois de présence dans l'entreprise :<br/><br/>- décès du conjoint : 3 jours ;<br/><br/>Ces jours s'entendent en jours ouvrables habituellement travaillés dans l'entreprise."],
            ['KALIARTI000045968978', '5', '2022-03-01', 'PREAVIS', "Sauf pendant la période d'essai, tout départ d'un ouvrier de l'entreprise donne lieu, sauf faute grave, à un délai-congé dans les conditions suivantes :<br/><br/>– en cas de démission, et quelle que soit l'ancienneté de l'ouvrier, la durée du délai-congé est de 1 semaine ;<br/><br/>– en cas de licenciement d'un ouvrier comptant moins de 6 mois d'ancienneté, période d'essai comprise, le délai-congé est de 1 semaine ;<br/><br/>– en cas de licenciement d'un ouvrier comptant 2 ans d'ancienneté, le délai-congé est de 2 mois."],
        ]], ['KALITEXT000054454000', 'Minima conventionnels au 1er avril 2026 (entreprises exerçant des activités de prestations logistiques)', 'Textes Salaires', 'KALISCTA000054454001', 'Annexes', [
            ['KALIARTI000054454049', '', '2026-04-01', 'SALAIRES', "Annexe 1<br/><br/>Personnels ouvriers<br/><br/>Taux horaires applicables à compter du 1er avril 2026.<br/><br/>Coefficient<br/>Emploi<br/>À l'embauche<br/>Après 6 mois<br/><br/>110 L<br/>Opérateur/emballeur<br/>12,03<br/>12,08<br/><br/>115 L<br/>Préparateur de commandes<br/>12,03<br/>12,17"],
        ]]];
        if ($extraWage) {
            $texts[] = ['KALITEXT000054999000', 'Minima conventionnels au 1er avril 2027 (entreprises exerçant des activités de prestations logistiques)', 'Textes Salaires', 'KALISCTA000054999001', 'Annexes', [
                ['KALIARTI000054999049', '', '2027-04-01', 'SALAIRES', "Annexe 1<br/><br/>Personnels ouvriers<br/><br/>Taux horaires applicables à compter du 1er avril 2027.<br/><br/>Coefficient<br/>Emploi<br/>À l'embauche<br/><br/>110 L<br/>Opérateur/emballeur<br/>12,40"],
            ]];
        }
        $path = function (string $kind, string $id) use ($root) {
            preg_match('/^KALI(CONT|TEXT|SCTA|ARTI)(\d{12})$/', $id, $m);
            $f = "{$root}/{$kind}/KALI/{$m[1]}/".implode('/', str_split(substr($m[2], 0, 10), 2))."/{$id}.xml";
            @mkdir(dirname($f), 0777, true);

            return $f;
        };
        $links = implode('', array_map(fn ($t) => '<LIEN_TXT idtxt="'.$t[0].'" titretxt="'.htmlspecialchars($t[1]).'"/>', $texts));
        file_put_contents($path('conteneur', 'KALICONT000005635624'), '<?xml version="1.0" encoding="UTF-8"?><IDCC><META><META_SPEC><META_CONTENEUR><TITRE>Convention collective nationale des transports routiers et activités auxiliaires du transport du 21 décembre 1950</TITRE><NUM>16</NUM></META_CONTENEUR></META_SPEC></META><STRUCTURE_TXT>'
            .implode('', array_map(fn ($g) => '<TM niv="1"><TITRE_TM>'.$g.'</TITRE_TM>'.implode('', array_map(fn ($t) => '<LIEN_TXT idtxt="'.$t[0].'" titretxt="'.htmlspecialchars($t[1]).'"/>', array_filter($texts, fn ($t) => $t[2] === $g))).'</TM>', array_unique(array_column($texts, 2)))).'</STRUCTURE_TXT></IDCC>');
        foreach ($texts as [$tid, $title, , $sid, $stitle, $arts]) {
            file_put_contents($path('texte/struct', $tid), '<?xml version="1.0" encoding="UTF-8"?><TEXTEKALI><STRUCT><LIEN_SECTION_TA id="'.$sid.'">'.$stitle.'</LIEN_SECTION_TA></STRUCT></TEXTEKALI>');
            file_put_contents($path('section_ta', $sid), '<?xml version="1.0" encoding="UTF-8"?><SECTION_TA><TITRE_TA>'.$stitle.'</TITRE_TA><STRUCTURE_TA>'
                .implode('', array_map(fn ($a) => '<LIEN_ART id="'.$a[0].'"/>', $arts)).'</STRUCTURE_TA></SECTION_TA>');
            foreach ($arts as [$aid, $num, $from, $topic, $html]) {
                file_put_contents($path('article', $aid), '<?xml version="1.0" encoding="UTF-8"?><ARTICLE><META><META_SPEC><META_ARTICLE><NUM>'.$num.'</NUM><ETAT>VIGUEUR_ETEN</ETAT><CALIPSOS><CALIPSO>'.$topic
                    .'</CALIPSO></CALIPSOS><DATE_DEBUT>'.$from.'</DATE_DEBUT><DATE_FIN>2999-01-01</DATE_FIN></META_ARTICLE></META_SPEC></META><BLOC_TEXTUEL><CONTENU>'.$html.'</CONTENU></BLOC_TEXTUEL></ARTICLE>');
            }
        }
        unset($links);

        return $root;
    }
}
