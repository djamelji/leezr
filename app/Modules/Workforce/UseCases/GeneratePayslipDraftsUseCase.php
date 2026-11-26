<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\Services\DocumentTemplateResolver;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\PayrollCalculation;
use App\Core\Workforce\PayrollRun;

class GeneratePayslipDraftsUseCase
{
    const TEMPLATE_CODE = 'payslip_draft_fr';

    public function __construct(
        private GenerateDocumentUseCase $generateDocument,
    ) {}

    /**
     * Generate payslip draft PDFs for all lines in a validated PayrollRun.
     *
     * @return \App\Core\Documents\GeneratedDocument[]
     */
    public function execute(PayrollRun $run, int $actorId): array
    {
        // Guard: run must be validated
        if ($run->status !== PayrollRun::STATUS_VALIDATED) {
            throw new \DomainException(__('workforce_errors.cannot_generate_payslip_drafts_payrollrun_status_is', ['p1' => $run->status]));
        }

        // Guard: modules enabled
        if (! ModuleGate::isEnabledGlobally('workforce_payroll')) {
            throw new \DomainException(__('workforce_errors.module_workforce_payroll_is_not_enabled'));
        }
        if (! ModuleGate::isEnabledGlobally('workforce_documents')) {
            throw new \DomainException(__('workforce_errors.module_workforce_documents_is_not_enabled'));
        }

        // Guard: all calculations must be validated with no blocking anomalies
        $lines = $run->lines()->with('calculation')->get();

        $linesWithoutCalc = $lines->filter(fn ($l) => $l->calculation === null)->count();
        if ($linesWithoutCalc > 0) {
            throw new \DomainException(__('workforce_errors.cannot_generate_payslip_drafts_line_s_have', ['p1' => $linesWithoutCalc]));
        }

        $nonValidatedCalcs = $lines->filter(
            fn ($l) => $l->calculation->status !== PayrollCalculation::STATUS_VALIDATED
        )->count();
        if ($nonValidatedCalcs > 0) {
            throw new \DomainException(__('workforce_errors.cannot_generate_payslip_drafts_calculation_s_are', ['p1' => $nonValidatedCalcs]));
        }

        $blockingCount = $lines->filter(
            fn ($l) => $l->calculation->hasBlockingAnomalies()
        )->count();
        if ($blockingCount > 0) {
            throw new \DomainException(__('workforce_errors.cannot_generate_payslip_drafts_calculation_s_have', ['p1' => $blockingCount]));
        }

        // Verify template exists (fail fast before iterating)
        DocumentTemplateResolver::resolve($run->company_id, self::TEMPLATE_CODE);

        // Generate payslip draft for each line (idempotent via GenerateDocumentUseCase)
        $documents = [];
        foreach ($lines as $line) {
            $documents[] = $this->generateDocument->execute(
                companyId: $run->company_id,
                templateCode: self::TEMPLATE_CODE,
                subjectType: 'payroll_line',
                subjectId: $line->id,
                actorId: $actorId,
            );
        }

        app(AuditLogger::class)->logCompany(
            companyId: $run->company_id,
            action: 'payslip_drafts.generated',
            targetType: 'payroll_run',
            targetId: (string) $run->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.payroll',
                    'document_count' => count($documents),
                    'employee_count' => $run->employee_count,
                    'template_code' => self::TEMPLATE_CODE,
                ],
            ],
        );

        return $documents;
    }
}
