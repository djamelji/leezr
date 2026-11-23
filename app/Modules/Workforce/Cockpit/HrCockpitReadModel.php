<?php

namespace App\Modules\Workforce\Cockpit;

use App\Core\Documents\DocumentRequest;
use App\Core\Documents\Payslip\PublishedPayslip;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryPosition;
use App\Modules\Integrations\Models\IntegrationSyncRun;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Workforce\Security\WorkforceAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * ADR-874 — « Vue RH », the operational HR cockpit: what is happening NOW in the reader's perimeter, from real records
 * only (never an estimate or a decorative counter): present (working / on break), absent today (approved leave), late
 * (published shift started > 10 min ago without a punch), anomalies (punch open > 12 h, punch out of zone / without
 * position), today's planning (published shifts), documents to review, payslips published this month, integration
 * health. Perimeter = the domain « see all » authority, otherwise one's own team (same rule as every other screen).
 */
final class HrCockpitReadModel
{
    public const LATE_MINUTES = 10;

    public static function build(Request $request): array
    {
        $companyId = (int) $request->attributes->get('company_id');
        $now = Carbon::now();
        $today = $now->toDateString();
        $all = WorkforceAccess::hasViewAll($request, 'employee');
        $visible = $all ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
        $scope = fn ($q, string $col = 'employee_id') => $visible === null ? $q : $q->whereIn($col, $visible);

        $employees = $scope(Employee::query()->where('company_id', $companyId)->where('status', 'active'), 'id')
            ->get(['id', 'first_name', 'last_name', 'job_role_id', 'department_id'])->keyBy('id');
        $name = fn ($id) => ($e = $employees->get($id)) ? trim($e->first_name.' '.$e->last_name) : null;
        $person = fn ($id, array $extra = []) => ['employee_id' => $id, 'name' => $name($id)] + $extra;

        $active = $scope(TimeEntry::query()->where('company_id', $companyId)->whereNull('clock_out')->whereIn('status', [TimeEntry::STATUS_WORKING, TimeEntry::STATUS_ON_BREAK]))->get();
        $present = $active->filter(fn ($t) => $t->clock_in && $t->clock_in->gt($now->copy()->subHours(14)));
        $stale = $active->filter(fn ($t) => $t->clock_in && $t->clock_in->lte($now->copy()->subHours(12)));

        $leaves = $scope(LeaveRequest::query()->where('company_id', $companyId)->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', $today)->whereDate('date_to', '>=', $today))->with('leaveType:id,name,code')->get();

        $replaced = Shift::query()->where('company_id', $companyId)->whereNotNull('replaces_shift_id')->where('status', '!=', 'cancelled')->pluck('replaces_shift_id')->all();
        $shifts = $scope(Shift::query()->where('company_id', $companyId)->where('status', Shift::STATUS_PUBLISHED)->whereDate('date', $today))
            ->whereNotIn('id', $replaced)->orderBy('start_at')->get(['id', 'employee_id', 'start_at', 'end_at', 'lock_version']);
        $punchedToday = $scope(TimeEntry::query()->where('company_id', $companyId)->whereDate('date', $today))->pluck('employee_id')->unique()->all();
        $onLeave = $leaves->pluck('employee_id')->all();
        $late = $shifts->filter(fn ($s) => $s->start_at->lte($now->copy()->subMinutes(self::LATE_MINUTES)) && $s->end_at->gt($now)
            && ! in_array($s->employee_id, $punchedToday, true) && ! in_array($s->employee_id, $onLeave, true));

        $flagged = TimeEntryPosition::query()->where('company_id', $companyId)->whereIn('zone_status', ['out_of_zone', 'no_position'])->whereDate('received_at', $today)
            ->get(['time_entry_id', 'zone_status'])->keyBy('time_entry_id');
        $flaggedEntries = $flagged->isEmpty() ? collect() : $scope(TimeEntry::query()->where('company_id', $companyId)->whereIn('id', $flagged->keys()))->get(['id', 'employee_id', 'clock_in']);

        $company = $request->attributes->get('company');
        $docs = $request->user()->hasCompanyPermission($company, 'documents.manage')
            ? DocumentRequest::query()->where('company_id', $companyId)->where('status', DocumentRequest::STATUS_SUBMITTED)->count() : null;
        $amendmentsToSign = $scope(EmploymentContractAmendment::query()->where('company_id', $companyId)->where('status', EmploymentContractAmendment::STATUS_TO_SIGN))->count();
        $payslips = PublishedPayslip::query()->where('company_id', $companyId)->where('created_at', '>=', $now->copy()->startOfMonth())->whereNull('revoked_at')->count();

        $integrations = null;
        if ($request->user()->hasCompanyPermission($company, 'integrations.manage')) {
            $integrations = [
                'failed_runs_7d' => IntegrationSyncRun::query()->where('company_id', $companyId)->whereIn('status', ['failed', 'partial'])->where('created_at', '>=', $now->copy()->subDays(7))->count(),
                'webhooks_failing' => WebhookDelivery::query()->where('company_id', $companyId)->whereIn('status', ['dead', 'blocked'])->count(),
            ];
        }

        return [
            'at' => $now->toIso8601String(),
            'scope' => $all ? 'company' : 'team',
            'headcount' => $employees->count(),
            'present' => $present->map(fn ($t) => $person($t->employee_id, ['since' => $t->clock_in?->toIso8601String(), 'on_break' => $t->status === TimeEntry::STATUS_ON_BREAK, 'source' => $t->source]))->values(),
            'absent' => $leaves->map(fn ($l) => $person($l->employee_id, ['type' => $l->leaveType?->name ?? $l->leaveType?->code, 'until' => $l->date_to?->toDateString()]))->values(),
            'late' => $late->map(fn ($s) => $person($s->employee_id, ['shift_id' => $s->id, 'start' => $s->start_at->toIso8601String(), 'minutes' => (int) $s->start_at->diffInMinutes($now)]))->values(),
            'anomalies' => $stale->map(fn ($t) => $person($t->employee_id, ['kind' => 'open_punch', 'since' => $t->clock_in?->toIso8601String(), 'entry_id' => $t->id]))
                ->concat($flaggedEntries->map(fn ($t) => $person($t->employee_id, ['kind' => $flagged[$t->id]->zone_status, 'since' => $t->clock_in?->toIso8601String(), 'entry_id' => $t->id])))->values(),
            'today' => $shifts->map(fn ($s) => $person($s->employee_id, ['shift_id' => $s->id, 'start' => $s->start_at->toIso8601String(), 'end' => $s->end_at->toIso8601String(),
                'state' => in_array($s->employee_id, $onLeave, true) ? 'absent' : ($present->contains('employee_id', $s->employee_id) ? 'present' : ($late->contains('id', $s->id) ? 'late' : ($s->end_at->lt($now) ? 'done' : 'upcoming')))]))->values(),
            'documents_to_review' => $docs,
            'amendments_to_sign' => $amendmentsToSign,
            'payslips_this_month' => $payslips,
            'integrations' => $integrations,
        ];
    }
}
