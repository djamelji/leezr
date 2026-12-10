<?php

namespace Tests\Feature;

use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Workforce\LeaveType;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;

/**
 * ADR-962.69 (C1) — enabling / re-enabling the leave module provisions the MISSING reference types only : a Company's
 * type is never rewritten (name, entitlement, approval, payment, order), never re-enabled once archived, never duplicated.
 */
class Adr96269LeaveTypeProvisioningTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, \Tests\Support\SetsUpCompanyRbac;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave']]);
        $this->company = Company::create(['name' => 'A', 'slug' => 'c-a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($this->company);
        foreach (['workforce', 'workforce_leave'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->company->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
    }

    private function types()
    {
        return LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id);
    }

    public function test_re_enabling_the_module_never_rewrites_nor_revives_a_company_type(): void
    {
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');
        $count = $this->types()->count();
        $this->assertGreaterThan(0, $count);

        // the Company's own choices
        $cp = $this->types()->where('code', 'annual_leave')->first();
        $cp->forceFill(['name' => 'Congés annuels', 'annual_entitlement_hundredths' => 2700, 'requires_approval' => false, 'sort_order' => 9,
            'metadata' => ['legal_basis' => 'statutory', 'paid_leave' => ['basis' => 'ouvres', 'entitlement' => 'own']]])->save();
        $unpaid = $this->types()->where('code', 'unpaid')->first();
        $unpaid->forceFill(['enabled' => false, 'archived_at' => now()])->save();
        $rtt = $this->types()->where('code', 'rtt')->first();
        $rtt->delete(); // a reference type the Company does not have : it comes back (missing), the others are untouched

        // re-activation (the listener ignores « first activation » : it runs every time)
        ModuleEnabled::dispatch($this->company, 'workforce_leave');
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');

        $this->assertSame($count, $this->types()->count(), 'no duplicate, the missing one provisioned');
        $cp = $cp->fresh();
        $this->assertSame(['Congés annuels', 2700, false, 9, 'own'], [$cp->name, $cp->annual_entitlement_hundredths, (bool) $cp->requires_approval, $cp->sort_order, $cp->metadata['paid_leave']['entitlement']]);
        $unpaid = $unpaid->fresh();
        $this->assertFalse((bool) $unpaid->enabled, 'an archived type stays archived');
        $this->assertNotNull($unpaid->archived_at);
        $this->assertTrue($this->types()->where('code', 'rtt')->exists(), 'a missing reference type is provisioned');
        $this->assertSame('to_configure', $this->types()->where('code', 'rtt')->first()->metadata['acquisition']['status'], 'provisioned non-statutory : acquires nothing until configured');
    }

    public function test_historical_unconfigured_rtt_is_frozen_for_the_future_only(): void
    {
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');
        $rtt = $this->types()->where('code', 'rtt')->first();
        $rtt->forceFill(['metadata' => null])->save(); // provisioned before ADR-959.6 : no decision recorded
        $cp = $this->types()->where('code', 'annual_leave')->first();
        $other = Company::create(['name' => 'B', 'slug' => 'c-b-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        LeaveTypeSeeder::seedForCompany($other->id, 'FR');
        $configured = LeaveType::withoutGlobalScopes()->where('company_id', $other->id)->where('code', 'rtt')->first();
        $configured->forceFill(['metadata' => ['legal_basis' => 'collective_agreement', 'acquisition' => ['status' => 'configured', 'from' => '2026-01']]])->save();
        $ledger = \App\Core\Workforce\LeaveLedgerEntry::count();

        $migration = require database_path('migrations/2026_12_31_000080_adr96269_freeze_unconfigured_historical_accruals.php');
        $migration->up();
        $migration->up(); // replay : idempotent

        $this->assertSame(['to_configure', 'adr-962.69', 'collective_agreement'], [$rtt->fresh()->metadata['acquisition']['status'], $rtt->fresh()->metadata['acquisition']['frozen_by'], $rtt->fresh()->metadata['legal_basis']]);
        $this->assertArrayNotHasKey('acquisition', (array) $cp->fresh()->metadata, 'statutory paid leave keeps acquiring by law');
        $this->assertSame('configured', $configured->fresh()->metadata['acquisition']['status'], 'a company decision is left alone');
        $this->assertSame($ledger, \App\Core\Workforce\LeaveLedgerEntry::count(), 'nothing already acquired is touched');

        $migration->down();
        $this->assertArrayNotHasKey('acquisition', (array) $rtt->fresh()->metadata, 'reversible : only its own marks');
        $this->assertSame('configured', $configured->fresh()->metadata['acquisition']['status']);
    }

    public function test_confirmed_means_a_recorded_decision_and_an_explicit_creation_is_one(): void
    {
        $review = fn (LeaveType $t) => \App\Modules\Workforce\Absences\AbsencePolicyReview::state($t->fresh());
        // a convention copy (category set by the applier, no decision) : proposed, its own values as the proposal
        $conv = LeaveType::create(['company_id' => $this->company->id, 'code' => 'conv_mariage', 'name' => 'Mariage', 'category' => 'family_event',
            'counting_unit' => 'days', 'durations' => ['full', 'multi'], 'accrual_mode' => 'none', 'enabled' => true, 'metadata' => ['origin' => 'convention']]);
        $s = $review($conv);
        $this->assertSame('proposed', $s['state']);
        $this->assertSame(['family_event', 'days', null], [$s['proposal']['category'], $s['proposal']['counting_unit'], $s['proposal']['justification_policy']], 'the document rule stays to decide');

        // an administrator creates a type with its category and document rule : the save is the confirmation, audited
        $this->setUpCompanyRbac($this->company);
        $owner = \App\Core\Models\User::factory()->create();
        $this->company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $api = $this->actingAs($owner)->withHeaders(['X-Company-Id' => $this->company->id]);
        $id = $api->postJson('/api/workforce/leaves/types', ['code' => 'FORM', 'name' => 'Formation', 'accrual_mode' => 'none', 'category' => 'training', 'justification_policy' => 'optional'])
            ->assertCreated()->json('id');
        $this->assertSame('confirmed', $review(LeaveType::withoutGlobalScopes()->find($id))['state']);
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::where('company_id', $this->company->id)->where('action', 'leave_type.policy_confirmed')->where('target_id', (string) $id)->exists());

        // a rename of a confirmed type resent with its unchanged policy confirms nothing again ; a policy change does
        $confirmedAt = LeaveType::withoutGlobalScopes()->find($id)->metadata['policy']['confirmed_at'];
        $this->travel(2)->minutes();
        $api->putJson("/api/workforce/leaves/types/{$id}", ['name' => 'Formation pro', 'category' => 'training', 'justification_policy' => 'optional'])->assertOk();
        $this->assertSame($confirmedAt, LeaveType::withoutGlobalScopes()->find($id)->metadata['policy']['confirmed_at']);
        $api->putJson("/api/workforce/leaves/types/{$id}", ['category' => 'training', 'justification_policy' => 'required'])->assertOk();
        $this->assertNotSame($confirmedAt, LeaveType::withoutGlobalScopes()->find($id)->metadata['policy']['confirmed_at']);

        // created without its policy : stays to confirm
        $id2 = $api->postJson('/api/workforce/leaves/types', ['code' => 'LIBRE', 'name' => 'Libre', 'accrual_mode' => 'none'])->assertCreated()->json('id');
        $this->assertSame('absent', $review(LeaveType::withoutGlobalScopes()->find($id2))['state']);
    }
}
