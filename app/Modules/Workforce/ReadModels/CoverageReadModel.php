<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\CoverageCategory;
use App\Core\Workforce\CoverageRequirement;
use App\Core\Workforce\Employee;
use App\Core\Workforce\ScheduledActivity;
use App\Core\Workforce\Shift;
use Illuminate\Support\Carbon;

/**
 * Couverture PERSONNEL QUALIFIÉE par sous-intervalles (Smart Planning Lot A, ADR-710).
 *
 * Distingue la présence RH de la COUVERTURE OPÉRATIONNELLE : un besoin cible une CATÉGORIE (Route, Formation…).
 * À chaque sous-intervalle, on compte les employés DISTINCTS dont la catégorie EFFECTIVE contribue à celle
 * du besoin :
 *   - l'ACTIVITÉ planifiée couvrant l'intervalle (si elle a une catégorie) PRIME (shift polyvalent) ;
 *   - sinon la catégorie du SHIFT (snapshot du modèle) ;
 *   - une plage sans activité et sans catégorie de shift n'est JAMAIS comptée comme production.
 * → une formation 09-12 puis route 13-17 ne compte PAS comme route toute la journée ; 3 formations ne
 *   gonflent pas la couverture Route. Aucune pondération inventée. Rétro-compatible : un besoin sans
 *   catégorie retombe sur l'ancien comportement (toute présence éligible compte).
 *
 * Lecture seule. Balayage O(shifts·segments) borné.
 */
