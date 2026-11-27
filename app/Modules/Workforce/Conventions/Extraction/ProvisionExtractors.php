<?php

namespace App\Modules\Workforce\Conventions\Extraction;

/**
 * ADR-916 — deterministic, explainable extraction of conventional provisions from the OFFICIAL article text. Each
 * proposal carries the exact excerpts it was read from (checked against the article afterwards : an excerpt that is
 * not in the text is rejected) and a confidence ; nothing here is validated — every proposal goes to the legal review.
 *
 * Proposal : ['domain', 'rule_type', 'rule_key', 'value', 'excerpts' => list<string>, 'confidence' => float, 'extractor']
 * The population (professional category) and the scope (sub-sector annex) are read from the article's context by
 * ArticleContext, not here.
 */
final class ProvisionExtractors
{
    private const WORDS = ['un' => 1, 'une' => 1, 'deux' => 2, 'trois' => 3, 'quatre' => 4, 'cinq' => 5, 'six' => 6, 'huit' => 8, 'dix' => 10, 'douze' => 12, 'quinze' => 15];

    /** @return list<array<string, mixed>> */
    public static function all(array $article): array
    {
        $text = (string) $article['content'];
        $topics = (array) ($article['topics'] ?? []);
        $out = [];
        foreach ([self::notice(...), self::exceptionalLeave(...), self::annualLeave(...), self::overtime(...), self::rest(...), self::trial(...)] as $fn) {
            array_push($out, ...$fn($text, $topics));
        }
        if (in_array('SALAIRES', $topics, true) || preg_match('/^Coefficient$/mu', $text)) {
            array_push($out, ...SalaryTableParser::proposals($text));
        }

        return $out;
    }

    /** « délai-congé » / « préavis » : resignation and dismissal by seniority */
    public static function notice(string $text, array $topics): array
    {
        if (! in_array('PREAVIS', $topics, true) && ! preg_match('/d[ée]lai-cong[ée]|pr[ée]avis/iu', $text)) {
            return [];
        }
        $resignation = $dismissal = $excerpts = [];
        foreach (self::lines($text) as $line) {
            $d = self::duration($line, '(?:délai-congé|préavis)[^;.]*?(?:est|sera)\s+(?:fixée?\s+)?(?:de|à)\s+');
            if ($d === null) {
                continue;
            }
            $applies = preg_match('/\bpour (les (?:salariés|conducteurs|techniciens|agents|ouvriers|employés|ingénieurs|cadres)[^,;.]*)/u', $line, $m) ? trim($m[1]) : null;
            if (preg_match('/démission/u', $line)) {
                $resignation[] = array_filter(['duration' => $d, 'applies_to' => $applies]);
                $excerpts[] = $line;
            } elseif (preg_match('/licenciement/u', $line)) {
                $dismissal[] = self::seniority($line) + array_filter(['duration' => $d, 'applies_to' => $applies]);
                $excerpts[] = $line;
            } elseif (preg_match('/réciproque/u', $line)) { // one notice for both parties
                $resignation[] = array_filter(['duration' => $d, 'applies_to' => $applies]);
                $dismissal[] = ['seniority_from_months' => 0, 'seniority_to_months' => null] + array_filter(['duration' => $d, 'applies_to' => $applies]);
                $excerpts[] = $line;
            }
        }
        if ($resignation === [] && $dismissal === []) {
            return [];
        }

        return [['domain' => 'workforce_contract', 'rule_type' => 'notice_period', 'rule_key' => 'notice_period',
            'value' => ['resignation' => $resignation, 'dismissal' => $dismissal], 'excerpts' => $excerpts,
            'confidence' => count($resignation) > 1 || preg_match('/groupes? \\d+ à \\d+/u', $text) ? 0.6 : 0.9, 'extractor' => 'notice_v1',
            'note' => count($resignation) > 1 ? 'several resignation notices (specific case) : the reviewer chooses'
                : (preg_match('/groupes? \\d+ à \\d+/u', $text) ? 'durations vary by classification group' : null)]];
    }

