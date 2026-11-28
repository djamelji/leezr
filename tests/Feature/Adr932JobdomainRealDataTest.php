<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Workforce\Conventions\ConventionAutomationStatus;
use App\Modules\Workforce\Conventions\ConventionCatalogueSync;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveSource;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-932 — the configurator works on REAL local data : the catalogue is fed from the official KALI archive (conventions
 * in force + activity codes CITED by their official scope, kept apart from observed declarations), twice without
 * duplicates ; activities carry their INSEE label, the candidates their provenance, and related codes are proposed ;
 * without any convention the national configuration is shown ; a missing source stays visible ; the watch says its source,
 * rhythm and next run. Nothing is validated. The archive below is a minimal FICTITIOUS tree in the official layout.
 */
class Adr932JobdomainRealDataTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private string $root;

    private Jobdomain $jd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        JobdomainRegistry::sync();
        $this->jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $this->jd->update(['activity_codes' => ['FR' => ['49.41B']]]);
        $this->root = storage_path('framework/testing/kali932/global');
        File::deleteDirectory(dirname($this->root));
        $this->convention('KALICONT000000000016', '0016', 'Convention collective nationale des transports routiers du 21 décembre 1950', 'VIGUEUR_ETEN', 'KALITEXT000000000161', 'KALIARTI000000000161',
            'Le présent accord concerne les entreprises de transport routier de marchandises (codes NAF 49.41A, 49.41B et 52.29A) et de transport sanitaire (86.90A). Sont exclues les entreprises relevant du code 49.39A.');
        $this->convention('KALICONT000000001090', '1090', 'Convention collective nationale des services de l\'automobile du 15 janvier 1981', 'VIGUEUR_ETEN', 'KALITEXT000000010901', 'KALIARTI000000010901',
            'La présente convention s\'applique aux entreprises dont l\'activité relève des codes 45.20A et 45.20B.');
        $this->convention('KALICONT000000009999', '0777', 'Convention collective nationale abrogée du 1 janvier 1970', 'ABROGE', 'KALITEXT000000077701', 'KALIARTI000000077701', 'Concerne le code 49.41B.');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->root));
        parent::tearDown();
    }

    private function file(string $kind, string $id, string $xml): void
    {
        preg_match('/^KALI(CONT|TEXT|ARTI)(\d{12})$/', $id, $m);
        $dir = "{$this->root}/{$kind}/KALI/{$m[1]}/".implode('/', str_split(substr($m[2], 0, 10), 2));
        File::ensureDirectoryExists($dir);
        file_put_contents("$dir/$id.xml", "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n$xml");
    }

    private function convention(string $cont, string $num, string $title, string $state, string $text, string $art, string $content): void
    {
        $this->file('conteneur', $cont, "<IDCC><META><META_COMMUN><ID>$cont</ID><NATURE>IDCC</NATURE></META_COMMUN><META_SPEC><META_CONTENEUR><TITRE>$title</TITRE><ETAT>$state</ETAT><NUM>$num</NUM></META_CONTENEUR></META_SPEC></META>"
            ."<STRUCTURE_TXT><TM niv=\"1\"><TITRE_TM>Textes Attachés</TITRE_TM><LIEN_TXT idtxt=\"$text\" titretxt=\"Accord du 1er mars 2020\"/></TM></STRUCTURE_TXT></IDCC>");
        $this->file('texte/struct', $text, "<TEXTE_KALI><STRUCT><LIEN_ART id=\"$art\" num=\"1er\"/></STRUCT></TEXTE_KALI>");
        $this->file('article', $art, "<ARTICLE><META><META_SPEC><META_ARTICLE><NUM>1er</NUM><ETAT>VIGUEUR</ETAT><DATE_DEBUT>2020-03-01</DATE_DEBUT><DATE_FIN>2999-01-01</DATE_FIN></META_ARTICLE></META_SPEC></META>"
            ."<BLOC_TEXTUEL><CONTENU><p>$content</p></CONTENU></BLOC_TEXTUEL></ARTICLE>");
    }

    private function import(): ConventionSyncRun
    {
        return app(ConventionCatalogueSync::class)->run(new KaliArchiveSource(new KaliArchiveReader($this->root), '2026-11-28'), 'FR');
    }

    private ?PlatformUser $readerUser = null;

    private function reader(): PlatformUser
    {
        if ($this->readerUser) {
            return $this->readerUser;
        }
        $role = PlatformRole::create(['key' => 'jd932', 'name' => 'Reader']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_jobdomains'])->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => 'R', 'last_name' => 'R', 'email' => 'r932@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $this->readerUser = $u;
    }

    public function test_the_official_archive_feeds_the_catalogue_twice_without_duplicates_and_validates_nothing(): void
    {
        $this->assertSame('succeeded', $this->import()->status);
        $this->assertSame('succeeded', $this->import()->status);
        $this->assertSame(['1090', '16'], ConventionCollective::orderBy('idcc')->pluck('idcc')->all(), 'in force only, once each');
        $cc = ConventionCollective::where('idcc', '16')->first();
        $this->assertSame('Transports routiers', $cc->short_name);
        $this->assertFalse((bool) $cc->is_active, 'imported, never activated');
        $this->assertSame('https://www.legifrance.gouv.fr/conv_coll/id/KALICONT000000000016', $cc->legal_source_url);
        $official = $cc->activity_criteria['official'];
        $this->assertSame(['cited', 'cited', 'cited', 'cited', 'excluded'], array_column(array_map(fn ($c) => $c, [$official['codes']['49.41A'], $official['codes']['49.41B'], $official['codes']['52.29A'], $official['codes']['86.90A'], $official['codes']['49.39A']]), 'mention'));
        $this->assertSame('1er', $official['codes']['49.41B']['article']);
        $this->assertArrayNotHasKey('codes', $cc->activity_criteria, 'never mixed with observed declarations');
        $this->assertSame(0, \App\Core\Workforce\ConventionCollectiveRule::count());
    }

    public function test_activities_have_labels_candidates_with_provenance_and_proposed_codes(): void
    {
        $this->import();
        $r = $this->actingAs($this->reader(), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk()->json();
        $codes = collect($r['codes'])->keyBy('code');
        $this->assertSame('Transports routiers de fret de proximité', $codes['49.41B']['label']);
        $c = $codes['49.41B']['candidates'][0];
        $this->assertSame(['16', null, '1er'], [$c['idcc'], $c['share'], $c['official']['article']], 'official scope, not an observed share');
        $this->assertSame('not_observed', $codes['49.41B']['status']);
        $this->assertSame(['16'], $codes['49.41A']['proposed_by'], 'proposed by the scope of the trade\'s convention (same NAF group)');
        // ADR-933 : another NAF group with no text naming the trade is set apart (« à examiner »), never proposed
        $this->assertFalse($codes->has('52.29A'));
        $this->assertContains('52.29A', array_column($r['out_of_scope'], 'code'));
        $this->assertFalse($codes->has('86.90A'), 'another nomenclature section (health) is not proposed for a logistics trade');
        $this->assertFalse($codes->has('49.39A'), 'an excluded code is never proposed');
        $this->assertSame(['16'], array_column($r['main_conventions'], 'idcc'));
        $this->assertCount(2, $r['catalogue']);
    }

    public function test_without_convention_the_national_configuration_is_shown_and_missing_sources_stay_visible(): void
    {
        $q = fn (array $p) => $this->actingAs($this->reader(), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/reference-configuration?".http_build_query($p + ['market_key' => 'FR']))->assertOk()->json();
        // before the labour code is known : every parameter is listed, those without source said so
        $before = collect($q([])['groups'])->flatten(1);
        $missing = $before->firstWhere('why', 'source_missing');
        $this->assertNotNull($missing, 'a parameter without source is listed, not hidden');
        $this->assertSame('not_set', $missing['status']);
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        $national = $q([]);
        $rows = collect($national['groups'])->flatten(1);
        $this->assertNull($national['context']['convention_id'] ?? null);
        $this->assertGreaterThan(20, $rows->count(), 'the configuration is never empty');
        $this->assertSame(0, $rows->where('status', 'applied')->count(), 'nothing validated : nothing shown as applied');
        $this->assertSame('to_decide', collect($q(['staff_group' => 'roulant'])['groups'])->flatten(1)->firstWhere('key', 'weekly_hours_legal')['status'],
            'driving staff without any equivalence source : 35 h is not presented as their threshold');
        $this->assertSame('equivalence_source_missing', collect($q(['staff_group' => 'roulant'])['groups'])->flatten(1)->firstWhere('key', 'weekly_hours_legal')['why']);
    }

    public function test_the_watch_says_its_source_rhythm_next_run_and_errors(): void
    {
        config(['conventions.watch.enabled' => true, 'conventions.sync.enabled' => true, 'conventions.kali_archive' => $this->root, 'conventions.kali_archive_edition' => '2026-11-08']);
        $this->artisan('conventions:watch', ['--source' => 'kali_archive', '--every' => 21600, '--runner' => 'launchd'])->assertSuccessful();
        $s = ConventionAutomationStatus::for('FR');
        $this->assertSame(['active', 'kali_archive', '2026-11-08', 'launchd', null], [$s['state'], $s['source'], $s['edition'], $s['runner'], $s['last_error']]);
        $this->assertNotNull($s['next_run_at']);
        $this->travel(13)->hours();
        $this->assertSame('stale', ConventionAutomationStatus::for('FR')['state'], 'a job that missed its run is not « active »');
    }
}
