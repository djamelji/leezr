<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\ConventionArticle;
use App\Modules\Workforce\Conventions\ConventionExtraction;
use App\Modules\Workforce\Conventions\Extraction\ArticleContext;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractors;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Counting\CountingRules;
use App\Modules\Workforce\Leave\PaidLeaveAcquisitionClosing;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-927 (lot 4 of audit 923) — conventional provisions read from the official texts of IDCC 16, 2216, 1090 and 2683 with
 * their context (category, driving / sedentary staff, sub-sector, territory, contract condition), submitted to the legal
 * review, then used by the existing engines exactly as written — or said « to decide » with the precise reason. The
 * sentences below are quoted from the official KALI texts. Validation = a TEST reviewer.
 */
class Adr927ConventionExtractionTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private PlatformUser $jurist;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
        $role = PlatformRole::create(['key' => 'jurist927', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $this->jurist = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j927@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->jurist->roles()->attach($role->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function law(): void
    {
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu (test)']);
        }
    }

    private function cc(string $idcc): ConventionCollective
    {
        return ConventionCollective::create(['idcc' => $idcc, 'short_name' => 'CC '.$idcc, 'full_name' => 'CC '.$idcc, 'market_key' => 'FR', 'is_active' => true]);
    }

    private function provision(ConventionCollective $cc, string $domain, string $key, array $value, ?array $population = null, bool $validate = true): ConventionCollectiveRule
    {
        $r = ProvisionSubmission::submit($cc, ['domain' => $domain, 'rule_type' => 'working_time', 'rule_key' => $key, 'value' => $value, 'population' => $population, 'effective_from' => '2020-01-01',
            'reference' => 'KALI (test) '.$key], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        if ($validate) {
            app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié (test)']);
        }

        return $r->fresh();
    }

    public function test_the_new_extractors_read_the_official_sentences_as_written(): void
    {
        $ot = ProvisionExtractors::overtimeTranches('Le taux de cette majoration est égal à 25 % pour les 8 premières heures supplémentaires, et de 50 % pour les suivantes.', []); // IDCC 1090
        $this->assertSame(['relative_to' => 'legal_duration', 'tiers' => [['first_hours' => 8, 'rate_percent' => 25], ['rate_percent' => 50]]], $ot[0]['value']);
        $ranges = ProvisionExtractors::overtimeTranches("au regard du mode de décompte :\n\n― de 36 heures à 43 heures : majorées à 25 % ;\n\n― de 44 heures à 48 heures : majorées à 50 %.", []); // IDCC 16, La Réunion
        $this->assertSame([['from_hour' => 36, 'to_hour' => 43, 'rate_percent' => 25], ['from_hour' => 44, 'to_hour' => 48, 'rate_percent' => 50]], $ranges[0]['value']['tiers']);
        $this->assertStringContainsString("\n", $ranges[0]['excerpts'][0], 'the excerpt keeps the article\'s own whitespace (grounding compares the raw text)');

        $n = ProvisionExtractors::nightPremium("b) Le salarié dont le contrat de travail ne prévoit aucune activité au cours de la période de nuit bénéficie, en cas de travail exceptionnel de nuit et pour chaque heure comprise dans la période de nuit, d'une majoration de 50 % du salaire horaire brut de base.", []); // IDCC 1090
        $this->assertSame([['rate_bps' => 5000, 'form' => 'pay'], ['night_work' => ['none']]], [$n[0]['value'], $n[0]['population']]);
        $c = ProvisionExtractors::nightPremium('Les heures de temps de travail effectif donnent lieu à contrepartie pécuniaire ou sous forme de repos lorsque la durée journalière continue de travail de nuit est supérieure à une heure, à raison de 20 % de leur durée sauf dispositions plus favorables.', []); // IDCC 16
        $this->assertSame(['rate_bps' => 2000, 'form' => 'pay_or_rest', 'min_continuous_minutes' => 60], $c[0]['value']);
        $r = ProvisionExtractors::nightPremium("pour les personnels ambulanciers dont le contrat de travail ou un avenant à celui-ci prévoit leur affectation exclusive à des services de nuit, les heures d'amplitude entre 22 heures et 5 heures ouvrent droit à un repos de 15 %", []); // IDCC 16
        $this->assertSame(['rest', 1500, ['contractual']], [$r[0]['value']['form'], $r[0]['value']['rate_bps'], $r[0]['population']['night_work']]);

        $w = ProvisionExtractors::nightWindow('Définition du travail de nuit Est considéré comme travail de nuit tout travail effectué dans la période de 21 heures à 6 heures du matin.', []); // IDCC 1090
        $this->assertSame(['21:00', '06:00'], [$w[0]['value']['amount'], $w[1]['value']['amount']]);
        $this->assertSame([], ProvisionExtractors::nightWindow('Tout travail entre 21 heures et 6 heures est considéré comme travail de nuit par la loi', []), 'IDCC 2216 restates the law : nothing conventional');

        $s = ProvisionExtractors::seniorityLeave("7.1.2. Un congé supplémentaire d'ancienneté sera accordé dans les conditions suivantes :\n\n- 1 jour après 10 ans d'ancienneté dans l'entreprise ;\n\n- 2 jours après 15 ans d'ancienneté dans l'entreprise ;\n\n- 3 jours après 20 ans d'ancienneté dans l'entreprise.\n\nLe franchissement de l'un des seuils d'ancienneté ci-dessus entraîne la majoration des congés payés acquis au 31 mai suivant la date à laquelle l'ancienneté prévue a été atteinte. En cas de droits incomplets cette majoration s'applique au prorata et intervient avant application de la règle de l'arrondi prévue à l'article L. 3141-7 du code du travail.", []); // IDCC 2216
        $this->assertSame([[10, 1], [15, 2], [20, 3]], array_map(fn ($t) => [$t['min_years'], $t['days']], $s[0]['value']['tiers']));
        $this->assertTrue($s[0]['value']['before_rounding']);
    }

    public function test_reading_defects_found_on_the_real_texts_are_fixed(): void
    {
        $l = ProvisionExtractors::annualLeave('Le salarié a droit à un congé de 2,5 jours ouvrables par mois de travail effectif sans que la durée totale du congé exigible puisse excéder 30 jours ouvrables.', []);
        $this->assertSame(2.5, $l[0]['value']['days_per_month'], '« 2,5 » was read as 5 (IDCC 1090)');
        $a = fn (string $title) => new ConventionArticle(['text_title' => $title, 'section_path' => []]);
        $this->assertSame(['work_models' => ['forfait_jours']], ArticleContext::workPopulation($a('Forfait annuel en jours')), 'IDCC 2216 : the 12 h rest is for days packages only');
        $this->assertSame('meurthe_et_moselle', ArticleContext::scope($a('Repos dominical (Meurthe-et-Moselle)'))['slug'], 'IDCC 1090 : a department text is limited to it');
        $r = ProvisionExtractors::nightPremium("pour les personnels ambulanciers dont le contrat de travail ou un avenant à celui-ci prévoit leur affectation exclusive à des services de nuit, les heures d'amplitude entre 22 heures et 5 heures ouvrent droit à un repos de 15 %", []);
        $this->assertSame(['transport_sanitaire'], $r[0]['population']['sub_sectors'], 'IDCC 16 : the sentence names the ambulance staff');
    }

    public function test_the_context_says_who_and_where(): void
    {
        $a = fn (string $title, array $path = []) => new ConventionArticle(['text_title' => $title, 'section_path' => $path]);
        $this->assertSame('transport_sanitaire', ArticleContext::sector($a('Durée et organisation du travail dans les activités du transport sanitaire'))['slug']);
        $this->assertSame(['transport_sanitaire', 'FR-RE'], [ArticleContext::sector($a('ARTT Transport sanitaire (La Réunion)'))['slug'], ArticleContext::territory($a('ARTT Transport sanitaire (La Réunion)'))]);
        $this->assertNull(ArticleContext::sector($a('Convention collective nationale du 21 décembre 1950')));
        $this->assertSame('roulant', ArticleContext::staffGroup($a('Convention', ['Chapitre IV : Dispositions particulières au personnel roulant « Marchandises »'])));
        $this->assertNull(ArticleContext::sector($a('Transport de marchandises et de voyageurs')), 'two sub-sectors named : none (ambiguous), never one guessed');
    }

    public function test_extraction_submits_each_provision_with_its_context_to_the_legal_review(): void
    {
        $cc = $this->cc('9016');
        ConventionArticle::create(['convention_collective_id' => $cc->id, 'source' => 'kali', 'source_ref' => 'KALIARTI-TEST-1', 'text_ref' => 'KALITEXT-TEST', 'text_title' => 'ARTT Transport sanitaire (La Réunion)',
            'num' => '4', 'state' => 'VIGUEUR_ETEN', 'topics' => [], 'section_path' => [], 'effective_from' => '2009-01-01', 'content_hash' => md5('x'),
            'content' => "Les majorations des heures supplémentaires s'appliquent :\n\n― de 36 heures à 43 heures : majorées à 25 % ;\n\n― de 44 heures à 48 heures : majorées à 50 %."]);
        $stats = app(ProvisionExtractionService::class)->extract($cc);
        $this->assertSame(1, $stats['submitted']);
        $r = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->where('rule_key', 'overtime_premium')->firstOrFail();
        $this->assertSame(RuleReviewStatus::TO_REVIEW, $r->effectiveReviewStatus(), 'never validated by the extraction');
        $this->assertSame(['sub_sectors' => ['transport_sanitaire'], 'territories' => ['fr-re']], $r->population, 'a La Réunion ambulance text never applies to mainland transport');
    }

    public function test_the_engines_apply_a_provision_only_to_the_population_it_covers(): void
    {
        $this->law();
        $cc = $this->cc('9017');
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now(), 'convention_scope' => 'prestations_logistiques'])->save();
        $e = $this->presenceEmployee('Pop');
        $contract = $e->currentContract;
        // a territorial scale (La Réunion ambulance) : a mainland logistics company is EXCLUDED by its sub-sector → the law
        $this->provision($cc, 'workforce_payroll', 'overtime_premium', ['tiers' => [['from_hour' => 36, 'to_hour' => 43, 'rate_percent' => 25], ['from_hour' => 44, 'to_hour' => 48, 'rate_percent' => 50]]],
            ['sub_sectors' => ['transport_sanitaire'], 'territories' => ['FR-RE']]);
        $this->assertSame(['market', true], [CountingRules::read($this->co->fresh(), $contract, '2026-11-30', 'overtime_scale')['layer'], CountingRules::read($this->co->fresh(), $contract, '2026-11-30', 'overtime_scale')['usable']]);
        // the same company declared « transport sanitaire » but without a territory on its establishment : unknown, never the law
        $this->co->forceFill(['convention_scope' => 'transport_sanitaire'])->save();
        $this->assertSame('convention_population_unverifiable', CountingRules::read($this->co->fresh(), $contract->fresh(), '2026-11-30', 'overtime_scale')['status']);
        Establishment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Saint-Denis', 'is_primary' => true, 'subdivision_key' => 'FR-RE']);
        $ok = CountingRules::read($this->co->fresh(), $contract->fresh(), '2026-11-30', 'overtime_scale');
        $this->assertSame(['convention', [2500, 5000]], [$ok['layer'], array_column($ok['value']['tranches'], 'rate_bps')]);

        // a sub-sector rest rule is applied by the working-time engine only in that sub-sector
        $this->provision($cc, 'workforce', 'daily_rest_min_hours', ['amount' => 12, 'unit' => 'hours'], ['sub_sectors' => ['transport_de_demenagement']]);
        $this->assertSame('market_law', app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh(), null, $contract->fresh())['daily_rest_min_hours']['source']);
        $this->co->forceFill(['convention_scope' => 'transport_de_demenagement'])->save();
        $this->assertSame([12.0, 'convention'], [(float) app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh(), null, $contract->fresh())['daily_rest_min_hours']['value'],
            app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh(), null, $contract->fresh())['daily_rest_min_hours']['source']]);
    }

    public function test_relative_tranches_night_conditions_and_forms(): void
    {
        $this->law();
        $cc = $this->cc('9018');
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $e = $this->presenceEmployee('Nuit');
        $contract = $e->currentContract;
        $this->provision($cc, 'workforce_payroll', 'overtime_premium', ['relative_to' => 'legal_duration', 'tiers' => [['first_hours' => 8, 'rate_percent' => 25], ['rate_percent' => 50]]]);
        $s = CountingRules::read($this->co->fresh(), $contract, '2026-11-30', 'overtime_scale');
        $this->assertSame([[35.0, 43.0, 2500], [43.0, null, 5000]], array_map(fn ($t) => [(float) $t['from_hours'], $t['to_hours'] === null ? null : (float) $t['to_hours'], $t['rate_bps']], $s['value']['tranches']));

        // exceptional night work +50 % : only for a contract WITHOUT night work ; undeclared = unknown (never assumed)
        $this->provision($cc, 'workforce', 'night_work_premium', ['rate_bps' => 5000, 'form' => 'pay'], ['night_work' => ['none']]);
        $this->assertSame('convention_population_unverifiable', CountingRules::read($this->co->fresh(), $contract, '2026-11-30', 'night_work_premium')['status']);
        $contract->forceFill(['metadata' => array_merge((array) $contract->metadata, ['population' => ['night_work' => 'none']])])->save();
        $this->assertSame([true, 5000], [CountingRules::read($this->co->fresh(), $contract->fresh(), '2026-11-30', 'night_work_premium')['usable'], CountingRules::read($this->co->fresh(), $contract->fresh(), '2026-11-30', 'night_work_premium')['value']['rate_bps']]);
        $contract->forceFill(['metadata' => array_merge((array) $contract->metadata, ['population' => ['night_work' => 'contractual']])])->save();
        $this->assertSame('market', CountingRules::read($this->co->fresh(), $contract->fresh(), '2026-11-30', 'night_work_premium')['layer'], 'a night worker is not concerned by the exceptional rate');

        // a « pay or rest » counterpart is never turned into pay by the engine : to decide, with its reason
        $cc2 = $this->cc('9019');
        $this->co->forceFill(['default_convention_collective_id' => $cc2->id])->save();
        $this->provision($cc2, 'workforce', 'night_work_premium', ['rate_bps' => 2000, 'form' => 'pay_or_rest', 'min_continuous_minutes' => 60]);
        $ts = \App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'status' => 'locked', 'total_worked_minutes' => 480, 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0, 'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'counting' => 'hours']);
        \Illuminate\Support\Facades\DB::table('workforce_timesheet_lines')->insert(['company_id' => $this->co->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id, 'date' => '2026-11-10', 'worked_minutes' => 480,
            'tracking_mode' => 'clock', 'source_snapshot' => '{}', 'metadata' => json_encode(['night_minutes' => 120]), 'created_at' => now(), 'updated_at' => now()]);
        $night = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($e->fresh(), '2026-11-01', '2026-11-30')['totals']['night'];
        $this->assertSame(['unverifiable', 'counterpart_form_pay_or_rest'], [$night['status'], $night['reason']]);
    }

    public function test_conventional_seniority_days_are_added_at_the_closing_prorata_before_rounding(): void
    {
        $this->law();
        $cc = $this->cc('9216');
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $this->provision($cc, 'workforce_leave', 'annual_leave_seniority', ['tiers' => [['min_years' => 10, 'days' => 1], ['min_years' => 15, 'days' => 2], ['min_years' => 20, 'days' => 3]],
            'basis' => 'ouvrables', 'granted_at' => 'acquisition_period_end', 'prorata' => true, 'before_rounding' => true]);
        $type = LeaveType::create(['company_id' => $this->co->id, 'code' => 'cp_sen', 'name' => 'CP', 'category' => 'paid_leave', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY, 'annual_entitlement_hundredths' => 2500,
            'requires_approval' => true, 'is_paid' => true, 'enabled' => true, 'metadata' => ['paid_leave' => ['basis' => 'ouvrables', 'entitlement' => 'inherited']]]);
        $senior = $this->presenceEmployee('Senior');
        $senior->forceFill(['hire_date' => '2010-01-01'])->save(); // 16 years at 31 May 2026
        $young = $this->presenceEmployee('Jeune');
        $young->forceFill(['hire_date' => '2025-06-01'])->save();
        foreach (['2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05'] as $m) {
            app(AccrueLeaveUseCase::class)->executeForEmployee($this->co->id, $senior->id, $m);
            app(AccrueLeaveUseCase::class)->executeForEmployee($this->co->id, $young->id, $m);
        }
        app(PaidLeaveAcquisitionClosing::class)->close($this->co->fresh(), '2025-06-01', true);
        $this->assertSame(3200, LeaveLedger::computeBalance($this->co->id, $senior->id, $type->id)['available'], '30 + 2 seniority days (15 years tier)');
        $this->assertSame(3000, LeaveLedger::computeBalance($this->co->id, $young->id, $type->id)['available'], 'no seniority');
        $this->assertSame(1, LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $senior->id)->where('entry_type', LeaveLedgerEntry::TYPE_GRANT)->count());
    }

    public function test_reextraction_supersedes_unvalidated_proposals_and_never_touches_validated_ones(): void
    {
        $cc = $this->cc('9020');
        $a = ConventionArticle::create(['convention_collective_id' => $cc->id, 'source' => 'kali', 'source_ref' => 'KALIARTI-TEST-2', 'text_ref' => 'KALITEXT-TEST', 'text_title' => 'Durée et organisation du travail dans les activités du transport sanitaire',
            'num' => '5', 'state' => 'VIGUEUR_ETEN', 'topics' => [], 'section_path' => [], 'effective_from' => '2016-01-01', 'content_hash' => md5('y'),
            'content' => 'Le taux de cette majoration est égal à 25 % pour les 8 premières heures supplémentaires, et de 50 % pour les suivantes.', 'extracted_at' => now()]);
        // former readings of this article (no context) : one to review, one validated
        $old = $this->provision($cc, 'workforce_payroll', 'overtime_premium', ['tiers' => [['from_hour' => 36, 'rate_percent' => 25]]], null, false);
        $kept = $this->provision($cc, 'workforce', 'break_min_minutes', ['amount' => 20], null, true);
        foreach ([$old, $kept] as $r) {
            ConventionExtraction::create(['convention_collective_id' => $cc->id, 'convention_article_id' => $a->id, 'convention_collective_rule_id' => $r->id, 'extractor' => 'old', 'rule_key' => $r->rule_key,
                'excerpt' => 'x', 'confidence' => 0.5, 'outcome' => 'submitted', 'proposal' => []]);
        }
        Carbon::setTestNow('2026-12-01 09:00:05');
        $stats = app(ProvisionExtractionService::class)->reextract($cc);
        $this->assertSame([1, 1], [$stats['superseded'], $stats['validated_to_review_again']]);
        $this->assertTrue($old->fresh()->effective_until->lt($old->fresh()->effective_from), 'the context-less reading never applies');
        $this->assertNull($kept->fresh()->effective_until, 'a validated provision is never modified (reported for the reviewer)');
        $new = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->where('rule_key', 'overtime_premium')->where('id', '!=', $old->id)->firstOrFail();
        $this->assertSame(['sub_sectors' => ['transport_sanitaire']], $new->population);
        Carbon::setTestNow('2026-12-01 09:00:10');
        $again = app(ProvisionExtractionService::class)->reextract($cc);
        $this->assertSame([0, 'unchanged'], [$again['superseded'], $again['unchanged'] ? 'unchanged' : 'changed'], 'idempotent : the same reading changes nothing');
    }
}
