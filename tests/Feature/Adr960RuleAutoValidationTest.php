<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Modules\Platform\Markets\Rules\RuleAutoValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-960 — automatic application on machine-checked evidence : a version that passes every proof is validated by the
 * system (origin, proofs kept) ; one that fails is an exception (reasons kept, nothing applied) ; a human review wins.
 */
class Adr960RuleAutoValidationTest extends TestCase
{
    use RefreshDatabase;

    private const M = 'XA';

    protected function setUp(): void
    {
        parent::setUp();
        \App\Core\Markets\Market::create(['key' => self::M, 'name' => 'Test', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
    }

    private function law(string $key, array $value, string $from, bool $grounded = true, string $reference = 'Code du travail L1 (LEGIARTI000033020000)'): MarketRuleSet
    {
        if ($grounded) {
            $value['_legal'] = ['unit' => 'hours', 'source' => 'snapshot:2026-11-28', 'articles' => [['num' => 'L1', 'excerpt' => 'la durée est fixée à trente-cinq heures', 'legiarti' => 'LEGIARTI000033020000']]];
        }
        Model::unguard();
        $r = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->create(['market_key' => self::M, 'domain' => 'workforce', 'rule_key' => $key, 'value' => $value,
            'effective_from' => $from, 'effective_until' => null, 'source' => 'official', 'reference' => $reference, 'review_status' => 'to_review']);
        Model::reguard();

        return $r;
    }

    public function test_a_grounded_official_version_is_validated_by_the_system_with_its_proofs(): void
    {
        $ok = $this->law('weekly_hours_legal', ['amount' => 35, 'unit' => 'hours'], '2016-08-10');
        $hand = $this->law('daily_hours_max', ['amount' => 10, 'unit' => 'hours'], '2000-01-01', false, 'Code du travail L3121-18');

        $sim = app(RuleAutoValidator::class)->runMarket(self::M, true);
        $this->assertSame([$ok->id], array_column($sim['validated'], 'id'));
        $this->assertSame('to_review', $ok->fresh()->effectiveReviewStatus(), 'a simulation writes nothing');

        app(RuleAutoValidator::class)->runMarket(self::M);
        $ok = $ok->fresh();
        $this->assertSame('validated', $ok->effectiveReviewStatus());
        $this->assertSame('automatic', $ok->review_origin);
        $this->assertNull($ok->legal_reviewed_by);
        $this->assertSame('LEGIARTI000033020000', $ok->review_evidence['checks']['official_id']['detail']);
        $this->assertTrue(\App\Core\Audit\PlatformAuditLog::query()->where('action', 'market_rule.auto_validated')->where('target_id', (string) $ok->id)->exists());

        $hand = $hand->fresh();
        $this->assertSame('to_review', $hand->effectiveReviewStatus(), 'no official id, placeholder date : an exception');
        $this->assertSame('exception', $hand->review_evidence['outcome']);
        $this->assertContains('official_id', $hand->review_evidence['failed']);
        $this->assertContains('dated', $hand->review_evidence['failed']);
    }

    public function test_an_implausible_money_change_is_an_exception_and_a_human_decision_is_never_overridden(): void
    {
        $v1 = $this->law('min_wage_hourly_cents', ['amount' => 1180, 'currency' => 'EUR'], '2025-01-01');
        app(RuleAutoValidator::class)->runMarket(self::M);
        $this->assertSame('validated', $v1->fresh()->effectiveReviewStatus());

        $drop = $this->law('min_wage_hourly_cents', ['amount' => 1100, 'currency' => 'EUR'], '2026-01-01');
        app(RuleAutoValidator::class)->runMarket(self::M);
        $this->assertSame('to_review', $drop->fresh()->effectiveReviewStatus(), 'a minimum wage never decreases');
        $this->assertContains('plausible', $drop->fresh()->review_evidence['failed']);

        $rise = $this->law('min_wage_hourly_cents', ['amount' => 1202, 'currency' => 'EUR'], '2026-06-01');
        $rise->forceFill(['legal_reviewed_by' => 1, 'review_status' => 'to_review', 'legal_review_note' => 'renvoyée'])->save(); // a reviewer sent it back
        app(RuleAutoValidator::class)->runMarket(self::M);
        $this->assertSame('to_review', $rise->fresh()->effectiveReviewStatus(), 'a human decision wins');
    }

    public function test_a_convention_version_is_grounded_in_the_official_article_and_tiers_must_be_told_apart(): void
    {
        $cc = ConventionCollective::create(['idcc' => '9958', 'short_name' => 'T', 'full_name' => 'T', 'market_key' => self::M, 'is_active' => true]);
        $art = DB::table('convention_articles')->insertGetId(['convention_collective_id' => $cc->id, 'source' => 'KALI', 'source_ref' => 'KALIARTI000047432668', 'num' => '12',
            'content' => "Le préavis de démission est fixé à 1 mois.\nGrille : coefficient 150 : 1 850,50 ; coefficient 160 : 1 910,00.", 'content_hash' => 'h', 'created_at' => now(), 'updated_at' => now()]);
        $rule = fn (array $value, string $excerpt, float $conf = 0.95) => tap(ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce_contract', 'rule_type' => 'x',
            'rule_key' => 'r'.uniqid(), 'value' => $value, 'effective_from' => '2021-10-01', 'override_mode' => 'replace', 'source' => 'extraction:test', 'reference' => 'KALI KALIARTI000047432668 — art. 12',
            'review_status' => 'to_review']), fn ($r) => DB::table('convention_extractions')->insert(['convention_collective_id' => $cc->id, 'convention_article_id' => $art, 'convention_collective_rule_id' => $r->id,
                'extractor' => 'test', 'rule_key' => $r->rule_key, 'excerpt' => $excerpt, 'confidence' => $conf, 'outcome' => 'submitted', 'proposal' => '{}', 'created_at' => now(), 'updated_at' => now()]));

        $notice = $rule(['resignation' => [['duration' => ['unit' => 'month', 'value' => 1]]]], 'Le préavis de démission est fixé à 1 mois.');
        $grid = $rule(['kind' => 'monthly', 'currency' => 'EUR', 'rows' => [['coefficient' => '150', 'amounts' => [1850.5]], ['coefficient' => '160', 'amounts' => [1910]]]], 'Grille');
        $invented = $rule(['kind' => 'monthly', 'currency' => 'EUR', 'rows' => [['coefficient' => '150', 'amounts' => [1999]]]], 'Grille');
        $ambiguous = $rule(['dismissal' => [['duration' => ['unit' => 'month', 'value' => 1]], ['duration' => ['unit' => 'month', 'value' => 2]]]], 'Le préavis de démission est fixé à 1 mois.');
        $unsure = $rule(['resignation' => [['duration' => ['unit' => 'month', 'value' => 1]]]], 'Le préavis de démission est fixé à 1 mois.', 0.6);

        $out = app(RuleAutoValidator::class)->runConvention($cc);
        $this->assertEqualsCanonicalizing([$notice->id, $grid->id], array_column($out['validated'], 'id'));
        $this->assertContains('grounded', $invented->fresh()->review_evidence['failed'], 'an amount absent from the official text');
        $this->assertContains('structure', $ambiguous->fresh()->review_evidence['failed']);
        $this->assertContains('confidence', $unsure->fresh()->review_evidence['failed']);
        $this->assertSame('automatic', $grid->fresh()->review_origin);
        $this->assertTrue($grid->fresh()->isApplicable());
    }
}
