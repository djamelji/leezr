<?php

namespace Tests\Feature;

use App\Core\Audit\PlatformAuditLog;
use App\Core\Billing\Invoice;
use App\Core\Billing\PlanChangeIntent;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use App\Platform\RBAC\PlatformPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\GivesFinancialBasis;
use Tests\TestCase;

/**
 * ADR-964.1 (E) — a Platform plan change states its nature (commercial / gesture / derogation) and a reason, journalled
 * with the actor and the financial impact of the supplement an immediate upgrade costs now.
 */
class PlatformPlanChangeNatureTest extends TestCase
{
    use ActivatesCompanyModules, GivesFinancialBasis, RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        PlatformPermissionCatalog::sync();
        Carbon::setTestNow(Carbon::parse('2026-03-16'));
        PlatformBillingPolicy::instance()->update(['upgrade_timing' => 'immediate', 'deferred_payment_mode' => 'manual']);

        $this->company = Company::create(['name' => 'Nature Co', 'slug' => 'nature-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($this->company);
        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'is_current' => 1,
            'current_period_start' => Carbon::parse('2026-03-01'), 'current_period_end' => Carbon::parse('2026-04-01')]);

        $user = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'E', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::random(6), 'name' => 'Role '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_companies', 'manage_companies', 'manage_billing'])->pluck('id')->all());
        $user->roles()->attach($role);
        $this->actingAs($user, 'platform');
    }

    public function test_a_concession_needs_manage_billing(): void
    {
        $op = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'C', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::random(6), 'name' => 'Role '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_companies', 'manage_companies'])->pluck('id')->all());
        $op->roles()->attach($role);
        $this->actingAs($op, 'platform');

        foreach (['gesture', 'derogation'] as $nature) {
            $this->change($nature)->assertForbidden()->assertJsonPath('reason', 'manage_billing_required');
        }
        $this->assertSame('pro', $this->company->fresh()->plan_key);
        $this->assertSame(0, PlanChangeIntent::count());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function change(string $nature, ?string $reason = 'Négociation commerciale Q2')
    {
        return $this->putJson("/api/platform/companies/{$this->company->id}/plan", array_filter(['plan_key' => 'business', 'nature' => $nature, 'reason' => $reason]));
    }

    private function prorationInvoices(): int
    {
        return Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->whereHas('lines', fn ($q) => $q->where('type', 'proration'))->count();
    }

    public function test_nature_and_reason_are_mandatory(): void
    {
        $this->putJson("/api/platform/companies/{$this->company->id}/plan", ['plan_key' => 'business'])->assertUnprocessable()->assertJsonValidationErrors(['nature', 'reason']);
        $this->change('free')->assertUnprocessable()->assertJsonValidationErrors('nature');
        $this->change('gesture', 'ok')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('pro', $this->company->fresh()->plan_key);
    }

    public function test_commercial_without_financial_basis_is_refused_and_changes_nothing(): void
    {
        $this->giveFinancialBasis($this->company);
        $this->company->update(['deferred_payment_override' => 'inherit', 'deferred_payment_allowed' => false]);
        $this->change('commercial')->assertUnprocessable()->assertJsonValidationErrors('nature');
        $this->assertSame('pro', $this->company->fresh()->plan_key);
        $this->assertSame(0, PlanChangeIntent::count());
    }

    public function test_commercial_with_deferral_issues_the_proration_invoice(): void
    {
        $this->giveFinancialBasis($this->company);
        $this->change('commercial')->assertOk()->assertJsonPath('intent.status', 'executed');
        $this->assertSame(1, $this->prorationInvoices());
        $intent = PlanChangeIntent::sole();
        $this->assertSame(['commercial', 'Négociation commerciale Q2'], [$intent->commercial_nature, $intent->commercial_reason]);
    }

    public function test_gesture_offers_this_supplement_once_and_keeps_the_normal_recurring_price(): void
    {
        // no financial basis at all : the operator offers the supplement, nothing is owed
        $this->change('gesture')->assertOk()->assertJsonPath('intent.status', 'executed');
        $this->assertSame('business', $this->company->fresh()->plan_key);
        $this->assertSame(0, $this->prorationInvoices(), 'supplement offered : no proration invoice');
        $intent = PlanChangeIntent::sole();
        $this->assertSame(0, $intent->proration_snapshot['net']);
        $this->assertGreaterThan(0, $intent->proration_snapshot['offered']['net'], 'the offered amount is kept');
        $sub = Subscription::where('company_id', $this->company->id)->where('is_current', 1)->sole();
        $this->assertSame('business', $sub->plan_key);
        $this->assertNotSame('promotional', $sub->plan_price_source, 'no permanent advantage');

        $log = PlatformAuditLog::where('action', 'subscription.plan_change_requested')->sole();
        $this->assertSame('gesture', $log->metadata['nature']);
        $this->assertSame('Négociation commerciale Q2', $log->metadata['reason']);
        $this->assertSame('platform_offered', $log->metadata['financial_impact']['borne_by']);
        $this->assertGreaterThan(0, $log->metadata['financial_impact']['supplement_ttc']);
        $this->assertNotNull($log->actor_id);
    }

    public function test_derogation_issues_the_invoice_even_when_not_deferrable(): void
    {
        $this->giveFinancialBasis($this->company);
        $this->company->update(['deferred_payment_override' => 'inherit', 'deferred_payment_allowed' => false]);
        $this->change('derogation')->assertOk()->assertJsonPath('intent.status', 'executed');
        $this->assertSame(1, $this->prorationInvoices());
        $log = PlatformAuditLog::where('action', 'subscription.plan_change_requested')->sole();
        $this->assertSame('derogation_deferred', $log->metadata['financial_impact']['settlement']);
    }

    public function test_derogation_still_respects_absolute_blocks(): void
    {
        // billing identity incomplete : no invoice can be issued, whatever the derogation
        $this->change('derogation')->assertUnprocessable();
        $this->assertSame('pro', $this->company->fresh()->plan_key);
    }

    public function test_a_gesture_on_a_scheduled_change_is_refused(): void
    {
        PlatformBillingPolicy::instance()->update(['upgrade_timing' => 'end_of_period']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->change('gesture')->assertUnprocessable()->assertJsonValidationErrors('nature');
        $this->assertSame(0, PlanChangeIntent::count());
    }
}
