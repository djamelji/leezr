<?php

namespace App\Modules\Workforce\Conventions\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Conventions\Registration\RegistrationPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ADR-918 — public signup reads : company lookup and configuration preview (no write, throttled). */
class RegistrationConventionController extends Controller
{
    private function base(Request $request): array
    {
        return $request->validate([
            'jobdomain_key' => ['required', 'string', Rule::exists('jobdomains', 'key')->where('is_active', true)->where('signup_available', true)],
            'market_key' => ['required', 'string', 'exists:markets,key'],
        ]);
    }

    public function lookup(Request $request, RegistrationPreview $preview): JsonResponse
    {
        $b = $this->base($request);
        $d = $request->validate(['siret' => ['nullable', 'string', 'regex:/^[0-9 ]{9,17}$/'], 'activity_code' => ['nullable', 'string', 'max:10']]);

        return response()->json($preview->lookup($b['jobdomain_key'], $b['market_key'], isset($d['siret']) ? preg_replace('/\D/', '', $d['siret']) : null, $d['activity_code'] ?? null));
    }

    public function preview(Request $request, RegistrationPreview $preview): JsonResponse
    {
        $b = $this->base($request);
        $d = $request->validate(['plan_key' => ['nullable', 'string', 'max:50'], 'convention_collective_id' => ['nullable', 'integer', 'exists:convention_collectives,id'],
            'convention_scope' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/']]);

        return response()->json($preview->preview($b['jobdomain_key'], $b['market_key'], $d['plan_key'] ?? 'starter', $d['convention_collective_id'] ?? null, $d['convention_scope'] ?? null));
    }
}
