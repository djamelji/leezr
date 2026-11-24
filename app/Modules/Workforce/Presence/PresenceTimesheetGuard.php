<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Models\Company;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ADR-905 (P0 présence D) — a timesheet is never approved while a day that needs a business qualification stays
 * unexplained : planned but nothing recorded (presumed absence), a punch left open, a presence during an approved
 * absence. Checked on the SERVER (approval use case), the front only shows it.
 *
 * Before deciding, the days of the period are evaluated (incidents created / closed — a punch, an approved absence or a
 * decision settles them) ; a company whose detection was never activated is activated from the period start (the
 * approval is the explicit act that needs it). Nothing is ever fabricated : no hour is added to pass the check.
 */
final class PresenceTimesheetGuard
{
    public function __construct(private readonly PresenceIncidentDetector $detector) {}

    /** Evaluate the days of the period (OUTSIDE any approval transaction : the incidents must survive a refusal). */
    public function evaluatePeriod(TimesheetPeriod $period): void
    {
        $this->evaluate((int) $period->company_id, (int) $period->employee_id,
            CarbonImmutable::parse($period->period_start)->toDateString(), CarbonImmutable::parse($period->period_end)->toDateString());
    }

    /** @return Collection<int, PresenceIncident> open blocking incidents of the period, oldest day first (read only) */
    public function openBlocking(TimesheetPeriod $period): Collection
    {
        return PresenceIncident::withoutGlobalScopes()->where('company_id', $period->company_id)->where('employee_id', $period->employee_id)
            ->whereDate('local_date', '>=', CarbonImmutable::parse($period->period_start)->toDateString())->whereDate('local_date', '<=', CarbonImmutable::parse($period->period_end)->toDateString())
            ->whereIn('status', PresenceIncident::OPEN)->where('fact_active', true)->where('blocks_timesheet', true)->orderBy('local_date')->get();
    }

    /** @return Collection<int, PresenceIncident> */
    public function blocking(TimesheetPeriod $period): Collection
    {
        $this->evaluatePeriod($period);

        return $this->openBlocking($period);
    }

    /** Qualified facts of a period (reporting / payroll) : counts per qualification and nature, and still open ones. */
    public static function summary(int $companyId, int $employeeId, string $from, string $to): array
    {
        $rows = PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('local_date', '>=', $from)->whereDate('local_date', '<=', $to)->get(['type', 'status', 'qualification', 'minutes', 'local_date', 'blocks_timesheet', 'fact_active']);

        return [
            'late_arrivals' => $rows->where('type', 'late_arrival')->count(),
            'late_minutes' => (int) $rows->where('type', 'late_arrival')->sum('minutes'),
            'early_departures' => $rows->where('type', 'early_departure')->count(),
            'unjustified_absence_days' => $rows->where('qualification', 'unjustified_absence')->pluck('local_date')->map(fn ($d) => $d->toDateString())->unique()->count(),
            'justified_absence_days' => $rows->where('qualification', 'justified_absence')->pluck('local_date')->map(fn ($d) => $d->toDateString())->unique()->count(),
            'to_qualify' => $rows->filter(fn ($r) => in_array($r->status, PresenceIncident::OPEN, true) && $r->fact_active && $r->blocks_timesheet)->count(),
        ];
    }

    private function evaluate(int $companyId, int $employeeId, string $from, string $to): void
    {
        $state = DB::table('workforce_presence_detection_states')->where('company_id', $companyId)->first();
        if (! $state) {
            DB::table('workforce_presence_detection_states')->insertOrIgnore(['company_id' => $companyId, 'since' => $from, 'created_at' => now(), 'updated_at' => now()]);
        }
        // The approval of THIS period is the explicit act : its days are evaluated even if they precede the company's
        // activation day (only this employee, only this period — the scheduled detector keeps its own start).
        $today = CarbonImmutable::now(ShiftTime::companyZone($companyId))->toDateString();
        $now = CarbonImmutable::now('UTC');
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= min($to, $today); $d = $d->addDay()) {
            $this->detector->evaluateDay($companyId, $d->toDateString(), [$employeeId], $now, false);
        }
    }

    public static function message(Collection $blocking, ?string $locale = null): string
    {
        $list = $blocking->map(fn ($i) => $i->local_date->locale($locale ?? app()->getLocale())->isoFormat('D MMM').' ('.__('presence.type.'.$i->type, [], $locale).')')->unique()->take(6)->implode(', ');

        return __('presence.timesheet_blocked', ['count' => $blocking->pluck('local_date')->map(fn ($d) => $d->toDateString())->unique()->count(), 'list' => $list], $locale);
    }

    /** Is the company's detection active (else nothing to read for reporting) ? */
    public static function active(Company|int $company): bool
    {
        return DB::table('workforce_presence_detection_states')->where('company_id', $company instanceof Company ? $company->id : $company)->exists();
    }

    /** What the timesheet screen shows : the days still to qualify (blocking the approval) and what was qualified. */
    public static function forTimesheet(TimesheetPeriod $period): ?array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')) {
            return null;
        }
        $companyId = (int) $period->company_id;
        $from = CarbonImmutable::parse($period->period_start)->toDateString();
        $to = CarbonImmutable::parse($period->period_end)->toDateString();

        return [
            'to_qualify' => app(self::class)->openBlocking($period)->map(fn ($i) => ['id' => $i->id, 'date' => $i->local_date->toDateString(), 'type' => $i->type, 'status' => $i->status])->values(),
            'summary' => self::summary($companyId, (int) $period->employee_id, $from, $to),
            'qualified' => PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $period->employee_id)
                ->whereDate('local_date', '>=', $from)->whereDate('local_date', '<=', $to)->whereNotNull('qualification')->orderBy('local_date')->get(['id', 'local_date', 'type', 'qualification'])
                ->map(fn ($i) => ['id' => $i->id, 'date' => $i->local_date->toDateString(), 'type' => $i->type, 'qualification' => $i->qualification])->values(),
        ];
    }

    /**
     * A timesheet generated BEFORE a regularisation (punch recorded / corrected, absence approved or cancelled) no longer
     * says what happened : approving it would carry stale hours. Returns the changed days (empty = up to date).
     */
    public static function outdatedDays(TimesheetPeriod $period): array
    {
        $generatedAt = \App\Core\Workforce\TimesheetLine::withoutGlobalScopes()->where('timesheet_period_id', $period->id)->max('created_at');
        if (! $generatedAt) {
            return [];
        }
        $from = CarbonImmutable::parse($period->period_start)->toDateString();
        $to = CarbonImmutable::parse($period->period_end)->toDateString();
        $punches = \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $period->company_id)->where('employee_id', $period->employee_id)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->where('updated_at', '>', $generatedAt)->pluck('date')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString());
        $leaves = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $period->company_id)->where('employee_id', $period->employee_id)
            ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)->where('updated_at', '>', $generatedAt)->pluck('date_from')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString());

        return $punches->merge($leaves)->unique()->sort()->values()->all();
    }
}
