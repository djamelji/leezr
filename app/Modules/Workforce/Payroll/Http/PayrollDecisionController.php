<?php

namespace App\Modules\Workforce\Payroll\Http;

use App\Core\Audit\CompanyAuditLog;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\UseCases\ReopenPayrollUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C6 (ADR-909) — controlled reopening of a validated pre-payroll and the decision history of a run. */
class PayrollDecisionController
{
    public function reopen(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['reason' => 'required|string|min:5|max:1000']);
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        try {
            app(ReopenPayrollUseCase::class)->execute($run, (int) $request->user()->id, $d['reason']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['reason' => [$e->getMessage()]]], 422);
        }

        return response()->json(['status' => $run->fresh()->status]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        $rows = CompanyAuditLog::withoutGlobalScopes()->where('company_id', $run->company_id)->where('target_type', 'payroll_run')->where('target_id', (string) $run->id)
            ->orderBy('id')->get(['action', 'actor_id', 'metadata', 'created_at']);

        return response()->json(['history' => $rows->map(fn ($r) => ['action' => $r->action, 'actor_id' => $r->actor_id, 'at' => $r->created_at?->toIso8601String(),
            'reason' => $r->metadata['reason'] ?? null, 'note' => ($r->metadata['has_validation_note'] ?? false) ? $run->validation_note : null])->values()]);
    }
}
