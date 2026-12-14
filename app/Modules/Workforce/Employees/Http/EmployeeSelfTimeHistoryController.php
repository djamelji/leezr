<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\ReadModels\PersonalTimeHistoryReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * MF-2 (M-E J-09) — GET /workforce/me/hours/history?from=&to= : MY time, day by day (« Mes heures »).
 * Ownership only, as GET /workforce/me/hours : the requester's own active employee record in the active company ;
 * no parameter can target someone else. No record → 404. A range is at most PersonalTimeHistoryReadModel::MAX_DAYS.
 */
class EmployeeSelfTimeHistoryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        $from = CarbonImmutable::parse($data['from'])->startOfDay();
        $to = CarbonImmutable::parse($data['to'])->startOfDay();
        abort_if($from->diffInDays($to) + 1 > PersonalTimeHistoryReadModel::MAX_DAYS, 422, __('time_policy.me_hours_range_too_long', ['days' => PersonalTimeHistoryReadModel::MAX_DAYS]));

        $employee = Employee::withoutCompanyScope()
            ->where('company_id', $request->attributes->get('company_id'))
            ->where('user_id', $request->user()->id)
            ->where('status', Employee::STATUS_ACTIVE)
            ->firstOrFail();

        return response()->json(PersonalTimeHistoryReadModel::forEmployee($employee, $from, $to));
    }
}
