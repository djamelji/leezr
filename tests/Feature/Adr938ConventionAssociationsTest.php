<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Conventions\ApplicableConvention;
use App\Modules\Workforce\Conventions\ConventionDiscovery;
use App\Modules\Workforce\Conventions\JobdomainConventionAssociation;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-938 — ONE engine of candidate conventions per trade activity (official scope › Platform association › partial scope ›
 * observation), administered in Platform › JobDomain (justified include / exclude, stale when the official scope changes),
 * read by the company (proposals, « other convention » only with a justification) ; an unconfirmed convention is never
 * applied ; the fictitious IDCC 3248 data is no longer system data.
 */
class Adr938ConventionAssociationsTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Jobdomain $jd;

    /** @var array<string, ConventionCollective> */
    private array $cc = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        JobdomainRegistry::sync();
        $this->jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $this->jd->update(['activity_codes' => ['FR' => ['49.41B', '52.10B']]]);
        // official scopes as the KALI import stores them (ADR-932) ; inactive, without rules — still real conventions
        $this->cc['16'] = $this->conv('16', 'Transports routiers', ['49.41B' => [], '52.10B' => ['conditional' => true], '52.29A' => []]);
        $this->cc['44'] = $this->conv('44', 'Industries chimiques', ['52.10B' => []]);
        $this->cc['1880'] = $this->conv('1880', 'Négoce de l\'ameublement', ['52.10B' => []]);
        $this->cc['1501'] = $this->conv('1501', 'Restauration rapide', ['56.10C' => []]);
        $this->cc['3248'] = $this->conv('3248', 'Métallurgie', ['25.11Z' => []]);
        $this->cc['3248']->update(['is_active' => true]); // as the former system seeder left it
    }

    private function conv(string $idcc, string $name, array $codes): ConventionCollective
    {
        $official = collect($codes)->map(fn ($o) => $o + ['mention' => 'cited', 'article' => '1er', 'excerpt' => 'champ', 'partial' => false, 'conditional' => false])->all();

        return ConventionCollective::create(['idcc' => $idcc, 'short_name' => $name, 'full_name' => $name, 'market_key' => 'FR', 'is_active' => false,
            'source_ref' => 'KALICONT'.$idcc, 'activity_criteria' => ['official' => ['codes' => $official, 'as_of' => '2026-11-28']]]);
    }

    private function discover(?string $naf): array
    {
        $this->co->update(['naf_code' => $naf]);

        return app(ConventionDiscovery::class)->forCompany($this->co->fresh());
    }

    private function idcc(array $d): array
    {
        return array_column($d['candidates'], 'idcc');
    }

    private function operator(): PlatformUser
    {
        $role = PlatformRole::create(['key' => 'jd938', 'name' => 'JD']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['manage_jobdomains', 'view_jobdomains'])->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => 'J', 'last_name' => 'D', 'email' => 'jd938@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function fw(): array
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/workforce/working-time-setup')->assertOk()->json('framework');
    }

    public function test_logistics_49_41b_gets_idcc_16_by_its_official_scope_never_metallurgy(): void
    {
        $d = $this->discover('49.41B');
        $this->assertSame('16', $d['candidates'][0]['idcc']);
        $this->assertSame('official_scope', $d['candidates'][0]['match']);
        // the conventions of the trade's other activity (52.10B) stay below, « to check »
        $this->assertSame(['activity_code_differs'], array_values(array_unique(array_column(array_slice($d['candidates'], 1), 'match'))));
        $this->assertSame($this->cc['16']->id, $d['single_match'], 'one official match : pre-selected, never confirmed');
        $this->assertNotContains('3248', $this->idcc($this->discover(null)));
        $this->co->update(['naf_code' => '49.41B']);
        $fw = $this->fw();
        $this->assertSame('16', $fw['available'][0]['idcc']);
        $this->assertEqualsCanonicalizing(['16', '44', '1880'], array_column($fw['available'], 'idcc'), 'the trade\'s proposals only : no unfiltered list of the market');
        $this->assertNull($fw['current']);
    }

    public function test_a_narrow_scope_citing_the_same_code_never_outranks_the_trade_convention(): void
    {
        $this->conv('7004', 'Coopératives agricoles laitières', ['49.41B' => []]); // road collection of milk : one code
        $d = $this->discover('49.41B');
        $this->assertSame(['16', '7004'], array_slice($this->idcc($d), 0, 2), 'IDCC 16 covers many codes of the trade\'s divisions');
        $this->assertTrue($d['ambiguous']);
        $this->assertNull($d['single_match'], 'two official scopes : the company chooses');
    }

    public function test_warehousing_has_several_candidates_and_a_conditional_scope_is_to_examine(): void
    {
        $d = $this->discover('52.10B');
        $this->assertEqualsCanonicalizing(['44', '1880', '16'], $this->idcc($d));
        $this->assertSame('16', end($d['candidates'])['idcc'], 'conditional mention ranks after plain official ones');
        $this->assertSame('official_scope_partial', collect($d['candidates'])->firstWhere('idcc', '16')['match']);
        $this->assertTrue($d['ambiguous']);
        $this->assertNull($d['single_match'], 'never pre-selected when ambiguous');
    }

    public function test_another_trade_gets_its_own_convention(): void
    {
        $this->co->update(['jobdomain_key' => 'beta-services']);
        $this->assertSame(['1501'], $this->idcc($this->discover('56.10C')));
        $this->assertSame(['3248'], $this->idcc($this->discover('25.11Z')), 'the real Métallurgie stays available where it applies');
    }

    public function test_no_dsn_observation_does_not_empty_the_proposals(): void
    {
        $this->assertNull($this->cc['16']->activity_criteria['observed'] ?? null);
        $this->assertNotEmpty($this->discover('49.41B')['candidates']);
        $this->assertEqualsCanonicalizing(['16', '44', '1880'], $this->idcc($this->discover(null)), 'trade activities when the company has no code');
    }

    /** ADR-946 — (DEV recipe) once the Platform excludes the narrow scope, the activity is no longer « ambiguous » on Platform either */
    public function test_an_excluded_convention_no_longer_makes_the_activity_ambiguous_on_platform(): void
    {
        $this->cc['7004'] = $this->conv('7004', 'Coopératives agricoles laitières', ['49.41B' => []]);
        $op = $this->operator();
        $row = fn () => collect($this->actingAs($op, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk()->json('codes'))->firstWhere('code', '49.41B');
        $this->assertTrue($row()['ambiguous'], 'two official scopes');
        $this->actingAs($op, 'platform')->postJson("/api/platform/jobdomains/{$this->jd->id}/conventions/associations", ['market_key' => 'FR', 'activity_code' => '49.41B',
            'convention_collective_id' => $this->cc['7004']->id, 'decision' => 'exclude', 'justification' => 'Coopératives laitières : hors logistique pour compte de tiers'])->assertCreated();
        $this->assertSame(['16'], array_column($row()['candidates'], 'idcc'));
        $this->assertFalse($row()['ambiguous'], 'the excluded convention no longer competes');
        $this->assertFalse($this->discover('49.41B')['ambiguous'], 'same reading as the companies');
    }

    public function test_platform_excludes_and_includes_with_a_justification_and_decisions_go_stale(): void
    {
        $op = $this->operator();
        $url = "/api/platform/jobdomains/{$this->jd->id}/conventions/associations";
        $this->actingAs($op, 'platform')->postJson($url, ['market_key' => 'FR', 'activity_code' => '52.10B', 'convention_collective_id' => $this->cc['44']->id, 'decision' => 'exclude'])->assertStatus(422);
        $this->actingAs($op, 'platform')->postJson($url, ['market_key' => 'FR', 'activity_code' => '52.10B', 'convention_collective_id' => $this->cc['44']->id, 'decision' => 'exclude',
            'justification' => 'Chimie : hors entreposage logistique pour compte de tiers'])->assertCreated();
        $this->assertNotContains('44', $this->idcc($this->discover('52.10B')));
        $act = $this->actingAs($op, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk()->json('codes');
        $row = collect($act)->firstWhere('code', '52.10B');
        $this->assertSame('44', $row['excluded'][0]['idcc']);
        $this->assertNotContains('44', array_column($row['candidates'], 'idcc'));
        // a convention the official scope does not cite, associated with conditions
        $this->actingAs($op, 'platform')->postJson($url, ['market_key' => 'FR', 'activity_code' => '49.41B', 'convention_collective_id' => $this->cc['1880']->id, 'decision' => 'include',
            'justification' => 'Livraison de mobilier par des négociants', 'conditions' => ['real_activity' => 'livraison de meubles', 'hack' => 'x']])->assertCreated();
        $d = $this->discover('49.41B');
        $this->assertSame('administered', collect($d['candidates'])->firstWhere('idcc', '1880')['match']);
        $this->assertSame(['real_activity' => 'livraison de meubles'], JobdomainConventionAssociation::where('convention_collective_id', $this->cc['1880']->id)->value('conditions'));
        $this->assertSame('16', $d['candidates'][0]['idcc'], 'official scope outranks an administered association');
        // the official scope changes after the decision → « to review »
        $this->actingAs($op, 'platform')->postJson($url, ['market_key' => 'FR', 'activity_code' => '49.41B', 'convention_collective_id' => $this->cc['16']->id, 'decision' => 'include',
            'justification' => 'Transport routier de marchandises : cœur du métier'])->assertCreated();
        $crit = $this->cc['16']->activity_criteria;
        $crit['official']['codes']['49.41B']['partial'] = true;
        $this->cc['16']->update(['activity_criteria' => $crit]);
        $row = collect($this->actingAs($op, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->json('codes'))->firstWhere('code', '49.41B');
        $this->assertTrue($row['stale']);
        $this->actingAs($op, 'platform')->deleteJson("$url/".JobdomainConventionAssociation::where('convention_collective_id', $this->cc['44']->id)->value('id'))->assertOk();
        $this->assertContains('44', $this->idcc($this->discover('52.10B')), 'decision withdrawn : automatic evidence again');
    }

    public function test_company_confirms_a_proposal_or_another_convention_only_with_a_justification(): void
    {
        $this->co->update(['naf_code' => '49.41B']);
        $h = ['X-Company-Id' => $this->co->id];
        $this->actingAs($this->owner)->withHeaders($h)->getJson('/api/workforce/working-time-setup/conventions/search?q=restauration')->assertOk()->assertJsonPath('conventions.0.idcc', '1501');
        $this->actingAs($this->owner)->withHeaders($h)->postJson('/api/workforce/working-time-setup/convention', ['convention_collective_id' => $this->cc['1501']->id])->assertStatus(422)->assertJsonValidationErrors('justification');
        $fw = $this->actingAs($this->owner)->withHeaders($h)->postJson('/api/workforce/working-time-setup/convention', ['convention_collective_id' => $this->cc['1501']->id,
            'justification' => 'Notre activité principale est la restauration rapide'])->assertOk()->json();
        $this->assertSame('1501', $fw['current']['idcc']);
        $this->assertFalse($fw['current_still_proposed']);
        $this->assertSame('other', $this->co->fresh()->convention_basis['origin']);
        $this->actingAs($this->owner)->withHeaders($h)->postJson('/api/workforce/working-time-setup/convention', ['convention_collective_id' => $this->cc['16']->id])->assertOk();
        $basis = $this->co->fresh()->convention_basis;
        $this->assertSame(['proposal', 'official_scope', '49.41B'], [$basis['origin'], $basis['match'], $basis['evidence'][0]['code']]);
        // an establishment : another convention needs a reason too
        $this->actingAs($this->owner)->withHeaders($h)->postJson('/api/workforce/establishments', ['name' => 'Dépôt', 'convention_collective_id' => $this->cc['1501']->id])->assertStatus(422);
    }

    public function test_a_signup_choice_outside_the_proposals_is_recorded_to_justify_never_confirmed(): void
    {
        $this->co->update(['naf_code' => '49.41B']);
        \App\Modules\Workforce\Conventions\CompanyConventionSetup::forExisting($this->co->fresh(), $this->cc['1501']->id, null, null); // inactive, outside proposals
        $co = $this->co->fresh();
        $this->assertSame($this->cc['1501']->id, $co->default_convention_collective_id);
        $this->assertNull($co->convention_confirmed_at, 'to justify : never confirmed automatically');
        $this->assertSame('other_unjustified', $co->convention_basis['origin']);
        $this->assertNull(ApplicableConvention::resolve($co, null)['id']);
        \App\Modules\Workforce\Conventions\CompanyConventionSetup::forExisting($this->co->fresh(), $this->cc['16']->id, null, null); // a proposal (inactive : imported)
        $this->assertNotNull($this->co->fresh()->convention_confirmed_at);
        // contract form selector : proposals + confirmed only
        $ids = array_column($this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/workforce/conventions')->assertOk()->json(), 'idcc');
        $this->assertContains('16', $ids);
        $this->assertNotContains('3248', $ids);
    }

    public function test_the_activity_code_entered_in_the_company_profile_is_the_one_used(): void
    {
        $this->co->update(['naf_code' => null]);
        \App\Core\Fields\FieldDefinitionCatalog::sync();
        \App\Core\Fields\FieldActivation::updateOrCreate(['company_id' => $this->co->id, 'field_definition_id' => \App\Core\Fields\FieldDefinition::where('code', 'naf_code')->value('id')], ['enabled' => true, 'order' => 2]);
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->putJson('/api/company', ['name' => $this->co->name, 'dynamic_fields' => ['naf_code' => '56.10C']])->assertOk();
        $d = app(ConventionDiscovery::class)->forCompany($this->co->fresh());
        $this->assertSame('56.10C', $d['activity_code']);
        $this->assertSame('1501', $d['candidates'][0]['idcc']);
    }

    public function test_an_unconfirmed_company_convention_is_never_applied(): void
    {
        $this->co->forceFill(['default_convention_collective_id' => $this->cc['3248']->id, 'convention_confirmed_at' => null])->save();
        $r = ApplicableConvention::resolve($this->co->fresh(), null);
        $this->assertNull($r['id']);
        $this->assertSame(['company_unconfirmed', $this->cc['3248']->id], [$r['origin'], $r['pending_id']]);
        $this->assertTrue($this->fw()['unconfirmed_legacy']);
        $this->co->forceFill(['convention_confirmed_at' => now()])->save();
        $this->assertSame($this->cc['3248']->id, ApplicableConvention::resolve($this->co->fresh(), null)['id']);
    }

    public function test_the_fictitious_metallurgy_data_is_no_longer_system_data_and_is_withdrawn_safely(): void
    {
        $this->assertStringNotContainsString('$this->call(ConventionCollectiveSeeder::class)', file_get_contents(database_path('seeders/SystemSeeder.php')));
        $this->seed(\Database\Seeders\ConventionCollectiveSeeder::class); // the test fixture still exists, for engine tests
        $cc = ConventionCollective::where('idcc', '3248')->first();
        $this->assertSame(3, ConventionCollectiveRule::where('convention_collective_id', $cc->id)->count());
        $migration = require database_path('migrations/2026_12_31_000018_adr938_withdraw_test_convention_data.php');
        $migration->up();
        $this->assertSame(0, ConventionCollectiveRule::where('convention_collective_id', $cc->id)->count());
        $this->assertFalse((bool) $cc->fresh()->is_active);
        $this->assertNotNull($cc->fresh(), 'the real convention stays in the referential');
        // a company that CONFIRMED it keeps it : no deactivation
        $this->seed(\Database\Seeders\ConventionCollectiveSeeder::class);
        $cc->update(['is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $migration->up();
        $this->assertTrue((bool) $cc->fresh()->is_active);
        $this->assertSame($cc->id, $this->co->fresh()->default_convention_collective_id);
    }
}
