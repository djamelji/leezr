<?php

namespace App\Modules\Platform\Alerts\Http;

use App\Core\Alerts\PlatformAlert;
use App\Modules\Workforce\Departures\OwnerHandover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-940.1 — GET / POST /platform/api/alerts/{alert}/owner-handover : eligible members, then the audited resolution. */
class OwnerHandoverController
{
    public function candidates(PlatformAlert $alert): JsonResponse
    {
        abort_unless($alert->type === OwnerHandover::TYPE, 404);
        $alert->load('company:id,name');

        return response()->json(['alert' => $alert, 'candidates' => OwnerHandover::candidates($alert)]);
    }

    public function resolve(PlatformAlert $alert, Request $request): JsonResponse
    {
        abort_unless($alert->type === OwnerHandover::TYPE, 404);
        $d = $request->validate(['successor_user_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:1000'], 'confirm_company_name' => ['required', 'string']]);
        $alert->loadMissing('company:id,name');
        if (mb_strtolower(trim($d['confirm_company_name'])) !== mb_strtolower(trim((string) $alert->company?->name))) {
            return response()->json(['message' => 'Type the company name to confirm.', 'errors' => ['confirm_company_name' => ['Type the company name to confirm.']]], 422);
        }

        return response()->json(['alert' => OwnerHandover::resolve($alert, (int) $d['successor_user_id'], $d['reason'], $request->user())]);
    }
}
