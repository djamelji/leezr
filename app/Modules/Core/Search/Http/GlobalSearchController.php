<?php

namespace App\Modules\Core\Search\Http;

use App\Core\Home\HomeContext;
use App\Core\Search\GlobalSearch;
use App\Core\Search\SearchTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-935 — GET /api/company/search/entries (on every opening : rights re-read) and GET /api/company/search?q=
 * (authorised business rows). Company context and membership come from the route group ; each source checks its own
 * rights. Throttled per user.
 */
class GlobalSearchController
{
    public function entries(Request $request): JsonResponse
    {
        return response()->json(['entries' => GlobalSearch::entries(HomeContext::fromRequest($request))]);
    }

    public function search(Request $request): JsonResponse
    {
        $in = $request->validate(['q' => ['required', 'string', 'max:'.SearchTerm::MAX]]);

        return response()->json(['groups' => GlobalSearch::data(HomeContext::fromRequest($request), SearchTerm::from($in['q']))]);
    }
}
