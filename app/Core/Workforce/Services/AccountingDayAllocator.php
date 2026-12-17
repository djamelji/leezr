<?php

namespace App\Core\Workforce\Services;

use App\Core\Workforce\TimeEntry;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

class AccountingDayAllocator
{
    /**
     * Allocate a TimeEntry's worked hours across accounting days.
     *
     * A single TimeEntry spanning midnight (e.g., 22:00 → 06:00) is never split
     * into multiple records. Instead, this service produces an allocation array
     * showing how many minutes belong to each calendar day.
     *
     * PAY-FIX-B1 — `minutes` is WORKED time : presence (clock_in → clock_out) MINUS the completed breaks falling on
     * that day ; `break_minutes` is the break time of that day. Was : presence only, so an unpaid lunch counted as
     * worked time (454 instead of 409 min) and fed false overtime to the timesheet and the payroll. A break that the
     * rules count as working time is added back by the caller (it knows the rule), never here.
     *
     * @return array<int, array{date: string, minutes: int, break_minutes: int}>
     */
    public function allocate(TimeEntry $entry, ?string $timezone = null): array
    {
        // ADR-893 — days are split at LOCAL midnight of the company zone (punches are UTC instants)
        if (! $entry->clock_in || ! $entry->clock_out) {
            return [];
        }

        $zone = \App\Core\Workforce\ShiftTime::zone($timezone);
        $clockIn = CarbonImmutable::parse($entry->clock_in)->setTimezone($zone);
        $clockOut = CarbonImmutable::parse($entry->clock_out)->setTimezone($zone);

        $presence = [];
        $cursor = $clockIn;
        while ($cursor->lt($clockOut)) {
            $endOfDay = $cursor->addDay()->startOfDay(); // local start of next day (23 h / 25 h days on DST changes)
            $segmentEnd = $clockOut->lt($endOfDay) ? $clockOut : $endOfDay;
            $presence[$cursor->toDateString()] = ($presence[$cursor->toDateString()] ?? 0) + (int) $cursor->diffInMinutes($segmentEnd);
            $cursor = $segmentEnd;
        }

        $breaks = $this->breakMinutesByDay($entry, $clockIn, $clockOut, $zone);
        // An entry carrying its break as a TOTAL only (manual / imported entry, no break record) : that total is shared
        // between its days prorata of presence — never ignored.
        if ($breaks === [] && (int) $entry->total_break_minutes > 0) {
            $left = (int) $entry->total_break_minutes;
            $total = max(1, array_sum($presence));
            $days = array_keys($presence);
            foreach ($days as $i => $d) {
                $share = $i === count($days) - 1 ? $left : (int) round($entry->total_break_minutes * $presence[$d] / $total);
                $breaks[$d] = min($share, $left);
                $left -= $breaks[$d];
            }
        }

        $allocations = [];
        foreach ($presence as $date => $minutes) {
            $break = min($minutes, $breaks[$date] ?? 0);
            if ($minutes > 0) {
                $allocations[] = ['date' => $date, 'minutes' => $minutes - $break, 'break_minutes' => $break];
            }
        }

        return $allocations;
    }

    /**
     * Completed breaks of the entry, per local day. A break inside one day counts its recorded duration (the very
     * value TimeEntry::computeTotals subtracts) ; a break across midnight is split by its real interval.
     *
     * @return array<string, int>
     */
    private function breakMinutesByDay(TimeEntry $entry, CarbonImmutable $clockIn, CarbonImmutable $clockOut, string $zone): array
    {
        $out = [];
        foreach ($entry->breaks as $b) {
            if ($b->end_at === null) {
                continue; // an open break is not a completed break (computeTotals ignores it too)
            }
            if ($b->start_at === null) {
                $day = $clockIn->toDateString();
                $out[$day] = ($out[$day] ?? 0) + (int) $b->duration_minutes;

                continue;
            }
            $s = CarbonImmutable::parse($b->start_at)->setTimezone($zone);
            $e = CarbonImmutable::parse($b->end_at)->setTimezone($zone);
            $s = $s->lt($clockIn) ? $clockIn : $s;
            $e = $e->gt($clockOut) ? $clockOut : $e;
            if ($e->lte($s)) {
                continue;
            }
            if ($s->isSameDay($e)) {
                $out[$s->toDateString()] = ($out[$s->toDateString()] ?? 0) + (int) ($b->duration_minutes ?? $s->diffInMinutes($e));

                continue;
            }
            $cursor = $s;
            while ($cursor->lt($e)) {
                $endOfDay = $cursor->addDay()->startOfDay();
                $segEnd = $e->lt($endOfDay) ? $e : $endOfDay;
                $out[$cursor->toDateString()] = ($out[$cursor->toDateString()] ?? 0) + (int) $cursor->diffInMinutes($segEnd);
                $cursor = $segEnd;
            }
        }

        return $out;
    }

    /**
     * Get total allocated minutes for a specific date from a set of time entries.
     *
     * @param  TimeEntry[]  $entries
     */
    public function totalForDate(array $entries, Carbon|CarbonImmutable|string $date): int
    {
        $dateStr = $date instanceof Carbon || $date instanceof CarbonImmutable
            ? $date->toDateString()
            : $date;

        $total = 0;

        foreach ($entries as $entry) {
            foreach ($this->allocate($entry) as $allocation) {
                if ($allocation['date'] === $dateStr) {
                    $total += $allocation['minutes'];
                }
            }
        }

        return $total;
    }
}
