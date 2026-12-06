<?php

namespace App\Modules\Workforce\Departures\Http;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentSituation;
use App\Modules\Workforce\Departures\DepartureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-940 — POST / PUT / DELETE /workforce/employees/{id}/departure (schedule, correct, cancel), GET …/departure/impacts,
 * POST …/rehire. Company-scoped, `workforce.manage` + the employee perimeter (route middleware).
 */
class DepartureController
{
    public function __construct(private readonly DepartureService $departures) {}

    private function employee(Request $request, int $id): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function rules(bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';

        return ['termination_date' => [$r, 'date'], 'end_kind' => ['nullable', Rule::in(DepartureService::KINDS)], 'reason' => [$r, 'string', 'max:500'],
            'notified_at' => ['nullable', 'date'], 'notice_decision' => ['nullable', 'in:gross_misconduct,waived_by_employer,agreed_by_both'],
            'access_policy' => ['nullable', Rule::in(DepartureService::ACCESS)], 'access_until' => ['nullable', 'date'], 'owner_successor_user_id' => ['nullable', 'integer'],
            'interview_at' => ['nullable', 'date'], 'agreement_signed_at' => ['nullable', 'date'], 'homologation_at' => ['nullable', 'date'], 'cancel_future_shifts' => ['nullable', 'boolean']];
    }

    private function out(Employee $e): JsonResponse
    {
        return response()->json(['employee_id' => $e->id, 'situation' => EmploymentSituation::of($e), 'departure' => $e->metadata['departure'] ?? null,
            'impacts' => $this->departures->impacts($e)]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        return $this->out($this->departures->schedule($this->employee($request, $id), $request->validate($this->rules()), $request->user()));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->out($this->departures->correct($this->employee($request, $id), $request->validate($this->rules(true)), $request->user()));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->out($this->departures->cancel($this->employee($request, $id), $reason, $request->user()));
    }

    public function impacts(Request $request, int $id): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date']])['date'] ?? null;

        return response()->json($this->departures->impacts($this->employee($request, $id), $date));
    }

    /** ADR-941 — read-only preview of a draft departure (the assistant) : nothing is written. */
    public function preview(Request $request, int $id): JsonResponse
    {
        $draft = $request->validate(['end_kind' => ['nullable', Rule::in(DepartureService::KINDS)], 'termination_date' => ['nullable', 'date'], 'notified_at' => ['nullable', 'date']]);

        return response()->json(\App\Modules\Workforce\Departures\DeparturePreparation::preview($request->attributes->get('company'), $this->employee($request, $id), $draft, $request->user()));
    }

    public function rehire(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['hire_date' => ['required', 'date'], 'contract_type' => ['required', 'string', 'max:30'], 'work_model_key' => ['nullable', 'string', 'max:40'],
            'weekly_hours' => ['nullable', 'numeric', 'min:1', 'max:60'], 'end_date' => ['nullable', 'date', 'after:hire_date']]);

        return $this->out($this->departures->rehire($this->employee($request, $id), $d, $request->user()));
    }
}
