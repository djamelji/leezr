<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Leave\ReferenceLeaveTypeProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-962.73 through HTTP (release B3) — the reference review is a write path on leave rights : only leave managers of
 * the company reach it, and a decision only ever touches the company of the request.
 */
class Adr96273CatalogReviewHttpTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    private Company $other;

    private User $owner;

    private User $otherOwner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave']]);
        foreach (['company' => 'owner', 'other' => 'otherOwner'] as $c => $o) {
            $this->{$c} = Company::create(['name' => $c, 'slug' => 'c-'.$c.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
            $this->activateCompanyModules($this->{$c});
            foreach (['workforce', 'workforce_leave'] as $m) {
                CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->{$c}->id, 'module_key' => $m], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
            }
            $this->setUpCompanyRbac($this->{$c});
            $this->{$o} = User::factory()->create();
            $this->{$c}->memberships()->create(['user_id' => $this->{$o}->id, 'role' => 'owner']);
        }
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'staff', 'name' => 'Staff', 'is_administrative' => false]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.leave_request'])->pluck('id')->all());
        $this->staff = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->staff->id, 'role' => 'user', 'company_role_id' => $role->id]);

        $this->version(['alpha'], '2026-01-01');
        foreach ([$this->company, $this->other] as $c) {
            LeaveType::withoutGlobalScopes()->where('company_id', $c->id)->delete();
            app(ReferenceLeaveTypeProvisioner::class)->provision($c->id, 'FR');
        }
    }

    private function version(array $codes, string $from): MarketRuleSet
    {
        $types = array_map(fn ($c) => ['code' => $c, 'name' => ucfirst($c), 'category' => 'authorized', 'accrual_mode' => 'none', 'legal_basis' => 'statutory', 'applicability' => 'always'], $codes);
        $r = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'absence_type_catalog', 'scope' => 'national',
            'effective_from' => $from, 'source' => 'platform', 'reference' => 'test', 'value' => ['types' => $types], 'review_status' => 'validated']);
        $r->forceFill(['reviewed_value' => $r->value])->save();

        return $r;
    }

    private function as(User $u, Company $c)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id]);
    }

    private function codes(Company $c): array
    {
        return LeaveType::withoutGlobalScopes()->where('company_id', $c->id)->orderBy('code')->pluck('code')->all();
    }

    public function test_only_the_company_leave_managers_reach_the_review_and_a_decision_stays_in_the_company(): void
    {
        $v2 = $this->version(['alpha', 'delta'], '2026-06-01');
        $before = ['company' => $this->codes($this->company), 'other' => $this->codes($this->other)];
        $this->assertNotContains('delta', $before['company']);

        $this->as($this->owner, $this->company)->getJson('/api/workforce/leaves/reference-review')->assertOk()
            ->assertJsonFragment(['code' => 'delta', 'kind' => 'new']);

        // a member without leave_manage : neither read nor decide
        $this->as($this->staff, $this->company)->getJson('/api/workforce/leaves/reference-review')->assertForbidden();
        $this->as($this->staff, $this->company)->postJson('/api/workforce/leaves/reference-review/delta', ['version_id' => $v2->id, 'decision' => 'adopt'])->assertForbidden();

        // the owner of another company cannot act on this one by naming it
        $this->as($this->otherOwner, $this->company)->postJson('/api/workforce/leaves/reference-review/delta', ['version_id' => $v2->id, 'decision' => 'adopt'])
            ->assertForbidden();
        $this->assertSame($before, ['company' => $this->codes($this->company), 'other' => $this->codes($this->other)], 'nothing written by a refusal');

        // the owner adopts : the type appears in their company only
        $res = $this->as($this->owner, $this->company)->postJson('/api/workforce/leaves/reference-review/delta', ['version_id' => $v2->id, 'decision' => 'adopt'])->assertOk();
        $this->assertNotContains('delta', collect($res->json('rows'))->pluck('code')->all(), 'decided : no longer proposed');
        $this->assertContains('delta', $this->codes($this->company));
        $this->assertSame($before['other'], $this->codes($this->other));

        // the other company still sees its own pending change
        $this->as($this->otherOwner, $this->other)->getJson('/api/workforce/leaves/reference-review')->assertOk()->assertJsonFragment(['code' => 'delta', 'kind' => 'new']);

        // a stale or unknown decision is refused, not applied
        $this->as($this->owner, $this->company)->postJson('/api/workforce/leaves/reference-review/delta', ['version_id' => $v2->id, 'decision' => 'drop'])->assertStatus(422);
    }
}
