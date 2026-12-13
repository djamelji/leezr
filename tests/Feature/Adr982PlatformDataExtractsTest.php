<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-982 (P2-b, D3) — Platform › Companies › Extractions : every company's extractions in one read-only list, filtered by
 * company, state, origin and request period ; the global view right only (a company's creator does not read the others') ;
 * the same platform audience as a company's tab : metadata, no action, never the archive.
 */
class Adr982PlatformDataExtractsTest extends TestCase
{
    use RefreshDatabase;

    private Company $a;

    private Company $b;

    private User $ownerA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        Storage::fake('local');
        Notification::fake();
        [$this->a, $this->ownerA] = $this->company('Transverse A');
        [$this->b, $this->ownerB] = $this->company('Transverse B');
    }

    private function company(string $name): array
    {
        $c = Company::create(['name' => $name, 'slug' => Str::slug($name), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $o = User::factory()->create();
        $c->memberships()->create(['user_id' => $o->id, 'role' => 'owner']);

        return [$c, $o];
    }

    private function row(Company $c, User $by, string $status, array $extra = []): CompanyDataExport
    {
        return CompanyDataExport::forceCreate(['company_id' => $c->id, 'requested_by_user_id' => $by->id, 'status' => $status, 'disk' => 'local'] + $extra);
    }

    private function operator(array $perms): PlatformUser
    {
        $tag = Str::lower(Str::random(6));
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => $tag, 'email' => "op-$tag@platform.test", 'password' => 'P@ssw0rd!Strong']);
        $r = PlatformRole::create(['key' => "r_$tag", 'name' => "R $tag"]);
        $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u->roles()->attach($r);

        return $u;
    }

    private function ids(string $query = ''): array
    {
        return array_column($this->actingAs($this->operator(['view_companies']), 'platform')
            ->getJson('/api/platform/data-extracts'.$query)->assertOk()->json('data'), 'id');
    }

    public function test_the_global_view_right_reads_every_company_metadata_only_never_an_action(): void
    {
        $ea = $this->row($this->a, $this->ownerA, CompanyDataExport::READY, ['expires_at' => now()->addDays(3), 'path' => 'x/a.zip']);
        $eb = $this->row($this->b, $this->ownerB, CompanyDataExport::FAILED);

        $this->getJson('/api/platform/data-extracts')->assertUnauthorized();
        $this->actingAs($this->operator([]), 'platform')->getJson('/api/platform/data-extracts')->assertForbidden();
        // a company's creator reads that company's tab, never the others' extractions (ADR-834 : create_companies grants no global view)
        $this->actingAs($this->operator(['create_companies']), 'platform')->getJson('/api/platform/data-extracts')->assertForbidden();

        $res = $this->actingAs($this->operator(['view_companies']), 'platform')->getJson('/api/platform/data-extracts')->assertOk()->json();
        $this->assertSame([$eb->id, $ea->id], array_column($res['data'], 'id'), 'newest first, every company');
        $this->assertSame(['id' => $this->a->id, 'name' => 'Transverse A'], $res['data'][1]['company']);
        foreach ($res['data'] as $item) {
            $this->assertSame([[], null, false], [$item['actions'], $item['access'], $item['requires_step_up']], 'the platform never downloads');
            $this->assertArrayNotHasKey('path', $item);
        }
        $this->assertSame(2, $res['meta']['total']);
    }

    public function test_it_filters_by_company_origin_state_and_request_period(): void
    {
        $ready = $this->row($this->a, $this->ownerA, CompanyDataExport::READY, ['expires_at' => now()->addDay(), 'path' => 'x', 'origin' => CompanyDataExport::ORIGIN_OWNER]);
        $member = $this->row($this->a, $this->ownerA, CompanyDataExport::PENDING, ['origin' => CompanyDataExport::ORIGIN_MEMBER]);
        $running = $this->row($this->b, $this->ownerB, CompanyDataExport::RUNNING, ['origin' => CompanyDataExport::ORIGIN_OWNER]);
        $exceptional = $this->row($this->b, $this->ownerB, CompanyDataExport::AWAITING_APPROVAL, ['origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL]);
        $lapsed = $this->row($this->b, $this->ownerB, CompanyDataExport::READY, ['expires_at' => now()->subMinute(), 'path' => 'x']); // not yet swept
        $expired = $this->row($this->a, $this->ownerA, CompanyDataExport::EXPIRED);
        $old = $this->row($this->a, $this->ownerA, CompanyDataExport::REVOKED, ['created_at' => now()->subDays(40)]);

        $this->assertEqualsCanonicalizing([$ready->id, $member->id, $expired->id, $old->id], $this->ids("?company_id={$this->a->id}"));
        $this->assertEqualsCanonicalizing([$ready->id, $running->id, $lapsed->id, $expired->id, $old->id], $this->ids('?origin=owner'));
        $this->assertSame([$member->id], $this->ids('?origin=member'));
        $this->assertSame([$exceptional->id], $this->ids('?origin=platform_exceptional'));
        $this->assertEqualsCanonicalizing([$member->id, $running->id], $this->ids('?state=preparing'));
        $this->assertSame([$ready->id], $this->ids('?state=ready'), 'a passed date is not ready');
        $this->assertEqualsCanonicalizing([$lapsed->id, $expired->id], $this->ids('?state=expired'), 'shown expired, found expired');
        $this->assertSame([$exceptional->id], $this->ids('?state=awaiting_approval'));
        $this->assertSame([$old->id], $this->ids('?to='.now()->subDays(30)->toDateString()));
        $this->assertNotContains($old->id, $this->ids('?from='.now()->subDays(7)->toDateString()));
        $this->assertSame([$member->id], $this->ids("?company_id={$this->a->id}&state=preparing&origin=member&from=".now()->toDateString()));

        $op = $this->actingAs($this->operator(['view_companies']), 'platform');
        foreach (['?state=open', '?origin=anyone', '?from=13/12/2026', '?from=2026-12-10&to=2026-12-01', '?company_id=x'] as $bad) {
            $op->getJson('/api/platform/data-extracts'.$bad)->assertUnprocessable();
        }
    }
}
