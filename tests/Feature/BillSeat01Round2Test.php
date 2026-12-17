<?php

namespace Tests\Feature;

use App\Core\Billing\BillingCoupon;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\Metrics\BusinessMetricRegistry;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\SpendIntents\ModuleSpendQuote;
use App\Core\Billing\Subscription;
use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\EntitlementResolver;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Modules\Pricing\UndeterminedPriceException;
use App\Core\Modules\SignupOffer;
use App\Core\Plans\PlanRegistry;
use App\Core\Tenancy\CompanyContext;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentSituation;
use Carbon\CarbonImmutable;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * BILL-SEAT-01 round 2 — findings of the independent mid-way review (NO-GO) and the mutations that survived the acceptance
 * set. Each test was written RED before its fix. Scenarios 1 and 2 are the review's probes (ReviewProbeSeatTest).
 * Period ends carry a time of day, as real subscriptions do (the acceptance set used midnight only).
 *
 * Prices : only the SEEDED per_seat parameters — workforce starter 5 included / 3 €, pro 15 / 2 €. Any other amount here
 * is FICTITIOUS and says so.
 */
class BillSeat01Round2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        PlatformModule::query()->update(['addon_pricing' => null]); // the product seeder INITIALISES the seeded prices
        $this->seed(ModuleProductConfigSeeder::class);
        Cache::flush();
        PlatformBillingPolicy::instance()->update(['proration_strategy' => 'day_based']);
        Cache::flush();
    }

    // ── fixtures ────────────────────────────────────────────────────────────────────────────────────────────────

    private function company(string $plan = 'starter', string $interval = 'monthly', string $start = '2026-12-01', string $end = '2027-01-01', string $status = 'active'): Company
    {
        $c = Company::create(['name' => 'Seat '.uniqid(), 'slug' => 'seat-'.uniqid(), 'plan_key' => $plan, 'status' => 'active',
            'market_key' => 'FR', 'address_country_code' => 'FR', 'jobdomain_key' => 'logistique']);
        Subscription::create(['company_id' => $c->id, 'plan_key' => $plan, 'interval' => $interval, 'status' => $status, 'provider' => 'internal',
            'is_current' => 1, 'plan_price_cents' => 2900 /* fictitious plan price */, 'plan_price_source' => 'subscribed',
            'current_period_start' => $start, 'current_period_end' => $end]);

        return $c;
    }

    private function hire(Company $c, int $n, array $attrs = []): void
    {
        foreach (range(1, $n) as $i) {
            Employee::withoutCompanyScope()->create(array_merge(['company_id' => $c->id, 'first_name' => 'P'.uniqid(), 'last_name' => 'Seat',
                'hire_date' => '2026-01-01', 'status' => 'active'], $attrs));
        }
    }

    private function headcount(Company $c, string $at): int
    {
        return BusinessMetricRegistry::count($c, 'employees', CarbonImmutable::parse($at))->quantity;
    }

    private function addon(Company $c, string $key = 'workforce'): ?CompanyAddonSubscription
    {
        return CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $c->id)->where('module_key', $key)->first();
    }

    /** @return list<InvoiceLine> */
    private function lines(Company $c, string $key = 'workforce'): array
    {
        return InvoiceLine::where('module_key', $key)->whereIn('invoice_id', Invoice::where('company_id', $c->id)->whereNotIn('status', ['void', 'draft'])->pluck('id'))
            ->orderBy('id')->get()->all();
    }

    private function activate(Company $c, string $key = 'workforce'): void
    {
        CompanyModule::updateOrCreate(['company_id' => $c->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $key, 'reason' => 'direct', 'source_module_key' => null]);
        ModuleEnabled::dispatch($c, $key);
    }



    private function renewalLine(Company $c): ?InvoiceLine
    {
        $ids = Invoice::where('company_id', $c->id)->whereNotNull('renewal_key')->pluck('id');

        return InvoiceLine::whereIn('invoice_id', $ids)->where('module_key', 'workforce')->first();
    }

    /** finding 1 : the recount on the period's last day (period end with a time of day) bills nothing ; the renewal bills */
    public function test_r1_the_recount_on_the_last_day_of_the_period_never_bills_a_full_extra_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 9);
        $this->activate($c);
        $this->hire($c, 2, ['hire_date' => '2027-01-01']);
        $activation = count($this->lines($c));

        $this->travelTo(CarbonImmutable::parse('2027-01-01 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($activation, $this->lines($c), 'last day of the period : the renewal counts, not the recount');
        $this->assertSame(9, (int) $this->addon($c)->billed_quantity, 'the mark does not move');

        $this->travelTo(CarbonImmutable::parse('2027-01-02 01:00:00'));
        Artisan::call('billing:renew');
        $line = $this->renewalLine($c);
        $this->assertNotNull($line, 'the renewal bills the per-seat line');
        $this->assertSame([6, 300, 1800], [(int) $line->quantity, (int) $line->unit_amount, (int) $line->amount], '11 − 5 included × 3 €');
        $this->assertSame([11, '2027-01-01'], [(int) $this->addon($c)->billed_quantity, $this->addon($c)->billed_period_start->toDateString()]);
    }

    /** finding 1 : the day before the end still bills, prorated to the period end, never a full period */
    public function test_r1b_the_day_before_the_end_bills_one_day_prorata(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 9);
        $this->activate($c);
        $this->hire($c, 1, ['hire_date' => '2026-12-31']);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 03:00:00'));
        Artisan::call('billing:seat-recount');
        $line = last($this->lines($c));
        $this->assertSame([1, 9, '2026-12-31', '2027-01-01'], [(int) $line->quantity, (int) $line->unit_amount,
            $line->period_start?->toDateString(), $line->period_end?->toDateString()], 'floor(1/31 × 300) = 9, never 300');
    }

    /**
     * finding 2 : the paid period can start later than the mark (registration payment confirmation, first-period
     * settlement, end of trial, checkout activation, approval — each rewrites current_period_start) : the mark is
     * re-anchored on the new period, its quantity kept, and the recount goes on.
     */
    public function test_r2_a_moved_period_start_re_anchors_the_mark_and_the_recount_goes_on(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 9);
        $this->activate($c);
        $before = count($this->lines($c));
        Subscription::where('company_id', $c->id)->update(['current_period_start' => '2026-12-12 09:00:00', 'current_period_end' => '2027-01-12 09:00:00']);
        $this->hire($c, 3, ['hire_date' => '2026-12-15']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00:00'));
        Artisan::call('billing:seat-recount');

        $this->assertCount($before + 1, $this->lines($c));
        $this->assertSame(3, (int) last($this->lines($c))->quantity, 'only the seats above the mark');
        $this->assertSame([12, '2026-12-12'], [(int) $this->addon($c)->billed_quantity, $this->addon($c)->billed_period_start->toDateString()]);
    }

    /** finding 2 : a real moving path — the end of a trial (PlanChangeExecutor end_trial sets current_period_start = now) */
    public function test_r2b_end_of_trial_moves_the_period_and_the_recount_still_bills(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00', 'trialing');
        Subscription::where('company_id', $c->id)->update(['trial_ends_at' => '2027-01-01 14:00:00']);
        $this->hire($c, 9);
        $this->activate($c);
        $this->assertSame([], $this->lines($c), 'trial : nothing invoiced');
        Subscription::where('company_id', $c->id)->update(['status' => 'active', 'trial_ends_at' => null,
            'current_period_start' => now(), 'current_period_end' => now()->addMonth()]); // exactly what end_trial writes
        $this->hire($c, 2, ['hire_date' => '2026-12-20']);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertSame(2, (int) last($this->lines($c))?->quantity);
        $this->assertSame('2026-12-11', $this->addon($c)->billed_period_start->toDateString());
    }

    /** finding 2 : a contract the recount cannot anchor is never silent */
    public function test_r2c_an_unanchored_contract_raises_an_alert(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 9);
        $this->activate($c);
        $this->addon($c)->update(['billed_period_start' => '2026-12-05']); // after the period start : no period of its own
        Artisan::call('billing:seat-recount');
        $this->assertTrue(\App\Core\Alerts\PlatformAlert::where('company_id', $c->id)->where('type', 'seat_unanchored')->exists());
    }

    /** finding 3 : a company that is not suspended never opens a module through the billing-suspension access */
    public function test_r3_module_open_requires_a_billing_suspension(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 6);
        $this->activate($c);
        $this->addon($c)->update(['deactivated_at' => now()->subDay(), 'deactivation_reason' => 'suspension']); // stale reason
        $req = \Illuminate\Http\Request::create('/api/workforce/me/documents', 'GET');

        $this->assertFalse(\App\Company\Security\BillingSuspensionPersonalAccess::moduleOpen($c->fresh(), $req, 'workforce'), 'company active');
        $c->update(['status' => 'suspended', 'suspension_reason' => 'billing']);
        $this->assertTrue(\App\Company\Security\BillingSuspensionPersonalAccess::moduleOpen($c->fresh(), $req, 'workforce'));
    }

    /** mutation (b) : only an add-on cut BY the suspension is reopened, not one deactivated for another reason */
    public function test_rb_only_addons_cut_by_the_suspension_reopen(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 6);
        $this->activate($c);
        $c->update(['status' => 'suspended', 'suspension_reason' => 'billing']);
        $req = \Illuminate\Http\Request::create('/api/workforce/me/documents', 'GET');

        $this->addon($c)->update(['deactivated_at' => now()->subDay(), 'deactivation_reason' => null]); // cancelled by the customer
        $this->assertFalse(\App\Company\Security\BillingSuspensionPersonalAccess::moduleOpen($c->fresh(), $req, 'workforce'));
        $this->addon($c)->update(['deactivation_reason' => 'suspension']);
        $this->assertTrue(\App\Company\Security\BillingSuspensionPersonalAccess::moduleOpen($c->fresh(), $req, 'workforce'));
    }

    /** finding 4 : an activation invoice that fails leaves the mark where it was ; the recount then bills the seats */
    public function test_r4_a_failed_activation_invoice_does_not_move_the_mark(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 9);
        Invoice::creating(function () { throw new \RuntimeException('probe : invoice storage down'); });
        $this->activate($c); // handle() swallows the failure (ADR : activation never blocked by billing)
        Invoice::flushEventListeners();
        Invoice::boot();

        $this->assertSame([], $this->lines($c), 'nothing invoiced');
        $this->assertSame(0, (int) $this->addon($c)->billed_quantity, 'no seat recorded as billed');
        $this->travelTo(CarbonImmutable::parse('2026-12-12 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertSame(4, (int) last($this->lines($c))?->quantity, 'the recount bills the 4 seats above the included units');
    }

    /** finding 4 : the « already invoiced this period » skip keeps the previous mark */
    public function test_r4b_the_already_invoiced_skip_keeps_the_previous_mark(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $this->addon($c)->update(['deactivated_at' => now()->subMinute()]); // ended at once (no grace)
        $this->hire($c, 2);
        ModuleEnabled::dispatch($c, 'workforce'); // reactivation : already invoiced this period → no new invoice
        $this->assertSame(7, (int) $this->addon($c)->billed_quantity, 'the 2 new seats are not recorded as billed');
        $this->travelTo(CarbonImmutable::parse('2026-12-12 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertSame(2, (int) last($this->lines($c))?->quantity);
    }

    /** finding 5 : P12 refuses per_seat parameters missing for a plan that has active contracts */
    public function test_r5_per_seat_parameters_missing_for_a_plan_with_contracts_are_refused(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $this->activate($c);
        $use = new \App\Modules\Platform\Modules\UseCases\UpdateModuleConfigUseCase;

        foreach ([['included' => ['pro' => 15], 'overage_unit_price' => ['starter' => 3]], ['included' => ['starter' => 5], 'overage_unit_price' => ['pro' => 2]]] as $params) {
            try {
                $use->execute('workforce', ['addon_pricing' => ['pricing_model' => 'per_seat', 'pricing_metric' => 'employees', 'pricing_params' => $params]]);
                $this->fail('starter has an active contract : its parameters are required');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertSame(__('modules.pricing_undetermined_with_subscriptions'), $e->errors()['addon_pricing'][0]);
            }
        }
        // FICTITIOUS : starter only (no contract on another plan) is accepted
        $use->execute('workforce', ['addon_pricing' => ['pricing_model' => 'per_seat', 'pricing_metric' => 'employees',
            'pricing_params' => ['included' => ['starter' => 5], 'overage_unit_price' => ['starter' => 3]]]]);
        $this->assertSame(['starter' => 5], PlatformModule::where('key', 'workforce')->first()->addon_pricing['pricing_params']['included']);
    }

    /** finding 6 + mutation (e) : a contract in grace is not recounted ; its reactivation resumes the recount from the mark */
    public function test_r6_grace_is_not_recounted_and_reactivation_resumes_from_the_mark(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $before = count($this->lines($c));
        $this->addon($c)->update(['deactivated_at' => '2027-01-01 14:00:00']); // cancelled : grace until the period end
        $this->hire($c, 2, ['hire_date' => '2026-12-15']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($before, $this->lines($c), 'grace : a cancelled contract is not recounted');
        $this->assertSame(0, \App\Core\Billing\SeatBilling::recountAll($c->id)['checked'], 'grace rows are not even selected');
        $this->assertSame(7, (int) $this->addon($c)->billed_quantity);

        ModuleEnabled::dispatch($c, 'workforce'); // reactivated within grace (ADR-341 : no new invoice)
        $this->travelTo(CarbonImmutable::parse('2026-12-16 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($before + 1, $this->lines($c));
        $this->assertSame(2, (int) last($this->lines($c))->quantity, 'the seats added in grace are billed once the contract is active again');
    }

    /** mutation (c) : an undetermined count at the renewal keeps the contracted amount and the mark, never 0 */
    public function test_rc_an_undetermined_renewal_keeps_the_contracted_amount(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 9);
        $this->activate($c);
        $this->addon($c)->update(['pricing_metric' => 'users']); // FICTITIOUS : the counter is gone → undetermined
        $this->travelTo(CarbonImmutable::parse('2027-01-02 01:00:00'));
        Artisan::call('billing:renew');

        $line = $this->renewalLine($c);
        $this->assertNotNull($line, 'the contracted amount is billed, never nothing');
        $this->assertSame(1200, (int) $line->amount);
        $this->assertSame([9, 1200, '2026-12-01'], [(int) $this->addon($c)->billed_quantity, (int) $this->addon($c)->amount_cents,
            $this->addon($c)->billed_period_start->toDateString()], 'nothing rewritten');
    }

    /** mutation (d) : a count returned for another company is never used */
    public function test_rd_a_count_of_another_company_is_undetermined(): void
    {
        BusinessMetricRegistry::register(Round2WrongCompanyMetric::class);
        $c = $this->company('starter');
        $this->assertNull(BusinessMetricRegistry::count($c, 'round2_wrong_company', CarbonImmutable::parse('2026-12-11')));
    }

    /** mutation (f) : at a plan change a per-seat CONTRACT takes the new offer ; a historical row keeps its amount */
    public function test_rf_plan_change_rewrites_contracts_only(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $contract = $this->company('starter');
        $this->hire($contract, 20);
        $this->activate($contract);
        $historical = $this->company('starter');
        $this->hire($historical, 20);
        $old = CompanyAddonSubscription::create(['company_id' => $historical->id, 'module_key' => 'workforce', 'interval' => 'monthly',
            'amount_cents' => 1234 /* fictitious historical amount */, 'currency' => 'EUR', 'activated_at' => '2026-06-01']);

        $preview = function (Company $c) {
            $sub = Subscription::where('company_id', $c->id)->first();
            $b = CompanyContext::runFor($c, fn () => \App\Core\Billing\PricingEngine::forPlanChange($c, $sub, 'pro'));

            return (int) collect($b->nextPeriod->lines)->firstWhere('moduleKey', 'workforce')->unitAmount;
        };
        $this->assertSame(1000, $preview($contract), '(20 − 15) × 2 €');
        $this->assertSame(1234, $preview($historical));

        $sync = new \ReflectionMethod(PlanChangeExecutor::class, 'syncAddonSubscriptions');
        $sync->invoke(null, $contract, 'pro', 'monthly');
        $sync->invoke(null, $historical, 'pro', 'monthly');
        $this->assertSame([15, 200, 1000], [(int) $this->addon($contract)->included_quantity, (int) $this->addon($contract)->unit_amount_cents, (int) $this->addon($contract)->amount_cents]);
        $this->assertSame([1234, null], [(int) $old->fresh()->amount_cents, $old->fresh()->pricing_model]);
    }
}

final class Round2WrongCompanyMetric implements \App\Core\Billing\Metrics\BusinessMetric
{
    public function key(): string { return 'round2_wrong_company'; }
    public function definition(): string { return 'test only'; }
    public function source(): string { return 'test'; }
    public function tenantScope(): string { return 'company_id'; }
    public function referenceDate(): string { return 'day'; }
    public function count(Company $company, CarbonImmutable $at): \App\Core\Billing\Metrics\MetricCount
    {
        return new \App\Core\Billing\Metrics\MetricCount('round2_wrong_company', (int) $company->id + 1, $at->toDateString(), 99);
    }
}
