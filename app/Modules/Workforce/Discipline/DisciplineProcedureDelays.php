<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Markets\MarketRuleSet;
use App\Core\Markets\PublicHolidays;
use App\Core\Rules\RuleValueValidator;
use Carbon\CarbonImmutable;

/**
 * ADR-962.82 (D5b1) — `workforce.discipline_procedure_delays`, read from a VALIDATED Market version only :
 *  - interview_after_convocation : null = no numeric minimum (≠ an unknown rule), else {value, unit} ;
 *  - pronounce_min_after_interview : {value, unit: working_day, basis: ouvrables} — Monday → Saturday minus the public
 *    holidays of the Market calendar ; a year without a calendar makes the check unavailable (never guessed). The
 *    earliest date is the day after the n-th « ouvrable » day following the interview (prudent reading, under review) ;
 *  - pronounce_max_after_interview : {value, unit: month|day} from the day FIXED for the interview (calendar units) ;
 *  - antecedent_invocable : {value, unit: year|month}.
 */
final class DisciplineProcedureDelays implements RuleValueValidator
{
    public const KEYS = ['interview_after_convocation', 'pronounce_min_after_interview', 'pronounce_max_after_interview', 'antecedent_invocable'];

    public function validate(array $value): void
    {
        $errors = [];
        foreach (self::KEYS as $k) {
            if (! array_key_exists($k, $value)) {
                $errors[] = $k.' : missing';

                continue;
            }
            $v = $value[$k];
            if ($v === null && $k === 'interview_after_convocation') {
                continue; // explicitly : no numeric minimum
            }
            $units = $k === 'pronounce_min_after_interview' ? ['working_day'] : ['day', 'month', 'year'];
            if (! is_array($v) || ! is_int($v['value'] ?? null) || $v['value'] < 0 || ! in_array($v['unit'] ?? null, $units, true)
                || ($k === 'pronounce_min_after_interview' && ($v['basis'] ?? null) !== 'ouvrables')) {
                $errors[] = $k.' : invalid';
            }
        }
        if ($errors) {
            throw new \InvalidArgumentException(__('market_rules.catalog_invalid', ['entries' => implode(' ; ', $errors)]));
        }
    }

    /** @return array{version_id: int, value: array<string, mixed>}|null the validated rule in force, or null */
    public static function rule(?string $marketKey, ?string $at = null): ?array
    {
        $m = $marketKey ? MarketRuleSet::applicable($marketKey, 'workforce', 'discipline_procedure_delays', $at ?? now()->toDateString()) : null;
        if (! $m || $m->effectiveReviewStatus() !== 'validated') {
            return null;
        }
        $value = (array) ($m->reviewed_value ?? $m->value);
        try {
            (new self)->validate($value);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return ['version_id' => (int) $m->id, 'value' => $value];
    }

    /** The earliest date a sanction may be pronounced after the interview, or null when the calendar is missing. */
    public static function earliest(string $interviewOn, int $workingDays, string $marketKey): ?string
    {
        $d = CarbonImmutable::parse($interviewOn);
        $counted = 0;
        for ($i = 0; $counted < $workingDays && $i < 60; $i++) {
            $d = $d->addDay();
            $calendar = PublicHolidays::calendarFor($marketKey, $d->year);
            if ($calendar === null) {
                return null; // no calendar for that year : unavailable, said
            }
            if ($d->dayOfWeekIso <= 6 && ! isset($calendar[$d->toDateString()])) {
                $counted++;
            }
        }

        return $d->addDay()->toDateString();
    }

    /** @param  array{value: int, unit: string}  $delay */
    public static function add(string $date, array $delay): string
    {
        $d = CarbonImmutable::parse($date);

        return (match ($delay['unit']) {
            'day' => $d->addDays($delay['value']),
            'month' => $d->addMonthsNoOverflow($delay['value']),
            'year' => $d->addYearsNoOverflow($delay['value']),
        })->toDateString();
    }
}
