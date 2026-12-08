<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\Services\DocumentTemplateResolver;
use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\PayrollCalculation;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Facades\DB;

class GenerateOfficialPayslipsUseCase
{
    const TEMPLATE_CODE = 'payslip_official_fr';

    public function __construct(
        private GenerateDocumentUseCase $generateDocument,
    ) {}

    /**
     * Generate official payslip PDFs for all lines in a validated PayrollRun.
     * Stricter guards than draft: siret/naf_code mandatory, vault forced, non-deletable.
     *
     * @return \App\Core\Documents\GeneratedDocument[]
     */
    public function execute(PayrollRun $run, int $actorId): array
    {
        // Guard 1: run must be validated
        if ($run->status !== PayrollRun::STATUS_VALIDATED) {
            throw new \DomainException(__('workforce_errors.cannot_generate_official_payslips_payrollrun_status_is', ['p1' => $run->status]));
        }

        // Guard: modules enabled
        if (! ModuleGate::isEnabledGlobally('workforce_payroll')) {
            throw new \DomainException(__('workforce_errors.module_workforce_payroll_is_not_enabled'));
        }
        if (! ModuleGate::isEnabledGlobally('workforce_documents')) {
            throw new \DomainException(__('workforce_errors.module_workforce_documents_is_not_enabled'));
        }

        // Guard 4: Company must have siret + naf_code — ADR-785 : lus dans l'identité légale canonique
        // (profil Company, colonnes historiques en repli), comme les contrats et la DSN.
        $company = Company::findOrFail($run->company_id);
        $identity = \App\Company\Fields\ReadModels\CompanyLegalIdentity::for($company);
        if (empty($identity['siret'])) {
            throw new \DomainException(__('workforce_errors.cannot_generate_official_payslips_company_siret_is'));
        }
        if (empty($identity['naf_code'])) {
            throw new \DomainException(__('workforce_errors.cannot_generate_official_payslips_company_naf_code'));
        }

        // Guard 2+3: all calculations validated, no blocking anomalies
        $lines = $run->lines()->with('calculation')->get();

        $linesWithoutCalc = $lines->filter(fn ($l) => $l->calculation === null)->count();
        if ($linesWithoutCalc > 0) {
            throw new \DomainException(__('workforce_errors.cannot_generate_official_payslips_line_s_have', ['p1' => $linesWithoutCalc]));
        }

        $nonValidatedCalcs = $lines->filter(
            fn ($l) => $l->calculation->status !== PayrollCalculation::STATUS_VALIDATED
        )->count();
        if ($nonValidatedCalcs > 0) {
            throw new \DomainException(__('workforce_errors.cannot_generate_official_payslips_calculation_s_are', ['p1' => $nonValidatedCalcs]));
        }

        $blockingCount = $lines->filter(
            fn ($l) => $l->calculation->hasBlockingAnomalies()
        )->count();
        if ($blockingCount > 0) {
            throw new \DomainException(__('workforce_errors.cannot_generate_official_payslips_calculation_s_have', ['p1' => $blockingCount]));
        }

        // ADR-957.1 — an official (non-deletable) payslip rests only on legally VALIDATED Market references
        \App\Core\Workforce\PayrollReferenceGate::assertOfficial($run, $lines->pluck('calculation'), 'official_payslips');

        // Guard 5: template must exist and be active
        DocumentTemplateResolver::resolve($run->company_id, self::TEMPLATE_CODE);

        // Atomic: all documents + audit in a single transaction
        return DB::transaction(function () use ($run, $lines, $actorId) {
            // Generate official payslip for each line
            // forceVault: true → MemberDocument vault mandatory (Guard 6)
            // extraMetadata: non_deletable → document cannot be deleted (Guard 7)
            $documents = [];
            foreach ($lines as $line) {
                $documents[] = $this->generateDocument->execute(
                    companyId: $run->company_id,
                    templateCode: self::TEMPLATE_CODE,
                    subjectType: 'payroll_line',
                    subjectId: $line->id,
                    actorId: $actorId,
                    forceVault: true,
                    extraMetadata: ['official' => true, 'non_deletable' => true],
                );
            }

            // Guard 8: AuditLogger with category workforce.payslip_official
            app(AuditLogger::class)->logCompany(
                companyId: $run->company_id,
                action: 'payslip_official.generated',
                targetType: 'payroll_run',
                targetId: (string) $run->id,
                options: [
                    'actorId' => $actorId,
                    'metadata' => [
                        'category' => 'workforce.payslip_official',
                        'document_count' => count($documents),
                        'employee_count' => $run->employee_count,
                        'template_code' => self::TEMPLATE_CODE,
                    ],
                ],
            );

            return $documents;
        });
    }
}
