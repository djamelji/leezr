<?php

namespace App\Modules\Workforce\Conventions\Extraction;

/**
 * ADR-916 — reads the wage tables of an official article (as published in KALI : one cell per line) :
 *   « Coefficient » header → [Emploi] → seniority columns (« À l'embauche », « Après 6 mois », « Après 2 ans »…)
 *   then rows : coefficient line, optional job lines, one amount per seniority column (or two : annual + monthly).
 * Produces one salary-minimum proposal per table and one classification proposal (coefficients → jobs) per article.
 * Positional and strict : a row that does not have exactly the expected number of amounts ends the table.
 */
final class SalaryTableParser
{
    private const AMOUNT = '/^\d{1,3}(?:[\x{202F}\x{A0} ]\d{3})*(?:,\d+)?(?:\s*€)?$/u';

    /** @return list<array<string, mixed>> */
    public static function proposals(string $text): array
    {
        $lines = ProvisionExtractors::lines($text);
        $tables = [];
        $kind = null;
        $population = null;
        for ($i = 0; $i < count($lines); $i++) {
            $l = $lines[$i];
            $population = self::population($l) ?? $population;
            if (preg_match('/taux horaires?/iu', $l)) {
                $kind = 'hourly';
            } elseif (preg_match('/(garanties?|rémunérations?) annuelles? (garanties?|de rémunération)|rémunération annuelle garantie/iu', $l)) {
                $kind = 'annual';
            } elseif (preg_match('/salaires? mensuels?|rémunérations? mensuelles?/iu', $l)) {
                $kind = 'monthly';
            }
            if ($l !== 'Coefficient') {
                continue;
            }
            [$table, $i] = self::table($lines, $i + 1, $kind ?? 'unknown', $population);
            if ($table !== null) {
                $tables[] = $table;
            }
        }

        $out = [];
        $levels = [];
        foreach ($tables as $t) {
            $out[] = ['domain' => 'workforce_payroll', 'rule_type' => 'salary_minimum', 'rule_key' => 'salary_minimum.'.$t['kind'],
                'value' => ['kind' => $t['kind'], 'currency' => 'EUR', 'seniority_months' => $t['seniority'], 'paired_monthly' => $t['paired'], 'rows' => $t['rows']],
                'excerpts' => $t['excerpts'], 'confidence' => 0.85, 'extractor' => 'salary_table_v1', 'population_hint' => $t['population']];
            foreach ($t['rows'] as $r) {
                $levels[$r['coefficient']]['coefficient'] = $r['coefficient'];
                if ($r['job']) {
                    $levels[$r['coefficient']]['jobs'][$r['job']] = true;
                }
            }
        }
        if ($levels !== []) {
            $out[] = ['domain' => 'workforce_contract', 'rule_type' => 'classification', 'rule_key' => 'classification',
                'value' => ['levels' => array_values(array_map(fn ($l) => ['coefficient' => $l['coefficient'], 'jobs' => array_keys($l['jobs'] ?? [])], $levels))],
                'excerpts' => array_values(array_unique(array_merge(...array_map(fn ($t) => array_slice($t['excerpts'], 0, 2), $tables)))),
                'confidence' => 0.85, 'extractor' => 'salary_table_v1', 'population_hint' => $tables[0]['population'] ?? null];
        }

        return $out;
    }

    private static function table(array $lines, int $i, string $kind, ?string $population): array
    {
        $header = [];
        while ($i < count($lines) && ! self::isCoefficient($lines[$i]) && count($header) < 40) {
            $header[] = $lines[$i++];
        }
        $seniority = [];
        foreach ($header as $h) {
            if (preg_match("/^À l'embauche/u", $h)) {
                $seniority[] = 0;
            } elseif (preg_match('/^Après (\d+) (mois|ans?)/u', $h, $m)) {
                $seniority[] = (int) $m[1] * (str_starts_with($m[2], 'an') ? 12 : 1);
            }
        }
        $hasJob = in_array('Emploi', $header, true);
        $paired = (bool) preg_grep('/Paiement mensuel/u', $header);
        $n = count($seniority) * ($paired ? 2 : 1);
        if ($n === 0) {
            return [null, $i];
        }
        $rows = [];
        $excerpts = [];
        $coef = null;
        while ($i < count($lines)) {
            $l = $lines[$i];
            if (self::isCoefficient($l) && ! preg_match(self::AMOUNT, $l)) {
                $coef = $l;
                $i++;

                continue;
            }
            if ($coef === null) {
                break;
            }
            $job = null;
            if ($hasJob && ! preg_match(self::AMOUNT, $l)) {
                $job = trim(preg_replace('/\s*\[\d+\]/u', '', $l));
                $i++;
            }
            $amounts = [];
            while (count($amounts) < $n && $i < count($lines) && preg_match(self::AMOUNT, $lines[$i])) {
                $amounts[] = self::decimal($lines[$i++]);
            }
            if (count($amounts) !== $n) {
                break; // not a row of this table : the table ends here
            }
            $rows[] = ['coefficient' => $coef, 'job' => $job, 'amounts' => $paired ? ['annual' => array_values(array_filter($amounts, fn ($k) => $k % 2 === 0, ARRAY_FILTER_USE_KEY)),
                'monthly' => array_values(array_filter($amounts, fn ($k) => $k % 2 === 1, ARRAY_FILTER_USE_KEY))] : $amounts];
            $excerpts[] = $job ?? $coef;
        }

        return [$rows === [] ? null : ['kind' => $paired ? 'annual' : $kind, 'paired' => $paired, 'seniority' => $seniority, 'rows' => $rows,
            'population' => $population, 'excerpts' => array_values(array_unique(array_merge(['Coefficient'], $excerpts)))], $i - 1];
    }

    private static function isCoefficient(string $l): bool
    {
        return (bool) preg_match('/^\d{1,4}(?:[.,]\d+)?(?:\s+[A-Z]{1,4}){0,4}(?:\s+\d)?$/u', $l);
    }

    private static function decimal(string $v): string
    {
        return str_replace(',', '.', preg_replace('/[\x{202F}\x{A0} €]/u', '', $v));
    }

    /** the professional category a heading names */
    public static function population(string $l): ?string
    {
        return match (true) {
            (bool) preg_match('/ingénieurs? et cadres|personnels? cadres?/iu', $l) => 'cadre',
            (bool) preg_match('/techniciens? et agents? de maîtrise|agents? de maîtrise/iu', $l) => 'tam',
            (bool) preg_match('/personnels? employés?|annexe ii\s*:\s*employés/iu', $l) => 'employe',
            (bool) preg_match('/personnels? ouvriers?|annexe i\s*:\s*ouvriers/iu', $l) => 'ouvrier',
            default => null,
        };
    }
}