    /** « congés exceptionnels » : one line per family event, with the seniority block it belongs to */
    public static function exceptionalLeave(string $text, array $topics): array
    {
        if (! in_array('CONGES_EXCEPTIONNELS', $topics, true) && ! preg_match('/cong[ée]s? exceptionnels?|cong[ée]s? pour [ée]v[ée]nements? familiaux/iu', $text)) {
            return [];
        }
        $events = $excerpts = [];
        $minMonths = 0;
        foreach (self::lines($text) as $line) {
            if (preg_match("/sous réserve d'avoir (\\d+) mois/iu", $line, $m)) {
                $minMonths = (int) $m[1];
            } elseif (preg_match("/sans condition d'ancienneté/iu", $line)) {
                $minMonths = 0;
            }
            if (preg_match('/^[-–•]\s*(.+?)\s*(?:\(au maximum\))?\s*:\s*(\d+|un|une|deux|trois|quatre|cinq)\s*jours?\b/iu', $line, $m)) {
                $label = trim(preg_replace('/\s*\(au maximum\)/u', '', $m[1]));
                $events[] = ['event' => self::slug($label), 'label' => $label, 'days' => self::number($m[2]), 'min_seniority_months' => $minMonths];
                $excerpts[] = $line;
            }
        }
        if ($events === []) {
            return [];
        }
        $unit = preg_match('/jours ouvr[ée]s/u', $text) ? 'worked_days' : (preg_match('/jours ouvrables/u', $text) ? 'working_days' : 'days');

        return [['domain' => 'workforce_leave', 'rule_type' => 'leave', 'rule_key' => 'exceptional_leave', 'value' => ['unit' => $unit, 'events' => $events],
            'excerpts' => $excerpts, 'confidence' => 0.9, 'extractor' => 'exceptional_leave_v1']];
    }

    public static function annualLeave(string $text, array $topics): array
    {
        if (! preg_match('/(\d+) jours?( et demi)? ouvrables par mois[^.]*?exc[ée]der (\d+) jours ouvrables/u', $text, $m)) {
            return [];
        }

        return [['domain' => 'workforce_leave', 'rule_type' => 'leave', 'rule_key' => 'annual_leave',
            'value' => ['days_per_month' => (float) $m[1] + ($m[2] ? 0.5 : 0), 'max_days' => (int) $m[3], 'unit' => 'working_days'],
            'excerpts' => [$m[0]], 'confidence' => 0.9, 'extractor' => 'annual_leave_v1']];
    }

    /** « majorées de 25 % pour les heures de la 40e à la 47e et de 50 % au-delà de la 47e » */
    public static function overtime(string $text, array $topics): array
    {
        if (! preg_match('/major[ée]es? de (\d+) ?% pour les heures de la (\d+)e à la (\d+)e et de (\d+) ?% au-delà de la (\d+)e/u', $text, $m)) {
            return [];
        }

        return [['domain' => 'workforce_payroll', 'rule_type' => 'overtime', 'rule_key' => 'overtime_premium',
            'value' => ['tiers' => [['from_hour' => (int) $m[2], 'to_hour' => (int) $m[3], 'rate_percent' => (int) $m[1]], ['from_hour' => (int) $m[5] + 1, 'rate_percent' => (int) $m[4]]]],
            'excerpts' => [$m[0]], 'confidence' => 0.8, 'extractor' => 'overtime_v1',
            'note' => preg_match('/(\d+) heures par semaine/u', $text, $w) ? "the text's weekly reference is {$w[1]} h" : null]];
    }

    /** daily / weekly rest : keys read by the working-time engine */
    public static function rest(string $text, array $topics): array
    {
        $out = [];
        foreach (['daily_rest_min_hours' => 'repos quotidien', 'weekly_rest_min_hours' => 'repos hebdomadaire'] as $key => $words) {
            if (preg_match('/'.$words.'[^.;]{0,90}?(?:d\'une durée (?:minimale )?de|d\'au moins|est de|de) (\d+) heures(?: consécutives)?/iu', $text, $m)) {
                $out[] = ['domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => $key, 'value' => ['amount' => (int) $m[1], 'unit' => 'hours'],
                    'excerpts' => [$m[0]], 'confidence' => 0.6, 'extractor' => 'rest_v1', 'note' => 'check that it is not a derogation'];
            }
        }

        return $out;
    }

