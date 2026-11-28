<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-925 — the validated legal referential in the real calculations : the planning applies the legal limits it did not
 * have (6 days a week, 44 h over 12 weeks), the time tracking measures night work on the legal window without any company
 * setting ; a company's lawful own setting is kept, an unlawful one never applies. Validation = a TEST reviewer.
 */
class Adr925LegalReferentialPlanningTimeTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
    }

    private function feed(): void
    {
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function validate(array $keys): void
    {
        if (! MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('source', 'official')->exists()) {
            $this->feed();
        }
        $role = PlatformRole::firstOrCreate(['key' => 'jurist925p'], ['name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $j = PlatformUser::firstOrCreate(['email' => 'j925p@test.com'], ['first_name' => 'J', 'last_name' => 'R', 'password' => 'P@ssw0rd!Strong']);
        $j->roles()->syncWithoutDetaching([$role->id]);
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->whereIn('rule_key', $keys)->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($j, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu sur le texte officiel (test)']);
        }
    }

    public function test_the_planning_applies_the_legal_six_days_limit_once_validated(): void
    {
        $e = $this->presenceEmployee('Sept');
        foreach (range(7, 13) as $d) { // Monday 7 → Sunday 13 December 2026 : 7 days
            $date = sprintf('2026-12-%02d', $d); // drafts : the 7th day is refused at publication by the weekly rest already
            app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $this->co->id, employeeId: $e->id, date: $date, startAt: "$date 09:00:00", endAt: "$date 12:00:00", timezone: 'Europe/Paris', skipOverstaffing: true);
        }
        $this->assertNull(collect(app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$e->id], '2026-12-07', '2026-12-13')['employees'][0]['findings'])->firstWhere('check', 'work_days_week'),
            'no legal value before the feed : nothing claimed');
        $this->feed();
        $before = app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$e->id], '2026-12-07', '2026-12-13')['employees'][0];
        $this->assertNotNull(collect($before['findings'])->firstWhere('check', 'work_days_week'), 'the legal limit protects at once');
        $this->assertContains('work_days_week', collect($before['unverifiable'])->firstWhere('key', 'to_review')['detail']['rules'] ?? [], 'but said « to review » until validated');
        $this->validate(['work_days_week_max']);
        $limits = app(WorkforceRuleResolver::class)->resolvePlanningLimits($this->co->fresh());
        $this->assertSame([6, 'market_law', 'validated'], [(int) $limits['work_days_week_max']['value'], $limits['work_days_week_max']['source'], $limits['work_days_week_max']['review_status']]);
        $after = app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$e->id], '2026-12-07', '2026-12-13')['employees'][0];
        $this->assertNotNull(collect($after['findings'])->firstWhere('check', 'work_days_week'), '7 days in the week : signalled from the validated law');
        $this->assertNotContains('work_days_week', collect($after['unverifiable'])->firstWhere('key', 'to_review')['detail']['rules'] ?? []);
    }

    public function test_the_average_weekly_limit_comes_from_the_law(): void
    {
        $this->validate(['weekly_hours_avg_max']);
        $l = app(WorkforceRuleResolver::class)->resolvePlanningLimits($this->co->fresh());
        $this->assertSame([44.0, 12], [(float) $l['weekly_hours_avg_max']['value'], (int) $l['weekly_hours_avg_weeks']['value']]);
    }

    public function test_time_tracking_measures_night_work_on_the_legal_window_and_keeps_a_company_window(): void
    {
        $this->validate(['night_work_window']);
        $wt = app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh());
        $this->assertSame(['21:00', '06:00', 'market_law'], [$wt['night_work_start']['value'], $wt['night_work_end']['value'], $wt['night_work_start']['source']]);

        $e = $this->presenceEmployee('Nuit');
        $this->presenceShift($e, '2026-12-08', '19:00', '23:30');
        $this->presencePunch($e, '2026-12-08', '2026-12-08 18:00:00', '2026-12-08 22:30:00'); // UTC : 19:00 → 23:30 Paris
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-12-07', '2026-12-13');
        $line = $ts->lines()->whereDate('date', '2026-12-08')->first();
        $this->assertSame(150, (int) ($line->metadata['night_minutes'] ?? 0), '21:00 → 23:30 : night by the law, no company setting');

        // the company's own window (an agreement) is kept : 22:00
        CompanyPolicy::create(['company_id' => $this->co->id, 'domain' => WorkforceRuleResolver::DOMAIN, 'policy_key' => 'night_work_start', 'value' => '22:00', 'source' => 'admin_manual', 'effective_from' => '2020-01-01']);
        \App\Modules\Workforce\Presence\PresenceRules::flush();
        $this->assertSame(['22:00', 'company'], [app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh())['night_work_start']['value'], app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh())['night_work_start']['source']]);
    }

    public function test_an_own_setting_below_the_legal_floor_never_applies(): void
    {
        $this->validate(['rest_daily_min']);
        CompanyPolicy::create(['company_id' => $this->co->id, 'domain' => WorkforceRuleResolver::DOMAIN, 'policy_key' => 'daily_rest_min_hours', 'value' => 10, 'source' => 'admin_manual', 'effective_from' => '2020-01-01']);
        $r = app(WorkforceRuleResolver::class)->resolveWorkTimeRules($this->co->fresh())['daily_rest_min_hours'];
        $this->assertSame(11.0, (float) $r['value'], 'the validated legal floor applies');
        $this->assertNotEmpty($r['conflicts'], 'the unlawful own value is reported, the row kept untouched');
        $this->assertSame(10, (int) CompanyPolicy::where('company_id', $this->co->id)->where('policy_key', 'daily_rest_min_hours')->value('value'));
    }
}
