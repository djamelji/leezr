<?php

namespace App\Core\Storage;

use App\Core\Documents\DocumentRequest;

/**
 * ADR-963 — the purpose of a person-file deposit, decided on the SERVER from facts : an open request of the employer
 * for that subject and type makes it « requested » (counted, never blocked — the employer asked for it) ; a server
 * path delivering a document the employer must hand over passes legally_due ; anything else is a voluntary deposit.
 */
final class DepositPurpose
{
    public const OPEN = [DocumentRequest::STATUS_REQUESTED, DocumentRequest::STATUS_REJECTED, DocumentRequest::STATUS_TO_REPLACE];

    public static function forSubject(int $companyId, ?string $subjectType, ?int $subjectId, ?int $userId, int $documentTypeId, bool $legallyDue = false): StoragePurpose
    {
        if ($legallyDue) {
            return StoragePurpose::LegallyDue;
        }
        $open = DocumentRequest::query()->where('company_id', $companyId)->where('document_type_id', $documentTypeId)
            ->whereIn('status', self::OPEN)
            ->where(function ($q) use ($subjectType, $subjectId, $userId) {
                if ($subjectType && $subjectId) {
                    $q->orWhere(fn ($s) => $s->where('document_subject_type', $subjectType)->where('document_subject_id', $subjectId));
                }
                if ($userId) {
                    $q->orWhere('user_id', $userId);
                }
            })->exists();

        return $open ? StoragePurpose::Requested : StoragePurpose::Optional;
    }
}
