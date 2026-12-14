<?php

namespace App\Modules\Core\Settings\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1c-4 (ADR-966.30) — the shared references the company USES, so that its archive is readable without Leezr : its market,
 * its legal status, and the plans of its subscriptions. Only the rows the company uses, never the Platform catalogue ;
 * the Platform's catalogue state (active, default, ordering, marketing flags, assets) is not a company data. The
 * historical market / legal status of each invoice is already in its billing snapshot (core.billing:billing_details) ;
 * these are the values at the extraction date.
 */
final class UsedReferencesExtract implements DataExtractProvider
{
    private const MARKET = ['key', 'name', 'currency', 'vat_rate_bps', 'locale', 'timezone', 'admitted_timezones', 'dial_code', 'flag_code', 'is_eu'];

    private const LEGAL = ['key', 'market_key', 'name', 'description', 'is_vat_applicable', 'vat_rate'];

    private const PLAN = ['key', 'name', 'description', 'level', 'price_monthly', 'price_yearly', 'trial_days', 'feature_labels', 'limits'];

    private const CATALOGUE = 'Platform catalogue state (activation, default, ordering, marketing, asset) — not a company data';

    public function datasets(): array
    {
        $timestamps = ['created_at' => 'technical timestamp', 'updated_at' => 'technical timestamp'];

        return [new DatasetDefinition(key: 'core.settings:used_references', scope: 'company', order: 172, format: 'csv',
            paths: ['organisation/references/market.csv', 'organisation/references/legal_status.csv', 'organisation/references/plans.csv'],
            columns: array_values(array_unique([...self::MARKET, ...self::LEGAL, ...self::PLAN])),
            sensitivity: 'standard', tables: ['markets', 'legal_statuses', 'plans'], permission: 'billing.manage', // ADR-982 (O1) : mixed : plans with prices and history are billing ; the strictest part decides
            sourceColumns: ['markets' => self::MARKET, 'legal_statuses' => self::LEGAL, 'plans' => self::PLAN],
            excludedColumns: [
                'markets' => $timestamps + ['id' => 'technical id'] + array_fill_keys(['flag_svg', 'is_active', 'is_default', 'sort_order', 'recovery_window_days'], self::CATALOGUE),
                'legal_statuses' => $timestamps + ['id' => 'technical id'] + array_fill_keys(['is_default', 'sort_order'], self::CATALOGUE),
                'plans' => $timestamps + ['id' => 'technical id'] + array_fill_keys(['is_popular', 'is_active'], self::CATALOGUE),
            ],
            columnTypes: ['key' => 'code', 'name' => 'text', 'description' => 'text?', 'currency' => 'currency', 'vat_rate_bps' => 'integer?', 'locale' => 'code?', 'timezone' => 'timezone?',
                'admitted_timezones,feature_labels,limits' => 'json?', 'dial_code' => 'text?', 'flag_code' => 'code?', 'is_eu,is_vat_applicable' => 'boolean', 'market_key' => 'code',
                'vat_rate' => 'decimal?', 'level' => 'integer?', 'price_monthly,price_yearly' => 'amount_cents?', 'trial_days' => 'integer?'],
            references: ['legal_status.csv#market_key' => 'organisation/references/market.csv#key'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $bool = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        $rows = function (string $table, array $columns, array $keys, array $bools = []) use ($bool) {
            foreach (DB::table($table)->whereIn('key', array_values(array_filter($keys)) ?: [''])->orderBy('key')->get($columns) as $r) {
                $row = (array) $r;
                foreach ($bools as $b) {
                    $row[$b] = $bool($row[$b]);
                }
                yield $row;
            }
        };
        $sink->csv('organisation/references/market.csv', 'references_market', self::MARKET, $rows('markets', self::MARKET, [$company->market_key], ['is_eu']));
        $sink->csv('organisation/references/legal_status.csv', 'references_legal_status', self::LEGAL,
            (function () use ($company, $bool) {
                $q = DB::table('legal_statuses')->where('key', (string) $company->legal_status_key)->where('market_key', (string) $company->market_key)->get(self::LEGAL);
                foreach ($q as $r) {
                    yield ['is_vat_applicable' => $bool($r->is_vat_applicable)] + (array) $r;
                }
            })());
        $plans = DB::table('subscriptions')->where('company_id', $company->id)->distinct()->pluck('plan_key')->push($company->plan_key)->unique()->all();
        $sink->csv('organisation/references/plans.csv', 'references_plans', self::PLAN, $rows('plans', self::PLAN, $plans));
    }
}
