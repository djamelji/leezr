<?php

namespace App\Modules\Workforce\Payroll\Http;

use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\Payroll\PayrollPreparationService;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-910 R0 — who the period covers, named exclusions, and the two bulk actions that complete a period. */
class PayrollPopulationController
{
    public function __construct(private readonly PayrollPreparationService $prep) {}

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(PayrollPopulation::summary($this->run($request, $id)) + ['reasons' => PayrollPopulation::EXCLUSION_REASONS]);
    }

    public function exclude(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['employee_id' => 'required|integer', 'reason' => 'required|string|in:'.implode(',', PayrollPopulation::EXCLUSION_REASONS),
            'note' => 'required|string|min:5|max:500']);

        return $this->run2(fn () => $this->prep->exclude($this->run($request, $id), $request->user(), (int) $d['employee_id'], $d['reason'], $d['note']), $request, $id);
    }

    public function unexclude(Request $request, int $id, int $employeeId): JsonResponse
    {
        return $this->run2(fn () => $this->prep->unexclude($this->run($request, $id), $request->user(), $employeeId), $request, $id);
    }

    public function generate(Request $request, int $id): JsonResponse
    {
        return $this->run2(fn () => ['message' => __('payroll_population.generated', ['count' => $this->prep->generateMissing($this->run($request, $id), $request->user())])], $request, $id);
    }

    public function lock(Request $request, int $id): JsonResponse
    {
        abort_unless(WorkforceAccess::can($request, 'workforce.time_approve'), 403);

        return $this->run2(fn () => ['message' => __('payroll_population.locked', ['count' => $this->prep->lockApproved($this->run($request, $id), $request->user())])], $request, $id);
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

        return response()->json((is_array($out) ? $out : []) + PayrollPopulation::summary($this->run($request, $id)));
    }
}
