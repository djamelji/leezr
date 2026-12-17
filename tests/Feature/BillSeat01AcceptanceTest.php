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
 * BILL-SEAT-01 — ACCEPTANCE TESTS written BEFORE the implementation (method step 2).
 *
 * Source : docs/bmad/product-completion/BILL-SEAT-01/DECISIONS.md (Q1 → Q13, calculation rule) and IMPLEMENTATION-PLAN.md
 * (§5 maps each test to its decision). Committed RED on purpose : they describe the target behaviour.
 *
 * Prices : only the SEEDED per_seat parameters (ModuleProductConfigSeeder) — workforce starter 5 included / 3 €,
 * pro 15 / 2 € ; workforce_payroll starter 5 / 5 €. Any other amount here is FICTITIOUS and says so.
 */
class BillSeat01AcceptanceTest extends TestCase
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

    // ── 1-7 : the « employees » metric and its registry ─────────────────────────────────────────────────────────

    /** Q2 */
    public function test_01_contractors_and_independents_are_excluded_from_the_employees_metric(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company();
        $this->hire($c, 3);
        $this->hire($c, 1, ['worker_status' => 'independent']);
        $this->hire($c, 1, ['worker_status' => 'contractor']);

        $this->assertSame(3, $this->headcount($c, '2026-12-11'));
    }

    /** Q3 (interpretation I-1 : the canonical effective date of EmploymentSituation) */
    public function test_02_a_future_hire_is_not_counted_before_its_effective_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company();
        $this->hire($c, 2);
        $this->hire($c, 1, ['hire_date' => '2026-12-20']);
        $this->hire($c, 1, ['hire_date' => '2026-12-01', 'preparatory_at' => '2026-11-20 10:00:00']); // hiring not finalised

        $this->assertSame(2, $this->headcount($c, '2026-12-19'));
        $this->assertSame(3, $this->headcount($c, '2026-12-20'), 'counted from its effective date');
    }

    /** Q4 */
    public function test_03_a_conventional_termination_awaiting_approval_is_still_counted(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company();
        $this->hire($c, 1);
        $this->hire($c, 1, ['termination_date' => '2026-12-05', 'metadata' => ['departure' => ['end_kind' => 'conventional_break', 'details' => []]]]);
        $this->hire($c, 1, ['termination_date' => '2026-12-05', 'metadata' => ['departure' => ['end_kind' => 'conventional_break', 'details' => ['homologation_at' => '2026-12-04']]]]);
        $this->hire($c, 1, ['termination_date' => '2026-12-05', 'status' => 'terminated']);

        $this->assertSame(2, $this->headcount($c, '2026-12-11'), 'the unapproved one counts until the effective end ; the approved and the terminated do not');
    }

    /** Q5 */
    public function test_04_an_administrator_counts_only_when_in_the_covered_population(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company();
        $owner = User::factory()->create();
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']); // administrator WITHOUT an employee file
        $admin = User::factory()->create();
        $c->memberships()->create(['user_id' => $admin->id, 'role' => 'owner']);
        $this->hire($c, 1, ['user_id' => $admin->id]); // administrator WITH an active employee file

        $this->assertSame(1, $this->headcount($c, '2026-12-11'));
    }

    /** Tenant Guardian T-1 : counted per company, whatever tenant context is bound */
    public function test_05_the_count_is_strictly_per_company(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $a = $this->company();
        $b = $this->company();
        $this->hire($a, 3);
        $this->hire($b, 5);

        $this->assertSame(3, $this->headcount($a, '2026-12-11'));
        $this->assertSame(5, $this->headcount($b, '2026-12-11'));
        $this->assertSame(3, CompanyContext::runFor($b, fn () => $this->headcount($a, '2026-12-11')), 'a foreign tenant context changes nothing');
    }

    /** Architecture : the counter IS the canonical rule (no second definition) */
    public function test_06_the_counter_reproduces_employment_situation_exactly(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company();
        $this->hire($c, 2);
        $this->hire($c, 1, ['status' => 'on_leave']);
        $this->hire($c, 1, ['status' => 'suspended']);
        $this->hire($c, 1, ['status' => 'inactive']);
        $this->hire($c, 1, ['hire_date' => '2027-02-01']);
        $this->hire($c, 1, ['termination_date' => '2026-12-31']);
        $this->hire($c, 1, ['termination_date' => '2026-11-30']);

        foreach (['2026-12-11', '2027-01-15', '2027-02-01'] as $day) {
            $expected = Employee::withoutGlobalScopes()->where('company_id', $c->id)->get()
                ->filter(fn ($e) => EmploymentSituation::countsInWorkforce(EmploymentSituation::of($e, CarbonImmutable::parse($day))['situation']))->count();
            $this->assertSame($expected, $this->headcount($c, $day), "fidelity on $day");
        }
    }

    /** Architecture : each metric declares its canonical source, definition, tenant scope and reference date */
    public function test_07_the_registry_declares_the_employees_metric_and_nothing_for_users(): void
    {
        $m = BusinessMetricRegistry::for('employees');
        $this->assertNotNull($m);
        $this->assertSame('employees', $m->key());
        $this->assertNotSame('', $m->definition());
        $this->assertStringContainsString('workforce_employees', $m->source());
        $this->assertSame('company', $m->tenantScope());
        $this->assertSame('day', $m->referenceDate());
        $this->assertNull(BusinessMetricRegistry::for('users'), 'Q6 : no Fleet counter is invented');
    }

    // ── 8-10 : the tri-state price ──────────────────────────────────────────────────────────────────────────────

    /** Q6 + P1/P4/P5 : undetermined is never free */
    public function test_08_fleet_is_undetermined_never_zero_and_never_recorded(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('pro');
        $fleet = PlatformModule::where('key', 'logistics_fleet')->first();

        $price = ModuleQuoteCalculator::price($fleet, 'pro', $c);
        $this->assertSame('undetermined', $price->status);
        $this->assertNull($price->monthlyCents);
        $this->assertSame('metric_unregistered', $price->reason);

        try {
            ModuleQuoteCalculator::computeAmount($fleet, 'pro');
            $this->fail('computeAmount must not answer 0 for an undetermined price');
        } catch (UndeterminedPriceException) {
        }
        ModuleEnabled::dispatch($c, 'logistics_fleet'); // last-resort guard (P5) : logged critical, nothing recorded
        $this->assertNull($this->addon($c, 'logistics_fleet'), 'no add-on row, no zero line');
        $this->assertSame([], $this->lines($c, 'logistics_fleet'));

        $this->expectException(UndeterminedPriceException::class); // P4 : the activation line refuses, never null (= free)
        AddonBillingListener::activationLine($c, 'logistics_fleet');
    }

    /** Calculation rule : positive / legitimate zero / undetermined are three distinct states */
    public function test_09_the_price_has_three_distinct_states(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $wf = PlatformModule::where('key', 'workforce')->first();
        $c = $this->company('pro');
        $this->hire($c, 7);

        $zero = ModuleQuoteCalculator::price($wf, 'pro', $c);
        $this->assertSame('zero', $zero->status, '7 employees ≤ 15 included : a LEGITIMATE zero');
        $this->assertSame(0, $zero->monthlyCents);
        $this->assertSame([7, 15, 200], [$zero->quantity, $zero->included, $zero->unitCents]);

        $this->assertSame('undetermined', ModuleQuoteCalculator::price($wf, 'pro', null)->status, 'no company : no quantity');
        $this->assertSame('no_company', ModuleQuoteCalculator::price($wf, 'pro', null)->reason);

        $wf->update(['addon_pricing' => ['pricing_model' => 'per_seat', 'pricing_metric' => 'employees',
            'pricing_params' => ['included' => ['starter' => 5], 'overage_unit_price' => ['starter' => 3]]]]); // business params removed (fictitious)
        $this->assertSame('params_missing_for_plan', ModuleQuoteCalculator::price($wf->fresh(), 'business', $c)->reason);

        $flat = PlatformModule::where('key', 'workforce_leave')->first();
        $this->assertSame(['priced', 1900], [ModuleQuoteCalculator::price($flat, 'pro', $c)->status, ModuleQuoteCalculator::price($flat, 'pro', $c)->monthlyCents]);
        $this->assertSame(1900, ModuleQuoteCalculator::computeAmount($flat, 'pro'), 'flat unchanged');
    }

    /** Calculation rule : max(0, covered − included) × contractual unit price */
    public function test_10_the_monthly_amount_follows_the_rule_with_seeded_parameters(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $wf = PlatformModule::where('key', 'workforce')->first();
        $pay = PlatformModule::where('key', 'workforce_payroll')->first();

        $this->assertSame('priced', ModuleQuoteCalculator::price($wf, 'starter', $c)->status);
        $this->assertSame(600, ModuleQuoteCalculator::price($wf, 'starter', $c)->monthlyCents, '(7 − 5) × 3 €');
        $this->assertSame(1000, ModuleQuoteCalculator::price($pay, 'starter', $c)->monthlyCents, '(7 − 5) × 5 €');
    }

    // ── 11-13 : activation, zero supplement, consent ────────────────────────────────────────────────────────────

    /** Q1 */
    public function test_11_a_positive_activation_records_the_contract_and_invoices_the_prorata(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $this->activate($c);

        $a = $this->addon($c);
        $this->assertNotNull($a);
        $this->assertSame(['per_seat', 'employees', 5, 300, 7, 600], [$a->pricing_model, $a->pricing_metric, (int) $a->included_quantity,
            (int) $a->unit_amount_cents, (int) $a->billed_quantity, (int) $a->amount_cents]);
        $this->assertSame('2026-12-01', substr((string) $a->billed_period_start, 0, 10));

        $lines = $this->lines($c);
        $this->assertCount(1, $lines);
        // 21 of 31 days, rounded down per seat : floor(21/31 × 300) = 203 ; 2 seats over the included
        $this->assertSame([2, 203, 406], [(int) $lines[0]->quantity, (int) $lines[0]->unit_amount, (int) $lines[0]->amount]);
        $this->assertSame(['counted' => 7, 'included' => 5], array_intersect_key((array) $lines[0]->metadata, ['counted' => 1, 'included' => 1]));
        $this->assertSame(['entitled' => true, 'source' => 'addon', 'reason' => null], EntitlementResolver::check($c, 'workforce'));
    }

    /** Calculation rule : the add-on subscription exists even when the supplement is legitimately zero */
    public function test_12_a_zero_supplement_activation_still_creates_the_addon_subscription(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('pro');
        $this->hire($c, 7);
        $this->activate($c);

        $a = $this->addon($c);
        $this->assertNotNull($a, 'zero supplement : the commercial record exists');
        $this->assertSame([0, 7, 15, 200], [(int) $a->amount_cents, (int) $a->billed_quantity, (int) $a->included_quantity, (int) $a->unit_amount_cents]);
        $this->assertSame([], $this->lines($c), 'nothing invoiced now');
    }

    /** P3 + R7 : a per-seat price is consented, even at zero today ; a different head-count = another consent */
    public function test_13_consent_terms_exist_at_zero_and_change_with_the_head_count(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('pro');
        $this->hire($c, 7);

        $terms = ModuleSpendQuote::terms($c, 'workforce');
        $this->assertNotNull($terms, 'never « free, no consent » for a per-seat price');
        $this->assertSame(['counted' => 7, 'included' => 15, 'unit_cents' => 200], $terms['seats']['workforce']);

        $this->hire($c, 1);
        $this->assertNotSame($terms['hash'], ModuleSpendQuote::terms($c, 'workforce')['hash']);
        $this->assertSame('quote_changed', ModuleSpendQuote::consentRefusal($c, 'workforce', $terms['hash'])['code']);
    }

    // ── 14-17 : daily recount, decrease, renewal, reactivation ──────────────────────────────────────────────────

    /** Q7 */
    public function test_14_the_daily_recount_bills_only_above_the_quantity_already_billed_and_is_idempotent(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $this->activate($c);

        $this->hire($c, 2, ['hire_date' => '2026-12-20']);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 03:00:00'));
        Artisan::call('billing:seat-recount');
        Artisan::call('billing:seat-recount'); // replay : nothing more

        $lines = $this->lines($c);
        $this->assertCount(2, $lines);
        // 12 of 31 days : floor(12/31 × 300) = 116 per added seat
        $this->assertSame([2, 116, 232], [(int) $lines[1]->quantity, (int) $lines[1]->unit_amount, (int) $lines[1]->amount]);
        $this->assertSame([9, 1200], [(int) $this->addon($c)->billed_quantity, (int) $this->addon($c)->amount_cents]);

        // one leaves, another arrives : back to 9, not above what is billed → nothing
        Employee::withoutGlobalScopes()->where('company_id', $c->id)->orderBy('id')->first()->update(['termination_date' => '2026-12-21']);
        $this->hire($c, 1, ['hire_date' => '2026-12-22']);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount(2, $this->lines($c), 'a replacement within the high-water mark costs nothing');

        $this->hire($c, 1, ['hire_date' => '2026-12-26']);
        $this->travelTo(CarbonImmutable::parse('2026-12-26 03:00:00'));
        Artisan::call('billing:seat-recount');
        $lines = $this->lines($c);
        $this->assertCount(3, $lines);
        $this->assertSame([1, 58], [(int) $lines[2]->quantity, (int) $lines[2]->unit_amount], 'floor(6/31 × 300)');
    }

    /** Q8 + Q7 (renewal and recount the same day) */
    public function test_15_16_a_decrease_waits_for_the_renewal_which_recounts_and_never_refunds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 9);
        $this->activate($c);
        $billed = count($this->lines($c));

        // two leave mid-period : no credit note, no refund, the high-water mark stays
        Employee::withoutGlobalScopes()->where('company_id', $c->id)->orderBy('id')->limit(2)->get()->each->update(['termination_date' => '2026-12-15']);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->assertCount($billed, $this->lines($c));
        $this->assertSame(0, \App\Core\Billing\CreditNote::where('company_id', $c->id)->count());
        $this->assertSame(9, (int) $this->addon($c)->billed_quantity);

        // renewal : recounted at its date (7) → (7 − 5) × 3 €, quantity readable ; the recount the same day adds nothing
        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00'));
        Artisan::call('billing:renew');
        Artisan::call('billing:seat-recount');
        $renewal = collect($this->lines($c))->last();
        $this->assertSame([2, 300, 600], [(int) $renewal->quantity, (int) $renewal->unit_amount, (int) $renewal->amount]);
        $this->assertSame('2027-01-01', substr((string) Invoice::find($renewal->invoice_id)->period_start, 0, 10));
        $this->assertSame([7, 600], [(int) $this->addon($c)->billed_quantity, (int) $this->addon($c)->amount_cents]);
        $this->assertSame('2027-01-01', substr((string) $this->addon($c)->billed_period_start, 0, 10));
        $this->assertCount($billed + 1, $this->lines($c));
    }

    /** Q9 (interpretation I-3) */
    public function test_17_reactivation_keeps_the_contractual_tariff_while_the_right_subsists_else_the_current_one(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $this->activate($c);

        // FICTITIOUS catalogue change after the contract : 4 € instead of the seeded 3 €
        $wf = PlatformModule::where('key', 'workforce')->first();
        $p = $wf->addon_pricing;
        $p['pricing_params']['overage_unit_price']['starter'] = 4;
        $wf->update(['addon_pricing' => $p]);

        $this->addon($c)->update(['deactivated_at' => '2027-01-01 00:00:00']); // grace : paid until the period end
        ModuleEnabled::dispatch($c, 'workforce');
        $this->assertSame(300, (int) $this->addon($c)->unit_amount_cents, 'right subsists : contractual tariff');
        $this->assertNull($this->addon($c)->deactivated_at);

        $this->addon($c)->update(['deactivated_at' => '2026-12-10 00:00:00']); // ended
        ModuleEnabled::dispatch($c, 'workforce');
        $this->assertSame(400, (int) $this->addon($c)->unit_amount_cents, 'right lapsed : current tariff');
        $this->assertSame(800, (int) $this->addon($c)->amount_cents);
    }

    // ── 18-24 ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** Q10 */
    public function test_18_workforce_and_payroll_are_billed_independently(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $this->activate($c, 'workforce');
        $this->activate($c, 'workforce_payroll');

        $this->assertSame([600, 1000], [(int) $this->addon($c, 'workforce')->amount_cents, (int) $this->addon($c, 'workforce_payroll')->amount_cents]);
        $this->assertSame([5, 5], [(int) $this->addon($c, 'workforce')->included_quantity, (int) $this->addon($c, 'workforce_payroll')->included_quantity], 'no pooled included units');
        $this->assertCount(1, $this->lines($c, 'workforce'));
        $this->assertCount(1, $this->lines($c, 'workforce_payroll'));
    }

    /** Q11 (interpretation I-4) */
    public function test_19_personal_documents_stay_reachable_during_a_billing_suspension_and_nothing_else(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        \App\Company\RBAC\CompanyPermissionCatalog::sync();
        $c = $this->company('starter');
        $this->hire($c, 6);
        $this->activate($c);
        $u = User::factory()->create();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $c->id, 'key' => 'emp'.uniqid(), 'name' => 'Salarié', 'is_administrative' => false]);
        $c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->hire($c, 1, ['user_id' => $u->id]);

        // final dunning suspension : company suspended for billing, add-ons deactivated (DunningTransitioner)
        $c->update(['status' => 'suspended', 'suspension_reason' => 'billing']);
        CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $c->id)->update(['deactivated_at' => now(), 'deactivation_reason' => 'suspension']);

        $get = fn (string $uri) => $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id])->getJson($uri);
        $get('/api/profile/payslips')->assertOk();
        $get('/api/workforce/me/documents')->assertOk();
        $get('/api/company/members')->assertForbidden();
        $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id])->postJson('/api/workforce/me/clock-in')->assertForbidden();

        $c->update(['suspension_reason' => 'manual']); // a Platform decision is not a commercial suspension
        $get('/api/profile/payslips')->assertForbidden();
    }

    /** Q12 : historical companies are left exactly as they are */
    public function test_20_historical_companies_are_untouched(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 20); // far above the included units
        CompanyModule::create(['company_id' => $c->id, 'module_key' => 'workforce', 'is_enabled_for_company' => true]);
        CompanyModuleActivationReason::create(['company_id' => $c->id, 'module_key' => 'workforce', 'reason' => 'direct']);

        $this->travelTo(CarbonImmutable::parse('2026-12-20 03:00:00'));
        Artisan::call('billing:seat-recount');
        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00'));
        Artisan::call('billing:renew');
        Artisan::call('billing:seat-recount');

        $this->assertNull($this->addon($c), 'no add-on row created : no regularisation');
        $this->assertSame([], $this->lines($c), 'no invoice line : no retroactive billing, no debt');
        $this->assertSame(['entitled' => true, 'source' => 'addon', 'reason' => null], EntitlementResolver::check($c, 'workforce'), 'no suspension');
    }

    /** Q12 + P10 : a historical add-on row (no contract snapshot) is never rewritten */
    public function test_21_a_historical_addon_row_is_never_rewritten(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 20);
        $row = CompanyAddonSubscription::create(['company_id' => $c->id, 'module_key' => 'workforce', 'interval' => 'monthly',
            'amount_cents' => 1234 /* fictitious historical amount */, 'currency' => 'EUR', 'activated_at' => '2026-06-01']);

        Artisan::call('billing:seat-recount');
        (new \ReflectionMethod(PlanChangeExecutor::class, 'syncAddonSubscriptions'))->invoke(null, $c, 'business', 'monthly');

        $this->assertSame(1234, (int) $row->fresh()->amount_cents, 'contracted amount kept');
        $this->assertNull($row->fresh()->pricing_model);
        $this->assertSame([], $this->lines($c));
    }

    /** Q13 : coupon scope applied, once */
    public function test_22_the_coupon_scope_is_applied_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $coupon = fn (?string $mode, ?array $keys) => BillingCoupon::create(['code' => 'C'.strtoupper(uniqid()), 'name' => 'Test', 'type' => 'percentage',
            'value' => 1000 /* fictitious 10 % */, 'is_active' => true, 'addon_mode' => $mode, 'applicable_addon_keys' => $keys]);
        $invoice = function () use ($c) {
            $i = InvoiceIssuer::createDraft($c, null, '2027-01-01', '2027-02-01');
            InvoiceIssuer::addLine($i, 'plan', 'Plan', 2900);
            InvoiceIssuer::addLine($i, 'addon', 'Workforce', 300, 2, moduleKey: 'workforce');
            InvoiceIssuer::addLine($i, 'addon', 'Leave', 1900, moduleKey: 'workforce_leave');

            return $i;
        };

        $this->assertSame(350, InvoiceIssuer::applyCoupon($invoice(), $coupon('include', ['workforce']), $c), '10 % of plan + workforce');
        $this->assertSame(480, InvoiceIssuer::applyCoupon($invoice(), $coupon('exclude', ['workforce']), $c), '10 % of plan + leave');
        $this->assertSame(540, InvoiceIssuer::applyCoupon($invoice(), $coupon(null, null), $c), 'null mode : current behaviour kept (conflict C-1)');

        $once = $invoice();
        InvoiceIssuer::applyCoupon($once, $coupon('include', ['workforce']), $c);
        $this->expectException(\RuntimeException::class);
        InvoiceIssuer::applyCoupon($once, $coupon('include', ['workforce']), $c);
    }

    /** P10 : undetermined at a plan change → the contracted amount is kept, never 0 */
    public function test_23_a_plan_change_never_writes_zero_for_an_undetermined_price(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('pro');
        $row = CompanyAddonSubscription::create(['company_id' => $c->id, 'module_key' => 'logistics_fleet', 'interval' => 'monthly',
            'amount_cents' => 777 /* fictitious contracted amount */, 'currency' => 'EUR', 'activated_at' => '2026-06-01']);

        (new \ReflectionMethod(PlanChangeExecutor::class, 'syncAddonSubscriptions'))->invoke(null, $c, 'business', 'monthly');

        $this->assertSame(777, (int) $row->fresh()->amount_cents);
    }

    /**
     * P7 : at signup nothing is offered at an undetermined price, and a per-seat module is never « started free ».
     * Rewritten during the implementation (see IMPLEMENTATION-PLAN §8) : the RED version asserted workforce itself was
     * undetermined at signup ; a company that does not exist yet has a population of 0 by construction (determined zero,
     * the activation then records the per-seat contract), so the undetermined case is a metric nobody counts.
     */
    public function test_24_signup_never_offers_an_undetermined_price_nor_starts_a_per_seat_module_free(): void
    {
        $jd = \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->first();
        $jd->update(['default_modules' => array_values(array_unique(array_merge($jd->default_modules ?? [], ['workforce'])))]);
        $this->assertNull(SignupOffer::blockReason('logistique', 'pro', 'workforce'));
        $this->assertSame(0, SignupOffer::monthlyAmount('pro', 'workforce'), 'new company : 0 employees, a legitimate zero');
        $this->assertContains('workforce', array_column(SignupOffer::offered($jd->fresh(), 'pro'), 'key'),
            'a default per-seat module is offered and consented, never started free with the company');

        $wf = PlatformModule::where('key', 'workforce')->first();
        $p = $wf->addon_pricing;
        $p['pricing_metric'] = 'users'; // FICTITIOUS : a metric nobody counts
        $wf->update(['addon_pricing' => $p]);
        $this->assertSame('pricing_undetermined', SignupOffer::blockReason('logistique', 'pro', 'workforce'));
        $this->assertSame('pricing_undetermined', SignupOffer::blockReason('logistique', 'pro', 'workforce_leave'), 'its requirement is undetermined');
        $this->assertNotContains('workforce', array_column(SignupOffer::offered($jd->fresh(), 'pro'), 'key'));
    }

    /** P12 (added in the implementation commit, after the RED set) : no switch to an unpriceable model under active contracts */
    public function test_25_platform_cannot_move_a_module_with_active_contracts_to_an_undetermined_pricing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company('starter');
        $this->hire($c, 7);
        $this->activate($c);
        $use = new \App\Modules\Platform\Modules\UseCases\UpdateModuleConfigUseCase;

        try {
            $use->execute('workforce', ['addon_pricing' => ['pricing_model' => 'per_seat', 'pricing_metric' => 'users',
                'pricing_params' => ['included' => ['starter' => 5], 'overage_unit_price' => ['starter' => 3]]]]);
            $this->fail('a per-seat metric nobody counts is refused while contracts are active');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame(__('modules.pricing_undetermined_with_subscriptions'), $e->errors()['addon_pricing'][0]);
        }
        $this->assertSame('employees', PlatformModule::where('key', 'workforce')->first()->addon_pricing['pricing_metric'], 'nothing changed');
    }
}
