<?php

namespace App\Modules\Platform\Companies\ReadModels;

use App\Core\Companies\CompanyHealthScoreCalculator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * One page of the Platform companies list (P-010).
 *  ADR-962.37 — the list asks for its page size and its sort (were ignored : the client showed 20 rows under « 10 »,
 *  never reloaded on page change, never sorted). Bounded size ; sort keys whitelisted (no raw column).
 *  ADR-962.38 — health is computed per company : the health filter applies to the WHOLE filtered set, then paginates
 *  (was : filtered inside one page → an empty first page while matches sat on the next one, and a false total).
 */
final class CompanyListPage
{
    public const SORTABLE = ['name', 'status', 'memberships_count', 'last_activity_at', 'open_tickets_count', 'created_at'];

    public const HEALTH = ['healthy', 'attention', 'at-risk'];

    public static function paginate(Builder $query, Request $request, CompanyHealthScoreCalculator $calculator): Paginator
    {
        if (in_array($request->query('sort'), self::SORTABLE, true)) {
            $query->reorder($request->query('sort'), $request->query('order') === 'desc' ? 'desc' : 'asc');
        }
        $perPage = max(10, min(100, (int) $request->query('per_page', 20)));

        $health = $request->query('health');
        if (! in_array($health, self::HEALTH, true)) {
            return $query->paginate($perPage);
        }

        $matching = $query->get()
            ->filter(fn ($c) => CompanyHealthScoreCalculator::label($calculator->calculate($c)) === $health)
            ->values();
        $page = max(1, (int) $request->query('page', 1));

        return new LengthAwarePaginator($matching->forPage($page, $perPage)->values(), $matching->count(), $perPage, $page);
    }
}
