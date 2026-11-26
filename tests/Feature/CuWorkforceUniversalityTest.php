<?php

namespace Tests\Feature;

use App\Core\Workforce\ScheduleTemplate;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimesheetPeriod;
use App\Core\Workforce\WorkLocation;
use App\Core\Workforce\WorkforceMarketReadiness;
use App\Modules\Workforce\Organization\OrgProfileRegistry;
use App\Modules\Workforce\Services\WorkTimeComplianceChecker;
use App\Modules\Workforce\UseCases\BulkApplyTemplateUseCase;
use App\Modules\Workforce\UseCases\BulkCreateShiftsUseCase;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * CU (ADR-907) — the Workforce core makes no France / Logistics assumption : the zone of a created shift is the place's,
 * no regulatory fallback to « FR », no French absence list for another Market, the regulatory week is Market data, the
 * organisation profiles are JobDomain data, and a company setting cannot weaken a legal minimum nor reach a Market rule.
 */
class CuWorkforceUniversalityTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        OrgProfileRegistry::flush();
        parent::tearDown();
    }

    /** The FR Market row must exist for the shared rule seed (foreign key), whatever the company's own Market. */
    private function withFrenchMarketRow(): void
    {
        \App\Core\Markets\Market::updateOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
    }

    public function test_created_shifts_take_the_place_zone_never_paris_by_default(): void
    {
        $this->withFrenchMarketRow();
        $this->presenceCompany('GB', 'Europe/London');
        $e = $this->presenceEmployee('London');
        $tpl = ScheduleTemplate::create(['company_id' => $this->co->id, 'name' => 'Day', 'start_time' => '09:00', 'end_time' => '17:00', 'color' => '#3b82f6']);
        // template applied to cells (was : 'Europe/Paris' forced)
        $res = app(BulkApplyTemplateUseCase::class)->commit($this->co->id, $tpl->id, [['employee_id' => $e->id, 'date' => '2026-11-02']], null, null, null, null);
        $this->assertSame('Europe/London', Shift::withoutGlobalScopes()->find($res['created'][0] ?? $res['created_ids'][0] ?? Shift::withoutGlobalScopes()->max('id'))->timezone);
        // bulk creation without a location (was : the application zone, UTC — `companies.timezone` does not exist)
        $made = app(BulkCreateShiftsUseCase::class)->execute($this->co->id, $tpl->id, [$e->id], '2026-11-03', '2026-11-03');
        $this->assertSame('Europe/London', $made->first()->timezone);
        $this->assertSame('09:00', $made->first()->start_at->format('H:i'), 'template hours stored as wall clock (was : converted to UTC)');
        // a work location with its own zone wins
        $site = WorkLocation::create(['company_id' => $this->co->id, 'name' => 'Belfast', 'type' => 'internal', 'enabled' => true, 'timezone' => 'Europe/Dublin']);
        $this->assertSame('Europe/Dublin', ShiftTime::placeZone($this->co->id, $site->id));
    }

    public function test_a_market_without_zone_is_refused_explicitly(): void
    {
        $this->withFrenchMarketRow();
        $this->presenceCompany('ZZ', '');
        $this->expectException(\DomainException::class);
        ShiftTime::placeZone($this->co->id, null);
    }

    public function test_no_french_fallback_for_absences_or_readiness(): void
    {
        $this->assertNotSame([], LeaveTypeSeeder::typesForMarket('FR'));
        $this->assertSame([], LeaveTypeSeeder::typesForMarket('GB'), 'no French list given to another Market');
        $this->assertTrue(WorkforceMarketReadiness::ready('FR'));
        $this->assertFalse(WorkforceMarketReadiness::ready('GB'));
        $this->assertFalse(WorkforceMarketReadiness::ready(null), 'no declared default Market → explicitly not ready (was : France)');
    }

    private function weeklyResults(string $market, string $tz)
    {
        $this->withFrenchMarketRow();
        $this->presenceCompany($market, $tz);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        $e = $this->presenceEmployee('W'.$market);
        $this->presencePunch($e, '2026-11-02', '2026-11-02 08:00:00', '2026-11-02 16:00:00');
        Carbon::setTestNow('2026-11-10 10:00:00');
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-02', '2026-11-09');

        return collect(app(WorkTimeComplianceChecker::class)->check(TimesheetPeriod::withoutGlobalScopes()->find($ts->id)))
            ->whereIn('rule_key', ['weekly', 'weekly_hours_max', 'weekly_rest_min_hours']);
    }

    public function test_regulatory_week_is_market_data_france_unchanged(): void
    {
        $weekly = $this->weeklyResults('FR', 'Europe/Paris');
        // ADR-910 R4 — checked against the Market's week and threshold ; « to review » values make it not verifiable, never
        // « compliant » : the week was read (a threshold applied), the value's review status is said
        $this->assertTrue($weekly->contains(fn ($r) => $r['rule_key'] === 'weekly_hours_max' && $r['threshold_minutes'] !== null && $r['rule_review_status'] === 'to_review'),
            'the French regulatory week (Monday → Sunday) is still checked, now read from the Market rule');
    }

    public function test_a_market_without_regulatory_week_is_not_verifiable(): void
    {
        $weekly = $this->weeklyResults('GB', 'Europe/London');
        $this->assertNotEmpty($weekly);
        $this->assertTrue($weekly->every(fn ($r) => $r['status'] === WorkTimeComplianceChecker::STATUS_NOT_VERIFIABLE), 'never the French week for another Market');
    }

    public function test_organisation_profiles_are_jobdomain_data(): void
    {
        \App\Core\Jobdomains\Jobdomain::query()->updateOrCreate(['key' => 'coiffure'], ['label' => 'Coiffure', 'workforce_presets' => ['schema_version' => 1,
            'org_profiles' => [['key' => 'salon', 'label' => 'Salon']]]]);
        \App\Core\Jobdomains\Jobdomain::query()->updateOrCreate(['key' => 'sans-profil'], ['label' => 'Sans profil', 'workforce_presets' => null]);
        OrgProfileRegistry::flush();
        $this->assertSame([['key' => 'salon', 'label' => 'Salon']], OrgProfileRegistry::forJobdomain('coiffure'));
        $this->assertTrue(OrgProfileRegistry::isValid('coiffure', 'salon'));
        $this->assertFalse(OrgProfileRegistry::isValid('coiffure', 'warehouse_operations'), 'no logistics profile outside its JobDomain');
        $this->assertSame([], OrgProfileRegistry::forJobdomain('sans-profil'));
        $this->assertSame([], OrgProfileRegistry::forJobdomain('inconnu'));
    }

    public function test_a_company_setting_cannot_weaken_a_legal_minimum_nor_reach_a_market_rule(): void
    {
        $this->presenceCompany();
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        $api = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
        $api->putJson('/api/workforce/working-time-setup', ['values' => ['daily_rest_min_hours' => 9]])->assertStatus(422);
        $api->putJson('/api/workforce/working-time-setup', ['values' => ['weekly_reference_period' => 'tuesday']])->assertStatus(422);
        $this->assertSame(0, \App\Core\Policies\CompanyPolicy::withoutGlobalScopes()->where('company_id', $this->co->id)
            ->whereIn('policy_key', ['daily_rest_min_hours', 'weekly_reference_period'])->count(), 'nothing written');
    }
}
