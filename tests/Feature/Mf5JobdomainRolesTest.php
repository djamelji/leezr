<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentTemplate;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRole;
use App\Modules\Platform\Jobdomains\JobdomainRoles;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use App\Modules\Workforce\Contract\SmartContract;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MF-5 — « Rôles du métier » : one list of a trade's roles, each a canonical identity linking EXPLICITLY its job function
 * and its main access (a key match is only a proposal), administrative roles without contract, a common contract
 * template reused by several roles without copy and really used by the contract engine. Fictitious trades only.
 */
class Mf5JobdomainRolesTest extends TestCase
{
    use RefreshDatabase;

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_a_new_trade_lists_its_starting_roles_and_a_professional_role_gets_its_job_function(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');
        $id = $this->actingAs($admin, 'platform')->postJson('/api/platform/jobdomains', ['key' => 'restauration_fiction', 'label' => 'Restauration (fiction)'])
            ->assertOk()->json('jobdomain.id');

        $list = $this->actingAs($admin, 'platform')->getJson("/api/platform/jobdomains/{$id}/roles")->assertOk()->json();
        $roles = collect($list['roles'])->keyBy('key');
        $this->assertSame(['owner', 'manager'], $roles->keys()->all(), 'the baseline access profiles are roles at once');
        $this->assertSame('administrative', $roles['owner']['kind']);
        $this->assertSame([], $roles['owner']['missing'], 'an administrative role needs no job function nor contract');

        $list = $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$id}/roles", ['label' => 'Serveur', 'kind' => 'professional', 'access_role_key' => 'manager'])
            ->assertCreated()->json();
        $serveur = collect($list['roles'])->firstWhere('key', 'serveur');
        $this->assertSame('serveur', $serveur['function']['key'], 'the job function is written with the role');
        $this->assertSame('confirmed', $serveur['access_link']);
        $this->assertSame(1, $serveur['access']['shared_with'], 'the access is shared with the manager role, not duplicated');
        $this->assertContains('contract', $serveur['missing']);

