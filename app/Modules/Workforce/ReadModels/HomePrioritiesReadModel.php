<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\Signature\ReadModels\SignatureReadModel;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * PRODUCT-UX-3 / P2-A (ADR-682) — authorized, manager-scoped home priorities.
 *
 * Aggregates "what needs my attention" from the owning modules' read models,
 * built SERVER-SIDE per the viewer's authorization (RBAC + ModuleGate + manager
 * scope). Explicitly whitelisted output fields (counts + routing only) — NO
 * salary amount is ever returned, so this cannot bypass the C2/C3 confidentiality.
 */
class HomePrioritiesReadModel
{
    public static function forRequest(Request $request): array
    {
        $companyId = (int) $request->attributes->get('company_id');
        $company = Company::find($companyId);
        $today = Carbon::now();

        $priorities = [];
        $moduleActive = fn (string $m) => $company && ModuleGate::isActive($company, $m);
        $can = fn (string $p) => WorkforceAccess::can($request, $p);

        // Cockpit summary (presence + anomalies + pending timesheets), manager-scoped.
        $timeScope = WorkforceAccess::scopeIdsOrNull($request, 'time');
        $cockpit = ($can('workforce.timesheet_view'))
            ? TimeCockpitReadModel::summary($companyId, $today, $timeScope)
            : null;

        // 1. Leave requests to approve (manager-scoped).
        if ($can('workforce.leave_approve')) {
            $leaveScope = WorkforceAccess::scopeIdsOrNull($request, 'leave');
            $count = LeaveRequest::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('status', LeaveRequest::STATUS_PENDING)
                ->when($leaveScope !== null, fn ($q) => $q->whereIn('employee_id', $leaveScope))
                ->count();
            $priorities[] = self::item('leave_to_approve', $count, 'warning', 'tabler-calendar-off', [
                'name' => 'company-workforce-leave',
            ]);
        }

        // 2. Timesheets to approve (manager-scoped).
        if ($can('workforce.timesheet_approve')) {
            $count = $cockpit['pending_timesheets'] ?? TimesheetPeriod::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('status', TimesheetPeriod::STATUS_SUBMITTED)
                ->when($timeScope !== null, fn ($q) => $q->whereIn('employee_id', $timeScope))
                ->count();
            $priorities[] = self::item('timesheets_to_approve', $count, 'warning', 'tabler-file-time', [
                'name' => 'company-workforce-time', 'params' => ['tab' => 'timesheets'],
            ]);
        }

        // 3. Clock-in anomalies today (manager-scoped).
        if ($can('workforce.timesheet_view') && $cockpit) {
            $count = (int) ($cockpit['anomalies'] ?? 0) + (int) ($cockpit['incomplete'] ?? 0);
            $priorities[] = self::item('time_anomalies', $count, 'error', 'tabler-alert-triangle', [
                'name' => 'company-workforce-time',
            ]);
        }

        // 4. Signatures pending (module + manager-scoped).
        if ($moduleActive('workforce_signature') && $can('workforce_signature.view')) {
            $count = SignatureReadModel::scopedQuery($request, $companyId)
                ->where('status', 'pending')->count();
            $priorities[] = self::item('signatures_pending', $count, 'info', 'tabler-signature', [
                'name' => 'company-documents-tab', 'params' => ['tab' => 'signatures'], 'query' => ['status' => 'pending'], // ADR-778 : vue Signatures de l'espace Documents, déjà filtrée
            ]);
        }

        // 5. Payroll periods to control (NO amounts — counts only). Company-wide (management).
        if ($moduleActive('workforce_payroll') && $can('workforce.payroll_prepare')) {
            $count = PayrollRun::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('status', [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED])
                ->count();
            $priorities[] = self::item('payroll_to_control', $count, 'info', 'tabler-receipt', [
                'name' => 'company-workforce-payroll',
            ]);
        }

        // 6. Onboarding incomplete: active employees without an active contract.
        // ADR-912 (U1) — counted inside the reader's perimeter (a manager used to see the whole company's figure).
        $employeeScope = WorkforceAccess::scopeIdsOrNull($request, 'employee');
        if ($can('workforce.view')) {
            $withContract = EmploymentContract::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('status', 'active')
                ->pluck('employee_id')->unique();
            $withoutContract = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('status', Employee::STATUS_ACTIVE)
                ->whereNotIn('id', $withContract->all() ?: [-1])
                ->when($employeeScope !== null, fn ($q) => $q->whereIn('id', $employeeScope ?: [-1]));
            $count = (clone $withoutContract)->count();
            // R2.3 (G5) — the first person concerned (the nearest arrival first), from the same set : « Lucas Bernard · arrivée le 4 janvier »
            $first = $count > 0 ? (clone $withoutContract)->orderByRaw('hire_date is null')->orderBy('hire_date')->orderBy('id')->first(['first_name', 'last_name', 'hire_date']) : null;
            $priorities[] = self::item('onboarding_incomplete', $count, 'warning', 'tabler-user-plus', [
                'name' => 'company-people', // ADR-777 : la liste Équipe unique (plus l'ancienne liste des salariés)
            ], $first ? ['subject' => trim($first->first_name.' '.$first->last_name), 'detail' => 'arrival',
                'due_at' => $first->hire_date && $first->hire_date->toDateString() >= $today->toDateString() ? $first->hire_date->toDateString() : null] : []);
        }

        // 7. ADR-953.2 (P1-8) — contract deadlines to anticipate : end of a fixed-term contract within 30 days, end of a
        // probation within 14 days — the SAME windows and perimeter as the HR cockpit « À surveiller » (HrCockpitReadModel)
        if ($can('workforce.view')) {
            $day = $today->toDateString();
            $endSoon = [$day, $today->copy()->addDays(30)->toDateString()];
            $probationSoon = [$day, $today->copy()->addDays(14)->toDateString()];
            $deadlines = EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'active')
                ->when($employeeScope !== null, fn ($q) => $q->whereIn('employee_id', $employeeScope ?: [-1]))
                ->where(fn ($q) => $q->whereBetween('end_date', $endSoon)->orWhereBetween('probation_end_date', $probationSoon))
                ->get(['employee_id', 'end_date', 'probation_end_date']);
            // R2.3 (G5) — the nearest deadline of the same set (who, which, when)
            $nearest = $deadlines->flatMap(fn ($c) => array_filter([
                $c->end_date && $c->end_date->toDateString() <= $endSoon[1] && $c->end_date->toDateString() >= $day ? ['employee_id' => $c->employee_id, 'detail' => 'contract_end', 'date' => $c->end_date->toDateString()] : null,
                $c->probation_end_date && $c->probation_end_date->toDateString() <= $probationSoon[1] && $c->probation_end_date->toDateString() >= $day ? ['employee_id' => $c->employee_id, 'detail' => 'probation_end', 'date' => $c->probation_end_date->toDateString()] : null,
            ]))->sortBy('date')->first();
            $who = $nearest ? Employee::withoutGlobalScopes()->where('company_id', $companyId)->find($nearest['employee_id'], ['first_name', 'last_name']) : null;
            $priorities[] = self::item('contract_deadlines', $deadlines->count(), 'info', 'tabler-calendar-due', [
                'name' => 'company-workforce-cockpit', 'hash' => '#cockpit-watch',
            ], $nearest ? ['subject' => $who ? trim($who->first_name.' '.$who->last_name) : null, 'detail' => $nearest['detail'], 'due_at' => $nearest['date']] : []);
        }