    /** « La durée de la période d'essai est fixée à 1 mois pour …, et … à 2 semaines » : every duration of the sentence */
    public static function trial(string $text, array $topics): array
    {
        if (! preg_match("/durée de la période d'essai est (?:fixée à|de) [^.]*\\./u", $text, $m)) {
            return [];
        }
        preg_match_all('/(?:à|de) (\\d+|un|une|deux|trois|quatre|six) (mois|semaines?|jours?)/u', $m[0], $all, PREG_SET_ORDER);
        $durations = array_map(fn ($d) => ['value' => self::number($d[1]), 'unit' => self::unit($d[2])], $all);
        if ($durations === []) {
            return [];
        }

        return [['domain' => 'workforce_contract', 'rule_type' => 'notice_period', 'rule_key' => 'trial_period',
            'value' => count($durations) === 1 ? ['duration' => $durations[0]] : ['variants' => $durations, 'sentence' => $m[0]],
            'excerpts' => [$m[0]], 'confidence' => count($durations) === 1 ? 0.9 : 0.6, 'extractor' => 'trial_v2',
            'note' => count($durations) > 1 ? 'several durations by population in one sentence : the reviewer splits them' : null]];
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> non-empty lines (lists and paragraphs) */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\n+/u', $text)), fn ($l) => $l !== ''));
    }

    private static function duration(string $line, string $lead): ?array
    {
        if (preg_match('/'.$lead.'(\d+|un|une|deux|trois|quatre|six)\s+(semaines?|mois|jours?)/iu', $line, $m)
            || preg_match('/(?:durée du délai-congé|délai-congé|préavis)[^;.]*?(?:est|sera)\s+(?:fixée?\s+)?(?:de|à)\s+(\d+|un|une|deux|trois|quatre|six)\s+(semaines?|mois|jours?)/iu', $line, $m)) {
            return ['value' => self::number($m[1]), 'unit' => self::unit($m[2])];
        }

        return null;
    }

    /** seniority bounds of a dismissal line, in months */
    private static function seniority(string $line): array
    {
        $m2 = fn ($n, $u) => self::number($n) * (str_starts_with(mb_strtolower($u), 'an') ? 12 : 1);
        if (preg_match('/quelle que soit (?:son|leur) ancienneté/u', $line)) {
            return ['seniority_from_months' => 0, 'seniority_to_months' => null];
        }
        if (preg_match('/comprise entre (\d+) (mois|ans?) et (?:moins de )?(\d+) (mois|ans?)/u', $line, $m)) {
            return ['seniority_from_months' => $m2($m[1], $m[2]), 'seniority_to_months' => $m2($m[3], $m[4])];
        }
        if (preg_match('/moins de (\d+) (mois|ans?)/u', $line, $m)) {
            return ['seniority_from_months' => 0, 'seniority_to_months' => $m2($m[1], $m[2])];
        }
        if (preg_match("/(\\d+) (mois|ans?) (?:et plus )?d'ancienneté/u", $line, $m)) {
            return ['seniority_from_months' => $m2($m[1], $m[2]), 'seniority_to_months' => null];
        }

        return ['seniority_from_months' => null, 'seniority_to_months' => null];
    }

    public static function number(string $v): int
    {
        return ctype_digit($v) ? (int) $v : (self::WORDS[mb_strtolower($v)] ?? 0);
    }

    private static function unit(string $u): string
    {
        $u = mb_strtolower($u);

        return str_starts_with($u, 'semaine') ? 'week' : (str_starts_with($u, 'mois') ? 'month' : 'day');
    }

    public static function slug(string $label): string
    {
        return \Illuminate\Support\Str::slug($label, '_', 'fr');
    }
}
