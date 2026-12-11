<?php

namespace App\Modules\Core\Documents\Http;

use App\Core\Documents\DocumentRequest;
use App\Core\Documents\DocumentType;
use App\Core\Documents\MemberDocument;
use App\Core\Documents\RetryDocumentAiService;
use App\Core\Fields\EmployeeFieldStore;
use App\Core\Fields\PersonFieldWriter;
use App\Core\Realtime\PublishesRealtimeEvents;
use App\Modules\Core\Documents\Support\PersonDocumentSubject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-962.22 (C-024 P6-B, gap G-1/G-2) — the person file addresses documents by personRef ; delete, retry the analysis
 * and apply its suggestions existed only on the old member address (`/company/members/{id}/documents/...`), so the
 * buttons shown in the file answered 404. Same rules as the member endpoints, for an account OR an employee without one.
 */
class PersonDocumentActionController extends Controller
{
    use PublishesRealtimeEvents;

    public function destroy(Request $request, string $personRef, string $documentCode): JsonResponse
    {
        $company = $request->attributes->get('company');
        [$subject] = PersonDocumentSubject::resolve($company, $personRef);
        $type = DocumentType::where('code', $documentCode)->firstOrFail();
        $document = $this->find($company, $subject, $type);

        // ADR-810.1 : the vault row and the request state change TOGETHER ; the file is erased after the commit.
        $filePath = $document->file_path;
        $document->getConnection()->transaction(function () use ($company, $subject, $type, $document) {
            $document->delete();
            DocumentRequest::where('company_id', $company->id)
                ->where('document_subject_type', $subject->type)
                ->where('document_subject_id', $subject->id)
                ->where('document_type_id', $type->id)
                ->whereIn('status', [DocumentRequest::STATUS_SUBMITTED, DocumentRequest::STATUS_IN_REVIEW, DocumentRequest::STATUS_APPROVED, DocumentRequest::STATUS_REJECTED])
                ->first()
                ?->update(['status' => DocumentRequest::STATUS_REQUESTED, 'reviewer_id' => null, 'review_note' => null, 'reviewed_at' => null, 'submitted_at' => null]);
        });
        if ($filePath) {
            // ADR-963 — deleted and uncounted only when no other row (a generated document, a version) still uses it
            app(\App\Core\Storage\TenantStorage::class)->release('local', $filePath);
        }

        $this->publishDomainEvent('document.updated', $company->id, ['type' => 'deleted', 'entity' => 'MemberDocument', 'document_type' => $documentCode]);

        return response()->json(['message' => 'Document deleted.']);
    }

    public function retryAi(Request $request, string $personRef, string $documentCode): JsonResponse
    {
        $company = $request->attributes->get('company');
        [$subject] = PersonDocumentSubject::resolve($company, $personRef);
        $document = $this->find($company, $subject, DocumentType::where('code', $documentCode)->firstOrFail());
        abort_if($document->file_path === null, 404);

        RetryDocumentAiService::retry($document);
        $this->publishDomainEvent('document.updated', $company->id, ['id' => $document->id, 'type' => 'ai.retried', 'entity' => 'MemberDocument', 'document_type' => $documentCode, 'ai_status' => 'pending']);

        return response()->json(['message' => __('documents.retryAiSuccess'), 'ai_status' => 'pending']);
    }

    public function applySuggestions(Request $request, string $personRef, string $documentCode): JsonResponse
    {
        $request->validate(['fields' => ['required', 'array', 'min:1'], 'fields.*' => ['required', 'string']]);
        $company = $request->attributes->get('company');
        [$subject, $user, $employee] = PersonDocumentSubject::resolve($company, $personRef);
        $document = $this->find($company, $subject, DocumentType::where('code', $documentCode)->firstOrFail());

        $byField = collect($document->ai_suggestions ?? [])->keyBy('field');
        if ($byField->isEmpty()) {
            return response()->json(['message' => 'No AI suggestions available.'], 422);
        }
        $fields = [];
        foreach ($request->input('fields') as $code) {
            if ($s = $byField->get($code)) {
                $fields[$s['field']] = $s['value'];
            }
        }
        if ($fields === []) {
            return response()->json(['message' => 'No matching suggestions found.'], 422);
        }

        // ADR-795.1 : the same canonical writer as the screens (ownership, sensitive fields, established contract, history).
        $written = (new PersonFieldWriter(new EmployeeFieldStore($company)))->write(
            $user ? null : $employee, $user, $fields, $request->user(), PersonFieldWriter::CONTEXT_SUGGESTION,
        );
        $applied = collect($fields)->except([...$written['ignored'], ...$written['unknown']])->map(fn ($v, $f) => ['field' => $f, 'value' => $v])->values();

        return response()->json(['message' => 'Suggestions applied.', 'applied' => $applied]);
    }

    private function find($company, $subject, DocumentType $type): MemberDocument
    {
        return MemberDocument::where('company_id', $company->id)
            ->where('document_subject_type', $subject->type)
            ->where('document_subject_id', $subject->id)
            ->where('document_type_id', $type->id)
            ->firstOrFail();
    }
}
