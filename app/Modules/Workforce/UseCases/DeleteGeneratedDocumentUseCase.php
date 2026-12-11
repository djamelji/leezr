<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\GeneratedDocument;
use Illuminate\Support\Facades\Storage;

class DeleteGeneratedDocumentUseCase
{
    public function execute(GeneratedDocument $doc, int $actorId): void
    {
        // I2: Signed documents cannot be deleted (boot() also enforces this)
        if ($doc->isSigned()) {
            throw new \DomainException(__('workforce_errors.cannot_delete_a_signed_document'));
        }

        $docId = $doc->id;
        $filePath = $doc->file_path;
        $templateCode = $doc->template?->code ?? 'unknown';

        $doc->delete();

        // ADR-963 : the file is deleted (and uncounted) only when no other row still uses it — the vault copy of this
        // document (member_documents) points to the SAME file : deleting it first left that vault entry without a file
        if ($filePath) {
            app(\App\Core\Storage\TenantStorage::class)->release(config('documents.generated_disk', 'local'), $filePath);
        }

        app(AuditLogger::class)->logCompany(
            companyId: $doc->company_id,
            action: 'document.deleted',
            targetType: 'generated_document',
            targetId: (string) $docId,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.documents',
                    'description' => "Generated document #{$docId} deleted (template: {$templateCode})",
                ],
            ],
        );
    }
}
