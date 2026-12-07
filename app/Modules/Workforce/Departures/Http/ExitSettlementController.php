<?php

namespace App\Modules\Workforce\Departures\Http;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Departures\Settlement\ExitSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-942 — /workforce/employees/{id}/exit-settlement : read (amounts with the compensation permission only), recompute,
 * framed input, validate / reopen / transmit (payroll validation right). Route middleware : `workforce.manage` + perimeter.
 */
class ExitSettlementController
{
    public function __construct(private readonly ExitSettlementService $service) {}

    private function employee(Request $request, int $id): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function canPay(Request $request): bool
    {
        return $request->user()->hasCompanyPermission($request->attributes->get('company'), 'workforce.compensation_read');
    }

    private function canValidate(Request $request): bool
    {
        return $this->canPay($request) && $request->user()->hasCompanyPermission($request->attributes->get('company'), 'workforce.payroll_validate');
    }

    private function out(Request $request, Employee $e): JsonResponse
    {
        return response()->json(['settlement' => $this->service->present($this->service->settlement($e->fresh()), $this->canPay($request)),
            'can' => ['see_amounts' => $this->canPay($request), 'edit' => $this->canPay($request), 'validate' => $this->canValidate($request)]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->out($request, $this->employee($request, $id));
    }

    public function compute(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canPay($request), 403);
        $e = $this->employee($request, $id);
        $this->service->refresh($request->attributes->get('company'), $e, $request->user());

        return $this->out($request, $e);
    }

    public function input(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canPay($request), 403);
        $d = $request->validate(['key' => ['required', 'string', 'max:40'], 'value' => ['required'], 'reason' => ['required', 'string', 'max:500'], 'label' => ['nullable', 'string', 'max:120']]);
        $e = $this->employee($request, $id);
        $this->service->input($request->attributes->get('company'), $e, $d['key'], $d['value'], $d['reason'], $d['label'] ?? null, $request->user());

        return $this->out($request, $e);
    }

    public function validateItem(Request $request, int $id, string $key): JsonResponse
    {
        abort_unless($this->canValidate($request), 403);
        $e = $this->employee($request, $id);
        $this->service->validate($e, $key, $request->user(), $request->boolean('manual_check_confirmed'));

        return $this->out($request, $e);
    }

    public function reopen(Request $request, int $id, string $key): JsonResponse
    {
        abort_unless($this->canValidate($request), 403);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $e = $this->employee($request, $id);
        $this->service->reopen($request->attributes->get('company'), $e, $key, $reason, $request->user());

        return $this->out($request, $e);
    }

    public function transmit(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canValidate($request), 403);
        $e = $this->employee($request, $id);
        $r = $this->service->transmit($e, $request->user());

        return response()->json(['transmitted' => $r] + $this->out($request, $e)->getData(true));
    }
}
