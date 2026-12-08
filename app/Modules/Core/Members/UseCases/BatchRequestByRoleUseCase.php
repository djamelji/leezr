<?php

namespace App\Modules\Core\Members\UseCases;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Documents\DocumentRequest;
use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;

/**
 * ADR-192: Batch-create document requests for all members of a role.
 *
 * Guards:
 * - DocumentTypeActivation must be enabled for the company
 * - Skips members with an active (requested/submitted) request for this doc type
 *
 * 1 batch = 1 audit entry (with count + role_id).
 */
class BatchRequestByRoleUseCase
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(int $companyId, ?array $companyRoleIds, string $documentTypeCode): array
    {
        $docType = DocumentType::where('code', $documentTypeCode)
            ->where('scope', DocumentType::SCOPE_COMPANY_USER)
            ->active()
            ->firstOrFail();

        $activation = DocumentTypeActivation::where('company_id', $companyId)
            ->where('document_type_id', $docType->id)
            ->where('enabled', true)
            ->first();

        if (! $activation) {
            abort(422, 'Document type is not activated for this company.');
        }

        // Get member user_ids — filtered by roles or all members
        $memberQuery = Membership::where('company_id', $companyId);

        if ($companyRoleIds !== null) {
            $memberQuery->whereIn('company_role_id', $companyRoleIds);
        }

        $memberUserIds = $memberQuery->pluck('user_id');

        // ADR-950.1 (A) — « Tous » also covers the active employees WITHOUT an account : the request is recorded in their
        // file (employee subject, no notification — nobody to notify) and is found again when they get an account
        // (PersonDocumentContinuity, ADR-770). An employee linked to an account is served once, through the account.
        $recorded = $companyRoleIds === null ? $this->recordForEmployeesWithoutAccount($companyId, $documentTypeCode) : ['recorded' => 0, 'skipped' => 0];

        if ($memberUserIds->isEmpty()) {
            return ['created' => 0, 'skipped' => $recorded['skipped'], 'recorded' => $recorded['recorded']];
        }

        // Find user_ids that already have an active request
        $existingActiveUserIds = DocumentRequest::where('company_id', $companyId)
            ->where('document_type_id', $docType->id)
            ->whereIn('user_id', $memberUserIds)
            ->whereIn('status', [DocumentRequest::STATUS_REQUESTED, DocumentRequest::STATUS_SUBMITTED])
            ->pluck('user_id')
            ->toArray();

        $eligibleUserIds = $memberUserIds->diff($existingActiveUserIds);
        $now = now();
        $created = 0;

        foreach ($eligibleUserIds as $userId) {
            // ADR-759 (M2): clé par SUJET (user) — cohérent avec le moteur de demandes.
            DocumentRequest::updateOrCreate(
                [
                    'company_id' => $companyId,
                    'document_subject_type' => \App\Core\Documents\DocumentSubject::TYPE_USER,
                    'document_subject_id' => $userId,
                    'document_type_id' => $docType->id,
                ],
                [
                    'user_id' => $userId,
                    'status' => DocumentRequest::STATUS_REQUESTED,
                    'requested_at' => $now,
                    'submitted_at' => null,
                    'reviewed_at' => null,
                    'reviewer_id' => null,
                    'review_note' => null,
                ],
            );
            $created++;
        }

        if ($created > 0) {
            $this->audit->logCompany(
                $companyId,
                AuditAction::DOCUMENT_BATCH_REQUESTED,
                'document_request',
                null,
                ['metadata' => [
                    'document_type_code' => $documentTypeCode,
                    'scope' => $companyRoleIds !== null ? 'role' : 'all',
                    'company_role_ids' => $companyRoleIds,
                    'created_count' => $created,
                    'skipped_count' => count($existingActiveUserIds),
                ]],
            );

            // ADR-389: Notify each eligible member
            $company = Company::find($companyId);
            $recipients = User::whereIn('id', $eligibleUserIds)->get();
            foreach ($recipients as $recipient) {
                NotificationDispatcher::send(
                    topicKey: 'documents.request_new',
                    recipients: [$recipient],
                    payload: [
                        'document_type' => $docType->label,
                        'document_code' => $documentTypeCode,
                        'link' => '/account-settings/documents',
                    ],
                    company: $company,
                    entityKey: "document_request:{$recipient->id}:{$documentTypeCode}",
                );
            }
        }

        return [
            'created' => $created,
            'skipped' => count($existingActiveUserIds) + $recorded['skipped'],
            'recorded' => $recorded['recorded'],
        ];
    }

    /** @return array{recorded: int, skipped: int} — skipped = a request already open in the file */
    private function recordForEmployeesWithoutAccount(int $companyId, string $documentTypeCode): array
    {
        $ids = \App\Core\Workforce\Employee::query()->where('company_id', $companyId)
            ->where('status', \App\Core\Workforce\Employee::STATUS_ACTIVE)->whereNull('user_id')->pluck('id');
        $single = app(RequestDocumentUseCase::class);
        $out = ['recorded' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            try {
                $single->execute($companyId, \App\Core\Documents\DocumentSubject::employee((int) $id), $documentTypeCode);
                $out['recorded']++;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                throw $e; // type not activated : the whole batch is refused, as for the members
            } catch (\Throwable) {
                $out['skipped']++; // already open for this person
            }
        }

        return $out;
    }
}
