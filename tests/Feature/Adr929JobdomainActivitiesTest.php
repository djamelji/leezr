<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-929 (lot 6 of audit 923) — the trade's activities (several NAF codes) with the conventions observed for each : share,
 * sample, date, source — said as an observation, never the legal scope ; ambiguous codes, codes dominated by another
 * convention (52.21Z → IDCC 1090) and minor conventions shown ; codes declared by the trade's companies proposed.
 */
class Adr929JobdomainActivitiesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Jobdomain $jd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        JobdomainRegistry::sync();
        $this->jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $this->jd->update(['activity_codes' => ['FR' => ['49.41A', '52.10B', '52.21Z']]]);
        $obs = fn (array $o) => ['codes' => array_keys($o), 'basis' => 'observed_declarations', 'observed' => $o, 'reference' => 'API Recherche d\'entreprises (DINUM)', 'source' => 'registry_dsn', 'as_of' => '2026-11-28'];
        ConventionCollective::create(['idcc' => '16', 'short_name' => 'Transports routiers', 'full_name' => 'Transports', 'market_key' => 'FR', 'is_active' => true,
            'activity_criteria' => $obs(['49.41A' => ['share' => 0.97, 'declared' => 97, 'sample' => 100], '52.10B' => ['share' => 0.62, 'declared' => 62, 'sample' => 100]])]);
        ConventionCollective::create(['idcc' => '1090', 'short_name' => 'Services de l\'automobile', 'full_name' => 'Automobile', 'market_key' => 'FR', 'is_active' => true,
            'activity_criteria' => $obs(['52.21Z' => ['share' => 0.71, 'declared' => 71, 'sample' => 100]])]);
        ConventionCollective::create(['idcc' => '2216', 'short_name' => 'Commerce alimentaire', 'full_name' => 'Commerce', 'market_key' => 'FR', 'is_active' => true]);
        ConventionSyncRun::create(['source' => 'registry_dsn', 'market_key' => 'FR', 'status' => 'succeeded', 'started_at' => now(), 'finished_at' => now(),
            'stats' => ['report' => [['code' => '52.10B', 'sample' => 100, 'without_convention' => 11, 'kept' => ['16' => 0.62], 'below_threshold' => ['2216' => 0.07, '1388' => 0.05], 'status' => 'ok']]]]);
        $this->co->forceFill(['naf_code' => '49.42Z'])->save();
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_activities_show_observed_conventions_never_as_legal_scope(): void
    {
        $r = $this->actingAs($this->operator(['view_jobdomains'], 'reader'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk()->json();
        $codes = collect($r['codes'])->keyBy('code');
        $this->assertSame('observed_declarations', $r['basis']);
        $this->assertSame(['16', false], [$codes['49.41A']['dominant']['idcc'], $codes['49.41A']['ambiguous']]);
        $this->assertTrue($codes['52.10B']['ambiguous'], '62 % : ambiguous');
        $this->assertSame(['2216', '1388'], array_column($codes['52.10B']['minor'], 'idcc'), 'minor conventions said, never kept');
        $this->assertSame(11, $codes['52.10B']['without_convention']);
        $this->assertSame(['1090', true], [$codes['52.21Z']['dominant']['idcc'], $codes['52.21Z']['other_convention_dominant']], '52.21Z is dominated by IDCC 1090, not the trade\'s convention');
        $this->assertSame([false, 1], [$codes['49.42Z']['in_trade'], $codes['49.42Z']['companies']], 'a code declared by a company of the trade is proposed');
        $this->assertSame('not_observed', $codes['49.42Z']['status']);
        $this->assertSame(['16'], array_column($r['main_conventions'], 'idcc'));
    }

    public function test_permissions_read_for_trade_and_reviewer_write_for_managers_only(): void
    {
        $this->actingAs($this->operator(['review_market_rules_legal'], 'jurist'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertOk();
        $this->actingAs($this->operator(['view_dashboard'], 'other'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/activities")->assertForbidden();
        $this->actingAs($this->operator(['view_jobdomains'], 'viewer'), 'platform')->putJson("/api/platform/jobdomains/{$this->jd->id}/conventions/activity-codes", ['activity_codes' => ['FR' => ['49.42Z']]])->assertForbidden();
        $this->actingAs($this->operator(['manage_jobdomains'], 'manager'), 'platform')->putJson("/api/platform/jobdomains/{$this->jd->id}/conventions/activity-codes", ['activity_codes' => ['FR' => ['49.41A', '49.42Z']]])->assertOk();
        $this->assertSame(['49.41A', '49.42Z'], $this->jd->fresh()->activity_codes['FR']);
    }
}
