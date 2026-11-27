<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Core\Workforce\TimesheetPeriod;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\UseCases\ApproveTimesheetUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-912 (U4) — POST /api/workforce/timesheets/approve-batch : approve the READY sheets in one gesture.
 *
 * Not a second approval engine : each sheet goes through ApproveTimesheetUseCase (its own transaction, row lock,
 * rules, notification and audit), one after the other. Each sheet is checked on its own — perimeter (the same rule
 * as the single approval), never one's own sheet — and a refusal is returned PER sheet with its reason. The batch
 * never writes an approval note : a sheet with error-level anomalies, a presence day to qualify or stale hours stays
 * to be decided one by one. `dry_run` = the same checks, nothing approved (the preview shown before confirming).
 */
class TimesheetBatchController extends Controller
{
    private const MAX = 500;

    public function __invoke(Request $request, ApproveTimesheetUseCase $approve): JsonResponse
    {
        $v = $request->validate([
            'ids' => 'nullable|array|max:'.self::MAX,
            'ids.*' => 'integer',
            'period_start' => 'nullable|date',
            'period_end' => 'nullable|date',
            'dry_run' => 'nullable|boolean',
        ]);
        $companyId = (int) $request->attributes->get('company_id');
        $self = WorkforceAccess::requesterEmployee($request)?->id;

        $periods = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('status', TimesheetPeriod::STATUS_SUBMITTED)
            ->when(! empty($v['ids']), fn ($q) => $q->whereIn('id', $v['ids']))
            ->when(! empty($v['period_start']), fn ($q) => $q->whereDate('period_start', '>=', $v['period_start']))
            ->when(! empty($v['period_end']), fn ($q) => $q->whereDate('period_end', '<=', $v['period_end']))
            ->with('employee:id,first_name,last_name')->orderBy('period_start')->orderBy('id')->limit(self::MAX)->get();

        $ready = [];
        $refused = [];
        // an asked id that is not a submitted sheet of this company is refused by name, never silently dropped
        foreach (array_diff(array_map('intval', $v['ids'] ?? []), $periods->pluck('id')->all()) as $missing) {
            $refused[] = ['id' => $missing, 'employee' => null, 'code' => 'not_submitted', 'message' => __('workforce_errors.batch_not_submitted')];
        }

        foreach ($periods as $p) {
            $row = ['id' => $p->id, 'employee' => ['id' => $p->employee_id, 'name' => trim(($p->employee?->first_name ?? '').' '.($p->employee?->last_name ?? ''))],
                'period_start' => $p->period_start?->toDateString(), 'period_end' => $p->period_end?->toDateString()];
            if ((int) $p->employee_id === (int) $self) {
                $refused[] = $row + ['code' => 'own', 'message' => __('workforce_errors.batch_own_timesheet')];

                continue;
            }
            if (! WorkforceAccess::canApproveTimesheet($request, (int) $p->employee_id)) {
                // out of perimeter : nothing about the sheet beyond its id (the name is not revealed)
                $refused[] = ['id' => $p->id, 'employee' => null, 'code' => 'out_of_scope', 'message' => __('workforce_errors.batch_out_of_scope')];

                continue;
            }
            if (! empty($v['dry_run'])) {
                ($why = $approve->refusal($p)) ? $refused[] = $row + $why : $ready[] = $row;

                continue;
            }
            try {
                $approve->execute(period: $p, approvedBy: $request->user()->id, approvalNote: null);
                $ready[] = $row;
            } catch (\DomainException $e) {
                $refused[] = $row + ApproveTimesheetUseCase::describe($e);
            }
        }

        return response()->json([
            'dry_run' => (bool) ($v['dry_run'] ?? false),
            ($v['dry_run'] ?? false) ? 'ready' : 'approved' => $ready,
            'refused' => $refused,
        ]);
    }
}
