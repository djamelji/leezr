<?php

namespace Database\Seeders;

use App\Core\Markets\MarketRuleSet;
use Illuminate\Database\Seeder;

class MarketRuleSetSeeder extends Seeder
{
    public function run(): void
    {
        $rules = [
            // CU (ADR-907) — the REGULATORY week, as data (was : `if ($market !== 'FR')` in the compliance checker) :
            // Monday 0:00 → Sunday 24:00 unless an agreement says otherwise. Same behaviour, now read from the Market.
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'weekly_reference_period',
                'value' => ['start_day' => 'monday', 'start_time' => '00:00', 'unit' => 'week'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3121-35',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'weekly_hours_legal',
                'value' => ['amount' => 35, 'unit' => 'hours'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3121-27',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'daily_hours_max',
                'value' => ['amount' => 10, 'unit' => 'hours'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3121-18',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'weekly_hours_max',
                'value' => ['amount' => 48, 'unit' => 'hours'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3121-20',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'rest_daily_min',
                'value' => ['amount' => 11, 'unit' => 'hours'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3131-1',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'rest_weekly_min',
                'value' => ['amount' => 35, 'unit' => 'hours'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3132-2',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'break_after_hours',
                'value' => ['amount' => 6, 'unit' => 'hours', 'break_min' => 20, 'break_unit' => 'minutes'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3121-16',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'annual_leave_days',
                'value' => ['amount' => 25, 'unit' => 'days', 'basis' => 'working_days'],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3141-3',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce',
                'rule_key' => 'min_wage_hourly_cents',
                'value' => ['amount' => 1178, 'currency' => 'EUR'],
                'effective_from' => '2026-01-01',
                'source' => 'law',
                'reference' => 'Décret D3231-3 (2026)',
            ],
            // ADR-870 — time tracking (domain workforce_time). Values to be validated by a lawyer (D-11, doc 21 §5/§7).
            [
                'market_key' => 'FR',
                'domain' => 'workforce_time',
                'rule_key' => 'time.mode_c_substitutes',
                'value' => ['mechanisms' => ['collective_schedule_posted', 'weekly_declaration']],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail D3171-8 (décompte si pas d\'horaire collectif affiché) — à valider',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce_time',
                'rule_key' => 'time.days_counting',
                'value' => ['work_models' => ['forfait_jours']],
                'effective_from' => '2000-01-01',
                'source' => 'law',
                'reference' => 'Code du travail L3121-58 (forfait annuel en jours)',
            ],
            [
                'market_key' => 'FR',
                'domain' => 'workforce_time',
                'rule_key' => 'time.geo_retention',
                'value' => ['days' => 60],
                'effective_from' => '2000-01-01',
                'source' => 'custom',
                'reference' => 'Doctrine CNIL géolocalisation des salariés (conservation limitée) — à valider',
            ],
        ];

        foreach ($rules as $rule) {
            // ADR-832 — legal reference owned by the code (no Platform editor ; a Company adapts it through its
            // own overrides, never here) : aligned on the code, every value change reported ; a new legal value
            // is a new row (effective_from).
            $match = ['market_key' => $rule['market_key'], 'domain' => $rule['domain'], 'rule_key' => $rule['rule_key'], 'effective_from' => $rule['effective_from']];
            \App\Core\System\SystemSync::reconcile('market_rule_sets', MarketRuleSet::class, $match, code: array_diff_key($rule, $match));
        }
    }
}
