<?php

namespace App\Modules\Core\Members\Http;

use App\Company\RBAC\MemberAccessAdjustments;
use App\Company\RBAC\MembershipPermissionAdjustment;
use App\Core\Models\Membership;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** MF-5 — a member's effective access (with provenance) and individual exceptions : grant, restrict, back to the role. */
class MemberPermissionAdjustmentController extends Controller
{
    public function __construct(private MemberAccessAdjustments $access) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');

        return response()->json($this->access->sheet($company, Membership::where('company_id', $company->id)->findOrFail($id), $request->user()));
    }

    public function adjust(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $data = $request->validate([
            'permission' => ['required', 'string', 'max:100'],
            'effect' => ['required', Rule::in(MembershipPermissionAdjustment::EFFECTS)],
            'until' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'confirm_company_wide' => ['sometimes', 'boolean'],
        ]);
        $m = Membership::where('company_id', $company->id)->findOrFail($id);

        return response()->json($this->access->adjust($company, $m, $request->user(), $data['permission'], $data['effect'], $data['until'] ?? null, $data['reason'] ?? null, (bool) ($data['confirm_company_wide'] ?? false)));
    }

    public function reset(Request $request, int $id, int $adjustmentId): JsonResponse
    {
        $company = $request->attributes->get('company');
        $m = Membership::where('company_id', $company->id)->findOrFail($id);

        return response()->json($this->access->revoke($company, $m, $request->user(), $adjustmentId));
    }
}
