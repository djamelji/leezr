<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Markets\MarketRuleSet;
use App\Core\Markets\PublicHolidays;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\WorkLocation;
use App\Core\Workforce\Services\PayrollRuleResolver;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C1 (ADR-907) — universal rule engine : dated versions with scope, articulation, source and review status ; four eyes
 * then a legal review by a DESIGNATED reviewer (never simulated by the super-admin bypass, never the author nor the
 * publisher) ; historical rules unchanged and « to review » ; convention rules applied only once validated ; Market
 * subdivisions and admitted zones ; tenant-isolated establishments ; first versions only for defined rules.
 * Values below marked « test » are fixtures of the mechanism, never legal values.
 */
class C1RuleEngineTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private function operator(array $perms, string $key, bool $superAdmin = false): PlatformUser
    {
        $role = PlatformRole::firstOrCreate(['key' => $superAdmin ? 'super_admin' : $key], ['name' => ucfirst($key)]);
        if (! $superAdmin) {
            $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        }
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function resolver(): WorkforceRuleResolver
    {
        return app(WorkforceRuleResolver::class);
    }

    public function test_historical_rules_keep_their_effect_and_are_to_review(): void
    {
        $this->presenceCompany();
        $this->assertSame(0, MarketRuleSet::where('market_key', 'FR')->where('review_status', '!=', RuleReviewStatus::TO_REVIEW)->count(), 'no historical rule is « validated » : no review is simulated');
        $this->assertSame(0, MarketRuleSet::where('market_key', 'FR')->whereNotNull('articulation')->count());
        $r = $this->resolver()->resolveWorkTimeRules($this->co)['daily_hours_max'];
        $this->assertSame(10, (int) $r['value']);
        $this->assertSame('market_law', $r['source']);
        $this->assertSame('to_review', $r['review_status']);
        $this->assertSame(['mode' => 'ceiling', 'origin' => 'legacy'], $r['articulation']);
        $api = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
        $row = collect($api->getJson('/api/workforce/config/work-time')->assertOk()->json())->flatten(1)->firstWhere('key', 'daily_hours_max')
            ?? collect($api->getJson('/api/workforce/config/work-time')->json('rules'))->firstWhere('key', 'daily_hours_max');
        $this->assertSame('to_review', $row['review_status'], 'the Company sees that the legal value is still to be reviewed');
    }

    public function test_four_eyes_then_legal_review_by_a_designated_reviewer_only(): void
    {
        $this->presenceCompany();
        $author = $this->operator(['manage_markets', 'review_market_rules_legal'], 'author');
        $publisher = $this->operator(['publish_market_rules', 'review_market_rules_legal'], 'publisher');
        $reviewer = $this->operator(['view_markets', 'review_market_rules_legal'], 'reviewer');
        $root = $this->operator([], 'root', true);
        $url = '/api/platform/markets/FR/rules/proposals';
        $body = ['domain' => 'workforce_time', 'rule_key' => 'time.geo_retention', 'value' => ['days' => 30], 'reference' => 'Source (test)',
            'effective_from' => now()->addDays(5)->toDateString(), 'articulation' => ['days' => ['mode' => 'ceiling']]];

        $id = $this->actingAs($author, 'platform')->postJson($url, $body)->assertCreated()->json('proposal.id');
        $this->assertSame(['days' => ['mode' => 'ceiling']], \App\Modules\Platform\Markets\Rules\MarketRuleProposal::find($id)->articulation);
        $this->actingAs($publisher, 'platform')->postJson("{$url}/{$id}/approve")->assertOk();
        $row = MarketRuleSet::where('source', 'platform')->firstOrFail();
        $this->assertSame(RuleReviewStatus::TO_REVIEW, $row->effectiveReviewStatus(), 'four eyes publish « to review », never « validated »');
        $this->assertSame(['days' => ['mode' => 'ceiling']], $row->articulation);

        $review = "/api/platform/markets/FR/rules/versions/{$row->id}/legal-review";
        $ok = ['decision' => 'validated', 'note' => 'Source vérifiée (test du mécanisme)', 'source_checked' => true]; // ADR-933 : the attestation
        $this->actingAs($root, 'platform')->postJson($review, $ok)->assertForbidden(); // super-admin bypass is not a designation
        $this->actingAs($author, 'platform')->postJson($review, $ok)->assertForbidden(); // never the author
        $this->actingAs($publisher, 'platform')->postJson($review, $ok)->assertForbidden(); // never the publisher
        $this->actingAs($reviewer, 'platform')->postJson($review, ['decision' => 'validated', 'note' => 'ok'])->assertStatus(422); // a real note
        $this->actingAs($reviewer, 'platform')->postJson($review, ['source_checked' => false] + $ok)->assertStatus(422); // ADR-933 : never without reading the source
        $this->actingAs($reviewer, 'platform')->postJson($review, $ok)->assertOk()->assertJsonPath('review_status', 'validated');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'market_rule.legal_review', 'target_id' => (string) $row->id]);
        $index = $this->actingAs($reviewer, 'platform')->getJson('/api/platform/markets/FR/rules')->assertOk()->json();
        $this->assertSame(3, $index['legal_reviewers']);
        $v = collect(collect($index['rules'])->firstWhere('rule_key', 'time.geo_retention')['versions'])->firstWhere('id', $row->id);
        $this->assertSame('reviewer Op', $v['legal_reviewed_by_name']);

        // the validation is bound to the reviewed value : a later change of value → « to review » again
        $row->forceFill(['value' => ['days' => 31]])->save();
        $this->assertSame(RuleReviewStatus::TO_REVIEW, $row->fresh()->effectiveReviewStatus());
    }

    public function test_an_unvalidated_convention_rule_is_discarded_never_applied_silently(): void
    {
        $this->presenceCompany();
        $cc = ConventionCollective::create(['idcc' => '0000', 'short_name' => 'CC test', 'full_name' => 'Convention de test', 'market_key' => 'FR', 'effective_from' => '2020-01-01', 'is_active' => true]);
        $rule = ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'break_min_minutes',
            'value' => ['amount' => 30], 'effective_from' => '2020-01-01', 'override_mode' => 'minimum', 'source' => 'custom', 'reference' => 'Article test']);
        $pay = ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce_payroll', 'rule_type' => 'contribution', 'rule_key' => 'contribution_cc_test',
            'value' => ['employee_rate_bps' => 10, 'employer_rate_bps' => 10, 'base_type' => 'gross', 'label' => 'Test', 'category' => 'other', 'code' => 'CCTEST'], 'effective_from' => '2020-01-01', 'override_mode' => 'supplement', 'source' => 'custom', 'reference' => 'Article test']);
        $this->co->update(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()]); // ADR-938 : only a confirmed convention applies

        $r = $this->resolver()->resolveBreakRules($this->co->fresh())['min_duration_minutes'];
        $this->assertSame('market_law', $r['source'], 'a convention rule not validated is never applied');
        $this->assertContains('not_validated', array_column($r['conflicts'], 'reason'));
        $payroll = app(PayrollRuleResolver::class)->resolveContributionsWithCC('FR', now(), $cc->id, $this->co->id);
        $this->assertNotContains('contribution_cc_test', array_column($payroll, 'rule_key'), 'payroll preparation keeps working without the unvalidated convention rule');

        $reviewer = $this->operator(['view_markets', 'review_market_rules_legal'], 'reviewer');
        $this->actingAs($reviewer, 'platform')->postJson("/api/platform/rule-governance/conventions/{$cc->id}/rules/{$rule->id}/legal-review", ['decision' => 'validated', 'note' => 'Article vérifié (test du mécanisme)', 'source_checked' => true])->assertOk();
        $r = $this->resolver()->resolveBreakRules($this->co->fresh())['min_duration_minutes'];
        $this->assertSame('convention', $r['source']);
        $this->assertSame(30, (int) $r['value']);
        $list = $this->actingAs($reviewer, 'platform')->getJson('/api/platform/rule-governance/conventions')->assertOk()->json('conventions.0.rules');
        $this->assertTrue(collect($list)->firstWhere('id', $rule->id)['applied']);
        $this->assertFalse(collect($list)->firstWhere('id', $pay->id)['applied']);
    }

    /** A dated version of the Market carrying its articulation (test data). */
    private function version(string $rule, array $value, array $articulation, ?string $scope = 'national'): MarketRuleSet
    {
        return MarketRuleSet::create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $rule, 'scope' => $scope, 'value' => $value, 'articulation' => $articulation,
            'effective_from' => now()->subDay()->toDateString(), 'source' => 'platform', 'reference' => 'Version de test']);
    }

    public function test_the_articulation_mode_of_the_version_governs_the_layers(): void
    {
        $this->presenceCompany();
        // public_order : no Company value
        $this->version('rest_daily_min', ['amount' => 11, 'unit' => 'hours'], ['amount' => ['mode' => 'public_order']]);
        $this->expectExceptionOnSet(fn () => $this->resolver()->setWorkTimeRule($this->co, 'daily_rest_min_hours', 12));
        // supplementary : a unilateral setting is not an agreement ; a validated convention replaces the Market value
        $this->version('daily_hours_max', ['amount' => 10, 'unit' => 'hours'], ['amount' => ['mode' => 'supplementary']]);
        $this->expectExceptionOnSet(fn () => $this->resolver()->setWorkTimeRule($this->co, 'daily_hours_max', 9));
        $cc = ConventionCollective::create(['idcc' => '0001', 'short_name' => 'CC', 'full_name' => 'CC', 'market_key' => 'FR', 'effective_from' => '2020-01-01', 'is_active' => true]);
        ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'daily_hours_max', 'value' => ['amount' => 12],
            'effective_from' => '2020-01-01', 'override_mode' => 'replace', 'source' => 'custom', 'reference' => 'Accord test', 'review_status' => 'validated', 'reviewed_value' => ['amount' => 12]]);
        $this->co->update(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()]); // ADR-938 : only a confirmed convention applies
        $r = $this->resolver()->resolveWorkTimeRules($this->co->fresh());
        $this->assertSame(12, (int) $r['daily_hours_max']['value']);
        $this->assertSame('convention', $r['daily_hours_max']['source']);
        $this->assertSame(['mode' => 'supplementary', 'origin' => 'version'], $r['daily_hours_max']['articulation']);
        $this->assertSame(['mode' => 'public_order', 'origin' => 'version'], $r['daily_rest_min_hours']['articulation']);
        // floor (historical behaviour of weekly rest) : a more protective Company value is accepted
        $this->resolver()->setWorkTimeRule($this->co, 'weekly_rest_min_hours', 40);
        $this->assertSame(40, (int) $this->resolver()->resolveWorkTimeRules($this->co->fresh())['weekly_rest_min_hours']['value']);
    }

    private function expectExceptionOnSet(callable $fn): void
    {
        try {
            $fn();
            $this->fail('the setting should have been refused');
        } catch (\DomainException) {
            $this->assertTrue(true);
        }
    }

    public function test_subdivision_versions_and_holidays_apply_only_to_places_of_that_subdivision(): void
    {
        $this->presenceCompany();
        DB::table('market_subdivisions')->insert(['market_key' => 'FR', 'key' => 'sub-test', 'name' => 'Subdivision de test', 'created_at' => now(), 'updated_at' => now()]);
        $nationalCount = MarketRuleSet::where('rule_key', 'rest_daily_min')->count();
        $this->version('rest_daily_min', ['amount' => 12, 'unit' => 'hours'], [], 'sub-test');
        $this->assertSame($nationalCount, MarketRuleSet::where('rule_key', 'rest_daily_min')->count(), 'a subdivision version is never read as national');

        $est = Establishment::create(['company_id' => $this->co->id, 'name' => 'Site régional', 'subdivision_key' => 'sub-test', 'timezone' => 'Indian/Reunion']);
        $loc = WorkLocation::create(['company_id' => $this->co->id, 'name' => 'Quai', 'type' => 'internal', 'enabled' => true, 'establishment_id' => $est->id]);
        $e = $this->presenceEmployee('Regional');
        $contract = EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->firstOrFail();
        $contract->forceFill(['metadata' => ['work_location_id' => $loc->id]])->save();

        $regional = $this->resolver()->resolveWorkTimeRules($this->co, null, $contract->fresh())['daily_rest_min_hours'];
        $this->assertSame(12, (int) $regional['value']);
        $this->assertSame('sub-test', $regional['scope']);
        $this->assertSame(11, (int) $this->resolver()->resolveWorkTimeRules($this->co)['daily_rest_min_hours']['value'], 'elsewhere : the national version');
        $this->assertSame('Indian/Reunion', ShiftTime::placeZone($this->co->id, $loc->id), 'the zone of the place comes from its establishment');

        DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => '2026-12-20', 'name' => 'Férié local (test)', 'scope' => 'sub-test', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        PublicHolidays::flush();
        $this->assertArrayHasKey('2026-12-20', PublicHolidays::calendarFor('FR', 2026, 'sub-test') ?? []);
        $this->assertArrayNotHasKey('2026-12-20', PublicHolidays::calendarFor('FR', 2026) ?? []);
    }

    public function test_establishments_are_tenant_isolated_and_zones_checked(): void
    {
        $this->presenceCompany();
        Market::where('key', 'FR')->update(['admitted_timezones' => json_encode(['Indian/Reunion'])]);
        $api = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
        $a = $api->postJson('/api/workforce/establishments', ['name' => 'Siège', 'is_primary' => true, 'timezone' => 'Indian/Reunion'])->assertCreated();
        $this->assertSame([], $a->json('warnings'));
        $w = $api->postJson('/api/workforce/establishments', ['name' => 'Bureau', 'timezone' => 'America/New_York'])->assertCreated()->json('warnings');
        $this->assertCount(1, $w, 'a zone outside the Market is reported');
        $api->postJson('/api/workforce/establishments', ['name' => 'X', 'subdivision_key' => 'inconnue'])->assertStatus(422);
        $this->assertSame('Indian/Reunion', ShiftTime::placeZone($this->co->id, null), 'no place : the primary establishment, before the Market');
        $mine = $a->json('establishment.id');

        $other = $this->co;
        $otherOwner = $this->owner;
        $this->presenceCompany();
        $api2 = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
        $api2->putJson("/api/workforce/establishments/{$mine}", ['name' => 'Piraté'])->assertNotFound();
        $this->assertSame([], $api2->getJson('/api/workforce/establishments')->assertOk()->json('establishments'));
        $api2->postJson('/api/workforce/planning/locations', ['name' => 'Quai', 'establishment_id' => $mine])->assertStatus(422);
        $this->assertSame('Siège', Establishment::withoutGlobalScopes()->find($mine)->name);
        $this->assertNotSame($other->id, $this->co->id);
        unset($otherOwner);
    }

    public function test_market_geography_is_platform_data_with_rights(): void
    {
        $this->presenceCompany();
        $reader = $this->operator(['view_markets'], 'reader');
        $manager = $this->operator(['manage_markets'], 'manager');
        $this->actingAs($reader, 'platform')->getJson('/api/platform/markets/FR/geography')->assertOk()->assertJsonPath('admitted_timezones', ['Europe/Paris']);
        $this->actingAs($reader, 'platform')->putJson('/api/platform/markets/FR/zones', ['admitted_timezones' => ['Indian/Reunion']])->assertForbidden();
        $this->actingAs($manager, 'platform')->putJson('/api/platform/markets/FR/zones', ['admitted_timezones' => ['Indian/Reunion', 'Pas/UneZone']])->assertStatus(422);
        $this->actingAs($manager, 'platform')->putJson('/api/platform/markets/FR/zones', ['admitted_timezones' => ['Indian/Reunion']])->assertOk()
            ->assertJsonPath('admitted_timezones', ['Europe/Paris', 'Indian/Reunion']);
        $this->actingAs($manager, 'platform')->postJson('/api/platform/markets/FR/subdivisions', ['key' => 'territoire-test', 'name' => 'Territoire', 'timezone' => 'America/Cayenne'])->assertStatus(422); // zone not admitted
        $this->actingAs($manager, 'platform')->postJson('/api/platform/markets/FR/subdivisions', ['key' => 'territoire-test', 'name' => 'Territoire', 'timezone' => 'Indian/Reunion'])->assertOk();
        Establishment::create(['company_id' => $this->co->id, 'name' => 'Site', 'subdivision_key' => 'territoire-test']);
        $this->actingAs($manager, 'platform')->deleteJson('/api/platform/markets/FR/subdivisions/territoire-test')->assertStatus(422); // in use
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'market.subdivision_created']);
    }

    public function test_a_first_version_only_for_a_defined_rule_and_a_market_without_rules_stays_not_configured(): void
    {
        Market::updateOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->presenceCompany('GB', 'Europe/London');
        $author = $this->operator(['manage_markets'], 'author');
        $url = '/api/platform/markets/GB/rules/proposals';
        $base = ['domain' => 'workforce', 'reference' => 'Source (test)', 'effective_from' => now()->addDays(3)->toDateString()];
        $this->actingAs($author, 'platform')->postJson($url, $base + ['rule_key' => 'invented_rule', 'value' => ['amount' => 1]])->assertStatus(422);
        $this->actingAs($author, 'platform')->postJson($url, $base + ['rule_key' => 'daily_hours_max', 'value' => ['amount' => 9]])->assertStatus(422); // missing « unit »
        $this->actingAs($author, 'platform')->postJson($url, $base + ['rule_key' => 'daily_hours_max', 'value' => ['amount' => 9, 'unit' => 'hours'], 'articulation' => ['amount' => ['mode' => 'branch_locked']]])->assertStatus(422); // direction needed
        $this->actingAs($author, 'platform')->postJson($url, $base + ['rule_key' => 'daily_hours_max', 'value' => ['amount' => 9, 'unit' => 'hours']])->assertCreated();
        $r = $this->resolver()->resolveWorkTimeRules($this->co)['daily_hours_max'];
        $this->assertSame('to_complete', $r['source'], 'a proposal is applied to nobody : GB stays not configured');
        $this->assertSame(0, MarketRuleSet::where('market_key', 'GB')->count());
    }
}
