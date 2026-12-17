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
 * BILL-SEAT-01 — qualification of the three financial-risk cases (ChatGPT, 2026-12-17) : annual subscription, trial and
 * conversion, cancellation then post-contractual grace (DECISIONS.md). Seeded per_seat parameters only : workforce starter
 * 5 included / 3 €. The plan price 2900 is FICTITIOUS (fixture), as in BillSeat01Round2Test whose fixtures are reused.
 */
class BillSeat01QualificationTest extends TestCase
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

    private function fundWallet(Company $c): void
    {
        \App\Core\Billing\WalletLedger::ensureWallet($c);
        \App\Core\Billing\WalletLedger::credit($c, 1_000_000, 'adjustment', null, 'fixture : pays the renewal', 'system', null, 'q-'.uniqid());
    }

    /** (a) annual : the mid-year recount bills the prorata of the ANNUAL seat price ; the annual renewal bills the seats */
    public function test_a_annual_recount_prorates_on_the_year_and_the_annual_renewal_bills_the_seats(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-01 10:00:00'));
        $c = $this->company('starter', 'yearly', '2026-01-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $this->assertSame(['per_seat', 7, '2026-01-01'], [$this->addon($c)->pricing_model, (int) $this->addon($c)->billed_quantity, $this->addon($c)->billed_period_start->toDateString()]);
        $before = count($this->lines($c));

        $this->hire($c, 2, ['hire_date' => '2026-07-01']);
        $this->travelTo(CarbonImmutable::parse('2026-07-01 03:00:00'));
        Artisan::call('billing:seat-recount');
        Artisan::call('billing:seat-recount'); // replay : nothing more
        $lines = $this->lines($c);
        $this->assertCount($before + 1, $lines);
        $line = last($lines);
        // 184 of 365 days of the yearly seat price (3 € × 12 = 3600) : floor(184/365 × 3600) = 1814 per seat, never 300
        $this->assertSame([2, 1814, 3628, '2026-07-01', '2027-01-01'], [(int) $line->quantity, (int) $line->unit_amount, (int) $line->amount,
            $line->period_start?->toDateString(), $line->period_end?->toDateString()]);
        $this->assertSame([9, 1200], [(int) $this->addon($c)->billed_quantity, (int) $this->addon($c)->amount_cents], 'amount stays MONTHLY');

        $this->travelTo(CarbonImmutable::parse('2027-01-02 01:00:00'));
        Artisan::call('billing:renew');
        $renewal = $this->renewalLine($c);
        $this->assertNotNull($renewal, 'the annual renewal bills the per-seat line');
        $this->assertSame([4, 3600, 14400], [(int) $renewal->quantity, (int) $renewal->unit_amount, (int) $renewal->amount], '(9 − 5) × 3 € × 12');
        $this->assertSame([9, '2027-01-01'], [(int) $this->addon($c)->billed_quantity, $this->addon($c)->billed_period_start->toDateString()]);
    }

    /** (b) trial : no seat invoice during the trial ; at the conversion the seat terms apply from the first paid period */
    public function test_b_no_seat_invoice_during_the_trial_and_the_terms_apply_from_the_first_paid_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-04 14:00:00', '2026-12-18 14:00:00', 'trialing');
        Subscription::where('company_id', $c->id)->update(['trial_ends_at' => '2026-12-18 14:00:00']);
        $this->hire($c, 7);
        $this->activate($c);
        $this->assertSame('per_seat', $this->addon($c)->pricing_model, 'the contract is recorded during the trial');
        $this->hire($c, 2, ['hire_date' => '2026-12-10']);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertSame([], $this->lines($c), 'trial : no seat invoice, neither at activation nor at the recount');

        $this->fundWallet($c);
        $this->travelTo(CarbonImmutable::parse('2026-12-19 01:00:00'));
        Artisan::call('billing:renew');
        $sub = Subscription::where('company_id', $c->id)->where('is_current', 1)->first();
        $this->assertSame(['active', '2026-12-18'], [$sub->status, $sub->current_period_start->toDateString()], 'converted on its first paid period');
        $first = $this->renewalLine($c);
        $this->assertNotNull($first, 'the first paid period bills the seats');
        $this->assertSame([4, 300, 1200], [(int) $first->quantity, (int) $first->unit_amount, (int) $first->amount], '(9 − 5) × 3 €');
        $this->assertSame([9, '2026-12-18'], [(int) $this->addon($c)->billed_quantity, $this->addon($c)->billed_period_start->toDateString()]);

        // and the daily recount now runs on that paid period
        $this->hire($c, 1, ['hire_date' => '2026-12-24']);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertSame(1, (int) last($this->lines($c))->quantity);
        $this->assertCount(2, $this->lines($c));
    }

    /** (c) cancelled module : before the cancellation the recount bills ; after it, in post-contractual grace, nothing */
    public function test_c_contractual_period_is_billed_post_contractual_grace_is_not(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $before = count($this->lines($c));

        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($before + 1, $this->lines($c), 'contractual period : billed as usual');
        $this->assertSame(8, (int) $this->addon($c)->billed_quantity);

        // the customer cancels (end_of_period policy) : access kept until the paid period ends — post-contractual grace
        $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00'));
        \App\Core\Events\ModuleDisabled::dispatch($c, 'workforce');
        $this->assertTrue($this->addon($c)->deactivated_at?->gt(now()), 'grace : the add-on ends in the future');
        $this->hire($c, 2, ['hire_date' => '2026-12-16']);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($before + 1, $this->lines($c), 'grace : the seats used are not billed');
        $this->assertSame([8, 0], [(int) $this->addon($c)->billed_quantity, \App\Core\Billing\SeatBilling::recountAll($c->id)['billed']]);

        // the renewal after the grace bills nothing for the module
        $this->travelTo(CarbonImmutable::parse('2027-01-02 01:00:00'));
        Artisan::call('billing:renew');
        $this->assertNull($this->renewalLine($c), 'no renewal line for a cancelled module');
    }

    /**
     * ruling 2026-12-17 (cancellation-day edge) : the calendar day is not the criterion. A seat added at T1 during the
     * contractual period is billed even when the cancellation is recorded at T2 > T1 the same day, prorated to the end
     * of the contractual period ; a seat added at T3 > T2, in grace, is not.
     */
    public function test_c2_a_seat_added_before_the_cancellation_the_same_day_is_billed_one_added_after_is_not(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $before = count($this->lines($c));
        $this->assertSame(7, (int) $this->addon($c)->billed_quantity);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00')); // T1
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00')); // T2 : the customer cancels (end_of_period → grace)
        \App\Core\Events\ModuleDisabled::dispatch($c, 'workforce');
        $this->assertTrue($this->addon($c)->deactivated_at?->gt(now()));
        $this->travelTo(CarbonImmutable::parse('2026-12-14 16:00:00')); // T3 : in grace
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00:00'));
        Artisan::call('billing:seat-recount');

        $lines = $this->lines($c);
        $this->assertCount($before + 1, $lines, 'the T1 seat is billed, once');
        $line = last($lines);
        $this->assertSame(1, (int) $line->quantity, 'only the T1 seat : the T3 seat (grace) is not billed');
        $this->assertSame('2027-01-01', $line->period_end?->toDateString(), 'prorated to the end of the contractual period');
        $this->assertSame(8, (int) $this->addon($c)->billed_quantity);

        Artisan::call('billing:seat-recount'); // replay : nothing more
        $this->assertCount($before + 1, $this->lines($c));
    }

    /** scheduled deactivation (ModuleLifecycle::schedule, end of the paid period) : seats before it are billed, after it not */
    public function test_c3_a_scheduled_deactivation_bills_the_seats_added_before_it_and_not_after(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $before = count($this->lines($c));

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00')); // T1
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00')); // T2 : scheduled at the end of the paid period
        $out = \App\Core\Modules\ModuleLifecycle::deactivate($c, 'workforce');
        $this->assertTrue($out['success'], json_encode($out));
        $this->assertSame(1, \App\Core\Modules\ModuleLifecycleIntent::withoutGlobalScopes()->where('company_id', $c->id)->scheduled()->count(), 'scheduled, not immediate');
        $this->assertTrue($this->addon($c)->deactivated_at?->gt(now()));
        $this->travelTo(CarbonImmutable::parse('2026-12-14 16:00:00')); // T3 : after the deactivation is recorded
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00:00'));
        Artisan::call('billing:seat-recount');

        $lines = $this->lines($c);
        $this->assertCount($before + 1, $lines, 'the T1 seat is billed');
        $this->assertSame([1, '2027-01-01'], [(int) last($lines)->quantity, last($lines)->period_end?->toDateString()], 'T1 only, to the period end');
        $this->assertSame(8, (int) $this->addon($c)->billed_quantity, 'the T3 seat is not billed');
    }

    /** a failed final recount is never a silent loss : Platform is alerted, the cancellation still goes through */
    public function test_c4_a_failed_final_recount_raises_an_alert_and_never_blocks_the_cancellation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $before = count($this->lines($c));
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00'));
        Invoice::creating(fn () => throw new \RuntimeException('forced invoice failure')); // the final recount fails

        $out = \App\Core\Modules\ModuleLifecycle::deactivate($c, 'workforce');

        $this->assertTrue($out['success'], 'the cancellation goes through');
        $this->assertTrue($this->addon($c)->deactivated_at?->gt(now()), 'grace recorded');
        $this->assertCount($before, $this->lines($c), 'nothing billed');
        $alert = \App\Core\Alerts\PlatformAlert::where('company_id', $c->id)->where('source', 'billing_seat')->where('type', 'seat_final_recount_failed')->first();
        $this->assertNotNull($alert, 'Platform is alerted');
        $this->assertSame(['critical', 'active', 'workforce'], [$alert->severity, $alert->status, $alert->metadata['module_key'] ?? null]);
    }

    /**
     * ChatGPT 2026-12-17 : a failed final recount is recoverable and idempotent — a durable marker on the add-on row ; the
     * daily recount settles it at the cancellation's moment (the seats present then, prorated from that day), exactly
     * once ; a seat added after the cancellation is never billed ; the alert resolves once settled.
     */
    public function test_c5_a_failed_final_recount_is_settled_once_by_the_daily_recount_at_the_cancellation_moment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter', 'monthly', '2026-12-01 14:00:00', '2027-01-01 14:00:00');
        $this->hire($c, 7);
        $this->activate($c);
        $before = count($this->lines($c));

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00')); // T1
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $fail = true;
        Invoice::creating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('forced invoice failure');
            }
        });
        $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00')); // T2 : cancellation, its final recount fails
        \App\Core\Events\ModuleDisabled::dispatch($c, 'workforce');
        $this->assertTrue($this->addon($c)->deactivated_at?->gt(now()), 'the cancellation went through');
        $this->assertCount($before, $this->lines($c));
        $this->assertSame([8, '2026-12-14 15:00:00'], [(int) $this->addon($c)->seat_settlement_quantity,
            $this->addon($c)->seat_settlement_due_at?->toDateTimeString()], 'durable marker : the count and the moment of the cancellation');
        $fail = false;

        $this->travelTo(CarbonImmutable::parse('2026-12-14 16:00:00')); // T3 : in grace
        $this->hire($c, 1, ['hire_date' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:00:00'));
        Artisan::call('billing:seat-recount');

        $lines = $this->lines($c);
        $this->assertCount($before + 1, $lines, 'settled : billed once');
        $line = last($lines);
        // T1 only, from the cancellation day to the period end : floor(18/31 × 300) = 174
        $this->assertSame([1, 174, '2026-12-14', '2027-01-01'], [(int) $line->quantity, (int) $line->unit_amount,
            $line->period_start?->toDateString(), $line->period_end?->toDateString()]);
        $this->assertSame([8, null], [(int) $this->addon($c)->billed_quantity, $this->addon($c)->seat_settlement_due_at], 'marker cleared');
        $alert = \App\Core\Alerts\PlatformAlert::where('company_id', $c->id)->where('type', 'seat_final_recount_failed')->first();
        $this->assertSame('resolved', $alert->status, 'the alert resolves once settled');

        $this->travelTo(CarbonImmutable::parse('2026-12-16 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($before + 1, $this->lines($c), 'a rerun bills 0');
    }
}
