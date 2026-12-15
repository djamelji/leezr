<?php

namespace App\Modules\Platform\Jobdomains\Http;

use App\Core\Jobdomains\Jobdomain;
use App\Modules\Platform\Jobdomains\JobdomainStudioProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** MF-4 — the trade studio's progress, read by the catalogue card and the studio overview (read only) */
class JobdomainStudioController
{
    public function progress(Request $request, int $id, JobdomainStudioProgress $progress): JsonResponse
    {
        $market = (string) ($request->validate(['market_key' => ['nullable', 'string', 'exists:markets,key']])['market_key'] ?? 'FR');

        return response()->json($progress->for(Jobdomain::findOrFail($id), $market));
    }
}
