<?php

namespace App\Modules\Workforce\Payroll\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Payroll\RegularizationPayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C3.1 (ADR-907) — corrections after validation in payroll preparation (see RegularizationPayrollService). */
class PayrollRegularizationController extends Controller
{
    public function __construct(private readonly RegularizationPayrollService $service) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => 'nullable|in:to_process,included,dismissed'])['status'] ?? null;

        return response()->json($this->service->list((int) $request->attributes->get('company_id'), $status));
    }

    public function forRun(Request $request, int $id): JsonResponse
    {
        return response()->json(['adjustments' => $this->service->forRun((int) $request->attributes->get('company_id'), $id)]);
    }

    public function include(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['payroll_run_id' => 'required|integer', 'note' => 'nullable|string|max:500']);
        $r = $this->service->include($request->user(), (int) $request->attributes->get('company_id'), $id, (int) $data['payroll_run_id'], $data['note'] ?? null);

        return response()->json(['id' => $r->id, 'status' => $r->status]);
    }

    public function dismiss(Request $request, int $id): JsonResponse
    {
        $note = $request->validate(['note' => 'required|string|min:3|max:500'])['note'];
        $r = $this->service->dismiss($request->user(), (int) $request->attributes->get('company_id'), $id, $note);

        return response()->json(['id' => $r->id, 'status' => $r->status]);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        $note = $request->validate(['note' => 'required|string|min:3|max:500'])['note'];
        $r = $this->service->reopen($request->user(), (int) $request->attributes->get('company_id'), $id, $note);

        return response()->json(['id' => $r->id, 'status' => $r->status]);
    }
}
