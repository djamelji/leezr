<?php

namespace App\Modules\Workforce\Requests;

use App\Core\Decisions\DecisionInboxBuilder;
use App\Core\Home\HomeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-869 → ADR-912 (U1) — GET /api/workforce/requests : the « À décider » inbox. Kept as the historical address of the
 * page ; the content is THE single read-model (DecisionInboxBuilder) also behind the menu badge and the home.
 */
class RequestsInboxController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        foreach (['workforce_requests', 'time_policies'] as $feature) { // ADR-889
            if (! \App\Core\System\SchemaGate::ready($feature)) {
                return \App\Core\System\SchemaGate::pendingResponse($feature);
            }
        }

        return response()->json(DecisionInboxBuilder::build(HomeContext::fromRequest($request)));
    }
}
