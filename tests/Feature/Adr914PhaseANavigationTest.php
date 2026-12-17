<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-914 phase A — navigation and permissions foundations :
 *  - DP-1 / DP-10 : decisions live in the Home widget ; no « À décider » entry, no badge ;
 *  - DP-2 : « Fonctionnalités » is a Réglages section ; DP-16 : automations / integrations are not offered ;
 *  - DP-4 : `workforce.view` alone never opens the Workforce settings, menu AND server ; shared referentials stay readable ;
 *  - FA-06 : the contract register and the communications need their own rights ;
 *  - the collective handling of absences follows the leave rights, whatever the job title ;
 *  - an « administrative » role without permission opens nothing ;
 *  - FA-32 foundation : an unconfirmed absence policy is a read-only decision of whoever configures absences.
 */
class Adr914PhaseANavigationTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave']]);
        $this->c = Company::create(['name' => 'A', 'slug' => 'pa-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->c);
        foreach (['workforce', 'workforce_leave'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($this->c);
        $this->owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
    }

    private function member(string $key, array $permissions, bool $administrative = true): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->c->id, 'key' => $key, 'name' => strtoupper($key), 'is_administrative' => $administrative]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $this->c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function as(User $u): self
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->c->id]);
    }

    /** @return array<string, array> every nav item (children included) by key */
    private function nav(User $u): array
    {
        $out = [];
        $walk = function (array $items) use (&$walk, &$out) {
            foreach ($items as $i) {
                $out[$i['key']] = $i;
                $walk($i['children'] ?? []);
            }
        };
        foreach ($this->as($u)->getJson('/api/nav')->assertOk()->json('groups') as $g) {
            $walk($g['items'] ?? []);
        }

        return $out;
    }

    public function test_decisions_are_reached_from_the_home_widget_not_from_a_menu_entry_or_badge(): void
    {
        $nav = $this->nav($this->owner);
        $this->assertArrayNotHasKey('workforce-requests', $nav, 'DP-1 : no « À décider » entry');
        foreach ($nav as $key => $item) {
            $this->assertNotContains('decisions', $item['tags'] ?? [], "DP-10 : no decision badge ({$key})");
        }
        $this->as($this->owner)->getJson('/api/decisions')->assertOk(); // the widget's single read-model is unchanged
        $this->assertSame('time', collect($this->as($this->owner)->getJson('/api/nav')->json('groups'))
            ->first(fn ($g) => collect($g['items'])->flatMap(fn ($i) => array_merge([$i['key']], array_column($i['children'] ?? [], 'key')))->contains('workforce-cockpit'))['key'],
            'the live day opens the Planning group');
    }

    public function test_settings_are_one_structured_space_without_unproven_features(): void
    {
        $nav = $this->nav($this->owner);
        // R2.4 (ADR-986) — Modules is a main entry again, its own space : no longer a Réglages section
        $this->assertNull($nav['modules']['settings'] ?? null, 'R2.4 : Modules is not a Réglages section');
        $this->assertArrayNotHasKey('workflows', $nav, 'DP-16 : automations not offered');
        $this->assertArrayNotHasKey('integrations', $nav, 'DP-16 : integrations not offered');
        foreach ($nav as $key => $item) {
            if (isset($item['settings']['section'])) {
                $this->assertContains($item['settings']['section'], ['company', 'organization', 'documents', 'access', 'billing'], $key);
            }
        }
    }

    public function test_the_general_workforce_view_alone_opens_neither_settings_nor_contracts_nor_communications(): void
    {
        $viewer = $this->member('viewer', ['workforce.view', 'workforce.planning_view', 'workforce.planning_manage']);
        $nav = $this->nav($viewer);
        foreach (['workforce-settings', 'workforce-organization', 'workforce-contracts', 'workforce-communications'] as $k) {
            $this->assertArrayNotHasKey($k, $nav, $k);
        }
        foreach (['/api/workforce/settings', '/api/workforce/time-policies', '/api/workforce/config/work-time', '/api/workforce/config/breaks',
            '/api/workforce/working-time-setup', '/api/workforce/acts/catalogue', '/api/workforce/contracts', '/api/workforce/announcements'] as $url) {
            $this->as($viewer)->getJson($url)->assertForbidden();
        }
        // shared referentials read by operational screens stay readable
        foreach (['/api/workforce/departments', '/api/workforce/job-roles', '/api/workforce/config/week-start'] as $url) {
            $this->as($viewer)->getJson($url)->assertOk();
        }
    }

    public function test_a_configuring_right_opens_the_settings_read_only_sections_and_the_contract_right_the_register(): void
    {
        $hr = $this->member('hr', ['workforce.view', 'workforce.manage', 'workforce.contracts']);
        $nav = $this->nav($hr);
        $this->assertArrayHasKey('workforce-settings', $nav);
        $this->assertArrayHasKey('workforce-contracts', $nav);
        foreach (['/api/workforce/settings', '/api/workforce/time-policies', '/api/workforce/config/work-time', '/api/workforce/contracts'] as $url) {
            $this->as($hr)->getJson($url)->assertOk();
        }
    }

    public function test_the_collective_handling_of_absences_follows_the_leave_rights_whatever_the_title(): void
    {
        $abs = $this->member('abs', ['workforce.view', 'workforce.leave_view_all', 'workforce.leave_manage']);
        $this->assertArrayHasKey('workforce-leave', $this->nav($abs), 'no « request my own leave » right needed to handle the files');
        foreach (['/api/workforce/leaves', '/api/workforce/leaves/types', '/api/workforce/leaves/balances', '/api/workforce/leaves/calendar?from=2026-12-01&to=2026-12-31'] as $url) {
            $this->as($abs)->getJson($url)->assertOk();
        }
        $self = $this->member('self', ['workforce.leave_request'], false);
        $this->assertArrayNotHasKey('workforce-leave', $this->nav($self), 'an employee requests from his own space');
    }

    public function test_an_administrative_role_without_permission_opens_nothing(): void
    {
        $flag = $this->member('flag', [], true);
        $keys = array_keys($this->nav($flag));
        $this->assertEmpty(array_diff($keys, ['dashboard', 'my-space', 'account-settings', 'workforce-me', 'my-referrals', 'space-personal', 'personal']), implode(',', $keys));
        $this->as($flag)->getJson('/api/workforce/settings')->assertForbidden();
        $this->as($flag)->getJson('/api/workforce/contracts')->assertForbidden();
    }

    public function test_unconfirmed_absence_policies_are_a_read_only_decision_of_whoever_configures_absences(): void
    {
        $unconfirmed = LeaveType::create(['company_id' => $this->c->id, 'code' => 'sick_leave', 'name' => 'Congé maladie', 'enabled' => true]);
        LeaveType::create(['company_id' => $this->c->id, 'code' => 'CONF', 'name' => 'Confirmé', 'enabled' => true, 'category' => 'authorized',
            'metadata' => ['policy' => ['status' => 'confirmed', 'confirmed_by' => $this->owner->id]]]); // ADR-962.69 (C3) : confirmed = a recorded decision, not a category alone
        $before = LeaveType::withoutGlobalScopes()->where('company_id', $this->c->id)->orderBy('id')->get(['id', 'updated_at', 'justification_policy', 'extendable', 'metadata'])->toArray();

        $items = collect($this->as($this->owner)->getJson('/api/decisions')->assertOk()->json('items'))->where('type', 'absence_policy');
        $this->assertSame([$unconfirmed->id], $items->pluck('id')->values()->all(), 'only the unconfirmed type');
        $this->assertSame('/company/workforce/leave/config', $items->first()['link']);

        $approver = $this->member('apr', ['workforce.view', 'workforce.leave_approve']);
        $this->assertSame([], collect($this->as($approver)->getJson('/api/decisions')->json('items'))->where('type', 'absence_policy')->values()->all(), 'not a decision of an approver');

        $after = LeaveType::withoutGlobalScopes()->where('company_id', $this->c->id)->orderBy('id')->get(['id', 'updated_at', 'justification_policy', 'extendable', 'metadata'])->toArray();
        $this->assertSame($before, $after, 'a read never writes a policy');
    }

    /** ADR-959 — several unconfirmed types are ONE setup step listing them, never adopted by the read. */
    public function test_several_unconfirmed_absence_policies_are_one_grouped_setup_step(): void
    {
        LeaveType::create(['company_id' => $this->c->id, 'code' => 'sick_leave', 'name' => 'Congé maladie', 'enabled' => true]);
        LeaveType::create(['company_id' => $this->c->id, 'code' => 'unpaid', 'name' => 'Congé sans solde', 'enabled' => true]);
        $before = LeaveType::withoutGlobalScopes()->where('company_id', $this->c->id)->orderBy('id')->get(['id', 'updated_at', 'justification_policy', 'metadata'])->toArray();

        $res = $this->as($this->owner)->getJson('/api/decisions')->assertOk();
        $items = collect($res->json('items'))->where('type', 'absence_policy')->values();
        $this->assertCount(1, $items);
        $this->assertSame(0, $items[0]['id']);
        $this->assertSame(2, $items[0]['summary']['count']);
        $this->assertSame(['Congé maladie', 'Congé sans solde'], $items[0]['summary']['types']);
        $this->assertSame(1, $res->json('counts.absence_policy'), 'one setup step');
        $this->assertSame($before, LeaveType::withoutGlobalScopes()->where('company_id', $this->c->id)->orderBy('id')->get(['id', 'updated_at', 'justification_policy', 'metadata'])->toArray());
    }
}
