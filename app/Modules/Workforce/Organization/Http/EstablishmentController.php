<?php

namespace App\Modules\Workforce\Organization\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Organization\EstablishmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C1 (ADR-907, D07 / D51–D54) — establishments of THE company (see EstablishmentService). */
class EstablishmentController extends Controller
{
    public function __construct(private readonly EstablishmentService $establishments) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->establishments->overview((int) $request->attributes->get('company_id')));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->establishments->create((int) $request->attributes->get('company_id'), $this->validated($request)), 201);
    }

    /** ADR-954.6 — « my people work at the head office » : the first establishment from the head office */
    public function fromHeadOffice(Request $request): JsonResponse
    {
        return response()->json($this->establishments->fromHeadOffice((int) $request->attributes->get('company_id')), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return response()->json($this->establishments->update((int) $request->attributes->get('company_id'), $id, $this->validated($request)));
    }

    /** Archive (never delete : places may refer to it) ; restore with `archived=false`. */
    public function archive(Request $request, int $id): JsonResponse
    {
        return response()->json(['establishment' => $this->establishments->archive((int) $request->attributes->get('company_id'), $id, $request->boolean('archived', true))]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:160',
            'legal_identifier' => 'nullable|string|max:40',
            'subdivision_key' => 'nullable|string|max:40',
            'timezone' => 'nullable|string|timezone:all',
            'address' => 'nullable|string|max:255',
            'is_primary' => 'nullable|boolean',
            // C2.1 — a convention of its own only with the establishment's real activity and a justification
            'convention_collective_id' => 'nullable|integer|exists:convention_collectives,id',
            'activity_label' => 'nullable|required_with:convention_collective_id|string|min:3|max:190',
            'convention_justification' => 'nullable|required_with:convention_collective_id|string|min:5|max:500',
            'convention_scope' => 'nullable|string|max:60|regex:/^[a-z0-9_]+$/', // ADR-918 : sub-sector within the establishment's convention
        ]);
    }
}