        // Keep only actionable priorities (count > 0).
        $active = array_values(array_filter($priorities, fn ($p) => $p['count'] > 0));

        // Situation (overview) — gated by management view; never salary.
        $situation = null;
        if ($can('workforce.view')) {
            $situation = [
                'active_employees' => Employee::withoutGlobalScopes()
                    ->where('company_id', $companyId)->where('status', Employee::STATUS_ACTIVE)
                    ->when($employeeScope !== null, fn ($q) => $q->whereIn('id', $employeeScope ?: [-1]))->count(), // ADR-912 (U1)
                'present_today' => $cockpit
                    ? (int) ($cockpit['working'] ?? 0) + (int) ($cockpit['on_break'] ?? 0) + (int) ($cockpit['completed'] ?? 0)
                    : null,
                'not_clocked_today' => $cockpit['not_clocked'] ?? null,
            ];
        }

        return [
            'scope' => WorkforceAccess::hasViewAll($request, 'employee') ? 'all' : 'team',
            'priorities' => $active,
            'all_clear' => count($active) === 0,
            'situation' => $situation,
        ];
    }

    private static function item(string $key, int $count, string $severity, string $icon, array $to, array $extra = []): array
    {
        return ['key' => $key, 'count' => (int) $count, 'severity' => $severity, 'icon' => $icon, 'to' => $to] + \App\Core\Home\HomePriority::enrich($extra);
    }
}
