<?php

namespace App\Modules\Workforce\Leave\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Leave\LeaveAccrualRegularisationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-965.3 — HR regularisation of the leave-accrual months missed while the module was off (workforce.leave_manage). */
class LeaveAccrualRegularisationController extends Controller
{
    public function __construct(private LeaveAccrualRegularisationService $service) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['months' => $this->service->list((int) $request->attributes->get('company')->id)]);
    }

    public function preview(Request $request, string $period): JsonResponse
    {
        try {
            return response()->json($this->service->preview((int) $request->attributes->get('company')->id, $period));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function decide(Request $request, string $period): JsonResponse
    {
        $d = $request->validate(['decision' => 'required|in:credit,acknowledge', 'reason' => 'required|string|min:5|max:500']);
        try {
            return response()->json($this->service->decide((int) $request->attributes->get('company')->id, $period, $d['decision'], $d['reason'], (int) $request->user()->id));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
