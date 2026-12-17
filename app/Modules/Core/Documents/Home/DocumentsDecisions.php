<?php

namespace App\Modules\Core\Documents\Home;

use App\Core\Decisions\DecisionProvider;
use App\Core\Documents\DocumentRequest;
use App\Core\Home\HomeContext;

/**
 * ADR-881 → ADR-912 (U1) — documents submitted and waiting for review (documents.manage) : ONE grouped row opening the
 * review queue (the review is the documents module's own flow), counted as the number of documents (`weight`).
 * Same source as the « À vérifier » of the Documents space (submitted requests) — the home no longer counts a second
 * figure from the compliance summary.
 */
class DocumentsDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->request->user()->hasCompanyPermission($ctx->company, 'documents.manage');
    }

    public function decisions(HomeContext $ctx): array
    {
        if (! $this->appliesTo($ctx)) {
            return [];
        }
        $docs = DocumentRequest::withoutGlobalScopes()->where('company_id', $ctx->company->id)->whereIn('status', [DocumentRequest::STATUS_SUBMITTED, DocumentRequest::STATUS_IN_REVIEW]); // same as the Documents « À vérifier » tab
        $n = (clone $docs)->count();
        if ($n === 0) {
            return [];
        }
        $oldest = (clone $docs)->min('updated_at');

        return [['type' => 'document', 'id' => 0, 'employee' => null, 'summary' => ['count' => $n], 'weight' => $n,
            'since' => $oldest ? \Carbon\Carbon::parse($oldest)->toIso8601String() : null, 'link' => '/company/documents/todo']];
    }
}
