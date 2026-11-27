<?php

namespace App\Modules\Workforce\Conventions\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Conventions\CompanyConventionChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-916 — the company's convention changes and its decisions (accept / decline). */
class ConventionChangesController extends Controller
{
    public function index(Request $request, CompanyConventionChanges $changes): JsonResponse
    {
        return response()->json(['items' => $changes->list($request->attributes->get('company'))]);
    }

    public function decide(Request $request, int $impact, CompanyConventionChanges $changes): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:accept,decline']]);

        return response()->json($changes->decide($request->attributes->get('company'), $impact, $data['decision'], $request->user()?->id));
    }
}
