<?php

namespace App\Core\Search;

use App\Core\Home\HomeContext;

/**
 * ADR-935 — a module's contribution to the Company global search : business rows the VIEWER may open.
 *
 * Contract (same rule as ADR-778 document sources) : the source applies ITS module's access rules — the
 * permission of the list endpoint it mirrors, the person / assignment perimeter, confidentiality — before a
 * row leaves it. A refused row is dropped entirely : never a title, a count or a redacted line.
 * Rows link to the screen that shows them (a route location the target page itself re-authorises).
 */
interface GlobalSearchSource
{
    /** Stable key, also the result group (people, documents, contracts…) ; label = i18n `globalSearch.group.<key>`. */
    public function key(): string;

    /**
     * @return list<array{id: string, title: string, subtitle: ?string, icon: string, to: array}>
     */
    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array;
}
