<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyRole;
use App\Core\Companies\CompanyProvisioner;
use App\Core\Fields\FieldActivation;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainCapabilities;
use App\Core\Models\User;
use App\Core\Workforce\Conventions\PopulationInference;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\ContractTermsConfirmation;
use App\Modules\Workforce\Contract\RegulatoryContext;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * MF-4 (C5 / C6, R-019, R-092, R-023, U-29) — a trade DECLARES its population dimensions and values, its act presets
 * and its activities ; the universal engines iterate what is declared. Logistics behaves exactly as before (snapshot
 * taken on the code preceding MF-4) ; a trade created in Platform declares its own without a deploy and its first
 * company receives the legal identity and a universal, non-empty start. Trades and companies are fictitious.
 */
class Mf4JobdomainCapabilitiesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany(); // logistics company ($this->co)
        PopulationInference::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function restaurantOverlay(): array
    {
        return [
            'population' => ['dimensions' => [
                ['key' => 'service_zone', 'label' => 'Zone de service', 'confirm' => true, 'values' => [['key' => 'salle', 'label' => 'Salle'], ['key' => 'cuisine', 'label' => 'Cuisine']],
                    'title_hints' => ['cuisine' => '/\b(cuisinier|commis|plongeur)\b/iu']],
            ], 'activity_evidence' => []],
            'act_presets' => [['key' => 'catering_event', 'name' => 'Prestation traiteur', 'unit' => 'prestation']],
            'activities' => [['key' => 'cooking', 'label' => 'Cuisine']],
        ];
    }

    public function test_logistics_population_is_identical_to_before_mf4(): void
    {
        $before = json_decode(file_get_contents(base_path('tests/Fixtures/mf4-logistique-population-before.json')), true);
        foreach (array_keys($before) as $i => $title) {
            $e = $this->presenceEmployee('P'.$i);
            if ($title !== '') {
                $e->forceFill(['job_role_id' => JobRole::create(['company_id' => $this->co->id, 'title' => $title])->id])->save();
            }
            PopulationInference::flush();
            $rows = app(RegulatoryContext::class)->at($e->fresh(), '2026-12-01')['population'];
            $this->assertSame($before[$title], array_map(fn ($r) => array_diff_key($r, ['label' => 1, 'choice_labels' => 1]), $rows), "« $title »");
        }
        // act presets of the trade : those Workforce hard-coded before (ActPresets::BY_JOBDOMAIN['logistique'])
        $this->assertSame([['key' => 'delivery', 'name' => 'Livraison', 'unit' => 'livraison'], ['key' => 'pickup', 'name' => 'Enlèvement', 'unit' => 'enlèvement']],
            JobdomainCapabilities::forCompany($this->co)['act_presets']);
    }

    public function test_a_platform_trade_declares_its_own_population_and_act_presets_without_a_deploy(): void
    {
        $jd = Jobdomain::create(['key' => 'restauration_fiction', 'label' => 'Restauration (fiction)', 'is_active' => true]);
        $this->assertSame([], JobdomainCapabilities::for('restauration_fiction')['population']['dimensions'], 'a new trade asks nothing sector-specific');

        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');
        $res = $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", $this->restaurantOverlay())->assertOk()->json();
        $this->assertSame(['salle', 'cuisine'], array_column($res['capabilities']['population']['dimensions'][0]['values'], 'key'));
        $this->assertSame(['driving', 'dispatching', 'management'], array_column(array_filter($res['capabilities']['activities'], fn ($a) => $a['module']), 'key'));
        $this->assertSame(['cooking'], array_column(array_filter($res['capabilities']['activities'], fn ($a) => ! $a['module']), 'key'));

        $this->co->forceFill(['jobdomain_key' => 'restauration_fiction'])->save();
        $cook = $this->presenceEmployee('Cook');
        $cook->forceFill(['job_role_id' => JobRole::create(['company_id' => $this->co->id, 'title' => 'Commis de cuisine'])->id])->save();
        PopulationInference::flush();
        $rows = collect(app(RegulatoryContext::class)->at($cook->fresh(), '2026-12-01')['population'])->keyBy('key');
        $this->assertSame(['salle', 'cuisine'], $rows['service_zone']['choices']);
        $this->assertSame('to_confirm', $rows['service_zone']['status']);
        $this->assertSame('Cuisine', $rows['service_zone']['choice_labels']['cuisine']);
        $this->assertArrayNotHasKey('staff_group', $rows->all(), 'no transport dimension outside a trade that declares it');
        $this->assertSame([['key' => 'catering_event', 'name' => 'Prestation traiteur', 'unit' => 'prestation']], JobdomainCapabilities::forCompany($this->co)['act_presets']);

        // the company confirms a declared value ; a transport value is refused
        app(ContractTermsConfirmation::class)->confirm($cook->fresh()->currentContract, ['population' => ['service_zone' => 'cuisine']], $this->owner);
        try {
            app(ContractTermsConfirmation::class)->confirm($cook->fresh()->currentContract, ['population' => ['staff_group' => 'roulant']], $this->owner);
            $this->fail('a value the trade does not declare is refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('population.staff_group', $e->errors());
        }
        PopulationInference::flush();
        $rows = collect(app(RegulatoryContext::class)->at($cook->fresh(), '2026-12-01')['population'])->keyBy('key');
        $this->assertSame(['confirmed', 'cuisine'], [$rows['service_zone']['status'], $rows['service_zone']['value']]);

        // back to the code defaults : nothing declared
        $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", ['reset' => true])->assertOk()->assertJsonPath('overlay', null);
        $this->assertSame([], JobdomainCapabilities::for('restauration_fiction')['act_presets']);
    }

    // MF-4 (ChatGPT) — changing a trade never degrades its existing companies : the capabilities are read, not copied ;
    // a value Platform withdraws keeps the answer a company already confirmed (stored, shown, still a choice for it) ;
    // each change is versioned with its before / after in the audit log
    public function test_changing_a_trade_keeps_what_its_companies_confirmed_and_is_versioned(): void
    {
        $jd = Jobdomain::create(['key' => 'restauration_fiction', 'label' => 'Restauration (fiction)', 'is_active' => true]);
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');
        $res = $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", $this->restaurantOverlay())->assertOk()->json();
        $this->assertSame(1, $res['version']);

        $this->co->forceFill(['jobdomain_key' => 'restauration_fiction'])->save();
        $cook = $this->presenceEmployee('Cook');
        app(ContractTermsConfirmation::class)->confirm($cook->fresh()->currentContract, ['population' => ['service_zone' => 'cuisine']], $this->owner);

        // Platform withdraws « cuisine » and renames the population
        $overlay = $this->restaurantOverlay();
        $overlay['population']['dimensions'][0]['label'] = 'Zone';
        $overlay['population']['dimensions'][0]['values'] = [['key' => 'salle', 'label' => 'Salle'], ['key' => 'terrasse', 'label' => 'Terrasse']];
        $overlay['population']['dimensions'][0]['title_hints'] = [];
        $res = $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", $overlay)->assertOk()->json();
        $this->assertSame(2, $res['version']);

        $this->assertSame('cuisine', $cook->fresh()->currentContract->metadata['population']['service_zone'], 'the stored answer is untouched');
        PopulationInference::flush();
        app(JobdomainCapabilities::class)->forget();
        $row = collect(app(RegulatoryContext::class)->at($cook->fresh(), '2026-12-01')['population'])->firstWhere('key', 'service_zone');
        $this->assertSame(['confirmed', 'cuisine'], [$row['status'], $row['value']]);
        $this->assertContains('cuisine', $row['choices'], 'the confirmed value stays a choice for this company');
        $this->assertContains('terrasse', $row['choices']);

        $log = \App\Core\Audit\PlatformAuditLog::where('action', 'jobdomain.capabilities_updated')->latest('id')->first();
        $this->assertSame(2, $log->metadata['version']);
        $this->assertSame(['salle', 'cuisine'], array_column($log->metadata['before']['population']['dimensions'][0]['values'], 'key'));
        $this->assertSame(['salle', 'terrasse'], array_column($log->metadata['after']['population']['dimensions'][0]['values'], 'key'));

        $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", ['reset' => true])->assertOk()->assertJsonPath('version', 3)->assertJsonPath('overlay', null);
        $this->assertSame('cuisine', $cook->fresh()->currentContract->metadata['population']['service_zone'], 'a reset does not touch companies either');
    }

    public function test_the_overlay_replaces_a_block_of_the_code_defaults_only(): void
    {
        $jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');
        $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", ['act_presets' => [['key' => 'night_delivery', 'name' => 'Livraison de nuit', 'unit' => 'livraison']]])
            ->assertOk()->assertJsonPath('capabilities.act_presets.0.key', 'night_delivery')->assertJsonPath('code.act_presets.0.key', 'delivery');
        $this->assertSame(['staff_group', 'driving_job', 'vehicle_class'], array_column(JobdomainCapabilities::for('logistique')['population']['dimensions'], 'key'), 'population kept from the code');
        $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", ['act_presets' => null])->assertOk()->assertJsonPath('capabilities.act_presets.0.key', 'delivery');
    }

    public function test_rights_and_validation(): void
    {
        $jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $viewer = $this->operator(['view_jobdomains'], 'trade_viewer');
        $this->actingAs($viewer, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/capabilities")->assertOk()
            ->assertJsonPath('universal.dimensions.0.key', 'night_work')->assertJsonStructure(['capabilities' => ['population' => ['dimensions'], 'act_presets', 'activities'], 'code', 'overlay']);
        $this->actingAs($viewer, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", ['act_presets' => []])->assertForbidden();
        $this->actingAs($this->operator(['view_dashboard'], 'nobody'), 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/capabilities")->assertForbidden();

        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');
        $dim = fn (array $over) => ['population' => ['dimensions' => [$over + ['key' => 'zone', 'label' => 'Zone', 'values' => [['key' => 'a', 'label' => 'A']]]]]];
        foreach ([
            [$dim(['key' => 'Bad Key']), 'population.dimensions.0.key'],
            [$dim(['key' => 'night_work']), 'population.dimensions.0.key'], // universal : not redeclared
            [$dim(['values' => []]), 'population.dimensions.0.values'],
            [$dim(['title_hints' => ['a' => '/(unclosed/']]), 'population.dimensions.zone.title_hints'],
            [$dim(['depends_on' => ['other' => 'x']]), 'population.dimensions.zone.depends_on'],
            [['act_presets' => [['key' => 'x', 'name' => str_repeat('n', 101)]]], 'act_presets.0.name'],
        ] as [$body, $error]) {
            $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$jd->id}/capabilities", $body)->assertStatus(422)->assertJsonValidationErrors($error);
        }
    }

    public function test_reference_and_functions_validate_against_the_declared_values(): void
    {
        $jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $viewer = $this->operator(['view_jobdomains'], 'trade_viewer');
        $this->actingAs($viewer, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/reference-configuration?market_key=FR&staff_group=roulant")->assertOk();
        $this->actingAs($viewer, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/reference-configuration?market_key=FR&staff_group=cuisine")->assertStatus(422)->assertJsonValidationErrors('staff_group');
    }

    public function test_a_trade_created_in_platform_gives_its_first_company_the_legal_identity_and_a_universal_start(): void
    {
        FieldDefinitionCatalog::sync();
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');
        $res = $this->actingAs($admin, 'platform')->postJson('/api/platform/jobdomains', ['key' => 'restauration_fiction', 'label' => 'Restauration (fiction)', 'description' => 'Fictitious', 'sector' => 'Restauration'])
            ->assertSuccessful()->json();
        $jd = Jobdomain::findOrFail($res['jobdomain']['id']);
        $this->assertSame('Restauration', $jd->sector);
        $this->assertSame(['owner', 'manager'], array_keys($jd->default_roles));
        $this->assertSame([], array_values(array_intersect(['license_number', 'vehicle_type', 'geographic_zone'], array_column($jd->default_fields, 'code'))), 'no sector field');

        // its first company, created the way registration and Platform create one
        $co = CompanyProvisioner::create('Bistrot (fiction)', 'FR', 'restauration_fiction', 'business');
        $owner = User::factory()->create();
        $co->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $init = CompanyProvisioner::initializeActivity($co, 'restauration_fiction', $owner->id);
        $this->assertSame('historical', $init['path']);

        $active = FieldActivation::where('field_activations.company_id', $co->id)->where('field_activations.enabled', true)->join('field_definitions', 'field_definitions.id', '=', 'field_activations.field_definition_id')->pluck('field_definitions.code')->all();
        foreach (['siret', 'naf_code', 'vat_number', 'legal_name', 'billing_address', 'company_address', 'job_title', 'phone'] as $code) {
            if (FieldDefinition::whereNull('company_id')->where('code', $code)->exists()) {
                $this->assertContains($code, $active, "legal identity / universal field $code");
            }
        }
        $this->assertNotContains('social_security_number', $active, 'personal identifiers are offered, never activated d\'office');
        $ownerRole = CompanyRole::where('company_id', $co->id)->where('key', 'owner')->firstOrFail();
        $this->assertTrue($ownerRole->permissions()->exists(), 'the owner role has its universal permissions');
        $this->assertTrue(CompanyRole::where('company_id', $co->id)->where('key', 'manager')->exists());
        $this->assertSame($ownerRole->id, $co->memberships()->where('role', 'owner')->value('company_role_id'));
    }
}
