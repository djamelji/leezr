<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\Services\DocumentTemplateResolver;
use App\Core\Markets\PublicHolidays;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Database\Seeders\ExitDocumentTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-962.85 (D7) — a company customises its discipline letters and exit documents from its module settings, through the
 * existing engine : a draft copy, a closed list of variables, sanitised HTML, a published version (immutable), earlier
 * versions archived, back to the reference ; the platform template untouched ; documents already generated unchanged.
 */
class Adr96285TemplateFamiliesTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

    private const WARNING = 'discipline_written_warning_fr';

    private const SIGN = ['place' => 'Lyon', 'signatory_name' => 'Claire Fictive', 'signatory_title' => 'Responsable RH'];

    protected function setUp(): void
    {
        parent::setUp();
        PublicHolidays::flush();
        Carbon::setTestNow('2026-12-15 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PublicHolidays::flush();
        parent::tearDown();
    }

    private function ready(): void
    {
        $this->scene();
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $this->seed(ExitDocumentTemplateSeeder::class);
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
    }

    public function test_customise_publish_version_and_restore_the_reference(): void
    {
        $this->ready();
        $base = '/api/workforce/template-families/discipline';
        $platform = DocumentTemplate::platform()->byCode(self::WARNING)->sole();
        $platformBody = $platform->body_html;

        $list = $this->api($this->hr)->getJson($base)->assertOk();
        $this->assertSame('reference', collect($list->json('templates'))->firstWhere('code', self::WARNING)['in_use']);
        $this->assertContains('discipline.motivation', collect($list->json('variables'))->pluck('key')->all());

        // a letter prepared BEFORE any customisation : it stays as it is
        $id = $this->caseWith('simplified', 'written_warning');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'D.'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/letters", ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'Casque.'])->assertOk();
        $before = DisciplineCaseDocument::sole();

        // a draft copy : the reference still resolves
        $draft = $this->api($this->hr)->postJson("{$base}/customize", ['code' => self::WARNING])->assertOk()->json('template');
        $this->assertSame(['company', 'draft', 1], [$draft['source'], $draft['status'], $draft['version']]);
        $this->assertContains('inline_style', $draft['layout_warnings'], 'the formatting the editor drops is said, never lost silently');
        $this->assertSame($platform->id, DocumentTemplateResolver::resolve($this->co->id, self::WARNING)->id);
        $this->assertSame($draft['id'], $this->api($this->hr)->postJson("{$base}/customize", ['code' => self::WARNING])->json('template.id'), 'one draft at a time');

        // closed variables, sanitised HTML
        $this->api($this->hr)->putJson("{$base}/{$draft['id']}", ['body_html' => '<p>{{ employee.salary_secret }}</p>'])->assertStatus(422)->assertJsonValidationErrors('body_html');
        $this->api($this->hr)->putJson("{$base}/{$draft['id']}", ['body_html' => '<p>Suite à {{ discipline.interview_date_fo et la suite</p>'])->assertStatus(422)
            ->assertJsonValidationErrors('body_html'); // a token broken while editing is never published
        $this->api($this->hr)->putJson("{$base}/{$draft['id']}", ['body_html' => '<p>{{#if discipline.interview_date_formatted}}Après l\'entretien.{{else}}Sans entretien.{{/if}}</p>'])->assertOk();
        $body = '<p>Avertissement maison pour {{ employee.full_name }} : {{ discipline.motivation }}</p><script>alert(1)</script>';
        $saved = $this->api($this->hr)->putJson("{$base}/{$draft['id']}", ['body_html' => $body])->assertOk()->json('template.body_html');
        $this->assertStringNotContainsString('<script', $saved);
        $html = $this->api($this->hr)->getJson("{$base}/{$draft['id']}/preview")->assertOk()->json('html');
        $this->assertStringContainsString('Avertissement maison', $html);
        $this->assertStringContainsString('[', $html, 'sample labels, never real data');

        // published : used by the engine, immutable ; the platform untouched
        $this->api($this->hr)->postJson("{$base}/{$draft['id']}/publish")->assertOk();
        $this->assertSame($draft['id'], DocumentTemplateResolver::resolve($this->co->id, self::WARNING)->id);
        $this->api($this->hr)->putJson("{$base}/{$draft['id']}", ['body_html' => '<p>Autre</p>'])->assertStatus(409);
        $this->assertSame($platformBody, $platform->fresh()->body_html);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/letters/preview", ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'Casque.'])
            ->assertOk()->assertSee('Avertissement maison', false);
        $this->assertSame([$before->sha256, $before->template_version, $before->path], [$before->fresh()->sha256, $before->fresh()->template_version, $before->fresh()->path]);

        // a second version from the first ; publishing it archives the first
        $v2 = $this->api($this->hr)->postJson("{$base}/customize", ['code' => self::WARNING, 'from_id' => $draft['id']])->json('template');
        $this->assertSame(2, $v2['version']);
        $this->api($this->hr)->postJson("{$base}/{$v2['id']}/publish")->assertOk();
        $this->assertSame('archived', DocumentTemplate::find($draft['id'])->metadata['status']);

        // a platform reconciliation never touches the company version
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $this->assertSame($v2['id'], DocumentTemplateResolver::resolve($this->co->id, self::WARNING)->id);

        // back to the reference : nothing deleted
        $this->api($this->hr)->postJson("{$base}/restore", ['code' => self::WARNING])->assertOk();
        $this->assertSame($platform->id, DocumentTemplateResolver::resolve($this->co->id, self::WARNING)->id);
        $this->assertSame(2, DocumentTemplate::forCompany($this->co->id)->byCode(self::WARNING)->count());
    }

    public function test_permissions_families_and_tenants(): void
    {
        $this->ready();
        $this->api($this->mgr)->getJson('/api/workforce/template-families/discipline')->assertForbidden();
        $this->api($this->salU)->getJson('/api/workforce/template-families/exit')->assertForbidden();
        $this->api($this->hr)->getJson('/api/workforce/template-families/contract')->assertNotFound();

        // the exit family : its own permission (workforce.manage) and closed variables (the sums included)
        $this->api($this->hr)->getJson('/api/workforce/template-families/exit')->assertForbidden();
        $this->co->memberships()->where('user_id', $this->hr->id)->update(['company_role_id' => $this->role('rh_manage', ['workforce.view', 'workforce.manage', 'workforce_discipline.settings'], true)->id]);
        $code = ExitDocumentTemplateSeeder::CODES['work_certificate'];
        $receiptCode = ExitDocumentTemplateSeeder::CODES['settlement_receipt'];
        $draft = $this->api($this->hr)->postJson('/api/workforce/template-families/exit/customize', ['code' => $code])->assertOk()->json('template');
        $this->api($this->hr)->putJson("/api/workforce/template-families/exit/{$draft['id']}", ['body_html' => '<p>{{ exit.sum.final_pay }} {{ exit.net_paid }}</p>'])->assertOk();
        $this->api($this->hr)->putJson("/api/workforce/template-families/exit/{$draft['id']}", ['body_html' => '<p>{{ discipline.motivation }}</p>'])->assertStatus(422);
        $this->api($this->hr)->postJson('/api/workforce/template-families/discipline/customize', ['code' => $code])->assertStatus(422);
        // a table layout : never edited (preview only), the reference kept whole
        $receipt = DocumentTemplate::platform()->byCode($receiptCode)->sole();
        $this->assertFalse(collect($this->api($this->hr)->getJson('/api/workforce/template-families/exit')->json('templates'))->firstWhere('code', $receiptCode)['editable']);
        $this->api($this->hr)->postJson('/api/workforce/template-families/exit/customize', ['code' => $receiptCode])->assertStatus(422);
        $this->api($this->hr)->getJson("/api/workforce/template-families/exit/{$receipt->id}/preview")->assertOk();
        $tableDraft = DocumentTemplate::create(['company_id' => $this->co->id, 'code' => $receiptCode, 'name' => 'x', 'subject_type' => 'employee', 'body_html' => $receipt->body_html,
            'version' => 9, 'is_active' => false, 'variables_schema' => [], 'metadata' => ['status' => 'draft']]);
        $this->api($this->hr)->putJson("/api/workforce/template-families/exit/{$tableDraft->id}", ['body_html' => '<p>{{ exit.net_paid }}</p>'])->assertStatus(409);
        $this->assertSame($receipt->body_html, $tableDraft->fresh()->body_html);
        $tableDraft->delete();

        // another company never reaches this draft
        [$co1, $hr1] = [$this->co, $this->hr];
        $this->scene();
        $this->co->memberships()->where('user_id', $this->hr->id)->update(['company_role_id' => $this->role('rh_manage', ['workforce.view', 'workforce.manage'], true)->id]);
        $this->api($this->hr)->getJson("/api/workforce/template-families/exit/{$draft['id']}")->assertNotFound();
        $this->api($this->hr)->postJson("/api/workforce/template-families/exit/{$draft['id']}/publish")->assertNotFound();
        $this->assertSame('reference', collect($this->api($this->hr)->getJson('/api/workforce/template-families/exit')->json('templates'))->firstWhere('code', $code)['in_use']);
    }
}
