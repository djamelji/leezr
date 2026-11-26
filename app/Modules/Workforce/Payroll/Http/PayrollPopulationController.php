<?php

namespace App\Modules\Workforce\Payroll\Http;

use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Payroll\PayrollExclusionPolicy;
use App\Modules\Workforce\Payroll\PayrollPartialExport;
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
        $run = $this->run($request, $id);

        return response()->json(PayrollPopulation::summary($run) + ['reasons' => PayrollExclusionPolicy::reasons(), 'verified_reasons' => PayrollExclusionPolicy::VERIFIED,
            'hours_decisions' => PayrollPreparationService::HOURS_DECISIONS, 'history' => array_slice((array) (($run->metadata ?? [])['exclusion_history'] ?? []), -50),
            'partial_exports' => collect(($run->metadata ?? [])['partial_exports'] ?? [])->map(fn ($x) => array_diff_key($x, ['lines' => 1]) + ['employee_ids' => array_column($x['lines'] ?? [], 'employee_id')])->values()]);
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
        $d = $request->validate(['employee_id' => 'required|integer', 'decision' => 'required|string|in:'.implode(',', PayrollPreparationService::HOURS_DECISIONS), 'note' => 'required|string|min:5|max:500']);

        return $this->run2(fn () => $this->prep->decideHours($this->run($request, $id), $request->user(), (int) $d['employee_id'], $d['decision'], $d['note']), $request, $id);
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
