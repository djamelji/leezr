<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\GeneratedDocument;
use App\Core\Documents\MemberDocument;
use App\Core\Documents\Services\DocumentPdfGenerator;
use App\Core\Documents\Services\DocumentTemplateResolver;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use Illuminate\Support\Facades\DB;
use App\Core\Workforce\EmploymentContract;
use Illuminate\Database\Eloquent\Model;

class GenerateDocumentUseCase
{
    // Subject types that ALWAYS create a MemberDocument in the vault
    const VAULT_SUBJECTS = ['employee', 'contract', 'contract_amendment'];

    public function __construct(
        private DocumentPdfGenerator $pdfGenerator,
    ) {}

    public function execute(
        int $companyId,
        string $templateCode,
        string $subjectType,
        int $subjectId,
        int $actorId,
        bool $forceVault = false,
        ?array $extraMetadata = null,
        ?array $extraVariables = null,   // ADR-943 : variables a caller resolves itself (exit documents), merged after the subject's
        ?string $versionScope = null,    // ADR-943 : a NEW version of the same template for the same subject (corrected exit document)
        bool $vault = true,              // ADR-943 : false = not filed in the vault at generation (a draft the person must not see yet)
        // ADR-963 — why this document is produced : an obligation (contract, amendment, exit document, disciplinary
        // letter → system_mandatory / legally_due : counted, never blocked) or an on-demand generation (system_optional,
        // the default : counted AND blocked by the quota). Decided by the server-side caller, never by a request.
        \App\Core\Storage\StoragePurpose $storagePurpose = \App\Core\Storage\StoragePurpose::SystemOptional,
    ): GeneratedDocument {
        // Guard: module enabled
        if (! ModuleGate::isEnabledGlobally('workforce_documents')) {
            throw new \DomainException(__('workforce_errors.module_workforce_documents_is_not_enabled_for'));
        }

        // Guard: valid subject type
        if (! in_array($subjectType, DocumentTemplate::SUBJECT_TYPES, true)) {
            throw new \DomainException(__('workforce_errors.invalid_subject_type', ['p1' => $subjectType]));
        }

        // Resolve template (company override > platform)
        $template = DocumentTemplateResolver::resolve($companyId, $templateCode);

        // Guard: template subject_type matches
        if ($template->subject_type !== $subjectType) {
            throw new \DomainException(__('workforce_errors.template_is_for_subject_not', ['p1' => $templateCode, 'p2' => $template->subject_type, 'p3' => $subjectType]));
        }

        // Load subject with cross-company guard
        $subject = $this->loadSubject($subjectType, $subjectId, $companyId);
        $company = Company::findOrFail($companyId);

        // Resolve variables
        $variables = DocumentVariableResolver::resolve($subjectType, $subject, $company);
        if ($extraVariables) {
            $variables = array_merge($variables, $extraVariables);
        }

        // I13: Validate all template variables are resolved
        $usedVars = $template->extractUsedVariables();
        $missingVars = array_diff($usedVars, array_keys($variables));
        if (! empty($missingVars)) {
            throw new \DomainException(__('workforce_errors.missing_variables', ['p1' => implode(', ', $missingVars)]));
        }

        // Build idempotency key. ADR-771 : la garde précède la génération du PDF — régénérer un document
        // déjà émis renvoie l'original sans écrire un second fichier (il restait orphelin sur le disque).
        $idempotencyKey = "doc:{$template->id}:{$subjectType}:{$subjectId}:{$template->version}".($versionScope !== null ? ":{$versionScope}" : '');

        // Idempotency guard: return existing document if already generated
        $existing = GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        // Generate PDF
        $result = $this->pdfGenerator->generate($template, $variables, $companyId, $storagePurpose);

        // Build generation_snapshot
        $snapshot = array_merge($variables, [
            '_meta' => [
                'template_id' => $template->id,
                'template_code' => $template->code,
                'template_version' => $template->version,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'generated_at' => now()->toIso8601String(),
                'resolver_version' => DocumentVariableResolver::RESOLVER_VERSION,
            ],
        ]);

        // Atomicité : l'entrée coffre (MemberDocument) et le GeneratedDocument de suivi
        // sont créés ensemble. Le PDF est déjà écrit en amont (dans $result) — aucune
        // écriture Storage ici, seulement du DB → transaction sûre. Évite un MemberDocument
        // orphelin en cas d'échec, et le retry re-créerait un doublon (createMemberDocument
        // utilise create(), non idempotent) que ce wrap empêche.
        try {
        $doc = DB::transaction(function () use (
            $subjectType, $forceVault, $vault, $subject, $companyId, $result,
            $template, $subjectId, $actorId, $snapshot, $idempotencyKey, $extraMetadata
        ) {
            // Create MemberDocument in vault for employee/contract subjects (or forced)
            $memberDocumentId = null;
            if ($vault && (in_array($subjectType, self::VAULT_SUBJECTS, true) || $forceVault)) {
                $memberDocumentId = $this->createMemberDocument($subjectType, $subject, $companyId, $result);

                // If vault was forced but creation failed (e.g. no resolvable user_id), abort
                if ($forceVault && $memberDocumentId === null) {
                    throw new \DomainException(__('workforce_errors.cannot_create_vault_entry_for_no_resolvable', ['p1' => $subjectType, 'p2' => $subjectId]));
                }
            }

            // Create GeneratedDocument
            return GeneratedDocument::create([
                'company_id' => $companyId,
                'document_template_id' => $template->id,
                'template_version' => $template->version,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'generated_by' => $actorId,
                'generated_at' => now(),
                'file_path' => $result['file_path'],
                'file_size_bytes' => $result['file_size_bytes'],
                'generation_snapshot' => $snapshot,
                'idempotency_key' => $idempotencyKey,
                'member_document_id' => $memberDocumentId,
                // ADR-966.22 : what this version may contain, frozen (never declassified by a later template edit)
                'metadata' => array_merge($extraMetadata ?? [], ['provenance' => \App\Modules\Workforce\Documents\Provenance\TemplateProvenance::ofTemplate($template)]),
            ]);
        });
        } catch (\Throwable $e) {
            // ADR-963 : nothing records the PDF → it is not left counted on the disk (it was an orphan before)
            app(\App\Core\Storage\TenantStorage::class)->release(config('documents.generated_disk', 'local'), $result['file_path']);
            throw $e;
        }

        app(AuditLogger::class)->logCompany(
            companyId: $companyId,
            action: 'document.generated',
            targetType: 'generated_document',
            targetId: (string) $doc->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.documents',
                    'template_code' => $templateCode,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                ],
            ],
        );

        return $doc;
    }

    private function loadSubject(string $subjectType, int $subjectId, int $companyId): Model
    {
        $modelClass = match ($subjectType) {
            'employee' => \App\Core\Workforce\Employee::class,
            'contract' => \App\Core\Workforce\EmploymentContract::class,
            'contract_amendment' => \App\Core\Workforce\EmploymentContractAmendment::class,
            'leave_request' => \App\Core\Workforce\LeaveRequest::class,
            'payroll_run' => \App\Core\Workforce\PayrollRun::class,
            'payroll_line' => \App\Core\Workforce\PayrollLine::class,
        };

        $subject = $modelClass::withoutGlobalScopes()->where('id', $subjectId)->first();

        if (! $subject) {
            throw new \DomainException(__('workforce_errors.subject_not_found', ['p1' => $subjectType, 'p2' => $subjectId]));
        }

        // Cross-company guard (I10)
        if ($subject->company_id !== $companyId) {
            throw new \DomainException(__('workforce_errors.subject_does_not_belong_to_company', ['p1' => $subjectType, 'p2' => $subjectId, 'p3' => $companyId]));
        }

        return $subject;
    }

    private function createMemberDocument(string $subjectType, Model $subject, int $companyId, array $fileResult): ?int
    {
        // Resolve user_id from subject
        $userId = null;

        if ($subjectType === 'employee') {
            $userId = $subject->user_id;
        } elseif ($subjectType === 'contract' || $subjectType === 'contract_amendment') {
            $userId = $subject->employee?->user_id;
        } elseif ($subjectType === 'payroll_line') {
            $userId = $subject->employee?->user_id;
        }

        if (! $userId) {
            return null;
        }

        // Create a MemberDocument entry (generated doc in vault)
        // Using direct create since we don't need the full upload pipeline
        $memberDoc = MemberDocument::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'document_type_id' => null, // Generated docs don't have a DocumentType
            'file_path' => $fileResult['file_path'],
            'file_name' => basename($fileResult['file_path']),
            'file_size_bytes' => $fileResult['file_size_bytes'],
            'mime_type' => 'application/pdf',
        ]);

        return $memberDoc->id;
    }
}
