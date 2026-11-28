<?php

namespace App\Modules\Workforce\Leave\Http;

use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Leave\PaidLeaveSetupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** ADR-926 — the paid-leave counting basis of a leave type : preview, then explicit adoption (workforce.leave_manage). */
class PaidLeaveSetupController extends Controller
{
    public function __construct(private readonly PaidLeaveSetupService $setup) {}

    public function preview(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['basis' => 'required|in:ouvrables,ouvres', 'entitlement' => 'required|in:inherited,own']);

        return response()->json($this->setup->preview($request->attributes->get('company'), $this->type($request, $id), $d['basis'], $d['entitlement']));
    }

    public function adopt(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['basis' => 'required|in:ouvrables,ouvres', 'entitlement' => 'required|in:inherited,own', 'confirm_conversion' => 'boolean']);
        try {
            return response()->json($this->setup->adopt($request->attributes->get('company'), $this->type($request, $id), $d['basis'], $d['entitlement'],
                (bool) ($d['confirm_conversion'] ?? false), (int) $request->user()->id));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function type(Request $request, int $id): LeaveType
    {
        return LeaveType::withoutGlobalScopes()->where('company_id', $request->attributes->get('company')->id)->findOrFail($id);
    }
}
