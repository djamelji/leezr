<?php

namespace App\Modules\Platform\Markets\Law;

/**
 * ADR-925 — the French labour code as Market rule proposals : for each rule, the official articles it is read from, the
 * value extracted from THEIR text (every number comes from an excerpt that must appear verbatim in the article), its unit,
 * how it combines with agreements (articulation), its conditions and exceptions. A data adapter of the FR Market — no
 * engine tests a country. Nothing here is a validated rule : every proposal goes to the existing legal review.
 *
 * Articulation (priority between law, agreements and conventions), from the articles themselves :
 *   public_order  — no agreement may depart from it ;
 *   supplementary — « à défaut d'accord » : applies only when no applicable agreement provides otherwise ;
 *   floor / ceiling — an agreement may only be more protective (higher minimum / lower maximum).
 */
final class FrLabourCode
{
    /** @return list<array{rule_key: string, domain: string, articles: list<string>, extract: \Closure, articulation: array, unit: string, conditions: string, exceptions: list<string>, controls: list<string>, hold?: string}> */
    public static function definitions(): array
    {
        $n = fn (string $words) => self::number($words);

        return [
            self::def('weekly_hours_legal', ['L3121-27'], function ($t) use ($n) {
                return ($m = self::match($t['L3121-27'], '/est fixée à ([a-zà-ü\- ]+?) heures par semaine/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['L3121-27' => $m[0]]] : null;
            }, ['amount' => 'public_order'], 'hours', 'Salariés à temps complet ; seuil de déclenchement des heures supplémentaires.', ['Durée considérée comme équivalente (décret, accord de branche étendu)'], ['payroll']),

            self::def('daily_hours_max', ['L3121-18'], function ($t) use ($n) {
                return ($m = self::match($t['L3121-18'], '/ne peut excéder ([a-zà-ü\- ]+?) heures/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['L3121-18' => $m[0]]] : null;
            }, ['amount' => 'ceiling'], 'hours', 'Travail effectif par jour et par salarié.', ['Dérogation de l\'inspecteur du travail', 'Urgence', 'Accord collectif : jusqu\'à 12 h (L3121-19)'], ['planning', 'time']),

            self::def('weekly_hours_max', ['L3121-20'], function ($t) use ($n) {
                return ($m = self::match($t['L3121-20'], '/durée maximale hebdomadaire de travail est de ([a-zà-ü\- ]+?) heures/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['L3121-20' => $m[0]]] : null;
            }, ['amount' => 'ceiling'], 'hours', 'Au cours d\'une même semaine.', ['Circonstances exceptionnelles : jusqu\'à 60 h sur autorisation (L3121-21)'], ['planning', 'time']),

            self::def('weekly_hours_avg_max', ['L3121-22'], function ($t) use ($n) {
                return ($m = self::match($t['L3121-22'], '/période quelconque de ([a-zà-ü\- ]+?) semaines consécutives ne peut dépasser ([a-zà-ü\- ]+?) heures/'))
                    ? [['amount' => $n($m[2]), 'weeks' => $n($m[1]), 'unit' => 'hours'], ['L3121-22' => $m[0]]] : null;
            }, ['amount' => 'ceiling'], 'hours', 'Moyenne sur toute période de 12 semaines consécutives.', ['Accord d\'entreprise ou de branche : jusqu\'à 46 h (L3121-23)', 'Autorisation administrative (L3121-24, L3121-25)'], ['planning']),

            self::def('break_after_hours', ['L3121-16'], function ($t) use ($n) {
                return ($m = self::match($t['L3121-16'], '/atteint ([a-zà-ü\- ]+?) heures, le salarié bénéficie d\'un temps de pause d\'une durée minimale de ([a-zà-ü\- ]+?) minutes/'))
                    ? [['amount' => $n($m[1]), 'unit' => 'hours', 'break_min' => $n($m[2]), 'break_unit' => 'minutes'], ['L3121-16' => $m[0]]] : null;
            }, ['amount' => 'public_order', 'break_min' => 'floor'], 'minutes', 'Dès 6 h de travail quotidien, pause consécutive.', ['Un accord peut prévoir une pause plus longue'], ['planning', 'time']),

            self::def('rest_daily_min', ['L3131-1'], function ($t) use ($n) {
                return ($m = self::match($t['L3131-1'], '/repos quotidien d\'une durée minimale de ([a-zà-ü\- ]+?) heures consécutives/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['L3131-1' => $m[0]]] : null;
            }, ['amount' => 'floor'], 'hours', 'Entre deux journées de travail.', ['Dérogations par accord ou décret (L3131-2, L3131-3)', 'Urgence'], ['planning', 'time']),

            self::def('rest_weekly_min', ['L3132-2', 'L3131-1'], function ($t) use ($n) {
                $a = self::match($t['L3132-2'], '/durée minimale de ([a-zà-ü\- ]+?) heures consécutives auxquelles s\'ajoutent les heures consécutives de repos quotidien/');
                $b = self::match($t['L3131-1'], '/repos quotidien d\'une durée minimale de ([a-zà-ü\- ]+?) heures consécutives/');

                return $a && $b ? [['amount' => $n($a[1]) + $n($b[1]), 'unit' => 'hours'], ['L3132-2' => $a[0], 'L3131-1' => $b[0]]] : null;
            }, ['amount' => 'floor'], 'hours', '24 h consécutives + le repos quotidien.', ['Dérogations au repos dominical (L3132-4 et s.)'], ['planning']),

            self::def('work_days_week_max', ['L3132-1'], function ($t) use ($n) {
                return ($m = self::match($t['L3132-1'], '/plus de ([a-zà-ü\- ]+?) jours par semaine/')) ? [['amount' => $n($m[1]), 'unit' => 'days'], ['L3132-1' => $m[0]]] : null;
            }, ['amount' => 'public_order'], 'days', 'Par semaine civile, pour un même salarié.', [], ['planning']),

            self::def('overtime_scale', ['L3121-36', 'L3121-27', 'L3121-33'], function ($t) use ($n) {
                $a = self::match($t['L3121-36'], '/majoration de salaire de (\d+) ?% pour chacune des ([a-zà-ü\- ]+?) premières heures supplémentaires\. Les heures suivantes donnent lieu à une majoration de (\d+) ?%/');
                $b = self::match($t['L3121-27'], '/est fixée à ([a-zà-ü\- ]+?) heures par semaine/');
                $f = self::match($t['L3121-33'], '/Ce taux ne peut être inférieur à (\d+) ?%/');
                if (! $a || ! $b || ! $f) {
                    return null;
                }
                $base = $n($b[1]);
                $first = $n($a[2]);

                return [['tranches' => [['from_hours' => $base, 'to_hours' => $base + $first, 'rate_bps' => (int) $a[1] * 100], ['from_hours' => $base + $first, 'to_hours' => null, 'rate_bps' => (int) $a[3] * 100]],
                    'floor_rate_bps' => (int) $f[1] * 100], ['L3121-36' => $a[0], 'L3121-27' => $b[0], 'L3121-33' => $f[0]]];
            }, ['tranches' => 'supplementary', 'floor_rate_bps' => 'public_order'], 'percent', 'À défaut d\'accord d\'entreprise ou, à défaut, de branche fixant d\'autres taux (jamais moins de 10 %).', ['Durée considérée comme équivalente : seuil propre', 'Remplacement par un repos compensateur (L3121-33 II)'], ['payroll']),

            self::def('overtime_annual_quota', ['D3121-24'], function ($t) use ($n) {
                return ($m = self::match($t['D3121-24'], '/contingent annuel d\'heures supplémentaires est fixé à ([a-zà-ü\- ]+?) heures par salarié/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['D3121-24' => $m[0]]] : null;
            }, ['amount' => 'supplementary'], 'hours', 'À défaut d\'accord fixant le contingent, par salarié et par an.', ['Salariés en forfait annuel en heures (L3121-56)'], []),

            self::def('overtime_compensatory_rest', ['L3121-38'], function ($t) {
                $m = self::match($t['L3121-38'], '/fixée à (\d+) ?% des heures supplémentaires accomplies au-delà du contingent annuel .{0,60}?pour les entreprises de vingt salariés au plus, et à (\d+) ?% de ces mêmes heures pour les entreprises de plus de vingt salariés/');

                return $m ? [['beyond_quota' => [['max_headcount' => 20, 'percent' => (int) $m[1]], ['min_headcount' => 21, 'percent' => (int) $m[2]]]], ['L3121-38' => $m[0]]] : null;
            }, ['beyond_quota' => 'floor'], 'percent', 'Heures au-delà du contingent annuel ; effectif selon L130-1 CSS.', [], []),

            self::def('complementary_hours_scale', ['L3123-29'], function ($t) {
                $m = self::match($t['L3123-29'], '/est de (\d+) ?% pour chacune des heures complémentaires accomplies dans la limite du dixième des heures prévues au contrat de travail et de (\d+) ?% pour chacune des heures accomplies entre le dixième et le tiers/');

                return $m ? [['tranches' => [['up_to_percent' => 10, 'rate_bps' => (int) $m[1] * 100], ['up_to_percent' => 33, 'rate_bps' => (int) $m[2] * 100]]], ['L3123-29' => $m[0]]] : null;
            }, ['tranches' => 'supplementary'], 'percent', 'Salariés à temps partiel, à défaut de stipulation conventionnelle (L3123-21).', [], ['payroll']),

            self::def('complementary_hours_max_percent', ['L3123-28'], function ($t) {
                return ($m = self::match($t['L3123-28'], '/ne peut être supérieur au dixième de la durée hebdomadaire ou mensuelle de travail prévue dans son contrat/')) ? [['amount' => 10, 'unit' => 'percent'], ['L3123-28' => $m[0]]] : null;
            }, ['amount' => 'supplementary'], 'percent', 'À défaut d\'accord : 1/10 de la durée contractuelle (un accord peut aller jusqu\'au tiers).', [], []),

            self::def('part_time_min_weekly_hours', ['L3123-27'], function ($t) use ($n) {
                return ($m = self::match($t['L3123-27'], '/fixée à ([a-zà-ü\- ]+?) heures par semaine/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['L3123-27' => $m[0]]] : null;
            }, ['amount' => 'supplementary'], 'hours', 'À défaut d\'accord de branche étendu (L3123-19).', ['Demande écrite et motivée du salarié', 'Étudiants de moins de 26 ans', 'Particuliers employeurs'], []),

            self::def('night_work_window', ['L3122-20', 'L3122-2'], function ($t) {
                $m = self::match($t['L3122-20'], '/tout travail accompli entre (\d+) heures et (\d+) heures est considéré comme du travail de nuit/');

                return $m ? [['start' => sprintf('%02d:00', (int) $m[1]), 'end' => sprintf('%02d:00', (int) $m[2])], ['L3122-20' => $m[0]]] : null;
            }, ['start' => 'company_config', 'end' => 'company_config'], 'time', 'À défaut de convention ou d\'accord (au moins 9 h consécutives incluant minuit–5 h, entre 21 h et 7 h : L3122-2).', ['Activités de L3122-3 : minuit–7 h'], ['time']),

            self::def('night_worker_threshold', ['L3122-5', 'L3122-23'], function ($t) use ($n) {
                $a = self::match($t['L3122-5'], '/au moins ([a-zà-ü\- ]+?) fois par semaine, selon son horaire de travail habituel, au moins ([a-zà-ü\- ]+?) heures de travail de nuit quotidiennes/');
                $b = self::match($t['L3122-23'], '/fixé à ([a-zà-ü\- ]+?) heures sur une période de référence de ([a-zà-ü\- ]+?) mois consécutifs/');

                return $a && $b ? [['times_per_week' => $n($a[1]), 'daily_night_hours' => $n($a[2]), 'period_hours' => $n($b[1]), 'period_months' => $n($b[2])], ['L3122-5' => $a[0], 'L3122-23' => $b[0]]] : null;
            }, ['period_hours' => 'supplementary'], 'hours', 'Travailleur de nuit : l\'un ou l\'autre critère.', [], []),

            self::def('night_daily_hours_max', ['L3122-6'], function ($t) use ($n) {
                return ($m = self::match($t['L3122-6'], '/travailleur de nuit ne peut excéder ([a-zà-ü\- ]+?) heures/')) ? [['amount' => $n($m[1]), 'unit' => 'hours'], ['L3122-6' => $m[0]]] : null;
            }, ['amount' => 'ceiling'], 'hours', 'Travailleurs de nuit.', ['Accord (L3122-17)', 'Autorisation de l\'inspecteur du travail'], []),

            self::def('night_weekly_hours_avg_max', ['L3122-7'], function ($t) use ($n) {
                $m = self::match($t['L3122-7'], '/période de ([a-zà-ü\- ]+?) semaines consécutives, ne peut dépasser ([a-zà-ü\- ]+?) heures/');

                return $m ? [['amount' => $n($m[2]), 'weeks' => $n($m[1]), 'unit' => 'hours'], ['L3122-7' => $m[0]]] : null;
            }, ['amount' => 'ceiling'], 'hours', 'Travailleurs de nuit, moyenne sur 12 semaines.', ['Accord : jusqu\'à 44 h (L3122-18)'], []),

            self::def('night_work_premium', ['L3122-8'], function ($t) {
                $m = self::match($t['L3122-8'], '/sous forme de repos compensateur et, le cas échéant, sous forme de compensation salariale/');

                return $m ? [['applicable' => false, 'rate_bps' => 0, 'counterpart' => 'compensatory_rest'], ['L3122-8' => $m[0]]] : null;
            }, ['rate_bps' => 'supplementary'], 'percent', 'La loi n\'impose aucune majoration de salaire : contrepartie obligatoire en repos pour les travailleurs de nuit ; une compensation salariale n\'existe que si un accord la prévoit.', [], ['payroll']),

            self::def('sunday_rest', ['L3132-3'], function ($t) {
                return ($m = self::match($t['L3132-3'], '/le repos hebdomadaire est donné le dimanche/')) ? [['day' => 'sunday'], ['L3132-3' => $m[0]]] : null;
            }, ['day' => 'public_order'], 'day', 'Dans l\'intérêt des salariés.', ['Dérogations permanentes ou temporaires (L3132-12 et s.)'], []),

            self::def('sunday_work_premium', ['L3132-27'], function ($t) {
                $m = self::match($t['L3132-27'], '/perçoit une rémunération au moins égale au double de la rémunération normalement due/');

                return $m ? [['applicable' => false, 'rate_bps' => 0, 'exceptions' => [['case' => 'mayor_sundays', 'rate_bps' => 10000, 'compensatory_rest' => true, 'reference' => 'L3132-27']]], ['L3132-27' => $m[0]]] : null;
            }, ['rate_bps' => 'supplementary'], 'percent', 'Aucune majoration générale du travail du dimanche dans la loi ; elle dépend de la dérogation (accord, décision) ou de la convention.', ['Dimanches du maire : rémunération au moins double + repos (L3132-27)'], ['payroll']),

            self::def('holiday_may_first_off', ['L3133-4'], function ($t) {
                return ($m = self::match($t['L3133-4'], '/1er mai est jour férié et chômé/')) ? [['date' => '05-01'], ['L3133-4' => $m[0]]] : null;
            }, ['date' => 'public_order'], 'day', 'Seul jour férié obligatoirement chômé.', ['Établissements ne pouvant interrompre le travail (L3133-6)'], []),

            self::def('holiday_work_premium', ['L3133-6'], function ($t) {
                $m = self::match($t['L3133-6'], '/les salariés occupés le 1er mai ont droit, en plus du salaire correspondant au travail accompli, à une indemnité égale au montant de ce salaire/');

                return $m ? [['applicable' => false, 'rate_bps' => 0, 'exceptions' => [['date' => '05-01', 'rate_bps' => 10000, 'reference' => 'L3133-6']]], ['L3133-6' => $m[0]]] : null;
            }, ['rate_bps' => 'supplementary'], 'percent', 'Les jours fériés autres que le 1er mai n\'ouvrent aucune majoration légale ; le 1er mai travaillé est payé double.', ['Convention ou accord plus favorable'], ['payroll']),

            self::def('forfait_days_max', ['L3121-64'], function ($t) use ($n) {
                return ($m = self::match($t['L3121-64'], '/dans la limite de ([a-zà-ü\- ]+?) jours s\'agissant du forfait en jours/')) ? [['amount' => $n($m[1]), 'unit' => 'days'], ['L3121-64' => $m[0]]] : null;
            }, ['amount' => 'ceiling'], 'days', 'Forfait annuel en jours prévu par accord.', ['Renonciation à des jours de repos (L3121-59)'], []),

            // ADR-926 — paid leave in its legal unit (« ouvrables ») ; the companies counting in « ouvrés » receive the
            // equivalent by their organisation (PaidLeaveRules) — never a second figure published here
            self::def('annual_leave_days', ['L3141-3'], function ($t) use ($n) {
                $m = self::match($t['L3141-3'], '/congé de deux jours et demi ouvrables par mois de travail effectif .{0,90}?ne peut excéder ([a-zà-ü\- ]+?) jours ouvrables/');

                return $m ? [['amount' => $n($m[1]), 'unit' => 'days', 'basis' => 'ouvrables', 'days_per_month' => 2.5], ['L3141-3' => $m[0]]] : null;
            }, ['amount' => 'floor'], 'days', 'Par mois de travail effectif chez le même employeur ; 4 semaines ou 24 jours de travail = un mois (L3141-4) ; temps partiel : mêmes droits.', ['Majoration par accord : âge, ancienneté, handicap (L3141-10)'], ['leave_accrual', 'leave_request']),

            self::def('leave_reference_period', ['R3141-4'], function ($t) {
                $m = self::match($t['R3141-4'], '/le point de départ de la période prise en compte pour le calcul du droit au congé est fixé au 1er juin de chaque année/');

                return $m ? [['start' => '06-01'], ['R3141-4' => $m[0]]] : null;
            }, ['start' => 'supplementary'], 'date', 'À défaut d\'accord (L3141-10).', ['Professions affiliées à une caisse de congés : 1er avril'], ['leave_accrual']),

            // ADR-928 — the legal minimum notice of a dismissal (not for gross misconduct) by seniority ; below 6 months : none set by law
            self::def('dismissal_notice_min', ['L1234-1'], function ($t) use ($n) {
                $a = self::match($t['L1234-1'], '/comprise entre six mois et moins de deux ans, à un préavis d\'(un) mois/');
                $b = self::match($t['L1234-1'], '/d\'au moins deux ans, à un préavis de ([a-zà-ü\- ]+?) mois/');
                $g = self::match($t['L1234-1'], '/Lorsque le licenciement n\'est pas motivé par une faute grave/');

                return $a && $b && $g ? [['tiers' => [['from_months' => 6, 'to_months' => 24, 'months' => $n($a[1])], ['from_months' => 24, 'to_months' => null, 'months' => $n($b[1])]], 'not_for' => ['gross_misconduct']],
                    ['L1234-1' => $b[0]]] : null; // one grounded excerpt per article ; the three sentences are matched above
            }, ['tiers' => 'floor'], 'months', 'Licenciement (hors faute grave) ; la convention, le contrat ou l\'usage peuvent être plus favorables.', ['Moins de 6 mois : convention, accord ou usage'], ['end_of_contract']),

            // ADR-926.1 — the acquired right is rounded UP to a whole day once, when the acquisition period is closed
            self::def('leave_rounding', ['L3141-7'], function ($t) {
                $m = self::match($t['L3141-7'], '/n\'est pas un nombre entier, la durée du congé est portée au nombre entier immédiatement supérieur/');

                return $m ? [['mode' => 'ceil_whole_day', 'when' => 'acquisition_period_end'], ['L3141-7' => $m[0]]] : null;
            }, ['mode' => 'public_order'], 'days', 'Sur le droit acquis de la période de référence.', [], ['leave_accrual']),

            // which absences acquire, reduce or suspend : the Leezr categories mapped on L3141-5 (to be confirmed by the reviewer)
            self::def('leave_accrual_suspension', ['L3141-5', 'L3141-5-1', 'L3141-6'], function ($t) use ($n) {
                $a = self::match($t['L3141-5'], '/1° Les périodes de congé payé ; 2° Les périodes de congé de maternité, de paternité et d\'accueil de l\'enfant et d\'adoption/');
                $b = self::match($t['L3141-5'], '/5° Les périodes pendant lesquelles l\'exécution du contrat de travail est suspendue pour cause d\'accident du travail ou de maladie professionnelle/');
                $c = self::match($t['L3141-5-1'], '/est de ([a-zà-ü\- ]+?) jours ouvrables par mois, dans la limite d\'une attribution, à ce titre, de ([a-zà-ü\- ]+?) jours ouvrables par période de référence/');
                $d = self::match($t['L3141-6'], '/ne peut avoir pour effet d\'entraîner une réduction de ses droits à congé plus que proportionnelle à la durée de cette absence/');

                return $a && $b && $c && $d ? [['categories' => ['personal', 'unauthorized', 'other'],
                    'reduced' => [['category' => 'sickness', 'days_per_month' => $n($c[1]), 'basis' => 'ouvrables', 'reference_period_cap' => $n($c[2])]],
                    'assimilated' => ['paid_leave', 'family_event', 'work_accident', 'commute_accident', 'authorized', 'training', 'medical_appointment']],
                    ['L3141-5' => $a[0], 'L3141-5-1' => $c[0], 'L3141-6' => $d[0]]] : null;
            }, ['categories' => 'floor'], 'days', 'Absences assimilées (congés, maternité/paternité/adoption, AT/MP) : acquisition entière ; maladie non professionnelle : 2 jours ouvrables par mois, 24 au plus par période ; autres absences : réduction proportionnelle seulement.', ['Stipulations conventionnelles plus favorables'], ['leave_accrual']),

            // ADR-942 (ADR-937 P2-B) — end-of-contract amounts, each value READ from the official text (never typed) :
            // the legal dismissal indemnity : eligibility (8 months, not for gross misconduct), the two fractions, the reference salary
            self::def('dismissal_indemnity_legal', ['L1234-9', 'R1234-2', 'R1234-4', 'L1234-11'], function ($t) use ($n) {
                $a = self::match($t['L1234-9'], '/compte ([0-9]+|[a-zà-ü\- ]+?) mois d\'ancienneté ininterrompus au service du même employeur, a droit, sauf en cas de faute grave/');
                $b = self::match($t['R1234-2'], '/Un (quart) de mois de salaire par année d\'ancienneté pour les années jusqu\'à ([a-zà-ü\- ]+?) ans ; 2° Un (tiers) de mois de salaire par année d\'ancienneté pour les années à partir de ([a-zà-ü\- ]+?) ans/');
                $c = self::match($t['R1234-4'], '/selon la formule la plus avantageuse pour le salarié : 1° Soit la moyenne mensuelle des ([a-zà-ü\- ]+?) derniers mois précédant le licenciement.*?2° Soit le tiers des ([a-zà-ü\- ]+?) derniers mois/');
                $d = self::match($t['L1234-11'], '/la période de suspension n\'entre pas en compte pour la détermination de la durée d\'ancienneté exigée/');
                $frac = ['quart' => [1, 4], 'tiers' => [1, 3]];

                return $a && $b && $c && $d ? [['min_seniority_months' => $n($a[1]), 'not_for' => ['gross_misconduct'],
                    'tiers' => [['from_years' => 0, 'to_years' => $n($b[2]), 'numerator' => $frac[$b[1]][0], 'denominator' => $frac[$b[1]][1]],
                        ['from_years' => $n($b[4]), 'to_years' => null, 'numerator' => $frac[$b[3]][0], 'denominator' => $frac[$b[3]][1]]],
                    'reference_salary' => ['average_months' => $n($c[1]), 'third_of_last_months' => $n($c[2]), 'retain' => 'higher'],
                    'suspension_excluded_from_eligibility' => true],
                    ['L1234-9' => $a[0], 'R1234-2' => $b[0], 'R1234-4' => $c[0], 'L1234-11' => $d[0]]] : null;
            }, ['tiers' => 'floor'], 'months', 'CDI licencié (hors faute grave) ; ancienneté ininterrompue ; la convention, le contrat ou l\'usage peuvent être plus favorables.', ['Faute grave ou lourde', 'Indemnité conventionnelle plus favorable'], ['end_of_contract']),

            // the paid-leave indemnity : one tenth of the gross pay of the reference period, never below the pay maintained
            self::def('paid_leave_indemnity', ['L3141-24', 'L3141-28'], function ($t) {
                $a = self::match($t['L3141-24'], '/ouvre droit à une indemnité égale au (dixième) de la rémunération brute totale perçue par le salarié au cours de la période de référence/');
                $b = self::match($t['L3141-24'], '/ne peut être inférieure au montant de la rémunération qui aurait été perçue pendant la période de congé si le salarié avait continué à travailler/');

                return $a && $b ? [['tenth' => ['numerator' => 1, 'denominator' => 10], 'floor' => 'maintained_pay', 'retain' => 'higher', 'prorata' => 'days_due'],
                    ['L3141-24' => $a[0]]] : null;
            }, ['tenth' => 'floor'], 'cents', 'Congés acquis et non pris à la rupture ; comparer le dixième et le maintien de salaire, retenir le plus favorable.', ['Caisse de congés payés (BTP, spectacle…)'], ['end_of_contract']),

            // the end of fixed-term indemnity and its legal exceptions
            self::def('end_of_fixed_term_indemnity', ['L1243-8', 'L1243-10'], function ($t) use ($n) {
                $a = self::match($t['L1243-8'], '/Cette indemnité est égale à ([0-9]+) % de la rémunération totale brute versée au salarié/');
                $b = self::match($t['L1243-10'], '/L\'indemnité de fin de contrat n\'est pas due/');

                return $a && $b ? [['percent' => (int) $a[1], 'base' => 'total_gross_paid', 'not_when_followed_by_cdi' => true,
                    'exceptions' => ['seasonal_or_usage', 'student_holidays', 'refused_cdi', 'early_end_employee_misconduct_force_majeure']],
                    ['L1243-8' => $a[0], 'L1243-10' => $b[0]]] : null;
            }, ['percent' => 'floor'], 'percent', 'Fin de CDD non suivie d\'un CDI.', ['Contrat saisonnier ou d\'usage (sauf convention)', 'Jeune pendant ses vacances scolaires', 'Refus d\'un CDI équivalent', 'Rupture anticipée à l\'initiative du salarié, faute grave, force majeure'], ['end_of_contract']),

            // the notice indemnity when the notice is not worked (not for gross misconduct)
            self::def('notice_indemnity', ['L1234-5'], function ($t) {
                $a = self::match($t['L1234-5'], '/Lorsque le salarié n\'exécute pas le préavis, il a droit, sauf s\'il a commis une faute grave, à une indemnité compensatrice/');
                $b = self::match($t['L1234-5'], '/n\'entraîne aucune diminution des salaires et avantages que le salarié aurait perçus s\'il avait accompli son travail jusqu\'à l\'expiration du préavis, indemnité de congés payés comprise/');

                return $a && $b ? [['not_for' => ['gross_misconduct'], 'basis' => 'pay_until_notice_end', 'includes_paid_leave' => true], ['L1234-5' => $a[0]]] : null;
            }, ['basis' => 'floor'], 'cents', 'Préavis non exécuté (dispense par l\'employeur) ; montant des salaires et avantages jusqu\'au terme du préavis.', ['Faute grave'], ['end_of_contract']),

            // the mutual termination : indemnity at least the legal dismissal indemnity ; end not before the day after the approval
            self::def('conventional_break', ['L1237-13', 'L1237-14'], function ($t) use ($n) {
                $a = self::match($t['L1237-13'], '/ne peut pas être inférieur à celui de l\'indemnité prévue à l\'article L\. 1234-9/');
                $b = self::match($t['L1237-13'], '/ne peut intervenir avant le lendemain du jour de l\'homologation/');
                $c = self::match($t['L1237-13'], '/dispose d\'un délai de ([a-zà-ü\- ]+?) jours calendaires pour exercer son droit de rétractation/');

                return $a && $b && $c ? [['minimum' => 'dismissal_indemnity_legal', 'end_not_before' => 'day_after_homologation', 'retraction_days' => $n($c[1])],
                    ['L1237-13' => $b[0]]] : null;
            }, ['minimum' => 'floor'], 'cents', 'Rupture conventionnelle homologuée ; indemnité spécifique au moins égale à l\'indemnité légale de licenciement.', ['Indemnité conventionnelle de licenciement plus favorable (ANI)'], ['end_of_contract']),

            // ADR-943 — the compulsory rest earned beyond the overtime quota and not taken at the end of the contract : paid as salary
            self::def('compensatory_rest_indemnity', ['D3121-23'], function ($t) {
                $a = self::match($t['D3121-23'], '/dont le contrat de travail prend fin avant qu\'il ait pu bénéficier de la contrepartie obligatoire en repos à laquelle il a droit .{0,120}?reçoit une indemnité en espèces dont le montant correspond à ses droits acquis/');
                $b = self::match($t['D3121-23'], '/Cette indemnité a le caractère de salaire/');

                return $a && $b ? [['basis' => 'acquired_rest_not_taken', 'nature' => 'salary'], ['D3121-23' => $a[0]]] : null;
            }, ['basis' => 'public_order'], 'hours', 'Contrepartie obligatoire en repos acquise (au-delà du contingent annuel) et non prise à la fin du contrat.', [], ['end_of_contract']),

            // ADR-943 (ADR-937 P3) — the documents handed at the end of the contract and what the law says they contain
            self::def('exit_documents', ['L1234-19', 'D1234-6', 'L1234-20', 'D1234-7', 'R1234-9'], function ($t) use ($n) {
                $a = self::match($t['L1234-19'], '/A l\'expiration du contrat de travail, l\'employeur délivre au salarié un certificat/');
                $b = self::match($t['D1234-6'], '/contient exclusivement les mentions suivantes : 1° La date d\'entrée du salarié et celle de sa sortie ; 2° La nature de l\'emploi ou des emplois successivement occupés et les périodes pendant lesquelles ces emplois ont été tenus/');
                $c = self::match($t['L1234-20'], '/fait l\'inventaire des sommes versées au salarié lors de la rupture du contrat de travail\. Le reçu pour solde de tout compte peut être dénoncé dans les ([a-zà-ü\- ]+?) mois qui suivent sa signature/');
                $d = self::match($t['D1234-7'], '/est établi en (double) exemplaire\. Mention en est faite sur le reçu/');
                $e = self::match($t['R1234-9'], '/Les employeurs d\'au moins ([a-zà-ü\- ]+?) salariés effectuent cette transmission à l\'opérateur France Travail par voie électronique/');

                return $a && $b && $c && $d && $e ? [[
                    'work_certificate' => ['mentions' => ['entry_date', 'exit_date', 'jobs_and_periods'], 'exclusive' => true],
                    'settlement_receipt' => ['content' => 'sums_paid', 'denunciation_months' => $n($c[1]), 'copies' => 2],
                    'unemployment_certificate' => ['deliver_to_employee' => true, 'transmit_to_france_travail' => true, 'electronic_from_headcount' => $n($e[1])],
                ], ['L1234-19' => $a[0], 'D1234-6' => $b[0], 'L1234-20' => $c[0], 'D1234-7' => $d[0], 'R1234-9' => $e[0]]] : null;
            }, ['work_certificate' => 'public_order'], 'documents', 'À l\'expiration du contrat : certificat de travail, reçu pour solde de tout compte (inventaire des sommes versées), attestation pour France Travail.', [], ['end_of_contract']),
        ];
    }

    private static function def(string $key, array $articles, \Closure $extract, array $modes, string $unit, string $conditions, array $exceptions, array $controls, ?string $hold = null): array
    {
        return array_filter(['rule_key' => $key, 'domain' => 'workforce', 'articles' => $articles, 'extract' => $extract,
            'articulation' => array_map(fn ($m) => ['mode' => $m], $modes), 'unit' => $unit, 'conditions' => $conditions, 'exceptions' => $exceptions, 'controls' => $controls, 'hold' => $hold], fn ($v) => $v !== null);
    }

    private static function match(?string $text, string $re): ?array
    {
        return $text !== null && preg_match($re.'u', $text, $m) ? $m : null;
    }

    /** French number words (0–999) → int ; digits pass through. Unknown word → exception (never a guess). */
    public static function number(string $words): int
    {
        $w = trim(mb_strtolower($words));
        if (is_numeric($w)) {
            return (int) $w;
        }
        $units = ['zéro' => 0, 'un' => 1, 'une' => 1, 'deux' => 2, 'trois' => 3, 'quatre' => 4, 'cinq' => 5, 'six' => 6, 'sept' => 7, 'huit' => 8, 'neuf' => 9, 'dix' => 10,
            'onze' => 11, 'douze' => 12, 'treize' => 13, 'quatorze' => 14, 'quinze' => 15, 'seize' => 16, 'vingt' => 20, 'vingts' => 20, 'trente' => 30, 'quarante' => 40,
            'cinquante' => 50, 'soixante' => 60, 'et' => 0];
        $total = 0;
        $current = 0;
        foreach (preg_split('/[\s\-]+/u', $w) as $t) {
            if ($t === 'cent' || $t === 'cents') {
                $current = max(1, $current) * 100;
            } elseif (isset($units[$t])) {
                $current += $units[$t];
            } else {
                throw new \InvalidArgumentException("Unknown number word « {$t} »");
            }
        }

        return $total + $current;
    }
}