        // an administrative role keeps its own name (it has no job sheet to be named by), whatever access it shares
        $list = $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$id}/roles", ['label' => 'Comptable externe', 'kind' => 'administrative', 'access_role_key' => 'manager'])
            ->assertCreated()->json();
        $this->assertSame('Comptable externe', collect($list['roles'])->firstWhere('key', 'comptable_externe')['label']);

        $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$id}/roles", ['label' => 'X', 'kind' => 'professional', 'access_role_key' => 'nope'])->assertUnprocessable();
    }

    public function test_a_key_match_is_only_proposed_until_platform_confirms_it(): void
    {
        $jd = Jobdomain::create(['key' => 'commerce_fiction', 'label' => 'Commerce (fiction)', 'is_active' => true,
            'default_roles' => ['vendeur' => ['name' => 'Vendeur', 'is_administrative' => false, 'bundles' => ['theme.full']]]]);
        app(\App\Modules\Platform\Jobdomains\JobdomainFunctions::class)->store($jd, [['key' => 'vendeur', 'title' => 'Vendeur', 'activities' => [], 'requirements' => []]], [], null);
        JobdomainRole::where('jobdomain_id', $jd->id)->delete();

        $roles = app(JobdomainRoles::class);
        $this->assertSame(1, $roles->backfill($jd));
        $this->assertSame(0, $roles->backfill($jd), 'idempotent');
        $row = collect($roles->list($jd)['roles'])->first();
        $this->assertSame('proposed', $row['access_link']);
        $this->assertContains('access_link', $row['missing']);

        $role = JobdomainRole::where('jobdomain_id', $jd->id)->first();
        $row = collect($roles->update($jd, $role, ['confirm_access' => true], null)['roles'])->first();
        $this->assertSame('confirmed', $row['access_link']);
        $this->assertNotContains('access_link', $row['missing']);
    }

    public function test_a_common_template_serves_several_roles_without_copy_and_reaches_the_contract_engine(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin2');
        $a = Jobdomain::create(['key' => 'beaute_fiction', 'label' => 'Beauté (fiction)', 'is_active' => true]);
        $b = Jobdomain::create(['key' => 'commerce_fiction2', 'label' => 'Commerce (fiction)', 'is_active' => true]);
        foreach ([$a, $b] as $jd) {
            app(JobdomainRoles::class)->create($jd, ['label' => 'Agent polyvalent', 'kind' => 'professional'], null);
        }
        $common = ContractTemplateService::platformCreate(['code' => 'contract_common_cdi', 'name' => 'CDI commun', 'jobdomain_key' => null, 'market_key' => 'FR',
            'contract_types' => ['cdi'], 'body_html' => '<p>{{ employee.full_name }}</p>'], (int) $admin->id);
        $common->update(['is_active' => true]);
        $before = DocumentTemplate::whereNull('company_id')->count();

        foreach ([$a, $b] as $jd) {
            $role = JobdomainRole::where('jobdomain_id', $jd->id)->where('key', 'agent_polyvalent')->firstOrFail();
            $list = $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/roles/{$role->id}/contracts", ['template_id' => $common->id])->assertOk()->json();
            $row = collect($list['roles'])->firstWhere('key', 'agent_polyvalent');
            $this->assertSame([$common->id], array_column($row['contracts'], 'id'));
            $this->assertNotContains('contract', $row['missing']);
        }
        $this->assertSame($before, DocumentTemplate::whereNull('company_id')->count(), 'no copy');
        $this->assertSame(['beaute_fiction:agent_polyvalent', 'commerce_fiction2:agent_polyvalent'], ContractTemplateService::attrs($common->fresh())['serves']);
        $this->assertSame($common->id, SmartContract::platformTemplate('beaute_fiction', 'agent_polyvalent', 'FR')?->id, 'the engine uses the associated common model');
        $this->assertNull(SmartContract::platformTemplate('beaute_fiction', 'other_role', 'FR'));

        $listA = app(JobdomainRoles::class)->list($a);
        $this->assertSame(['commerce_fiction2'], collect(app(JobdomainRoles::class)->templates($a))->firstWhere('id', $common->id)['other_trades'], 'its use in other trades is visible');

        $role = JobdomainRole::where('jobdomain_id', $a->id)->where('key', 'agent_polyvalent')->firstOrFail();
        $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$a->id}/roles/{$role->id}/contracts", ['template_id' => $common->id, 'detach' => true])->assertOk();
        $this->assertNull(SmartContract::platformTemplate('beaute_fiction', 'agent_polyvalent', 'FR'));
        $this->assertNotNull(SmartContract::platformTemplate('commerce_fiction2', 'agent_polyvalent', 'FR'), 'detaching in one trade leaves the other');
        $this->assertNotEmpty($listA['roles']);
    }

    public function test_platform_duplicates_a_template_to_adapt_it_for_a_role_then_associates_it_with_several_roles(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin3');
        $jd = Jobdomain::create(['key' => 'transport_fiction', 'label' => 'Transport (fiction)', 'is_active' => true]);
        foreach (['Chauffeur', 'Livreur', 'Magasinier'] as $label) {
            app(JobdomainRoles::class)->create($jd, ['label' => $label, 'kind' => 'professional'], null);
        }
        $role = fn ($k) => JobdomainRole::where('jobdomain_id', $jd->id)->where('key', $k)->firstOrFail();
        $common = ContractTemplateService::platformCreate(['code' => 'contract_common_cdi2', 'name' => 'CDI commun', 'jobdomain_key' => null, 'market_key' => 'FR',
            'contract_types' => ['cdi'], 'body_html' => '<p>{{ employee.full_name }}</p>', 'header_html' => '<p>En-tête</p>'], (int) $admin->id);
        $common->update(['is_active' => true]);
        foreach (['chauffeur', 'livreur'] as $k) {
            app(JobdomainRoles::class)->attach($jd, $role($k), $common->id, null);
        }

        // duplicate from the Chauffeur sheet : the trade's own draft, the copy replaces the source for THIS role only
        $res = $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/roles/{$role('chauffeur')->id}/contracts/duplicate", ['template_id' => $common->id])
            ->assertCreated()->json();
        $copy = DocumentTemplate::findOrFail($res['template_id']);
        $a = ContractTemplateService::attrs($copy);
        $this->assertNotSame($common->code, $copy->code, 'a new model, not a version');
        $this->assertSame(['transport_fiction', 'draft', 'example_unvalidated', ['cdi'], ['chauffeur']], [$a['jobdomain_key'], $a['status'], $a['legal_status'], $a['contract_types'], $a['function_keys']]);
        $this->assertSame('<p>En-tête</p>', $copy->header_html, 'text, header and footer are copied');
        $rows = collect($res['roles']['roles'])->keyBy('key');
        $this->assertSame([$copy->id], array_column($rows['chauffeur']['contracts'], 'id'));
        $this->assertSame([$common->id], array_column($rows['livreur']['contracts'], 'id'), 'the source keeps serving its other roles');

        // edit the copy, associate it with a second role, publish it once legally validated : the engine uses it
        $this->actingAs($admin, 'platform')->putJson("/api/platform/contract-templates/{$copy->id}", ['body_html' => '<p>Transport : {{ employee.full_name }}</p>'])->assertOk();
        $this->actingAs($admin, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/roles/{$role('magasinier')->id}/contracts", ['template_id' => $copy->id])->assertOk();
        $this->actingAs($admin, 'platform')->postJson("/api/platform/contract-templates/{$copy->id}/publish")->assertUnprocessable(); // legal review first
        $copy->refresh()->update(['metadata' => array_merge($copy->metadata, ['legal_status' => 'validated'])]); // the reviewer's decision (ADR-934.2)
        $this->actingAs($admin, 'platform')->postJson("/api/platform/contract-templates/{$copy->id}/publish")->assertOk();
        foreach (['chauffeur', 'magasinier'] as $k) {
            $this->assertSame($copy->id, SmartContract::platformTemplate('transport_fiction', $k, 'FR')?->id, "{$k} uses the adapted copy");
        }
        $this->assertSame($common->id, SmartContract::platformTemplate('transport_fiction', 'livreur', 'FR')?->id);

        // the catalogue duplicate keeps the scope (a common model stays common) and copies no association
        $dup = $this->actingAs($admin, 'platform')->postJson("/api/platform/contract-templates/{$common->id}/duplicate")->assertCreated()->json();
        $this->assertSame([null, [], []], [$dup['jobdomain_key'] ?? null, $dup['function_keys'], $dup['serves']]);
        $this->actingAs($this->operator(['view_jobdomains'], 'trade_viewer3'), 'platform')->postJson("/api/platform/contract-templates/{$common->id}/duplicate")->assertForbidden();
    }

    public function test_roles_are_read_with_the_trade_reading_right_and_written_with_the_write_right(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $jd = Jobdomain::create(['key' => 'logi_fiction', 'label' => 'Logi (fiction)', 'is_active' => true]);
        $viewer = $this->operator(['view_jobdomains'], 'trade_viewer');

        $this->actingAs($viewer, 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/roles")->assertOk();
        $this->actingAs($viewer, 'platform')->postJson("/api/platform/jobdomains/{$jd->id}/roles", ['label' => 'X', 'kind' => 'administrative'])->assertForbidden();
        $this->actingAs($this->operator(['view_plans'], 'other_viewer'), 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/roles")->assertForbidden();
    }
}
