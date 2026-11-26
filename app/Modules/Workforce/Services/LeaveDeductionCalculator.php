<?php

namespace App\Modules\Workforce\Services;

use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use Illuminate\Support\Carbon;

/**
 * Suggestion de DÉCOMPTE d'une absence (Smart Planning Lot 3 complément, ADR-717).
 *
 * Fonction PURE et documentée : à partir d'une fenêtre d'absence + du contrat, propose un décompte en
 * jours et en heures. Elle N'ARRONDIT PAS automatiquement (ex. 4 h NE deviennent PAS 0,5 jour de CP) :
 * le décompte horaire est proportionnel aux heures contractuelles journalières. La valeur reste une
 * SUGGESTION : le décideur/formulaire peut la surcharger, et c'est cette valeur transmise qui fait foi.
 * Ne modifie aucun solde historique ni aucun calcul Payroll.
 *
 * Matrice (heures contractuelles journalières = weekly_hours / jours travaillés, défaut 5) :
 *  - Jour entier (times NULL, 1 jour)            → 1,00 jour ; heures = daily.
 *  - Plusieurs jours entiers (N jours)           → N,00 jours ; heures = N × daily.
 *  - Demi-journée (preset ~ daily/2)             → fraction réelle (≈0,50) ; heures = daily/2.
 *  - Quelques heures (fenêtre h)                 → h / daily jour (NON arrondi) ; heures = h.
 *  - Période traversant plusieurs jours + bornes → somme des fenêtres jour par jour.
 */
class LeaveDeductionCalculator
{
    /** Jours travaillés par défaut si non déductible du contrat. */
    private const DEFAULT_WORKING_DAYS = 5;

    /**
     * @return array{days_count_hundredths:int, hours_count_hundredths:int, daily_hours:float}
     */
    public function suggest(
        EmploymentContract $contract,
        string $dateFrom,
        string $dateTo,
        ?string $startTime = null,
        ?string $endTime = null,
    ): array {
        $dailyHours = $this->dailyHours($contract);

        $from = Carbon::parse($dateFrom)->startOfDay();
        $to = Carbon::parse($dateTo)->startOfDay();

        // Fenêtre partielle sur une SEULE journée → décompte proportionnel aux heures.
        if ($from->equalTo($to) && ($startTime || $endTime)) {
            $hours = $this->windowHours($dateFrom, $startTime, $endTime);
            $daysHundredths = $dailyHours > 0 ? (int) round($hours / $dailyHours * 100) : 0;

            return [
                'days_count_hundredths' => $daysHundredths,
                'hours_count_hundredths' => (int) round($hours * 100),
                'daily_hours' => $dailyHours,
            ];
        }

        // Jour entier / plusieurs jours entiers (bornes partielles éventuelles sur 1er/dernier jour).
        // ADR-910 R5 (GA-17) — only the person's WORKING days are counted (was : every calendar day, a Saturday → Monday
        // absence read 3 days) : the published planning of the week when there is one, else the contractual week
        // (Monday → Friday, the same basis as the daily hours) ; a public holiday of the Market's calendar on a day
        // without planning is not counted and said. The legal counting mode (working / business days) is NOT decided
        // here (D-2) : the result stays a suggestion the decider may override, with its basis.
        $days = 0.0;
        $skipped = [];
        $methods = [];
        $working = $this->workingDays($contract, $from, $to);
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $date = $d->toDateString();
            [$isWorking, $why, $method] = $working[$date];
            $methods[$method] = true;
            if (! $isWorking) {
                $skipped[] = ['date' => $date, 'reason' => $why];

                continue;
            }
            $sTime = ($date === $from->toDateString()) ? $startTime : null;
            $eTime = ($date === $to->toDateString()) ? $endTime : null;
            if ($sTime || $eTime) {
                $hours = $this->windowHours($date, $sTime, $eTime);
                $days += $dailyHours > 0 ? $hours / $dailyHours : 0;
            } else {
                $days += 1.0;
            }
        }

        return [
            'days_count_hundredths' => (int) round($days * 100),
            'hours_count_hundredths' => (int) round($days * $dailyHours * 100),
            'daily_hours' => $dailyHours,
            'basis' => ['methods' => array_keys($methods), 'skipped' => $skipped, 'counting_mode' => 'to_validate'],
        ];
    }

    /**
     * date => [working ?, reason when not, method] — the planning of a week (published shifts) when it exists, else
     * the contractual week ; a public holiday without planning is not a working day.
     *
     * @return array<string, array{0: bool, 1: ?string, 2: string}>
     */
    private function workingDays(EmploymentContract $contract, Carbon $from, Carbon $to): array
    {
        if (! $contract->exists) { // a contract not persisted (pure computation) : the contractual week only
            $out = [];
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $out[$d->toDateString()] = $d->isWeekend() ? [false, 'rest_day', 'contract_week'] : [true, null, 'contract_week'];
            }

            return $out;
        }
        $shifts = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', $contract->company_id)->where('employee_id', $contract->employee_id)
            ->whereIn('status', [\App\Core\Workforce\Shift::STATUS_PUBLISHED, \App\Core\Workforce\Shift::STATUS_COMPLETED])
            ->whereDate('date', '>=', $from->copy()->startOfWeek()->toDateString())->whereDate('date', '<=', $to->copy()->endOfWeek()->toDateString())
            ->get(['date'])->map(fn ($s) => $s->date->toDateString())->unique()->flip();
        $plannedWeeks = $shifts->keys()->map(fn ($d) => Carbon::parse($d)->startOfWeek()->toDateString())->unique()->flip();
        $company = \App\Core\Models\Company::withoutGlobalScopes()->find($contract->company_id);
        $subdivision = $company ? app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->subdivisionFor($company, $contract) : null;
        $out = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $date = $d->toDateString();
            if ($plannedWeeks->has($d->copy()->startOfWeek()->toDateString())) {
                $out[$date] = $shifts->has($date) ? [true, null, 'planning'] : [false, 'rest_day', 'planning'];

                continue;
            }
            $holidays = $company ? \App\Core\Markets\PublicHolidays::calendarFor($company->market_key, (int) $d->year, $subdivision) : null;
            $out[$date] = $d->isWeekend() ? [false, 'rest_day', 'contract_week']
                : (isset($holidays[$date]) ? [false, 'public_holiday', 'contract_week'] : [true, null, 'contract_week']);
        }

        return $out;
    }

    /** Heures contractuelles journalières (weekly_hours / jours travaillés). */
    private function dailyHours(EmploymentContract $contract): float
    {
        $weekly = (float) ($contract->weekly_hours ?? 0);
        if ($weekly <= 0) {
            return 0.0;
        }

        return round($weekly / self::DEFAULT_WORKING_DAYS, 2);
    }

    /** Durée en heures d'une fenêtre [start,end] un jour donné ; bornes NULL = journée (0 → daily géré ailleurs). */
    private function windowHours(string $date, ?string $startTime, ?string $endTime): float
    {
        if (! $startTime && ! $endTime) {
            return 0.0;
        }
        $start = Carbon::parse($date.' '.substr($startTime ?? '00:00', 0, 5));
        $end = Carbon::parse($date.' '.substr($endTime ?? '00:00', 0, 5));
        if (! $endTime) {
            $end = Carbon::parse($date.' 00:00')->addDay();
        }
        if ($end->lte($start)) {
            return 0.0;
        }

        return round($start->diffInMinutes($end) / 60, 2);
    }
}
