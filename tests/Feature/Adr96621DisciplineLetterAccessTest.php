<?php

namespace Tests\Feature;

use App\Core\Markets\PublicHolidays;
use App\Core\Models\User;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-966.21 — a disciplinary letter is part of its case : the generic generated-document routes (registry, detail,
 * download, a person's file, the person's own space) apply the Discipline rule (DisciplineAccess::canReadCase, never
 * about oneself) on top of the employee perimeter ; the person sees a letter only once it was communicated to them.
 */
class Adr96621DisciplineLetterAccessTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

    private const SIGN = ['place' => 'Lyon', 'signatory_name' => 'Claire Fictive', 'signatory_title' => 'Responsable RH'];

    private User $hrNoDiscipline;

    protected function setUp(): void
    {
        parent::setUp();
        PublicHolidays::flush();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->scene();
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_documents'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline', 'workforce_documents']]);
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
        // a company-wide HR reader of generated documents, without any Discipline right
        $this->hrNoDiscipline = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hrNoDiscipline->id, 'role' => 'user',
            'company_role_id' => $this->role('hr_docs', ['workforce.view', 'workforce.view_all', 'workforce_documents.view'], true)->id]);
        // the HR team also reads generated documents
        foreach (['rh', 'conduct'] as $k) {
            \App\Company\RBAC\CompanyRole::where('company_id', $this->co->id)->where('key', $k)->first()
                ->permissions()->syncWithoutDetaching(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce_documents.view', 'workforce.view_all'])->pluck('id'));
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PublicHolidays::flush();
        parent::tearDown();
    }

    /** a convocation letter, prepared only (an internal draft) */
    private function prepared(): array
    {
        $id = $this->caseWith('interview', 'blame');
        $fields = ['purpose' => 'convocation'] + self::SIGN + ['interview_on' => '2026-12-22', 'interview_time' => '10:30', 'interview_place' => 'Bureau RH'];
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/letters", $fields)->assertOk();

        return [$id, DisciplineCaseDocument::where('kind', 'prepared_letter')->sole()];
    }

    private function registryIds(User $u): array
    {
        return array_column($this->api($u)->getJson('/api/workforce/documents?per_page=100')->assertOk()->json('data'), 'id');
    }

    public function test_an_employee_perimeter_is_not_enough_to_read_a_letter(): void
    {
        [, $p] = $this->prepared();
        $g = $p->generated_document_id;
        $this->assertNotContains($g, $this->registryIds($this->hrNoDiscipline), 'not even listed');
        $this->api($this->hrNoDiscipline)->getJson("/api/workforce/documents/{$g}")->assertForbidden();
        $this->api($this->hrNoDiscipline)->get("/api/workforce/documents/{$g}/download")->assertForbidden();
        $file = $this->api($this->hrNoDiscipline)->getJson("/api/workforce/documents/by-employee/{$this->sal->id}")->assertOk()->json('documents');
        $this->assertNotContains($g, array_column($file, 'id'), 'absent from the person\'s file');

        // a reader of cases opens it everywhere
        $this->assertContains($g, $this->registryIds($this->mgr));
        $this->api($this->mgr)->getJson("/api/workforce/documents/{$g}")->assertOk();
        $this->api($this->mgr)->get("/api/workforce/documents/{$g}/download")->assertOk();
        $this->assertContains($g, array_column($this->api($this->hr)->getJson("/api/workforce/documents/by-employee/{$this->sal->id}")->json('documents'), 'id'));
    }

    public function test_never_a_letter_about_oneself_through_a_generic_route(): void
    {
        $this->rebind(); // the HR officer becomes the subject : another case, about them
        [, $p] = $this->prepared();
        $g = $p->generated_document_id;
        $this->assertNotContains($g, $this->registryIds($this->hr2), 'the subject, even holding every Discipline right');
        $this->api($this->hr2)->get("/api/workforce/documents/{$g}/download")->assertForbidden();
        $this->api($this->hr)->get("/api/workforce/documents/{$g}/download")->assertOk();
    }

    public function test_the_person_sees_a_letter_once_communicated_only(): void
    {
        [$id, $p] = $this->prepared();
        $g = $p->generated_document_id;
        $mine = fn () => array_column($this->api($this->salU)->getJson('/api/workforce/me/documents')->assertOk()->json('documents'), 'id');
        $this->assertNotContains($g, $mine(), 'a prepared letter is an internal draft');
        $this->api($this->salU)->get("/api/workforce/me/generated-documents/{$g}/download")->assertNotFound();

        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt', 'prepared_letter_id' => $p->id, 'interview_on' => '2026-12-22'])->assertOk();
        $this->assertContains($g, $mine(), 'communicated : the person\'s own');
        $this->api($this->salU)->get("/api/workforce/me/generated-documents/{$g}/download")->assertOk();
        $this->api($this->hrNoDiscipline)->get("/api/workforce/documents/{$g}/download")->assertForbidden(); // communicated to the person is not opened to HR
    }

    /** the case is opened about the second HR officer instead of the employee */
    private function rebind(): void
    {
        $this->sal = \App\Core\Workforce\Employee::where('company_id', $this->co->id)->where('user_id', $this->hr2->id)->sole();
    }
}
