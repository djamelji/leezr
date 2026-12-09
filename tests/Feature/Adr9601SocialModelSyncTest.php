<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Modules\Platform\Markets\Law\SocialModelSync;
use App\Modules\Platform\Markets\Rules\RuleAutoValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-960.1 — social parameters read from the official machine-readable model (fixture copy of the public file), dated, proved, applied. */
class Adr9601SocialModelSyncTest extends TestCase
{
    use RefreshDatabase;

    private function content(): string
    {
        return file_get_contents(base_path('tests/Fixtures/social_model/base.publicodes'));
    }

    private function amount(string $domain, string $key, string $at): ?int
    {
        return data_get(MarketRuleSet::applicable('FR', $domain, $key, $at)?->value, 'amount');
    }

    public function test_both_condition_forms_give_dated_steps(): void
    {
        $doc = \Symfony\Component\Yaml\Yaml::parse($this->content());
        $smic = collect(SocialModelSync::steps($doc, ['rule' => 'SMIC . horaire', 'branch' => 'sinon', 'unit' => '€/heure']))->keyBy(0);
        $this->assertSame(12.02, $smic['2026-01-01'][1]);
        $this->assertSame(12.51, $smic['2026-12-01'][1]);
        $this->assertSame(11.88, $smic['2024-11-01'][1]);
        $pss = collect(SocialModelSync::steps($doc, ['rule' => 'plafond sécurité sociale', 'child' => 'cas général', 'unit' => '€/mois']))->keyBy(0);
        $this->assertSame(4005.0, $pss['2026-01-01'][1]);
        $this->assertSame(3925.0, $pss['2025-01-01'][1]);
    }

    public function test_the_model_replaces_an_unreviewed_hand_value_never_a_human_one_and_the_result_applies_automatically(): void
    {
        \App\Core\Markets\Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        Model::unguard();
        $hand = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'min_wage_hourly_cents',
            'value' => ['amount' => 1178, 'currency' => 'EUR'], 'effective_from' => '2026-01-01', 'source' => 'law', 'reference' => 'Décret (2026)', 'review_status' => 'to_review']);
        $human = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->create(['market_key' => 'FR', 'domain' => 'workforce_payroll', 'rule_key' => 'plafond_ss_monthly_cents',
            'value' => ['label' => 'x', 'amount' => 383400, 'currency' => 'EUR'], 'effective_from' => '2026-01-01', 'source' => 'urssaf.fr', 'reference' => 'PMSS', 'review_status' => 'validated',
            'reviewed_value' => ['label' => 'x', 'amount' => 383400, 'currency' => 'EUR'], 'legal_reviewed_by' => 7]);
        Model::reguard();

        $sim = app(SocialModelSync::class)->run('FR', true, $this->content());
        $this->assertSame(1178, $hand->fresh()->value['amount'], 'a simulation writes nothing');
        $this->assertCount(1, $sim['conflicts']);

        $r = app(SocialModelSync::class)->run('FR', false, $this->content());
        $this->assertSame(1202, $hand->fresh()->value['amount'], 'the hand value takes the official one');
        $this->assertSame('official_model', $hand->fresh()->source);
        $this->assertSame(383400, $human->fresh()->value['amount'], 'a human-reviewed value is never rewritten');
        $this->assertSame([['rule' => 'workforce_payroll.plafond_ss_monthly_cents', 'from' => '2026-01-01', 'carried' => 383400, 'official' => 400500]], $r['conflicts']);
        $this->assertTrue(\App\Core\Audit\PlatformAuditLog::query()->where('action', 'market_rule.official_model_update')->where('target_id', (string) $hand->id)->exists());

        $again = app(SocialModelSync::class)->run('FR', false, $this->content());
        $this->assertSame(0, $again['created'] + $again['updated'], 'idempotent');

        app(RuleAutoValidator::class)->runMarket('FR');
        $this->assertSame(1231, $this->amount('workforce', 'min_wage_hourly_cents', '2026-07-15'));
        $this->assertSame(1251, $this->amount('workforce_payroll', 'smic_horaire_cents', '2026-12-09'));
        $v = MarketRuleSet::applicable('FR', 'workforce', 'min_wage_hourly_cents', '2026-12-09');
        $this->assertSame(['validated', 'automatic'], [$v->effectiveReviewStatus(), $v->review_origin]);
        $this->assertSame('Urssaf / beta.gouv.fr (modele-social)', $v->review_evidence['checks']['official_id']['detail']);
    }
}
