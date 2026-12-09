<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.37 (H5.1, P-010) — the companies list honours its page size and its sort ; size bounded, sort keys whitelisted,
 * same right (`view_companies`).
 */
class Adr962H51CompaniesListTest extends TestCase
{
    use RefreshDatabase;

    private PlatformUser $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $role = PlatformRole::create(['key' => 'r_'.uniqid(), 'name' => 'R']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_companies'])->pluck('id')->all());
        $this->operator = PlatformUser::create(['first_name' => 'P', 'last_name' => 'U', 'email' => uniqid().'@t.com', 'password' => 'P@ssw0rd!Strong']);
        $this->operator->roles()->attach($role->id);
        foreach (range(1, 25) as $i) {
            Company::create(['name' => sprintf('Co %02d', $i), 'slug' => 'co-'.$i.'-'.uniqid(), 'plan_key' => 'starter', 'jobdomain_key' => 'logistique']);
        }
    }

    private function list(array $params)
    {
        return $this->actingAs($this->operator, 'platform')->getJson('/api/platform/companies?'.http_build_query($params))->assertOk();
    }

    public function test_page_size_is_honoured_and_bounded(): void
    {
        $this->assertCount(10, $this->list(['per_page' => 10])->json('data'));
        $r = $this->list(['per_page' => 10, 'page' => 3]);
        $this->assertSame(3, $r->json('current_page'));
        $this->assertCount(5, $r->json('data'));
        $this->assertCount(20, $this->list([])->json('data'), 'default unchanged');
        $this->assertCount(10, $this->list(['per_page' => 1])->json('data'), 'lower bound');
        $this->assertCount(25, $this->list(['per_page' => 100000])->json('data'), 'upper bound 100 (25 rows exist)');
    }

    public function test_sort_follows_a_whitelisted_key_only(): void
    {
        $asc = collect($this->list(['per_page' => 100, 'sort' => 'name', 'order' => 'asc'])->json('data'))->pluck('name');
        $this->assertSame($asc->sort()->values()->all(), $asc->values()->all());
        $desc = collect($this->list(['per_page' => 100, 'sort' => 'name', 'order' => 'desc'])->json('data'))->pluck('name');
        $this->assertSame('Co 25', $desc->first());

        // an unknown key (or an injection attempt) is ignored : default order (newest first), no error
        $this->list(['sort' => 'id; DROP TABLE companies', 'order' => 'asc']);
        $this->list(['sort' => 'password', 'order' => 'desc']);
        $this->assertSame(25, Company::count());
    }

    public function test_search_status_sort_and_pages_combine_with_a_consistent_total(): void
    {
        Company::where('name', 'like', 'Co 1%')->update(['status' => 'suspended']); // Co 10..19
        $r = $this->list(['search' => 'Co 1', 'status' => 'suspended', 'sort' => 'name', 'order' => 'desc', 'per_page' => 10, 'page' => 1]);
        $this->assertSame(10, $r->json('total'));
        $this->assertSame('Co 19', $r->json('data.0.name'));
        $this->assertSame(1, $r->json('last_page'));
        $r2 = $this->list(['status' => 'active', 'per_page' => 10, 'page' => 2]);
        $this->assertSame(15, $r2->json('total'));
        $this->assertCount(5, $r2->json('data'));
    }

    // ADR-962.38 — the health filter applies to the whole filtered set BEFORE pagination : total = every matching company
    public function test_health_filter_counts_every_matching_company_across_pages(): void
    {
        $calc = new \App\Core\Companies\CompanyHealthScoreCalculator;
        $label = \App\Core\Companies\CompanyHealthScoreCalculator::label($calc->calculate(Company::first()));
        $expected = Company::all()->filter(fn ($c) => \App\Core\Companies\CompanyHealthScoreCalculator::label($calc->calculate($c)) === $label)->count();
        $this->assertGreaterThan(10, $expected, 'fixture : more matches than one page');

        $p1 = $this->list(['health' => $label, 'per_page' => 10, 'page' => 1]);
        $this->assertSame($expected, $p1->json('total'));
        $this->assertCount(10, $p1->json('data'));
        $p2 = $this->list(['health' => $label, 'per_page' => 10, 'page' => 2]);
        $this->assertCount(min(10, $expected - 10), $p2->json('data'));
        $this->assertEmpty(array_intersect(collect($p1->json('data'))->pluck('id')->all(), collect($p2->json('data'))->pluck('id')->all()));
        foreach ($p1->json('data') as $row) {
            $this->assertSame($label, $row['health_label']);
        }
        $this->assertIsInt($this->list(['health' => $label === 'healthy' ? 'at-risk' : 'healthy'])->json('total'), 'total always present');
    }
}
