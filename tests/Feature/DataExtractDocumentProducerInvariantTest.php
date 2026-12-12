<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * P1c-1 (ADR-966.19) — the producers of documents are a closed, reviewed list. A new place that writes a document row (or
 * renders a generated document) fails here until it is reviewed : its documents must be claimed by the dataset of the
 * domain that produced them, or they stay refused at extraction (« origin_unknown », DocumentGate). Every subject type a
 * template can be rendered for is claimed by a Workforce dataset.
 */
class DataExtractDocumentProducerInvariantTest extends TestCase
{
    /** file → how its documents are claimed */
    private const WRITERS = [
        'app/Core/Documents/Payslip/PayslipImportService.php' => 'core.documents:payslip_imports (published_payslips + published_member_document_id)',
        'app/Core/Documents/Services/SubjectDocumentUploadService.php' => 'typed deposit : core.documents:personal_files / protected_personal_files ; untyped : origin_unknown',
        'app/Core/Documents/UseCases/UploadCompanyDocumentUseCase.php' => 'core.documents:documents (company documents)',
        'app/Modules/Core/Members/UseCases/UploadMemberDocumentUseCase.php' => 'typed deposit : personal_files / protected_personal_files',
        'app/Modules/Core/Members/UseCases/UploadOwnDocumentUseCase.php' => 'typed deposit : personal_files / protected_personal_files',
        'app/Modules/Workforce/UseCases/GenerateDocumentUseCase.php' => 'by subject type (below) ; the vault copy inherits (DocumentClaim::copy)',
    ];

    private const GENERATORS = [
        'app/Modules/Workforce/Contract/Amendments/AmendmentService.php' => 'contract_amendment → workforce_contract:compensation',
        'app/Modules/Workforce/Contract/Http/ContractController.php' => 'contract → workforce_contract:compensation',
        'app/Modules/Workforce/Contract/WorkforceContractModule.php' => 'binding only',
        'app/Modules/Workforce/Departures/Documents/ExitDocumentService.php' => 'employee → workforce:hr_details ; pay-bearing kinds also workforce:exit_pay',
        'app/Modules/Workforce/Discipline/DisciplineLetterService.php' => 'employee → workforce:hr_details + workforce_discipline:discipline (case documents)',
        'app/Modules/Workforce/Documents/Http/WorkforceDocumentController.php' => 'any template subject type (claimed below)',
        'app/Modules/Workforce/UseCases/BulkGenerateDocumentUseCase.php' => 'any template subject type (claimed below)',
        'app/Modules/Workforce/UseCases/GenerateDocumentUseCase.php' => 'the generator itself',
        'app/Modules/Workforce/UseCases/GenerateOfficialPayslipsUseCase.php' => 'payroll_line → workforce_payroll:payroll',
        'app/Modules/Workforce/UseCases/GeneratePayslipDraftsUseCase.php' => 'payroll_line → workforce_payroll:payroll',
        'database/seeders/DisciplineLetterTemplateSeeder.php' => 'template only',
        'database/seeders/ExitDocumentTemplateSeeder.php' => 'template only',
    ];

    /** subject types a template is seeded for → the dataset whose claims cover them (GeneratedDocumentClaims::bySubject) */
    private const CLAIMED_SUBJECTS = ['contract', 'contract_amendment', 'employee', 'payroll_line', 'leave_request'];

    private function scan(string $pattern, array $dirs): array
    {
        $found = [];
        foreach ($dirs as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() === 'php' && preg_match($pattern, file_get_contents($f->getPathname()))) {
                    $found[] = ltrim(str_replace(base_path(), '', $f->getPathname()), '/');
                }
            }
        }
        sort($found);

        return $found;
    }

    public function test_every_document_writer_is_reviewed(): void
    {
        $writers = $this->scan("/(MemberDocument|CompanyDocument|PublishedPayslip)::(create|forceCreate|updateOrCreate|firstOrCreate)|table\\('(member_documents|company_documents|published_payslips|generated_documents)'\\)->insert/", ['app']);
        $this->assertSame($this->sorted(array_keys(self::WRITERS)), $writers,
            'a new document writer : declare who claims its documents (a dataset `documents:` closure) and list it here — unclaimed documents are refused');
    }

    public function test_every_generator_is_reviewed(): void
    {
        $this->assertSame($this->sorted(array_keys(self::GENERATORS)), $this->scan('/GenerateDocumentUseCase/', ['app', 'database']),
            'a new caller of the document generator : make sure its subject type is claimed (GeneratedDocumentClaims) and list it here');
    }

    public function test_every_seeded_template_subject_is_claimed(): void
    {
        $subjects = [];
        foreach ($this->scan("/'subject_type' => '/", ['database/seeders']) as $file) {
            preg_match_all("/'subject_type' => '([a-z_]+)'/", file_get_contents(base_path($file)), $m);
            $subjects = [...$subjects, ...$m[1]];
        }
        $this->assertNotEmpty($subjects);
        $this->assertSame([], array_values(array_diff(array_unique($subjects), self::CLAIMED_SUBJECTS)), 'a template subject no dataset claims : its documents would be refused (origin_unknown)');
        $declared = implode("\n", array_map(fn ($f) => file_get_contents(base_path($f)), $this->scan('/GeneratedDocumentClaims::bySubject/', ['app/Modules'])));
        foreach (self::CLAIMED_SUBJECTS as $s) {
            $this->assertMatchesRegularExpression("/documents: fn \\(Company \\\$c\\) => [^\\n]*GeneratedDocumentClaims::bySubject\\(\\\$c, \\[[^\\]]*'$s'/", $declared, "$s is claimed by a dataset");
        }
    }

    private function sorted(array $a): array
    {
        sort($a);

        return $a;
    }
}
