<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Modules\Platform\Markets\Rules\RuleReviewAnomalies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-958 — read-only anomalies for the legal reviewer : signalled, never corrected nor validated. */
class Adr958RuleReviewAnomaliesTest extends TestCase
{
    use RefreshDatabase;

    private const M = 'XA';

    protected function setUp(): void
    {
        parent::setUp();
        \App\Core\Markets\Market::create(['key' => self::M, 'name' => 'Test', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
    }

    private function market(string $domain, string $key, array $value, string $from = '2026-01-01', string $reference = 'Code art. 1 (LEGIARTI000000000001)'): MarketRuleSet
    {
        Model::unguard();
        $r = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->create(['market_key' => self::M, 'domain' => $domain, 'rule_key' => $key, 'value' => $value,
            'effective_from' => $from, 'effective_until' => null, 'source' => 'law', 'reference' => $reference]);
        Model::reguard();

        return $r;
    }

    private function grid(ConventionCollective $cc, string $key, string $kind, array $amounts, string $from, string $population = 'ouvrier'): ConventionCollectiveRule
    {
        return ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'salary', 'rule_key' => $key,
            'value' => ['kind' => $kind, 'rows' => [['job' => null, 'amounts' => $amounts, 'coefficient' => '1']], 'currency' => 'EUR'],
            'population' => ['categories' => [$population]], 'effective_from' => $from, 'override_mode' => 'replace', 'source' => 'KALI',
            'reference' => 'KALI KALIARTI000000000001 — grille', 'review_status' => 'to_review']);
    }

    public function test_two_references_of_the_same_quantity_that_disagree_are_flagged_on_both(): void
    {
        $a = $this->market('workforce', 'min_wage_hourly_cents', ['amount' => 1178, 'currency' => 'EUR']);
        $b = $this->market('workforce_payroll', 'smic_horaire_cents', ['label' => 'x', 'amount' => 1147, 'currency' => 'EUR']);
        $out = RuleReviewAnomalies::forMarket(self::M);
        $this->assertSame('references_disagree', $out[$a->id][0]['type']);
        $this->assertSame('references_disagree', $out[$b->id][0]['type']);
        $this->assertCount(2, $out[$a->id][0]['references']);
        // nothing is written
        $this->assertSame(1178, $a->fresh()->value['amount']);
        $this->assertSame('to_review', $a->fresh()->effectiveReviewStatus());
    }

    public function test_equal_references_and_traced_rules_raise_nothing(): void
    {
        $this->market('workforce', 'min_wage_hourly_cents', ['amount' => 1202, 'currency' => 'EUR']);
        $this->market('workforce_payroll', 'smic_horaire_cents', ['label' => 'x', 'amount' => 1202, 'currency' => 'EUR']);
        $this->assertSame([], RuleReviewAnomalies::forMarket(self::M));
    }

    public function test_references_in_different_units_are_never_compared(): void
    {
        $a = $this->market('workforce', 'min_wage_hourly_cents', ['amount' => 1178, 'currency' => 'EUR']);
        $this->market('workforce_payroll', 'smic_horaire_cents', ['label' => 'x', 'amount' => 1147, 'currency' => 'MAD']);
        $this->assertArrayNotHasKey($a->id, RuleReviewAnomalies::forMarket(self::M));
    }

    public function test_a_rule_without_an_official_identifier_or_with_the_placeholder_date_is_a_traceability_signal(): void
    {
        $untraced = $this->market('workforce', 'daily_hours_max', ['amount' => 10, 'unit' => 'hours'], '2016-08-10', 'Code du travail L3121-18');
        $placeholder = $this->market('workforce', 'weekly_hours_max', ['amount' => 48, 'unit' => 'hours'], '2000-01-01');
        $out = RuleReviewAnomalies::forMarket(self::M);
        $this->assertSame('traceability', $out[$untraced->id][0]['type']);
        $this->assertSame('traceability', $out[$placeholder->id][0]['type']);
    }

    public function test_only_the_grid_in_force_today_is_compared_with_the_legal_minimum_in_force_today(): void
    {
        $this->market('workforce', 'min_wage_hourly_cents', ['amount' => 1202, 'currency' => 'EUR']);
        $this->market('workforce', 'weekly_hours_legal', ['amount' => 35, 'unit' => 'hours']);
        $cc = ConventionCollective::create(['idcc' => '9958', 'short_name' => 'T', 'full_name' => 'T', 'market_key' => self::M, 'is_active' => true]);
        $old = $this->grid($cc, 'salary_minimum.hourly', 'hourly', ['10.50'], '2021-01-01');                       // superseded : history, not compared
        $current = $this->grid($cc, 'salary_minimum.hourly', 'hourly', ['12.10', '12.40'], '2025-05-01');        // in force, above
        $stale = $this->grid($cc, 'salary_minimum.hourly', 'hourly', ['11.00', '12.50'], '2021-06-01', 'tam');   // in force for its population, below
        $annual = $this->grid($cc, 'salary_minimum.annual', 'annual', ['20000.00'], '2025-05-01');               // 12,02 × 35 × 52 = 21 876,40
        $mixed = $this->grid($cc, 'salary_minimum.annual.2', 'annual', ['40547.22', '3041.04'], '2025-05-01');   // two units in one series
        $out = RuleReviewAnomalies::forConvention($cc->id, self::M);

        $this->assertArrayNotHasKey($old->id, $out);
        $this->assertArrayNotHasKey($current->id, $out);
        $this->assertSame('grid_below_minimum', $out[$stale->id][0]['type']);
        $this->assertSame('grid_below_minimum', $out[$annual->id][0]['type']);
        $this->assertSame(['grid_structure'], array_column($out[$mixed->id], 'type'));
    }
}
