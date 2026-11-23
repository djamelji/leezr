<?php

namespace App\Modules\Workforce\Cockpit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-874 — GET /api/workforce/cockpit : the live HR cockpit of the reader's perimeter. */
class HrCockpitController
{
    public function __invoke(Request $request): JsonResponse
    {
        // ADR-889 — explicit 503 « mise à niveau en attente » while its tables are not migrated (never a SQL 500)
        foreach (['live', 'amendments', 'workforce_requests', 'time_policies'] as $feature) {
            if (! \App\Core\System\SchemaGate::ready($feature)) {
                return \App\Core\System\SchemaGate::pendingResponse($feature);
            }
        }

        return response()->json(HrCockpitReadModel::build($request));
    }
}
