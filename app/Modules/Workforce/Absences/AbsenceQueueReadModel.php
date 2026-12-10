<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Automation\ScheduledTaskRun;
use App\Core\Workforce\LeaveRequest;
use Carbon\CarbonImmutable;

/**
 * ADR-910 R3 (GA-09) — the HR / manager QUEUE of absence files : what waits for a decision, without going through a
 * day panel. States (one absence may be in several) :
 *  - to_review  : a document was sent and waits for the review (HR) ;
 *  - late       : the deadline passed without document ;
 *  - expected   : a document is expected, deadline not passed ;
 *  - refused    : the last document was refused, a new one is expected ;
 *  - undecided  : the authorization is not decided (requested / to review).
 * Bounded by the reader's perimeter (null = the company) ; never one's own absences ; the health nature is shown
 * only to who may read the documents (HR), otherwise « Absence ». The sweep task health is returned with it.
 */
final class AbsenceQueueReadModel
{
    public const STATES = ['to_review', 'late', 'expected', 'refused', 'undecided'];

    public static function forCompany(int $companyId, ?array $employeeIds, ?int $selfEmployeeId, bool $readsNature, ?string $state): array
    {
        $base = LeaveRequest::withoutGlobalScopes()->with(['leaveType', 'employee:id,first_name,last_name'])->where('company_id', $companyId)
            ->whereNotIn('status', [LeaveRequest::STATUS_CANCELLED, LeaveRequest::STATUS_REJECTED])
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->when($selfEmployeeId, fn ($q) => $q->where('employee_id', '!=', $selfEmployeeId));
        $now = CarbonImmutable::now();
        $match = fn ($q, string $s) => match ($s) {
            'to_review' => $q->where('justification_status', 'submitted'),
            'late' => $q->where('justification_status', 'late'),
            'expected' => $q->where('justification_status', 'expected'),
            'refused' => $q->where('justification_status', 'refused'),
            'undecided' => $q->whereIn('authorization_status', ['requested', 'to_review']),
        };
        $counts = [];
        foreach (self::STATES as $s) {
            $counts[$s] = $match(clone $base, $s)->count();
        }
        $rows = (clone $base)->where(function ($q) use ($state, $match) {
            foreach ($state ? [$state] : self::STATES as $s) {
                $q->orWhere(fn ($w) => $match($w, $s));
            }
        })->orderByRaw("CASE WHEN justification_status = 'submitted' THEN 0 WHEN justification_status = 'late' THEN 1 ELSE 2 END")->orderBy('justification_due_at')->limit(200)->get();
        $files = app(AbsenceFileService::class);
        $last = ScheduledTaskRun::query()->where('task', 'workforce:sweep-absence-justifications')->whereNotNull('finished_at')->latest('finished_at')->first();

        return [
            'counts' => $counts,
            'rows' => $rows->map(function (LeaveRequest $l) use ($files, $readsNature, $now) {
                $p = $l->leaveType ? $files->policy($l->leaveType) : null;

                return ['id' => $l->id, 'employee_id' => $l->employee_id, 'employee' => trim(($l->employee?->first_name ?? '').' '.($l->employee?->last_name ?? '')),
                    'type' => $readsNature || ! \App\Modules\Workforce\Absences\AbsenceCategory::isStoppageValue($p['category'] ?? null) ? $l->leaveType?->name : __('requests_decided.absence'),
                    'date_from' => $l->date_from?->toDateString(), 'date_to' => $l->date_to?->toDateString(),
                    'start_time' => $l->start_time ? substr((string) $l->start_time, 0, 5) : null, 'end_time' => $l->end_time ? substr((string) $l->end_time, 0, 5) : null,
                    'status' => $l->status, 'authorization' => $l->authorization_status, 'justification' => $l->justification_status,
                    'due' => $l->justification_due_at?->toIso8601String(), 'overdue' => $l->justification_due_at !== null && $l->justification_due_at->lt($now) && $l->justification_status === 'expected'];
            })->values(),
            // the deadlines task : the screen says when it does not run (leezr.test : no scheduler)
            // ADR-910 R3 (GA-11) — no antivirus = no document can be received (fail-closed) : said before anyone tries
            'scanner_ready' => ! (\App\Core\Documents\Scanning\FileScannerManager::driver() instanceof \App\Core\Documents\Scanning\UnavailableScanner),
            'automation' => ['task' => 'workforce:sweep-absence-justifications', 'last_run_at' => $last?->finished_at?->toIso8601String(),
                'running' => $last !== null && $last->finished_at->gt($now->subHours(2))],
        ];
    }
}
