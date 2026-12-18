<?php

namespace App\Modules\Workforce\Payroll\Http;

use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Payroll\PayrollExclusionPolicy;
use App\Modules\Workforce\Payroll\PayrollPartialExport;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\Payroll\PayrollPreparationService;
use App\Modules\Workforce\Payroll\PayrollStaleness;
use App\Modules\Workforce\Payroll\PayrollTimeSource;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-910 R0 — who the period covers, named exclusions, and the two bulk actions that complete a period. */
class PayrollPopulationController
{
    public function __construct(private readonly PayrollPreparationService $prep) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $run = $this->run($request, $id);

        return response()->json($this->currentPopulation($request, $run) + [
            'history' => array_slice((array) (($run->metadata ?? [])['exclusion_history'] ?? []), -50),
            'partial_exports' => collect(($run->metadata ?? [])['partial_exports'] ?? [])->map(fn ($x) => array_diff_key($x, ['lines' => 1]) + ['employee_ids' => array_column($x['lines'] ?? [], 'employee_id')])->values()]);
    }

    private function currentPopulation(Request $request, PayrollRun $run): array
    {
        $summary = PayrollPopulation::summary($run);
        $summary['reasons'] = PayrollExclusionPolicy::reasons();
        $summary['verified_reasons'] = PayrollExclusionPolicy::VERIFIED;
        $summary['hours_decisions'] = PayrollPreparationService::HOURS_DECISIONS;
        $summary['staleness'] = PayrollStaleness::of($run);
        foreach ($summary['people'] as $index => $person) {
            foreach ($person['reasons'] as $position => $reason) {
                unset($summary['people'][$index]['reasons'][$position]['pending']);
            }
        }
        if (! in_array($run->status, [PayrollRun::STATUS_COMPUTED, PayrollRun::STATUS_DRAFT], true)) {
            return $summary;
        }

        $missing = collect($summary['people'])->where('state', 'missing')->pluck('employee_id');
        $sheets = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $run->company_id)
            ->whereIn('employee_id', $missing)
            ->whereDate('period_start', '<=', $run->period_end->toDateString())
            ->whereDate('period_end', '>=', $run->period_start->toDateString())
            ->orderBy('period_start')->get(['id', 'employee_id', 'status', 'period_start', 'period_end', 'total_worked_minutes', 'anomaly_count'])->groupBy('employee_id');
        $scope = WorkforceAccess::scopeIdsOrNull($request, 'time');
        $readSheets = WorkforceAccess::can($request, 'workforce.timesheet_view');
        $readCounting = WorkforceAccess::can($request, 'workforce.view');
        $summary['can_generate_missing'] = false;
        $summary['can_lock_approved'] = false;
        $employees = Employee::withoutGlobalScopes()->where('company_id', $run->company_id)
            ->whereIn('id', $missing)->get(['id', 'hire_date', 'termination_date'])->keyBy('id');
        $exclusions = PayrollPopulation::exclusions($run);
        foreach ($summary['people'] as $index => $person) {
            $employeeId = $person['employee_id'];
            $visible = $scope === null || in_array($employeeId, $scope, true);
            $summary['people'][$index]['can_review_counting'] = $visible && $readCounting;
            if ($person['state'] === 'pending_exclusion') {
                $summary['people'][$index]['needs_other_approver'] = (int) $person['exclusion']['by'] === (int) $request->user()->id;
            }
            $own = $sheets->get($employeeId, collect());
            if ($visible && ! isset($exclusions[$employeeId]) && $employees->has($employeeId)) {
                [$from, $to] = PayrollTimeSource::employmentWindow(
                    $employees[$employeeId], $run->period_start->toDateString(), $run->period_end->toDateString());
                if ($from === null) {
                    continue;
                }
                $own = $own->filter(fn ($s) => $s->period_start->toDateString() <= $to && $s->period_end->toDateString() >= $from);
                $cursor = $from;
                foreach ($own as $sheet) {
                    if ($sheet->period_start->toDateString() > $cursor) {
                        break;
                    }
                    $cursor = max($cursor, $sheet->period_end->copy()->addDay()->toDateString());
                }
                $summary['can_generate_missing'] = $summary['can_generate_missing'] || $cursor <= $to;
                $summary['can_lock_approved'] = $summary['can_lock_approved'] || $own->contains('status', TimesheetPeriod::STATUS_APPROVED);
            }
            foreach ($own->where('status', '!=', TimesheetPeriod::STATUS_LOCKED) as $sheet) {
                $summary['people'][$index]['pending_sheets'][] = $visible && $readSheets
                    ? ['id' => $sheet->id, 'status' => $sheet->status, 'from' => $sheet->period_start->toDateString(), 'to' => $sheet->period_end->toDateString(),
                        'worked_minutes' => (int) $sheet->total_worked_minutes, 'anomalies' => (int) $sheet->anomaly_count,
                        'can_approve' => $sheet->status === TimesheetPeriod::STATUS_SUBMITTED && WorkforceAccess::canApproveTimesheet($request, $employeeId)]
                    : ['status' => $sheet->status];
            }
        }

        return $summary;
    }

    public function exclude(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['employee_id' => 'required|integer', 'reason' => 'required|string|in:'.implode(',', PayrollExclusionPolicy::reasons()),
            'note' => 'required|string|min:5|max:500', 'reference' => 'nullable|string|max:190']);

        return $this->run2(fn () => $this->prep->exclude($this->run($request, $id), $request->user(), (int) $d['employee_id'], $d['reason'], $d['note'], $d['reference'] ?? null), $request, $id);
    }

    public function approve(Request $request, int $id, int $employeeId): JsonResponse
    {
        return $this->run2(fn () => $this->prep->approveExclusion($this->run($request, $id), $request->user(), $employeeId), $request, $id);
    }

    public function decideHours(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['employee_id' => 'required|integer', 'minutes' => 'required|integer|min:1', 'decision' => 'required|string|in:'.implode(',', PayrollPreparationService::HOURS_DECISIONS), 'note' => 'required|string|min:5|max:500']);

        return $this->run2(fn () => $this->prep->decideHours($this->run($request, $id), $request->user(), (int) $d['employee_id'], $d['decision'], $d['note'], (int) $d['minutes']), $request, $id);
    }

    public function partialExport(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['employee_ids' => 'required|array|min:1', 'employee_ids.*' => 'integer']);

        return $this->run2(fn () => ['partial_export' => app(PayrollPartialExport::class)->execute($this->run($request, $id), $request->user(), $d['employee_ids'])], $request, $id);
    }

    public function unexclude(Request $request, int $id, int $employeeId): JsonResponse
    {
        return $this->run2(fn () => $this->prep->unexclude($this->run($request, $id), $request->user(), $employeeId), $request, $id);
    }

    public function generate(Request $request, int $id): JsonResponse
    {
        $scope = WorkforceAccess::scopeIdsOrNull($request, 'time');
        abort_if($scope === [], 403);

        return $this->run2(fn () => ['message' => __('payroll_population.generated', ['count' => $this->prep->generateMissing($this->run($request, $id), $request->user(), $scope)])], $request, $id);
    }

    public function lock(Request $request, int $id): JsonResponse
    {
        abort_unless(WorkforceAccess::can($request, 'workforce.time_approve'), 403);

        $scope = WorkforceAccess::scopeIdsOrNull($request, 'time');
        abort_if($scope === [], 403);

        return $this->run2(fn () => ['message' => __('payroll_population.locked', ['count' => $this->prep->lockApproved($this->run($request, $id), $request->user(), $scope)])], $request, $id);
    }

    private function run(Request $request, int $id): PayrollRun
    {
        return PayrollRun::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function run2(\Closure $f, Request $request, int $id): JsonResponse
    {
        try {
            $out = $f();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json((is_array($out) ? $out : []) + $this->currentPopulation($request, $this->run($request, $id)));
    }
}
