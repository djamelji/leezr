<?php

namespace App\Modules\Core\Dashboard\Http;

use App\Core\Decisions\DecisionInboxBuilder;
use App\Core\Home\HomeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-912 (U1) — GET /api/decisions : « À décider », the decisions of the active modules this viewer may take, in their
 * perimeter. The ONE source of the menu badge, the home block and the inbox page (same filters → same number).
 */
class DecisionInboxController
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(DecisionInboxBuilder::build(HomeContext::fromRequest($request)));
    }
}
