<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * ADR-962.68 (P1) — the Company's minimal notice to file a leave request of a type (calendar days, 0 = none).
 *   - the person asking for THEMSELF : a request filed too late is refused, the message says the earliest date ;
 *   - HR / a manager entering it for someone : allowed (urgent case, regularisation), the request carries a
 *     `notice_warning` and the late entry is audited.
 * Only the request paths call it : declared absences, regularisations, presence incidents and the API are untouched.
 * A management preference, never a legal delay.
 */
final class LeaveNotice
{
    /** @param callable(): LeaveRequest $create */
    public static function guard(Request $request, Employee $employee, int $leaveTypeId, string $dateFrom, callable $create): LeaveRequest
    {
        $gap = self::gap($employee, $leaveTypeId, $dateFrom);
        $self = $gap && (int) $employee->user_id === (int) $request->user()?->id;
        if ($gap && $self) {
            throw new \DomainException(__('Ce type de congé se demande au moins :days jours à l\'avance : première date possible le :date.', [
                'days' => $gap['required'], 'date' => $gap['earliest']->locale('fr')->isoFormat('D MMMM YYYY')]));
        }
        $leave = $create();
        if ($gap) {
            $leave->setAttribute('notice_warning', ['required_days' => $gap['required'], 'given_days' => $gap['given']]);
            app(AuditLogger::class)->logCompany(
                companyId: (int) $employee->company_id, action: 'leave.filed_late', targetType: 'leave_request', targetId: (string) $leave->id,
                options: ['actorId' => $request->user()?->id, 'metadata' => ['category' => 'workforce.leave', 'employee_id' => $employee->id,
                    'description' => "Leave entered {$gap['given']} day(s) ahead, the company asks {$gap['required']}", 'required_days' => $gap['required'], 'given_days' => $gap['given']]],
            );
        }

        return $leave;
    }

    /** @return array{required:int,given:int,earliest:CarbonImmutable}|null  null = no notice asked, or respected */
    public static function gap(Employee $employee, int $leaveTypeId, string $dateFrom): ?array
    {
        $required = (int) LeaveType::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('id', $leaveTypeId)->value('min_notice_days');
        if ($required <= 0) {
            return null;
        }
        $today = self::today((int) $employee->company_id);
        $given = (int) $today->diffInDays(CarbonImmutable::parse($dateFrom)->startOfDay(), false);

        return $given >= $required ? null : ['required' => $required, 'given' => max($given, 0), 'earliest' => $today->addDays($required)];
    }

    private static function today(int $companyId): CarbonImmutable
    {
        $market = Company::withoutGlobalScopes()->where('id', $companyId)->value('market_key');
        $tz = $market ? \App\Core\Markets\Market::where('key', $market)->value('timezone') : null;

        return CarbonImmutable::now($tz ?: config('app.timezone'))->startOfDay();
    }
}
