<?php

namespace Tests\Feature;

use App\Core\Markets\PublicHolidays;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\PlatformModule;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-970 — Discipline consolidation :
 *  - 970.1 availability : no offer grants Discipline because the catalogue decision was never taken (not listed, not
 *    sellable, no price, in no JobDomain default) — the existing Platform mechanisms open it, with no Discipline exception ;
 *  - 970.2 a disciplinary letter states, in the registry and in the person's file, whether it is an internal project or
 *    communicated (and when) ;
 *  - 970.3 refusals are localised and never name a permission or module key.
 */
class Adr970DisciplineConsolidationTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

    private const SIGN = ['place' => 'Lyon', 'signatory_name' => 'Claire Fictive', 'signatory_title' => 'Responsable RH'];

    protected function setUp(): void
    {
        parent::setUp();
        PublicHolidays::flush();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->scene();
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_documents'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline', 'workforce_documents']]);
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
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

    private function communicationIn(array $rows, int $documentId): ?array
    {
        return collect($rows)->firstWhere('id', $documentId)['communication'] ?? null;
    }

    public function test_a_letter_says_internal_project_then_communicated_with_its_date(): void
    {
        $id = $this->caseWith('interview', 'blame');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/letters", ['purpose' => 'convocation'] + self::SIGN
            + ['interview_on' => '2026-12-22', 'interview_time' => '10:30', 'interview_place' => 'Bureau RH'])->assertOk();
        $p = DisciplineCaseDocument::where('kind', 'prepared_letter')->sole();
        $g = (int) $p->generated_document_id;

        $registry = fn () => $this->api($this->hr)->getJson('/api/workforce/documents?per_page=100')->assertOk()->json('data');
        $file = fn () => $this->api($this->hr)->getJson("/api/workforce/documents/by-employee/{$this->sal->id}")->assertOk()->json('documents');
        $this->assertSame(['state' => 'internal_draft', 'purpose' => null, 'communicated_on' => null], $this->communicationIn($registry(), $g));
        $this->assertSame('internal_draft', $this->communicationIn($file(), $g)['state']);

        Carbon::setTestNow('2026-12-16 09:00:00'); // recorded the day after the hand delivery : the date shown is the real one
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt', 'prepared_letter_id' => $p->id, 'interview_on' => '2026-12-22'])->assertOk();
        $this->assertSame(['state' => 'communicated', 'purpose' => 'convocation', 'communicated_on' => '2026-12-15'], $this->communicationIn($registry(), $g));
        $this->assertSame('communicated', $this->communicationIn($file(), $g)['state']);

        // any other generated document carries no disciplinary state
        foreach ($registry() as $row) {
            if ($row['id'] !== $g) {
                $this->assertNull($row['communication']);
            }
        }
    }

    public function test_activation_refusals_are_localised_and_never_name_a_key(): void
    {
        app()->setLocale('fr');
        // a JobDomain without Discipline, no offer selling it : the real situation of the catalogue
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_documents']]);
        CompanyModuleActivationReason::where('company_id', $this->co->id)->whereIn('module_key', ['workforce_discipline', 'workforce_incidents'])->delete();
        $res = $this->api($this->owner)->putJson('/api/modules/workforce_discipline/enable')->assertStatus(422);
        $this->assertSame('not_available', $res->json('reason'));
        $this->assertStringContainsString('Discipline', $res->json('message'));
        $this->assertStringNotContainsString('workforce_discipline', $res->json('message'));
        $this->assertStringNotContainsString('This module', $res->json('message'));

        $core = $this->api($this->owner)->putJson('/api/modules/core.members/disable')->assertStatus(422);
        $this->assertSame([__('modules.activation.core_cannot_be_disabled'), 'core_module'], [$core->json('message'), $core->json('reason')]);
    }

    public function test_an_access_refusal_never_names_a_permission_key(): void
    {
        app()->setLocale('fr');
        $res = $this->api($this->salU)->getJson('/api/company/lifecycle')->assertForbidden();
        $this->assertSame(__('access.permission_required'), $res->json('message'));
        $this->assertStringNotContainsString('.manage', (string) $res->json('message'));
    }

    public function test_the_catalogue_decision_opens_discipline_through_the_existing_platform_mechanisms(): void
    {
        // 970.1 — the module itself is complete : listed + sellable + priced by Platform (no code change, no exception)
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_documents']]);
        $pm = PlatformModule::where('key', 'workforce_discipline')->first();
        $this->assertNotNull($pm, 'the catalogue row exists (synced)');
        $this->assertSame('no_offer', $pm->is_listed && $pm->is_sellable && $pm->addon_pricing !== null ? 'offered' : 'no_offer', 'today : no catalogue decision');
        $this->assertNotNull(ModuleCommercialPolicy::blockReason($this->co, 'workforce_discipline'));

        // a JobDomain default (a Platform setting) is enough to entitle a company of the trade
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_documents', 'workforce_incidents', 'workforce_discipline']]);
        $this->assertTrue(\App\Core\Modules\EntitlementResolver::check($this->co->fresh(), 'workforce_discipline')['entitled']);
    }
}
