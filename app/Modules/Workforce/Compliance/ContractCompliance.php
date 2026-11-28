<?php

namespace App\Modules\Workforce\Compliance;

use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Conventions\ConventionalParameters;
use App\Modules\Workforce\Counting\CountingRules;

/**
 * ADR-928 — the contractual controls, the SAME at contract creation and on an amendment (the resulting terms) : the
 * pay never below the validated conventional minimum of the coefficient nor the validated legal minimum wage ; a part
 * time below the validated minimum duration only with the written reason the law requires ; a days package never above
 * the validated ceiling. A rule not validated controls nothing (and claims nothing). Throws \DomainException.
 */
final class ContractCompliance
{
    public static function pay(Company $company, EmploymentContract $contract, string $date, string $type, ?int $baseCents, ?int $hourlyCents, ?float $weekly): void
    {
        $legal = CountingRules::hours(CountingRules::read($company, $contract, $date, 'weekly_hours_legal'));
        $year = fn (?float $w) => $w ? $w * 52 : null;
        $paid = $type === 'hourly' ? $hourlyCents : ($type === 'monthly' && $baseCents && $weekly ? $baseCents * 12 / $year($weekly) : null);
        if ($paid === null) {
            return;
        }
        $min = app(ConventionalParameters::class)->minimumWage($company, $contract, $contract->classification_coefficient, $date);
        if (($min['status'] ?? null) === 'applicable' && $min['cents']) {
            $minHourly = match ($min['kind']) { 'hourly' => $min['cents'], 'monthly' => $legal ? $min['cents'] * 12 / $year($legal) : null, 'annual' => $legal ? $min['cents'] / $year($legal) : null, default => null };
            if ($minHourly !== null && $paid + 0.5 < $minHourly) {
                throw new \DomainException(__('contracts.below_conventional_minimum', ['coefficient' => $contract->classification_coefficient,
                    'minimum' => number_format($minHourly / 100, 2, ',', ' '), 'reference' => $min['reference']]));
            }
        }
        $smic = CountingRules::read($company, $contract, $date, 'min_wage_hourly_cents');
        if ($smic['usable'] && is_numeric($smic['value']['amount'] ?? null) && $paid + 0.5 < (float) $smic['value']['amount']) {
            throw new \DomainException(__('contracts.below_legal_minimum_wage', ['minimum' => number_format((float) $smic['value']['amount'] / 100, 2, ',', ' '), 'reference' => $smic['reference']]));
        }
    }

    public static function partTime(Company $company, EmploymentContract $contract, string $date, ?float $weekly, ?string $derogation): void
    {
        if ($contract->work_model_key !== 'horaire' || $contract->time_basis !== 'part_time' || ! $weekly) {
            return;
        }
        $min = CountingRules::hours(CountingRules::read($company, $contract, $date, 'part_time_min_weekly_hours'));
        if ($min !== null && $weekly + 0.001 < $min && mb_strlen(trim((string) $derogation)) < 5) {
            throw new \DomainException(__('contracts.part_time_below_minimum', ['hours' => $weekly, 'minimum' => $min]));
        }
    }

    public static function forfait(Company $company, EmploymentContract $contract, string $date, ?int $days): void
    {
        if ($contract->work_model_key !== 'forfait_jours' || ! $days) {
            return;
        }
        $r = CountingRules::read($company, $contract, $date, 'forfait_days_max');
        if ($r['usable'] && is_numeric($r['value']['amount'] ?? null) && $days > (int) $r['value']['amount']) {
            throw new \DomainException(__('contracts.forfait_days_above_max', ['days' => $days, 'max' => (int) $r['value']['amount'], 'reference' => $r['reference']]));
        }
    }
}
