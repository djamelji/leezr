<?php

namespace App\Modules\Workforce\Cockpit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-874 — GET /api/workforce/cockpit : the live HR cockpit of the reader's perimeter. */
class HrCockpitController
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(HrCockpitReadModel::build($request));
    }
}
