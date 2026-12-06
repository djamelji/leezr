<?php

namespace App\Modules\Core\Documents\Search;

use App\Core\Documents\Search\DocumentSearch;
use App\Core\Documents\Search\DocumentSearchQuery;
use App\Core\Home\HomeContext;
use App\Core\Search\GlobalSearchSource;
use App\Core\Search\SearchTerm;

/**
 * ADR-935 — documents through the transversal document search (ADR-778) : same entry rule as
 * GET /company/documents/search, every row already authorised by ITS source (DocumentAccessPolicy per subject/type).
 */
class DocumentsGlobalSearchSource implements GlobalSearchSource
{
    public function key(): string
    {
        return 'documents';
    }

    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array
    {
        if (! $viewer->can('documents.view') && ! $viewer->can('workforce_documents.view')) {
            return [];
        }
        $found = DocumentSearch::run($viewer, new DocumentSearchQuery(term: $term->raw), 1, $limit);

        return array_map(fn (array $d) => [
            'id' => (string) $d['key'],
            'title' => (string) $d['name'],
            'subtitle' => trim(($d['person']['name'] ?? '').(($d['type_label'] ?? null) && ($d['type_label'] !== $d['name']) ? ' · '.$d['type_label'] : ''), ' ·') ?: null,
            'icon' => 'tabler-file-text',
            'to' => $d['open'],
        ], array_values(array_filter($found['data'], fn ($d) => ! empty($d['open']))));
    }
}
