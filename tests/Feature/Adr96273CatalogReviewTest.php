<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Leave\ReferenceCatalogReview;
use App\Modules\Workforce\Leave\ReferenceLeaveTypeProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-962.73 — a new validated catalog version is reviewed at read time (no write), decided explicitly per code,
 * the decision kept and bound to the version ; an archive only when nothing depends on the type.
 */
class Adr96273CatalogReviewTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    private Company $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        foreach (['company', 'other'] as $k) {
            $this->{$k} = Company::create(['name' => $k, 'slug' => 'c-'.$k.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
            CompanyModule::query()->create(['company_id' => $this->{$k}->id, 'module_key' => 'workforce_leave', 'is_enabled_for_company' => true]);
        }
    }

    private function version(array $types, string $from): MarketRuleSet
    {
        $r = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'absence_type_catalog', 'scope' => 'national',
            'effective_from' => $from, 'source' => 'platform', 'reference' => 'test', 'value' => ['types' => $types], 'review_status' => 'validated']);
        $r->forceFill(['reviewed_value' => $r->value])->save();

        return $r;
    }

    private function entry(string $code, array $o = []): array
    {
        return $o + ['code' => $code, 'name' => ucfirst($code), 'category' => 'authorized', 'accrual_mode' => 'none', 'legal_basis' => 'statutory', 'applicability' => 'always'];
    }

    private function review(): ReferenceCatalogReview
    {
        return app(ReferenceCatalogReview::class);
    }

    public function test_review_is_pure_decisions_are_kept_per_version_and_adoption_is_idempotent(): void
    {
        $v1 = $this->version([$this->entry('alpha'), $this->entry('beta'), $this->entry('gamma')], '2026-01-01');
        app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR');
        app(ReferenceLeaveTypeProvisioner::class)->provision($this->other->id, 'FR');
        $this->assertSame([], $this->review()->rows($this->company), 'up to date');

        $v2 = $this->version([$this->entry('alpha', ['name' => 'Alpha 2']), $this->entry('beta', ['accrual_mode' => 'monthly', 'legal_basis' => 'company_policy']), $this->entry('delta')], '2026-06-01');
        $count = fn () => [LeaveType::withoutGlobalScopes()->count(), DB::table('company_modules')->sum(DB::raw('length(coalesce(config_json, ""))')), LeaveType::withoutGlobalScopes()->max('updated_at')];
        $before = $count();
        $rows = collect($this->review()->rows($this->company))->keyBy('code');
        $this->assertSame($before, $count(), 'reading writes nothing');
        $this->assertSame(['changed', 'changed', 'new', 'removed'], [$rows['alpha']['kind'], $rows['beta']['kind'], $rows['delta']['kind'], $rows['gamma']['kind']]);
        $this->assertFalse($rows['alpha']['changes'][0]['consequence']);
        $this->assertSame([['field' => 'accrual_mode', 'current' => 'none', 'proposed' => 'monthly', 'consequence' => true], ['field' => 'legal_basis', 'current' => 'statutory', 'proposed' => 'company_policy', 'consequence' => true]], $rows['beta']['changes']);
        $this->assertTrue($rows['gamma']['can_adopt']);

        // keep : not proposed again for this version, after reload
        $this->review()->decide($this->company, 'alpha', $v2->id, 'keep', 1);
        $this->assertArrayNotHasKey('alpha', collect($this->review()->rows($this->company->fresh()))->keyBy('code')->all());
        $this->assertSame('Alpha', LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'alpha')->value('name'));

        // adopt a consequence change : no right opened ; version recorded ; repeating is refused (obsolete), nothing more changes
        $this->review()->decide($this->company, 'beta', $v2->id, 'adopt', 1);
        $beta = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'beta')->first();
        $this->assertSame(['monthly', 'company_policy', $v2->id, 'to_configure'], [$beta->accrual_mode, $beta->metadata['legal_basis'], $beta->metadata['reference_version_id'], $beta->metadata['acquisition']['status']]);
        try {
            $this->review()->decide($this->company, 'beta', $v2->id, 'adopt', 1);
            $this->fail('a second adoption must be refused');
        } catch (\DomainException) {
        }

        // new + removed
        $this->review()->decide($this->company, 'delta', $v2->id, 'adopt', 1);
        $this->review()->decide($this->company, 'gamma', $v2->id, 'adopt', 1);
        $t = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->get()->keyBy('code');
        $this->assertSame($v2->id, $t['delta']->metadata['reference_version_id']);
        $this->assertNotNull($t['gamma']->archived_at);
        $this->assertSame([], $this->review()->rows($this->company->fresh()));
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->company->id, 'action' => 'leave_type.reference_adopted']);

        // tenant isolation : the other company still has its own review, untouched
        $this->assertCount(4, $this->review()->rows($this->other));
        $this->assertNull(LeaveType::withoutGlobalScopes()->where('company_id', $this->other->id)->where('code', 'gamma')->value('archived_at'));

        // a newer relevant version after a « keep » proposes again ; an obsolete version is refused
        $v3 = $this->version([$this->entry('alpha', ['name' => 'Alpha 3']), $this->entry('beta', ['accrual_mode' => 'monthly', 'legal_basis' => 'company_policy']), $this->entry('delta')], '2026-09-01');
        $this->assertTrue(collect($this->review()->rows($this->company->fresh()))->contains('code', 'alpha'));
        try {
            $this->review()->decide($this->company->fresh(), 'alpha', $v2->id, 'adopt', 1);
            $this->fail('an obsolete version must be refused');
        } catch (\DomainException) {
        }
        $this->assertNotSame($v1->id, $v3->id);
    }

    public function test_an_archive_is_refused_when_the_type_has_history_and_customised_values_are_never_changed_unasked(): void
    {
        $this->version([$this->entry('alpha'), $this->entry('gamma')], '2026-01-01');
        app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR');
        $gamma = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'gamma')->first();
        $alpha = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'alpha')->first();
        $alpha->forceFill(['name' => 'Alpha maison'])->save(); // concurrent Company customisation
        $emp = \App\Core\Workforce\Employee::create(['company_id' => $this->company->id, 'first_name' => 'Ali', 'last_name' => 'Route', 'status' => 'active', 'hire_date' => now()]);
        DB::table('workforce_leave_ledger_entries')->insert(['company_id' => $this->company->id, 'employee_id' => $emp->id, 'leave_type_id' => $gamma->id, 'entry_type' => 'accrual',
            'credit' => 100, 'debit' => 0, 'balance_after' => 100, 'idempotency_key' => 'adr96273-test', 'correlation_id' => 'adr96273', 'actor_type' => 'system', 'period_key' => '2026-06', 'reference_type' => 'test', 'description' => 'test', 'recorded_at' => now(), 'created_at' => now()]);
        $v2 = $this->version([$this->entry('alpha', ['name' => 'Alpha 2'])], '2026-06-01');

        $rows = collect($this->review()->rows($this->company))->keyBy('code');
        $this->assertFalse($rows['gamma']['can_adopt'], 'ledger history : the removal is only said');
        $this->assertSame('Alpha maison', $rows['alpha']['changes'][0]['current']);
        try {
            $this->review()->decide($this->company, 'gamma', $v2->id, 'adopt', 1);
            $this->fail('archive must be refused');
        } catch (\DomainException) {
        }
        $this->assertNull($gamma->fresh()->archived_at);
        $this->assertSame('Alpha maison', $alpha->fresh()->name, 'nothing changes without adoption');
        $this->assertSame(1, DB::table('workforce_leave_ledger_entries')->where('leave_type_id', $gamma->id)->count());
    }

    public function test_no_validated_catalog_means_no_review(): void
    {
        $this->assertSame([], $this->review()->rows($this->company));
    }
}
