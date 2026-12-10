<?php

namespace App\Core\Rules;

/**
 * C1 (ADR-907) — the rule DEFINITIONS the universal engine knows : a key, its domain and the STRUCTURE of its value
 * (keys, which ones are numeric). Never a value, a country or a trade : the values are dated versions of each Market,
 * governed by Platform (proposal → second operator → legal review). A Market without a version of a defined rule is
 * « not configured » (to_complete), and a first version can be proposed for it (e.g. a Market not yet configured).
 */
final class RuleDefinitionRegistry
{
    /** domain => rule_key => [keys => value keys, numeric => numeric keys] */
    private const DEFINITIONS = [
        'workforce' => [
            'weekly_reference_period' => ['keys' => ['start_day', 'start_time', 'unit'], 'numeric' => []],
            'weekly_hours_legal' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            'daily_hours_max' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            'weekly_hours_max' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            'rest_daily_min' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            'rest_weekly_min' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            // C2.2 — planning limits a Market may publish (no value is published by default)
            'work_days_week_max' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            'consecutive_work_days_max' => ['keys' => ['amount', 'unit'], 'numeric' => ['amount']],
            'weekly_hours_avg_max' => ['keys' => ['amount', 'weeks', 'unit'], 'numeric' => ['amount', 'weeks']],
            'break_after_hours' => ['keys' => ['amount', 'unit', 'break_min', 'break_unit'], 'numeric' => ['amount', 'break_min']],
            'annual_leave_days' => ['keys' => ['amount', 'unit', 'basis'], 'numeric' => ['amount']],
            'min_wage_hourly_cents' => ['keys' => ['amount', 'currency'], 'numeric' => ['amount']],
            // C4 (ADR-908 Lot 5) — counting scales and premiums : DEFINITIONS only (the Platform proposes values, the
            // legal reviewer validates them) ; no value is coded anywhere
            'overtime_scale' => ['keys' => ['tranches'], 'numeric' => []],            // [{from_hours, to_hours|null, rate_bps}] per reference week
            'complementary_hours_scale' => ['keys' => ['tranches'], 'numeric' => []], // [{up_to_percent, rate_bps}] of the contractual hours
            'night_work_premium' => ['keys' => ['rate_bps'], 'numeric' => ['rate_bps']],
            'sunday_work_premium' => ['keys' => ['rate_bps'], 'numeric' => ['rate_bps']],
            'holiday_work_premium' => ['keys' => ['rate_bps'], 'numeric' => ['rate_bps']],
            // Finalisation 2 — absences : Market FLOORS per category ({category: {justification, delay_hours}}) and the
            // deadlines of the stoppage / AT-MP formalities ({formality: hours}) — definitions only, no value coded
            'absence_category_floor' => ['keys' => [], 'numeric' => []],
            'stoppage_formality_delays' => ['keys' => [], 'numeric' => []],
            'leave_accrual_suspension' => ['keys' => ['categories'], 'numeric' => []],
            'leave_reference_period' => ['keys' => ['start_month', 'start_day'], 'numeric' => ['start_month', 'start_day']], // C5 : acquisition reference period
            'leave_carry_over' => ['keys' => ['allowed', 'expiry_requires_information'], 'numeric' => []], // C5 : carry-over / expiry conditions
            // ADR-962.71 — the Market's reference absence types (versioned, legally reviewed) : [{code, name, category,
            // accrual_mode, legal_basis statutory|collective_agreement|company_policy, applicability always|if_agreement|optional,
            // description}] — a definition only ; until a version is VALIDATED the coded reference list keeps provisioning
            'absence_type_catalog' => ['keys' => ['types'], 'numeric' => [], 'validator' => 'App\\Modules\\Workforce\\Leave\\AbsenceTypeCatalogValidator'], // ADR-962.75
            // ADR-962.79 (D4) — disciplinary delays, in CALENDAR units ({value, unit: day|month|year}), never converted into
            // days ; definitions only, no value coded : until a version is VALIDATED, the regulatory check says « unavailable »
            'discipline_prescription' => ['keys' => ['value', 'unit'], 'numeric' => ['value']],
            // ADR-962.81 (D5a) — the sanction catalogue (stable codes, nature, interview, notification modes) ; checked entry by entry
            // ADR-962.82 (D5b1) — the procedure delays (null minimum = none ; working days on the Market calendar ; calendar units)
            'discipline_procedure_delays' => ['keys' => ['interview_after_convocation', 'pronounce_min_after_interview', 'pronounce_max_after_interview', 'antecedent_invocable'], 'numeric' => [], 'validator' => 'App\\Modules\\Workforce\\Discipline\\DisciplineProcedureDelays'],
            'discipline_sanctions' => ['keys' => ['sanctions'], 'numeric' => [], 'validator' => 'App\\Modules\\Workforce\\Discipline\\DisciplineSanctionCatalogValidator'],
        ],
        'workforce_time' => [
            'time.mode_c_substitutes' => ['keys' => ['mechanisms'], 'numeric' => []],
            'time.days_counting' => ['keys' => ['work_models'], 'numeric' => []],
            'time.geo_retention' => ['keys' => ['days'], 'numeric' => ['days']],
            // Lot 4 — how often the workload of a days package is reviewed (months) : Market data, none invented
            'time.forfait_review_frequency' => ['keys' => ['months'], 'numeric' => ['months']],
        ],
    ];

    /**
     * C2.2.1 — the ESSENTIAL working-time referential : without a version of each of these, no planning can be checked
     * (rest, maxima, reference week) and publication is refused until the Platform completes the Market. Keys only.
     */
    public const ESSENTIAL = ['workforce' => ['weekly_reference_period', 'rest_daily_min', 'rest_weekly_min', 'daily_hours_max', 'weekly_hours_max']];

    /** @return list<array{domain: string, rule_key: string}> */
    public static function essential(): array
    {
        $out = [];
        foreach (self::ESSENTIAL as $domain => $keys) {
            foreach ($keys as $k) {
                $out[] = ['domain' => $domain, 'rule_key' => $k];
            }
        }

        return $out;
    }

    public static function get(string $domain, string $ruleKey): ?array
    {
        return self::DEFINITIONS[$domain][$ruleKey] ?? null;
    }

    /** @return array<int, array{domain: string, rule_key: string, keys: array}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $domain => $rules) {
            foreach ($rules as $key => $def) {
                $out[] = ['domain' => $domain, 'rule_key' => $key, 'keys' => $def['keys']];
            }
        }

        return $out;
    }

    /** ADR-962.75 — the item-level check a definition may carry (every version, first or not). */
    public static function assertItems(string $domain, string $ruleKey, array $value): void
    {
        $class = self::get($domain, $ruleKey)['validator'] ?? null;
        if ($class && class_exists($class) && is_subclass_of($class, RuleValueValidator::class)) {
            app($class)->validate($value);
        }
    }

    /** A first version must give exactly the defined keys, numeric where numeric. */
    public static function assertValue(string $domain, string $ruleKey, array $value): void
    {
        $def = self::get($domain, $ruleKey) ?? throw new \InvalidArgumentException(__('market_rules.unknown_definition'));
        $keys = array_keys($value);
        sort($keys);
        $expected = $def['keys'];
        sort($expected);
        if ($keys !== $expected) {
            throw new \InvalidArgumentException(__('market_rules.definition_keys', ['keys' => implode(', ', $def['keys'])]));
        }
        foreach ($def['numeric'] as $k) {
            if (! is_numeric($value[$k])) {
                throw new \InvalidArgumentException(__('market_rules.definition_numeric', ['key' => $k]));
            }
        }
    }
}
