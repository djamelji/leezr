<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\Shift;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class ShiftReadModel
{
    public static function forEmployee(
        int $companyId,
        int $employeeId,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?string $status = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $query = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->with(['workLocation', 'scheduleTemplate']);

        if ($from) {
            $query->where('date', '>=', $from->toDateString());
        }

        if ($to) {
            $query->where('date', '<=', $to->toDateString());
        }

        if ($status) {
            $query->where('status', $status);
        }

        return $query->orderBy('date')->orderBy('start_at')->paginate($perPage);
    }

    public static function forDate(int $companyId, string $date): Collection
    {
        return Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('date', $date)
            ->notCancelled()
            ->with(['employee', 'workLocation'])
            ->orderBy('start_at')
            ->get();
    }

    public static function forWeek(int $companyId, Carbon $weekStart, ?array $visibleIds = null): Collection
    {
        $weekEnd = $weekStart->copy()->addDays(6);
        $titles = null;

        return Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            // ADR-893 — the SAME perimeter as the board / day agenda (PlanningScope) : null = whole company
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            // SP1a.1 §7 — whereDate (et non whereBetween) : la colonne `date` peut porter une composante
            // horaire selon le driver (SQLite) ; whereDate compare la partie date, robuste SQLite/MySQL.
            ->whereDate('date', '>=', $weekStart->toDateString())
            ->whereDate('date', '<=', $weekEnd->toDateString())
            ->notCancelled()
            ->with(['employee', 'workLocation'])
            ->withCount(['scheduledActivities as scheduled_activities_count' => fn ($q) => $q->where('status', 'planned')])
            ->orderBy('date')
            ->orderBy('start_at')
            ->get()
            // ADR-893.1 — the server's durations travel with the shift : real elapsed time and work time (break deducted)
            ->each(function (Shift $s) use (&$titles, $companyId) {
                $s->setAttribute('elapsed_minutes', \App\Core\Workforce\ShiftTime::durationMinutes($s));
                $s->setAttribute('work_minutes', $s->plannedWorkMinutes());
                // Lot 2 — the function exercised during the shift (title), when one is set
                if ($s->job_role_id) {
                    $titles ??= \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $companyId)->pluck('title', 'id');
                    $s->setAttribute('function_title', $titles[$s->job_role_id] ?? null);
                }
            });
    }

    /**
     * Return shifts in FullCalendar-compatible format.
     */
    /** @param  list<int>|null  $visibleIds  the caller's planning perimeter (null = the whole company) */
    public static function calendar(int $companyId, Carbon $from, Carbon $to, ?array $visibleIds = null): Collection
    {
        return Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->notCancelled()
            ->with(['employee', 'workLocation'])
            ->orderBy('start_at')
            ->get()
            ->map(fn (Shift $shift) => [
                'id' => $shift->id,
                'title' => $shift->employee->full_name,
                'start' => $shift->start_at->toIso8601String(),
                'end' => $shift->end_at->toIso8601String(),
                'allDay' => false,
                'color' => $shift->template_snapshot['color'] ?? null,
                'extendedProps' => [
                    'employee_id' => $shift->employee_id,
                    'employee_name' => $shift->employee->full_name,
                    'status' => $shift->status,
                    'location' => $shift->workLocation?->name,
                    'location_type' => $shift->workLocation?->type,
                    'planned_minutes' => $shift->plannedWorkMinutes(),
                    'date' => $shift->date->toDateString(),
                    'timezone' => $shift->timezone,
                    'template_name' => $shift->template_snapshot['template_name'] ?? null,
                ],
            ]);
    }

    public static function statistics(int $companyId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $query = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId);

        if ($from) {
            $query->where('date', '>=', $from->toDateString());
        }

        if ($to) {
            $query->where('date', '<=', $to->toDateString());
        }

        $shifts = $query->get();

        $byStatus = $shifts->groupBy('status')->map(fn ($group) => [
            'count' => $group->count(),
            'total_planned_minutes' => $group->sum(fn ($s) => $s->plannedWorkMinutes()),
        ]);

        return [
            'total' => $shifts->count(),
            'by_status' => $byStatus->toArray(),
            'total_planned_minutes' => $shifts->sum(fn ($s) => $s->plannedWorkMinutes()),
        ];
    }

    /** Self-service (W-HR-UX-4 §6) : the person's PUBLISHED shifts in a window — never HR drafts. */
    public static function publishedForEmployee(int $companyId, int $employeeId, Carbon $from, Carbon $to): array
    {
        return Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->where('status', Shift::STATUS_PUBLISHED)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            // ADR-869 — a shift replaced (by a manager or an approved give-away/swap) is no longer this person's to work
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('workforce_shifts as r')
                ->whereColumn('r.replaces_shift_id', 'workforce_shifts.id')->where('r.company_id', $companyId)->where('r.status', '!=', 'cancelled'))
            ->orderBy('start_at')
            ->get(['id', 'date', 'start_at', 'end_at', 'status', 'notes'])
            ->map(fn ($s) => [
                'id' => $s->id,
                'date' => $s->date?->toDateString(),
                'start_at' => $s->start_at?->toIso8601String(),
                'end_at' => $s->end_at?->toIso8601String(),
                'status' => $s->status,
                'notes' => $s->notes,
            ])->all();
    }
}