class CoverageReadModel
{
    /**
     * @param  array<\App\Core\Workforce\Shift>  $extraShifts  Shifts PROSPECTIFS (non persistés) injectés dans
     *   le balayage — utilisé par l'évaluation de sureffectif (ADR-719) pour comparer « avec » vs « sans »
     *   une affectation envisagée, en RÉUTILISANT exactement les mêmes règles de contribution qualifiée.
     */
    /**
     * C3.1 — `$plannedPresenceShiftIds` : shifts counted as PRESENT whatever their holder's absence — the planned
     * contribution of a replaced holder, used as the reference when a replacement is evaluated for overstaffing.
     */
    /**
     * R2.3 (Q1, G4) — `$employeeIds` : the READER's perimeter (null = the whole company). A team reader sees only the
     * needs of the teams (departments) of the people they may see, covered only by those people — never the company's
     * figures. A need without a department is company-wide : it is not in a team perimeter.
     */
    public static function forRange(int $companyId, string $from, string $to, array $extraShifts = [], array $ignoreShiftIds = [], array $plannedPresenceShiftIds = [], ?array $employeeIds = null): array
    {
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = Carbon::parse($to)->startOfDay();
        $scopeDepartments = $employeeIds === null ? null : Employee::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('id', $employeeIds ?: [-1])->whereNotNull('department_id')->distinct()->pluck('department_id')->all();

        $requirements = CoverageRequirement::withoutGlobalScopes()
            ->where('company_id', $companyId)->enabled()
            ->when($scopeDepartments !== null, fn ($q) => $q->whereIn('department_id', $scopeDepartments ?: [-1]))
            ->orderBy('priority')->orderBy('start_time')->get();

        $shifts = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)->notCancelled()
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds ?: [-1]))
            ->when($ignoreShiftIds, fn ($q) => $q->whereNotIn('id', $ignoreShiftIds))
            ->whereDate('date', '>=', $fromDate->toDateString())
            ->whereDate('date', '<=', $toDate->toDateString())
            ->get();

        if ($extraShifts) {
            $shifts = $shifts->concat($extraShifts)->values();
        }

        // Activités planifiées des shifts chargés (pour qualifier les sous-intervalles).
        $activitiesByShift = ScheduledActivity::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('shift_id', $shifts->pluck('id'))
            ->where('status', ScheduledActivity::STATUS_PLANNED)
            ->get()->groupBy('shift_id');

        $deptByEmployee = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)->pluck('department_id', 'id');

        // Lot 3 (ADR-716/717) — indisponibilités CONFIRMÉES : un salarié en congé approuvé/consommé ne
        // contribue PAS à la couverture pendant sa FENÊTRE d'absence. Une demande EN ATTENTE (pending) ne
        // retire JAMAIS la couverture. Les absences PARTIELLES (ADR-717) sont gérées par intervalle : un
        // salarié absent 09:00-13:00 ne compte pas sur 09:00-13:00 mais compte sur 13:00-17:00.
        $absences = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', [\App\Core\Workforce\LeaveRequest::STATUS_APPROVED, \App\Core\Workforce\LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', $toDate->toDateString())
            ->whereDate('date_to', '>=', $fromDate->toDateString())
            ->get();
        $absencesByEmployee = $absences->groupBy('employee_id');

        // Fenêtres d'absence confirmée d'un salarié un jour donné (plusieurs demandes possibles).
        $absentWindows = function (int $employeeId, Carbon $day) use ($absencesByEmployee): array {
            $windows = [];
            foreach ($absencesByEmployee->get($employeeId, []) as $a) {
                if ($w = $a->absentWindowOn($day)) {
                    $windows[] = $w;
                }
            }

            return $windows;
        };
        // Le salarié est-il absent pendant TOUT l'intervalle [segStart,segEnd] ? (segments découpés aux
        // bornes d'absence → un segment est soit entièrement dans une fenêtre d'absence, soit dehors.)
        $isAbsentDuring = function (int $employeeId, Carbon $segStart, Carbon $segEnd) use ($absentWindows): bool {
            foreach ($absentWindows($employeeId, $segStart->copy()->startOfDay()) as [$aStart, $aEnd]) {
                if ($aStart->lte($segStart) && $aEnd->gte($segEnd)) {
                    return true;
                }
            }

            return false;
        };

        $categories = CoverageCategory::withoutGlobalScopes()
            ->where('company_id', $companyId)->get()->keyBy('id');

        // ADR-904 — REAL coverage (today and past days) : a shift whose holder is not there (presence incident « not
        // arrived » / « presumed absence », whatever its treatment, while the fact holds) does not cover. Future days : null.
        $todayLocal = \Carbon\CarbonImmutable::now(\App\Core\Workforce\ShiftTime::companyZone($companyId))->toDateString();
        $missingShifts = \Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')
            ? \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)
                ->whereIn('type', ['not_arrived', 'presumed_absence'])->where('fact_active', true)->whereNotNull('shift_id')
                ->whereDate('local_date', '>=', $fromDate->toDateString())->whereDate('local_date', '<=', $toDate->toDateString())
                ->pluck('shift_id')->flip()
            : collect();

        $reqRows = [];
        $daily = [];
        for ($d = $fromDate->copy(); $d->lte($toDate); $d->addDay()) {
            $daily[$d->toDateString()] = ['needed' => 0, 'assigned' => 0, 'published_assigned' => 0, 'gap' => 0, 'published_gap' => 0, 'requirements' => 0, 'observed_assigned' => $d->toDateString() <= $todayLocal ? 0 : null];
        }

        foreach ($requirements as $req) {
            $catId = $req->coverage_category_id;
            for ($d = $fromDate->copy(); $d->lte($toDate); $d->addDay()) {
                if (! $req->appliesToDate($d)) {
                    continue;
                }
                $dayKey = $d->toDateString();
                $headcount = (int) $req->headcount;

                $eligible = $shifts->filter(function (Shift $s) use ($req, $d, $deptByEmployee) {
                    if (Carbon::parse($s->date)->toDateString() !== $d->toDateString()) {
                        return false;
                    }
                    if ($req->department_id !== null && (int) ($deptByEmployee[$s->employee_id] ?? 0) !== (int) $req->department_id) {
                        return false;
                    }
                    if ($req->work_location_id !== null && (int) $s->work_location_id !== (int) $req->work_location_id) {
                        return false;
                    }

                    return true;
                })->values();

                [$winStart, $winEnd] = self::window($req, $d, $eligible);

                $intervals = [];
                $minAssigned = 0;
                $maxAssigned = 0;
                $minObserved = 0;
                $minPublished = 0; // C2.2.1 — what the employees have been told (drafts out) vs the forecast (drafts in)
                $observable = $dayKey <= $todayLocal;

                if ($winStart && $winEnd && $winStart->lt($winEnd)) {
                    // Bornes d'absence confirmée des salariés éligibles ce jour → segments supplémentaires
                    // pour isoler les plages partielles (ADR-717).
                    $absenceBreaks = [];
                    foreach ($eligible as $s) {
                        foreach ($absentWindows((int) $s->employee_id, $d) as [$aStart, $aEnd]) {
                            $absenceBreaks[] = $aStart;
                            $absenceBreaks[] = $aEnd;
                        }
                    }
                    $segments = self::segments($winStart, $winEnd, $eligible, $activitiesByShift, $absenceBreaks);
                    $minAssigned = PHP_INT_MAX;
                    $minObserved = PHP_INT_MAX;
                    $minPublished = PHP_INT_MAX;
                    foreach ($segments as [$segStart, $segEnd]) {
                        $emp = [];
                        $obs = [];
                        $pub = [];
                        foreach ($eligible as $s) {
                            if (! ($s->start_at->lte($segStart) && $s->end_at->gte($segEnd))) {
                                continue;
                            }
                            // Indisponibilité confirmée pendant CET intervalle → ne compte pas (évite
                            // d'inclure un absent ET de double-compter absent + remplaçant). Partiel géré
                            // par intervalle : présent avant/après la fenêtre d'absence.
                            if (! in_array($s->id, $plannedPresenceShiftIds, true) && $isAbsentDuring((int) $s->employee_id, $segStart, $segEnd)) {
                                continue;
                            }
                            if (self::onBreak($s, $segStart, $segEnd)) {
                                continue;
                            }
                            if ($catId !== null && ! self::contributes($s, $activitiesByShift->get($s->id), $segStart, $segEnd, $catId)) {
                                continue;
                            }
                            $emp[$s->employee_id] = true;
                            if (($s->status ?? null) !== Shift::STATUS_DRAFT) {
                                $pub[$s->employee_id] = true;
                            }
                            if (! $missingShifts->has($s->id)) {
                                $obs[$s->employee_id] = true;
                            }
                        }
                        $assigned = count($emp);
                        $minObserved = min($minObserved, count($obs));
                        $minPublished = min($minPublished, count($pub));
                        $minAssigned = min($minAssigned, $assigned);
                        $maxAssigned = max($maxAssigned, $assigned);
                        $intervals[] = [
                            'start' => $segStart->toTimeString('minute'),
                            'end' => $segEnd->toTimeString('minute'),
                            'assigned' => $assigned,
                            'status' => $assigned >= $headcount ? ($assigned > $headcount ? 'over' : 'covered') : 'under',
                        ];
                    }
                    if ($minAssigned === PHP_INT_MAX) {
                        $minAssigned = 0;
                    }
                    if ($minObserved === PHP_INT_MAX) {
                        $minObserved = 0;
                    }
                    if ($minPublished === PHP_INT_MAX) {
                        $minPublished = 0;
                    }
                }

                $status = $minAssigned >= $headcount
                    ? ($maxAssigned > $headcount ? 'over' : 'covered')
                    : 'under';

                $cat = $catId ? $categories->get($catId) : null;

                $reqRows[] = [
                    'requirement_id' => $req->id,
                    'label' => $req->label,
                    'date' => $dayKey,
                    'day_of_week' => (int) $d->dayOfWeek,
                    'start_time' => $req->start_time,
                    'end_time' => $req->end_time,
                    'department_id' => $req->department_id,
                    'work_location_id' => $req->work_location_id,
                    'coverage_category_id' => $catId,
                    'category_code' => $cat?->code,
                    'category_name' => $cat?->name,
                    'category_color' => $cat?->color,
                    'priority' => $req->priority,
                    'headcount' => $headcount,
                    'assigned' => $minAssigned,
                    'peak_assigned' => $maxAssigned,
                    'gap' => $headcount - $minAssigned,
                    // C2.2.1 — published coverage (drafts excluded) : the forecast above counts the drafts
                    'published_assigned' => $minPublished,
                    'published_gap' => $headcount - $minPublished,
                    'published_status' => $minPublished >= $headcount ? 'covered' : 'under',
                    'observed_assigned' => $observable ? $minObserved : null, // ADR-904 : really there (planned minus not arrived)
                    'observed_gap' => $observable ? $headcount - $minObserved : null,
                    'status' => $status,
                    'intervals' => $intervals,
                ];

                $daily[$dayKey]['needed'] += $headcount;
                $daily[$dayKey]['assigned'] += $minAssigned;
                $daily[$dayKey]['gap'] += ($headcount - $minAssigned);
                $daily[$dayKey]['published_assigned'] += $minPublished;
                $daily[$dayKey]['published_gap'] += ($headcount - $minPublished);
                $daily[$dayKey]['requirements']++;
                if ($observable) {
                    $daily[$dayKey]['observed_assigned'] += $minObserved;
                }
            }
        }

        return [
            'requirements' => $reqRows,
            'daily' => $daily,
            'range' => ['from' => $fromDate->toDateString(), 'to' => $toDate->toDateString()],
        ];
    }

    /**
     * L'employé contribue-t-il à la catégorie $catId sur [segStart,segEnd] ?
     * Activité couvrante qualifiée PRIME ; sinon catégorie du shift ; sinon non (pas de production par défaut).
     */
    private static function contributes(Shift $s, $activities, Carbon $segStart, Carbon $segEnd, int $catId): bool
    {
        $effective = null;
        if ($activities) {
            foreach ($activities as $a) {
                if ($a->start_at->lte($segStart) && $a->end_at->gte($segEnd)) {
                    if ($a->coverage_category_id !== null) {
                        $effective = (int) $a->coverage_category_id;
                        break;
                    }
                    // Activité sans catégorie : neutralise la catégorie du shift sur ce créneau (travail qualifié autre).
                    $effective = 0;
                }
            }
        }
        if ($effective === null) {
            $effective = $s->template_snapshot['coverage_category_id'] ?? null;
            $effective = $effective !== null ? (int) $effective : null;
        }

        return $effective === $catId;
    }

    private static function window(CoverageRequirement $req, Carbon $date, $eligible): array
    {
        if (! empty($req->start_time) && ! empty($req->end_time)) {
            $start = Carbon::parse($date->toDateString().' '.substr($req->start_time, 0, 5));
            $end = Carbon::parse($date->toDateString().' '.substr($req->end_time, 0, 5));
            if ($end->lte($start)) {
                $end->addDay();
            }

            return [$start, $end];
        }
        if ($eligible->isEmpty()) {
            return [null, null];
        }

        return [Carbon::parse($eligible->pluck('start_at')->min()), Carbon::parse($eligible->pluck('end_at')->max())];
    }

    /** Découpe aux bornes des shifts, des activités (catégorie effective) ET des absences partielles. */
    private static function segments(Carbon $winStart, Carbon $winEnd, $eligible, $activitiesByShift, array $absenceBreaks = []): array
    {
        $points = [$winStart->getTimestamp(), $winEnd->getTimestamp()];
        $add = function ($ts) use (&$points, $winStart, $winEnd) {
            if ($ts > $winStart->getTimestamp() && $ts < $winEnd->getTimestamp()) {
                $points[] = $ts;
            }
        };
        foreach ($eligible as $s) {
            $add($s->start_at->getTimestamp());
            $add($s->end_at->getTimestamp());
            foreach (($activitiesByShift->get($s->id) ?? []) as $a) {
                $add($a->start_at->getTimestamp());
                $add($a->end_at->getTimestamp());
            }
        }
        foreach ($absenceBreaks as $brk) {
            $add($brk->getTimestamp());
        }
        $points = array_values(array_unique($points));
        sort($points);

        $segments = [];
        for ($i = 0; $i < count($points) - 1; $i++) {
            $segments[] = [Carbon::createFromTimestamp($points[$i]), Carbon::createFromTimestamp($points[$i + 1])];
        }

        return $segments;
    }

    private static function onBreak(Shift $s, Carbon $segStart, Carbon $segEnd): bool
    {
        $windows = $s->template_snapshot['break_windows'] ?? null;
        if (! is_array($windows)) {
            return false;
        }
        foreach ($windows as $w) {
            if (empty($w['start']) || empty($w['end'])) {
                continue;
            }
            $bStart = Carbon::parse($s->start_at->toDateString().' '.substr($w['start'], 0, 5));
            $bEnd = Carbon::parse($s->start_at->toDateString().' '.substr($w['end'], 0, 5));
            if ($bEnd->lte($bStart)) {
                $bEnd->addDay();
            }
            if ($segStart->gte($bStart) && $segEnd->lte($bEnd)) {
                return true;
            }
        }

        return false;
    }
}
