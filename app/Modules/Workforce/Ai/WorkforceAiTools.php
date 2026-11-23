<?php

namespace App\Modules\Workforce\Ai;

use App\Core\Documents\DocumentRequest;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Modules\Core\Assistant\AiDraft;
use App\Modules\Core\Assistant\AiTool;
use App\Modules\Core\Assistant\AiToolRegistry;
use App\Modules\Workforce\Planning\Swaps\ShiftSwapService;
use App\Modules\Workforce\ReadModels\LeaveBalanceReadModel;
use App\Modules\Workforce\Requests\RequestsInboxController;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Illuminate\Http\Request;

/**
 * ADR-872 — the AI tools DECLARED by Workforce (doc 10 §3). Each reads through the existing read models and
 * perimeter helpers as the acting user, or prepares a typed DRAFT; nothing here publishes, decides or sends.
 */
final class WorkforceAiTools
{
    public static function register(): void
    {
        AiToolRegistry::register(new AiTool('leave.my_balance', 1, null, 'workforce_leave', 'My leave balances (days available per type).', [],
            function (Request $r) {
                $me = self::me($r);

                return ['balances' => collect(LeaveBalanceReadModel::forEmployee($me->company_id, $me->id))->map(fn ($b) => ['type' => $b['leave_type_name'] ?? $b['leave_type_code'], 'available_days' => round(((int) $b['available']) / 100, 2)])->values()->all()];
            }));

        AiToolRegistry::register(new AiTool('time.my_policy', 1, null, 'workforce', 'How my time is tracked (clock, daily, none) and the rules that apply.', [],
            function (Request $r) {
                $p = TimePolicyResolver::at(self::me($r));

                return ['mode' => $p['mode'], 'origin' => $p['origin'], 'channels' => $p['channels'], 'geolocation' => $p['geolocation'], 'counting' => $p['counting'], 'disclaimer' => 'explanation of the configured rules, not legal advice'];
            }));

        AiToolRegistry::register(new AiTool('requests.summary', 1, 'workforce.view', 'workforce', 'What waits for my decision (leave, timesheets, swaps, days, amendments) — counts and oldest items.', [],
            function (Request $r) {
                $inbox = app(RequestsInboxController::class)($r)->getData(true);

                return ['counts' => $inbox['counts'], 'oldest' => collect($inbox['items'])->take(5)->map(fn ($i) => ['type' => $i['type'], 'employee' => $i['employee']['name'] ?? null, 'since' => $i['since']])->all()];
            }));

        AiToolRegistry::register(new AiTool('time.anomalies', 1, 'workforce.timesheet_view', 'workforce', 'Punches left open for more than 12 hours in my perimeter.', [],
            function (Request $r) {
                $companyId = (int) $r->attributes->get('company_id');
                $q = TimeEntry::query()->where('company_id', $companyId)->whereNull('clock_out')->where('clock_in', '<', now()->subHours(12))->with('employee:id,first_name,last_name');
                if (! WorkforceAccess::hasViewAll($r, 'time')) {
                    $q->whereIn('employee_id', WorkforceAccess::visibleEmployeeIds($r, 'employee'));
                }

                return ['open_punches' => $q->limit(50)->get()->map(fn ($t) => ['employee' => trim(($t->employee?->first_name ?? '').' '.($t->employee?->last_name ?? '')), 'since' => $t->clock_in?->toIso8601String()])->all()];
            }));

        AiToolRegistry::register(new AiTool('planning.replacement_draft', 2, 'workforce.planning_manage', 'workforce_planning', 'Prepare a replacement proposal for a shift (eligible free colleagues); a manager applies it.', ['shift_id' => 'integer'],
            function (Request $r, array $a) {
                $companyId = (int) $r->attributes->get('company_id');
                $shift = Shift::query()->where('company_id', $companyId)->where('id', (int) ($a['shift_id'] ?? 0))->firstOrFail();
                if (! WorkforceAccess::hasViewAll($r, 'planning') && ! in_array((int) $shift->employee_id, WorkforceAccess::visibleEmployeeIds($r, 'employee'), true)) {
                    throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
                }
                $owner = Employee::query()->where('company_id', $companyId)->where('id', $shift->employee_id)->firstOrFail();
                $cands = app(ShiftSwapService::class)->candidates($shift, $owner)->take(5)->map(fn ($e) => ['employee_id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name)])->values()->all();
                $draft = AiDraft::query()->create(['company_id' => $companyId, 'user_id' => $r->user()?->id, 'tool' => 'planning.replacement_draft', 'kind' => 'replacement',
                    'payload' => ['shift_id' => $shift->id, 'date' => $shift->date?->toDateString(), 'candidates' => $cands], 'status' => 'draft', 'origin' => (string) ($r->attributes->get('ai_origin') ?? 'ai')]);

                return ['draft_id' => $draft->id, 'date' => $shift->date?->toDateString(), 'candidates' => $cands, 'next_step' => 'a manager opens the draft and creates the replacement'];
            }));

        AiToolRegistry::register(new AiTool('comms.draft', 2, 'workforce.view', 'workforce', 'Prepare an internal message (never sent by the assistant).', ['subject' => 'string', 'body' => 'string', 'audience' => 'string'],
            function (Request $r, array $a) {
                $draft = AiDraft::query()->create(['company_id' => (int) $r->attributes->get('company_id'), 'user_id' => $r->user()?->id, 'tool' => 'comms.draft', 'kind' => 'message',
                    'payload' => ['subject' => mb_substr((string) ($a['subject'] ?? ''), 0, 150), 'body' => mb_substr((string) ($a['body'] ?? ''), 0, 4000), 'audience' => mb_substr((string) ($a['audience'] ?? ''), 0, 100)],
                    'status' => 'draft', 'origin' => (string) ($r->attributes->get('ai_origin') ?? 'ai')]);

                return ['draft_id' => $draft->id, 'next_step' => 'the author reviews and sends it himself'];
            }));

        // Level 3 — ONLY inside a standing order (capped, suspendable, journaled): remind people of documents requested
        // more than 7 days ago through the existing reminder use case. Deterministic, non-sensitive.
        AiToolRegistry::register(new AiTool('documents.remind_missing', 3, 'documents.manage', 'core.documents', 'Remind people of documents requested more than 7 days ago.', ['max' => 'integer'],
            function (Request $r, array $a) {
                $company = $r->attributes->get('company');
                $ids = DocumentRequest::query()->where('company_id', $company->id)->where('status', DocumentRequest::STATUS_REQUESTED)
                    ->where('updated_at', '<', now()->subDays(7))->orderBy('id')->limit(max(1, (int) ($a['max'] ?? 20)))->pluck('id');
                $sent = 0;
                foreach ($ids as $id) {
                    $sent += (int) app(\App\Modules\Core\Members\UseCases\RemindDocumentRequestUseCase::class)->execute($company, (int) $id, $r->user());
                }

                return ['reminded' => $sent];
            }));
    }

    private static function me(Request $r): Employee
    {
        return Employee::query()->where('company_id', $r->attributes->get('company_id'))->where('user_id', $r->user()?->id)->firstOrFail();
    }
}
