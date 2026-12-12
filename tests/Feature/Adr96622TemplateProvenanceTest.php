<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\GeneratedDocument;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Workforce\Documents\Provenance\TemplateProvenance;
use App\Modules\Workforce\Documents\Security\GeneratedDocumentAccess;
use App\Modules\Workforce\Documents\TemplateFamilies;
use App\Modules\Workforce\UseCases\GenerateDocumentUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * ADR-966.22 — a custom template is classified by the variables its version renders, automatically (never by a user's
 * choice, never by reading the PDF) ; the classification is frozen on each generated document ; a document whose content
 * cannot be proven is unknown : refused at extraction, treated as pay in the application.
 */
class Adr96622TemplateProvenanceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        Storage::fake('local');
        $this->company = Company::create(['name' => 'Modèles', 'slug' => 'modeles', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->employee = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Émile', 'last_name' => 'Modèle', 'employee_number' => 'M-1', 'status' => 'active', 'hire_date' => '2024-06-01']);
        $at = ['created_at' => now(), 'updated_at' => now()];
        $contract = DB::table('workforce_employment_contracts')->insertGetId(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'contract_type' => 'cdi',
            'work_model_key' => 'horaire', 'start_date' => '2024-06-01', 'status' => 'active', 'is_current' => 1] + $at);
        DB::table('workforce_compensation_plans')->insert(['company_id' => $this->company->id, 'contract_id' => $contract, 'compensation_type' => 'monthly', 'base_salary_cents' => 314159,
            'currency' => 'EUR', 'effective_from' => '2024-06-01'] + $at);
    }

    private function template(string $code, string $body, int $version = 1): DocumentTemplate
    {
        return DocumentTemplate::create(['company_id' => $this->company->id, 'code' => $code, 'name' => $code, 'subject_type' => 'employee', 'body_html' => $body,
            'variables_schema' => [], 'version' => $version, 'is_system' => false, 'is_active' => true]);
    }

    private function generate(string $code): GeneratedDocument
    {
        return app(GenerateDocumentUseCase::class)->execute($this->company->id, $code, 'employee', $this->employee->id, $this->owner->id, vault: false);
    }

    private function archiveText(): string
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id]);
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $all = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $all .= $zip->getNameIndex($i)."\n".$zip->getFromIndex($i)."\n";
        }

        return $all;
    }

    public function test_classification_is_derived_from_the_variables_used(): void
    {
        $c = fn (string $html) => TemplateProvenance::ofTemplate((object) ['body_html' => $html]);
        $this->assertSame(['datasets' => [], 'pay' => false, 'unknown' => []], array_intersect_key($c('{{ company.name }} {{ today }}'), array_flip(['datasets', 'pay', 'unknown'])));
        $this->assertSame(['workforce:hr_details'], $c('{{ employee.full_name }}')['datasets']);
        $pay = $c('{{ employee.full_name }} gagne {{ compensation.base_salary_formatted }}');
        $this->assertTrue($pay['pay']);
        $this->assertSame(['workforce:hr_details', 'workforce_contract:compensation'], $pay['datasets'], 'cumulative');
        $this->assertTrue($c('{{#if compensation.currency}}x{{/if}}')['pay'], 'a conditional clause reads the variable too');
        $this->assertTrue($c('{{ exit.sum.gross }}')['pay'], 'a pay key inside an ordinary namespace');
        $this->assertContains('workforce:exit_pay', $c('{{ exit.net_paid }}')['datasets']);
        $this->assertFalse($c('{{ exit.place }}')['pay']);
        $this->assertTrue($c('{{ discipline.motivation }}')['discipline']);
        $this->assertSame(['mystery.value'], $c('{{ mystery.value }}')['unknown'], 'an unknown variable is never ordinary');
        $this->assertTrue(TemplateProvenance::isUnknown($c('{{ mystery.value }}')));
    }

    /** every variable a template may use today is classified (a new one fails here until classified) */
    public function test_every_allowed_variable_is_classified(): void
    {
        $keys = [];
        foreach (DocumentTemplate::SUBJECT_TYPES as $type) {
            $keys = [...$keys, ...array_column(DocumentVariableResolver::availableVariables($type), 'key')];
        }
        foreach (['discipline', 'exit'] as $family) {
            $keys = [...$keys, ...array_map(fn ($k) => rtrim($k, '*').(str_ends_with($k, '.*') ? 'any' : ''), TemplateFamilies::allowed($family))];
        }
        foreach (DB::table('document_templates')->get(['header_html', 'body_html', 'footer_html']) as $t) {
            $keys = [...$keys, ...TemplateProvenance::usedVariables($t)];
        }
        $this->assertNotEmpty($keys);
        $this->assertSame([], TemplateProvenance::classify(array_values(array_unique($keys)))['unknown']);
    }

    public function test_generation_freezes_the_classification_and_a_later_edit_never_declassifies(): void
    {
        $tpl = $this->template('note_paie', '<p>{{ employee.full_name }} : {{ compensation.base_salary_formatted }}</p>');
        $doc = $this->generate('note_paie');
        $this->assertTrue($doc->metadata['provenance']['pay']);
        $this->assertTrue(GeneratedDocumentAccess::embedsCompensation($doc), 'treated as pay in the application');

        // the template is edited in place (no more pay) : the document keeps what it was rendered with
        DB::table('document_templates')->where('id', $tpl->id)->update(['body_html' => '<p>{{ employee.full_name }}</p>']);
        $this->assertTrue(GeneratedDocumentAccess::embedsCompensation($doc->fresh()));

        $ordinary = $this->template('attestation', '<p>{{ employee.full_name }} {{ company.name }}</p>');
        $this->assertFalse(GeneratedDocumentAccess::embedsCompensation($this->generate('attestation')));
    }

    public function test_extraction_follows_the_template_domains_and_refuses_unprovable_content(): void
    {
        $this->template('note_paie', '<p>{{ employee.full_name }} : {{ compensation.base_salary_formatted }}</p>');
        $this->template('attestation', '<p>Attestation {{ employee.full_name }}</p>');
        $pay = $this->generate('note_paie');
        $ordinary = $this->generate('attestation');
        // a document produced before the record, from a template version that no longer exists as such
        $old = $this->template('ancien', '<p>{{ employee.full_name }}</p>', 2);
        $historical = GeneratedDocument::create(['company_id' => $this->company->id, 'document_template_id' => $old->id, 'template_version' => 1, 'subject_type' => 'employee',
            'subject_id' => $this->employee->id, 'generated_by' => $this->owner->id, 'generated_at' => now(), 'file_path' => "documents/generated/{$this->company->id}/hist.pdf",
            'file_size_bytes' => 4, 'generation_snapshot' => []]);
        Storage::disk('local')->put($historical->file_path, 'HIST');
        $name = fn (GeneratedDocument $d) => basename($d->file_path);

        config(['data_extract.exposure' => array_fill_keys(['core.documents:documents', 'workforce:hr_details'], ['decision' => 'owner, test'])]);
        $text = $this->archiveText();
        $this->assertStringContainsString($name($ordinary), $text, 'an ordinary custom document is delivered');
        $this->assertStringNotContainsString($name($pay), $text, 'the pay template\'s document keeps the pay lock');
        $this->assertStringNotContainsString($name($historical), $text, 'unprovable content');

        config(['data_extract.exposure' => array_fill_keys(['core.documents:documents', 'workforce:hr_details', 'workforce_contract:compensation'], ['decision' => 'owner, test'])]);
        $text = $this->archiveText();
        $this->assertStringContainsString($name($pay), $text, 'delivered once its domain is opened');
        $this->assertStringNotContainsString($name($historical), $text, 'still unprovable, whatever is opened');
        $this->assertTrue(GeneratedDocumentAccess::embedsCompensation($historical), 'unprovable is treated as pay in the application');

        // the same historical document is provable when its template version is the one it was rendered from
        DB::table('document_templates')->where('id', $old->id)->update(['version' => 1]);
        $this->assertFalse(TemplateProvenance::isUnknown(TemplateProvenance::of($historical->fresh())));
    }
}
