<?php

namespace App\Modules\Workforce\Requests;

use App\Core\Live\LiveEvents;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Expense;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\ShiftSwap;
use Illuminate\Support\Facades\DB;

/**
 * ADR-873 — escalation of requests left without answer (doc 11 §3): after 48 h a reminder to the people who may decide
 * (decision right of the type), after 96 h an escalation to those holding the domain's « see all » authority. Each
 * stage happens ONCE per request (unique trail), is an event on the bus (`request.reminded` / `request.escalated`) so
 * inboxes refresh live, and never decides anything.
 */
final class RequestEscalationService
{
    public const REMIND_HOURS = 48;

    public const ESCALATE_HOURS = 96;

    private const TYPES = [
        'leave' => ['module' => 'workforce_leave', 'model' => LeaveRequest::class, 'status' => 'pending', 'since' => 'created_at', 'decide' => 'workforce.leave_approve', 'escalate' => 'workforce.leave_view_all'],
        'shift_swap' => ['module' => 'workforce_planning', 'model' => ShiftSwap::class, 'status' => 'accepted', 'since' => 'accepted_at', 'decide' => 'workforce.planning_publish', 'escalate' => 'workforce.planning_manage'],
        'day_declaration' => ['module' => 'workforce', 'model' => DayDeclaration::class, 'status' => 'declared', 'since' => 'created_at', 'decide' => 'workforce.timesheet_approve_team', 'escalate' => 'workforce.timesheet_approve'],
        'expense' => ['module' => 'workforce', 'model' => Expense::class, 'status' => 'submitted', 'since' => 'created_at', 'decide' => 'workforce.expenses_approve', 'escalate' => 'workforce.expenses_approve'],
    ];

    public function run(): array
    {
        $done = ['reminded' => 0, 'escalated' => 0];
        foreach (self::TYPES as $type => $def) {
            // Cadrage F P0 : only companies whose module of the request is active — filtered IN the query, so the 200-row
            // window is never filled by companies that will be skipped
            $companies = \App\Core\Modules\ModuleAutomationGuard::filterCompanyIds($def['module'],
                $def['model']::query()->withoutGlobalScopes()->where('status', $def['status'])->distinct()->pluck('company_id'));
            foreach ([['reminded', self::REMIND_HOURS, 'decide'], ['escalated', self::ESCALATE_HOURS, 'escalate']] as [$stage, $hours, $right]) {
                // ADR-965.1 — after a true resumption the delay restarts from it : max(since, resumed) <= now - hours, so a
                // reactivation never replays the backlog of reminders at once (the requests stay visible in the inbox)
                $inDelay = array_values(array_filter($companies, fn (int $id) => ! (($at = \App\Core\Modules\ModuleAutomationGuard::resumedAt($id, $def['module'])) && $at->gt(now()->subHours($hours)))));
                $rows = $def['model']::query()->withoutGlobalScopes()->whereIn('company_id', $inDelay)->where('status', $def['status'])->where($def['since'], '<=', now()->subHours($hours))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('workforce_request_escalations as e')->where('e.request_type', $type)->where('e.stage', $stage)
                        ->whereColumn('e.request_id', (new $def['model'])->getTable().'.id'))
                    ->limit(200)->get();
                foreach ($rows as $r) {
                    $company = Company::query()->where('id', $r->company_id)->first();
                    if (! $company) {
                        continue;
                    }
                    $recipients = $company->memberships()->with('user')->get()->pluck('user')->filter()
                        ->filter(fn (User $u) => $u->hasCompanyPermission($company, $def[$right]))
                        ->reject(fn (User $u) => isset($r->employee_id) && $u->id === \App\Core\Workforce\Employee::query()->where('company_id', $company->id)->where('id', $r->employee_id)->value('user_id'));
                    DB::table('workforce_request_escalations')->insertOrIgnore(['company_id' => $company->id, 'request_type' => $type, 'request_id' => $r->id, 'stage' => $stage, 'recipients' => $recipients->count(), 'created_at' => now()]);
                    try {
                        NotificationDispatcher::send('workforce.request_'.$stage, $recipients->values(), ['type' => $type, 'link' => '/company/workforce/requests'], $company, null, "request:{$type}:{$r->id}:{$stage}");
                    } catch (\Throwable $e) {
                        report($e);
                    }
                    LiveEvents::record($company->id, 'request.'.$stage, $type, $r->id, null, ['users' => $recipients->pluck('id')->values()->all()], ['type' => $type]);
                    $done[$stage]++;
                }
            }
        }

        return $done;
    }
}
