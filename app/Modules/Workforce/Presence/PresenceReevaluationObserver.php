<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * ADR-903 — business events re-evaluate the presence incidents of the employee's day right after the commit : a punch,
 * a correction, a manual entry, an approved / cancelled absence, a published / changed / cancelled / replaced shift.
 * No-op while the company's detection is not activated ; never notifies ; never breaks the business write.
 */
final class PresenceReevaluationObserver
{
    public function saved(Model $m): void
    {
        $this->schedule($m);
    }

    public function deleted(Model $m): void
    {
        $this->schedule($m);
    }

    private function schedule(Model $m): void
    {
        try {
            $targets = $this->targets($m);
        } catch (\Throwable $e) { // e.g. the P0 migration not run yet : the business write must never fail for it
            return;
        }
        if ($targets === []) {
            return;
        }
        DB::afterCommit(function () use ($targets) {
            foreach ($targets as [$companyId, $employeeId, $date]) {
                try {
                    app(PresenceIncidentDetector::class)->reevaluate($companyId, $employeeId, $date);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /** @return list<array{0: int, 1: int, 2: string}> */
    private function targets(Model $m): array
    {
        $companyId = (int) $m->company_id;
        if (! $companyId || ! DB::table('workforce_presence_detection_states')->where('company_id', $companyId)->exists()) {
            return [];
        }
        $out = [];
        if ($m instanceof TimeEntry && $m->date) {
            $d = CarbonImmutable::parse($m->date);
            $out[] = [$companyId, (int) $m->employee_id, $d->toDateString()];
            $out[] = [$companyId, (int) $m->employee_id, $d->subDay()->toDateString()]; // a night shift started the day before
        } elseif ($m instanceof Shift && $m->date) {
            $out[] = [$companyId, (int) $m->employee_id, CarbonImmutable::parse($m->date)->toDateString()];
            if ($m->replaces_shift_id && ($orig = Shift::withoutGlobalScopes()->where('company_id', $companyId)->find($m->replaces_shift_id))) {
                $out[] = [$companyId, (int) $orig->employee_id, CarbonImmutable::parse($orig->date)->toDateString()];
            }
        } elseif ($m instanceof LeaveRequest && $m->date_from && $m->date_to) {
            $from = CarbonImmutable::parse($m->date_from);
            $to = CarbonImmutable::parse($m->date_to);
            for ($d = $from, $n = 0; $d->lte($to) && $n < 62; $d = $d->addDay(), $n++) {
                $out[] = [$companyId, (int) $m->employee_id, $d->toDateString()];
            }
        }

        return $out;
    }
}
