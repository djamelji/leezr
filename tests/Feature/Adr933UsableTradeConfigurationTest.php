<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\ConventionAutomationStatus;
use App\Modules\Workforce\Conventions\ConventionCatalogueSync;
use App\Modules\Workforce\Conventions\ConventionArticle;
use App\Modules\Workforce\Conventions\ConventionExtraction;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveSource;
use App\Modules\Workforce\Conventions\Sources\KaliEditions;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-933 — a trade configuration that can really be used and stays current : older NAF codes of the official texts are
 * converted by the INSEE correspondence table (warehousing found, its condition said) ; codes outside the trade's
 * perimeter (passenger transport) are set apart, never proposed ; the DILA increments are listed and applied, the
 * freshness is said apart from the run's success ; each row says what the company really receives ; the legal reviewer
 * decides with the article, its dates and the decision trail, and validates only after attesting the source. Nothing is
 * validated automatically. The archive and the DILA listing below are minimal FICTITIOUS fixtures in the official layout.
 */
class Adr933UsableTradeConfigurationTest extends TestCase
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
        $this->root = storage_path('framework/testing/kali933/kali/global');
        File::deleteDirectory(dirname($this->root, 2));
        $this->file('conteneur', 'KALICONT000000000016', '<IDCC><META><META_COMMUN><NATURE>IDCC</NATURE></META_COMMUN><META_SPEC><META_CONTENEUR><TITRE>Convention collective nationale des transports routiers du 21 décembre 1950</TITRE><ETAT>VIGUEUR_ETEN</ETAT><NUM>0016</NUM></META_CONTENEUR></META_SPEC></META>'
            .'<STRUCTURE_TXT><TM><TITRE_TM>Texte de base</TITRE_TM><LIEN_TXT idtxt="KALITEXT000000000161" titretxt="Convention collective nationale du 21 décembre 1950"/></TM>'
            .'<TM><TITRE_TM>Textes Attachés</TITRE_TM><LIEN_TXT idtxt="KALITEXT000000000162" titretxt="Elargissement du champ d\'application de la CCN"/></TM></STRUCTURE_TXT></IDCC>');
        $this->text('KALITEXT000000000161', 'KALIARTI000000000161', 'Champ d\'application. 60-2 L. – Transports routiers de marchandises de proximité : cette classe comprend le transport. 60-2 B. – Transports routiers réguliers de voyageurs : lignes régulières.');
        $this->text('KALITEXT000000000162', 'KALIARTI000000000162', 'La présente convention règle également les rapports dans les entreprises identifiées sous le code 63-1 E entreposage non frigorifique, exerçant à titre principal, pour le compte de tiers, une activité de prestations logistiques.');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->root, 2));
        parent::tearDown();
    }

    private function file(string $kind, string $id, string $xml, ?string $root = null): void
    {
        preg_match('/^KALI(CONT|TEXT|ARTI)(\d{12})$/', $id, $m);
        $dir = ($root ?? $this->root)."/{$kind}/KALI/{$m[1]}/".implode('/', str_split(substr($m[2], 0, 10), 2));
        File::ensureDirectoryExists($dir);
        file_put_contents("$dir/$id.xml", "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n$xml");
    }

    private function article(string $art, string $content, ?string $root = null): void
    {
        $this->file('article', $art, "<ARTICLE><META><META_SPEC><META_ARTICLE><NUM>1er</NUM><ETAT>VIGUEUR</ETAT><DATE_DEBUT>2020-03-01</DATE_DEBUT><DATE_FIN>2999-01-01</DATE_FIN></META_ARTICLE></META_SPEC></META><BLOC_TEXTUEL><CONTENU><p>$content</p></CONTENU></BLOC_TEXTUEL></ARTICLE>", $root);
    }

    private function text(string $text, string $art, string $content): void
    {
        $this->file('texte/struct', $text, "<TEXTE_KALI><STRUCT><LIEN_ART id=\"$art\" num=\"1er\"/></STRUCT></TEXTE_KALI>");
        $this->article($art, $content);
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function import(): void
    {
        app(ConventionCatalogueSync::class)->run(new KaliArchiveSource(new KaliArchiveReader($this->root), '2026-11-28'), 'FR');
    }

    public function test_older_codes_are_converted_and_the_trade_perimeter_is_said(): void
    {
        $this->import();
        $codes = ConventionCollective::where('idcc', '16')->first()->activity_criteria['official']['codes'];
        $this->assertSame(['60.2L', false], [$codes['49.41B']['via'], $codes['49.41B']['conditional']], 'NAF 1993 « 60-2 L » → 49.41B (INSEE table)');
        $this->assertSame(['63.1E', true], [$codes['52.10B']['via'], $codes['52.10B']['conditional']], 'warehousing found, its condition (main activity for third parties) said');
        $r = $this->actingAs($this->operator(['view_jobdomains'], 'reader'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk()->json();
        $rows = collect($r['codes'])->keyBy('code');
        $this->assertSame('text_names_trade', $rows['52.10B']['proposal']['why'], 'proposed : the official text names the trade (« prestations logistiques »)');
        $this->assertFalse($rows['52.10B']['in_trade'], 'proposed, never attached automatically');
        $this->assertFalse($rows->has('49.39A'), 'passenger transport is not proposed for logistics');
        $this->assertSame('49.39A', collect($r['out_of_scope'])->firstWhere('code', '49.39A')['code'] ?? null, 'it is listed apart, with its justification');
    }

    public function test_dila_increments_are_applied_and_the_freshness_is_said_apart_from_the_run(): void
    {
        $this->import();
        config(['conventions.kali_archive' => $this->root, 'conventions.kali_archive_edition' => '2026-11-08', 'conventions.kali_updates.index' => 'https://dila.test/KALI/']);
        Http::fake(['dila.test/KALI/' => Http::response('<a href="Freemium_kali_global_20261108-140000.tar.gz">g</a><a href="KALI_20261109-212854.tar.gz">d</a><a href="KALI_20261127-214834.tar.gz">d</a>')]);
        $ed = KaliEditions::make();
        $f = $ed->freshness();
        $this->assertSame(['2026-11-08', ['KALI_20261109-212854.tar.gz', 'KALI_20261127-214834.tar.gz']], [$f['installed'], $f['pending']]);
        // an increment in the official layout : a changed article and a deleted one
        $build = storage_path('framework/testing/kali933/build');
        $this->article('KALIARTI000000000161', 'Champ d\'application. 60-2 L. – Transports routiers de marchandises de proximité. 60-2 M. – Transports routiers de marchandises interurbains.', "$build/20261109-212854/kali/global");
        file_put_contents("$build/20261109-212854/liste_suppression_kali.dat", "kali/global/article/KALI/ARTI/00/00/00/00/01/KALIARTI000000000162\n");
        Process::run(['tar', '-czf', "$build/KALI_20261109-212854.tar.gz", '-C', $build, '20261109-212854'])->throw();
        $ed->apply('KALI_20261109-212854.tar.gz', "$build/KALI_20261109-212854.tar.gz");
        $this->assertSame('2026-11-09', $ed->installed()['edition']);
        $this->assertFileDoesNotExist("{$this->root}/article/KALI/ARTI/00/00/00/00/01/KALIARTI000000000162.xml", 'the deletion list is applied');
        $this->assertSame(['KALI_20261127-214834.tar.gz'], $ed->freshness()['pending']);
        // the screen : a successful run is not « fresh sources »
        config(['conventions.watch.enabled' => true, 'conventions.sync.enabled' => true, 'conventions.kali_updates.enabled' => false]);
        $this->artisan('conventions:watch', ['--source' => 'kali_archive', '--every' => 21600, '--runner' => 'launchd'])->assertSuccessful();
        $s = ConventionAutomationStatus::for('FR');
        $this->assertSame(['active', 'not_verified', '2026-11-09'], [$s['state'], $s['freshness']['state'], $s['freshness']['installed']]);
    }

    public function test_each_row_says_what_the_company_really_receives(): void
    {
        $this->import();
        $cc = ConventionCollective::where('idcc', '16')->first();
        ProvisionSubmission::submit($cc, ['domain' => 'workforce_payroll', 'rule_type' => 'working_time', 'rule_key' => 'overtime_premium', 'value' => ['tiers' => [['first_hours' => 8, 'rate_percent' => 25]]],
            'effective_from' => '2020-01-01', 'reference' => 'KALI (test) art. 5'], 'import:test', null, RuleReviewStatus::TO_REVIEW);
        $c = $this->actingAs($this->operator(['view_jobdomains'], 'r2'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/reference-configuration?market_key=FR&convention_id={$cc->id}")->assertOk()->json();
        $rows = collect($c['groups'])->flatten(1)->keyBy('key');
        $this->assertSame('not_applied', $rows['overtime_scale']['receives'], 'a provision not yet validated : nothing computed from it');
        $this->assertSame('leezr_default', $rows['target_duration_minutes']['receives']);
        $this->assertContains($rows['night_daily_hours_max']['receives'], ['nothing', 'rule_to_verify', 'not_applied']);
        $this->assertFalse($c['summary']['guaranteed'], 'no compliance guarantee without validation');
        $this->assertSame(0, \App\Core\Workforce\ConventionCollectiveRule::where('review_status', RuleReviewStatus::VALIDATED)->count());
    }

    public function test_the_reviewer_decides_at_the_source_with_a_traceable_attestation(): void
    {
        $this->import();
        $cc = ConventionCollective::where('idcc', '16')->first();
        $rule = ProvisionSubmission::submit($cc, ['domain' => 'workforce_payroll', 'rule_type' => 'working_time', 'rule_key' => 'overtime_premium', 'value' => ['tiers' => [['first_hours' => 8, 'rate_percent' => 25]]],
            'effective_from' => '2020-01-01', 'reference' => 'KALI art. 5'], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        $art = ConventionArticle::create(['convention_collective_id' => $cc->id, 'source' => 'kali_archive', 'source_ref' => 'KALIARTI000000000555', 'text_ref' => 'KALITEXT000000000161', 'text_title' => 'Accord du 1er mars 2020',
            'num' => '5', 'state' => 'VIGUEUR', 'effective_from' => '2020-03-01', 'content' => 'Les heures supplémentaires sont majorées de 25 % pour les huit premières.', 'content_hash' => 'h']);
        ConventionExtraction::create(['convention_collective_id' => $cc->id, 'convention_article_id' => $art->id, 'convention_collective_rule_id' => $rule->id, 'extractor' => 'pattern', 'rule_key' => 'overtime_premium',
            'excerpt' => 'majorées de 25 % pour les huit premières', 'confidence' => 0.8, 'outcome' => 'submitted', 'proposal' => []]);
        $jurist = $this->operator(['view_markets', 'review_market_rules_legal'], 'jurist');
        $url = "/api/platform/rule-governance/conventions/{$cc->id}/rules/{$rule->id}/legal-review";
        $this->actingAs($jurist, 'platform')->postJson($url, ['decision' => 'changes_requested', 'note' => 'Population à préciser (cadres ?)'])->assertOk()->assertJsonPath('review_status', 'to_review');
        $this->actingAs($jurist, 'platform')->postJson($url, ['decision' => 'validated', 'note' => 'Taux lu dans l\'article 5'])->assertStatus(422);
        $list = $this->actingAs($jurist, 'platform')->getJson('/api/platform/rule-governance/conventions')->assertOk()->json();
        $r = collect(collect($list['conventions'])->firstWhere('id', $cc->id)['rules'])->firstWhere('id', $rule->id);
        $this->assertSame(['5', 'https://www.legifrance.gouv.fr/conv_coll/id/KALIARTI000000000555', '2020-03-01'], [$r['extraction']['article']['num'], $r['extraction']['article']['url'], $r['extraction']['article']['from']]);
        $this->assertSame([['jurist Op', 'changes_requested', 'Population à préciser (cadres ?)', false]], array_map(fn ($h) => [$h['by'], $h['decision'], $h['note'], $h['source_checked']], $r['history']));
        $this->assertSame('to_review', $rule->fresh()->effectiveReviewStatus(), 'nothing validated without the attestation');
    }
}
