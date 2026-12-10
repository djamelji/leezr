<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Leave\ReferenceLeaveTypeProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.72 — provisioning from the VALIDATED Market catalog only (in force, legally reviewed) ; otherwise the coded
 * list (never merged) ; missing codes only ; no right opened by the catalog ; provenance and version recorded.
 */
class Adr96272CatalogProvisioningTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->company = Company::create(['name' => 'A', 'slug' => 'c-a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
    }

    private function catalog(array $types, string $status = 'validated', string $from = '2026-01-01'): MarketRuleSet
    {
        $r = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'absence_type_catalog', 'scope' => 'national',
            'effective_from' => $from, 'source' => 'platform', 'reference' => 'test', 'value' => ['types' => $types], 'review_status' => $status]);
        if ($status === 'validated') {
            $r->forceFill(['reviewed_value' => $r->value])->save();
        }

        return $r;
    }

    private function types(): \Illuminate\Support\Collection
    {
        return LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->get()->keyBy('code');
    }

    public function test_without_a_validated_version_the_coded_list_provisions(): void
    {
        $this->catalog([['code' => 'only_in_catalog', 'name' => 'X', 'accrual_mode' => 'none', 'applicability' => 'always']], 'to_review');
        $this->catalog([['code' => 'future', 'name' => 'F', 'accrual_mode' => 'none', 'applicability' => 'always']], 'validated', now()->addYear()->toDateString());
        $out = app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR');
        $this->assertSame('legacy_seed', $out['source']);
        $this->assertTrue($this->types()->has('annual_leave'));
        $this->assertFalse($this->types()->has('only_in_catalog'), 'a version to review is never consumed');
        $this->assertFalse($this->types()->has('future'), 'nor a future one');
    }

    public function test_a_validated_catalog_provisions_missing_types_without_opening_rights(): void
    {
        LeaveType::create(['company_id' => $this->company->id, 'code' => 'sick_leave', 'name' => 'Maladie maison', 'accrual_mode' => 'none', 'enabled' => false,
            'archived_at' => now(), 'metadata' => ['origin' => 'company']]);
        $v = $this->catalog([
            ['code' => 'annual_leave', 'name' => 'Congés payés', 'category' => 'paid_leave', 'accrual_mode' => 'monthly', 'legal_basis' => 'statutory', 'applicability' => 'always'],
            ['code' => 'rtt', 'name' => 'RTT', 'category' => 'authorized', 'accrual_mode' => 'monthly', 'legal_basis' => 'collective_agreement', 'applicability' => 'if_agreement'],
            ['code' => 'sick_leave', 'name' => 'Maladie', 'category' => 'sickness', 'accrual_mode' => 'none', 'legal_basis' => 'statutory', 'applicability' => 'always'],
            ['code' => 'adoption', 'name' => 'Adoption', 'category' => 'adoption', 'accrual_mode' => 'none', 'legal_basis' => 'statutory', 'applicability' => 'always'],
            ['code' => 'odd', 'name' => 'Inconnu', 'category' => 'not_a_category', 'accrual_mode' => 'weird'],
        ]);

        $out = app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR');
        $this->assertSame(['market', $v->id], [$out['source'], $out['version_id']]);
        $this->assertEqualsCanonicalizing(['annual_leave', 'rtt', 'adoption'], $out['created']);
        $this->assertSame([['index' => 5, 'code' => 'odd']], array_map(fn ($i) => ['index' => $i['index'], 'code' => $i['code']], $out['invalid']), 'an invalid entry is skipped and said (ADR-962.75)');
        $t = $this->types();
        $this->assertFalse($t->has('unpaid'), 'never merged with the coded list');

        // the existing (archived, company) type is untouched
        $this->assertSame(['Maladie maison', false, 'company'], [$t['sick_leave']->name, (bool) $t['sick_leave']->enabled, $t['sick_leave']->metadata['origin']]);
        $this->assertNotNull($t['sick_leave']->archived_at);

        // provenance + version ; no figure coded, no right opened without a usable rule
        $this->assertSame(['market', $v->id, 'inherited'], [$t['annual_leave']->metadata['origin'], $t['annual_leave']->metadata['reference_version_id'], $t['annual_leave']->metadata['provenance']]);
        $this->assertSame(0, (int) $t['annual_leave']->annual_entitlement_hundredths);
        $this->assertSame('to_configure', $t['annual_leave']->metadata['acquisition']['status'], 'no usable annual leave rule here : nothing acquired');
        $this->assertFalse((bool) $t['rtt']->enabled, 'an agreement-conditioned type waits for the Company');
        $this->assertSame('to_configure', $t['rtt']->metadata['acquisition']['status']);
        $this->assertSame('adoption', $t['adoption']->category);
        $this->assertFalse($t->has('odd'));

        // idempotent
        $this->assertSame([], app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR')['created']);
    }

    public function test_paid_leave_inherits_the_validated_market_rule(): void
    {
        $r = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'annual_leave_days', 'scope' => 'national', 'effective_from' => '2016-01-01',
            'source' => 'platform', 'reference' => 'test', 'value' => ['amount' => 30, 'unit' => 'days', 'basis' => 'ouvrables'], 'review_status' => 'validated']);
        $r->forceFill(['reviewed_value' => $r->value])->save();
        $this->catalog([['code' => 'annual_leave', 'name' => 'Congés payés', 'category' => 'paid_leave', 'accrual_mode' => 'monthly', 'legal_basis' => 'statutory', 'applicability' => 'always']]);
        app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR');
        $t = $this->types()['annual_leave'];
        $this->assertSame(['basis' => 'ouvrables', 'entitlement' => 'inherited'], $t->metadata['paid_leave']);
        $this->assertArrayNotHasKey('acquisition', $t->metadata);
    }

    /** a company of another Market never receives the French list for lack of a local validated catalog */
    public function test_the_fallback_is_limited_to_its_market(): void
    {
        \App\Core\Markets\Market::firstOrCreate(['key' => 'GB'], ['name' => 'United Kingdom', 'currency' => 'GBP', 'locale' => 'en-GB', 'timezone' => 'Europe/London', 'vat_rate_bps' => 2000, 'dial_code' => '+44', 'flag_code' => 'gb', 'flag_svg' => '']);
        $gb = Company::create(['name' => 'B', 'slug' => 'c-b-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'GB']);
        $out = app(ReferenceLeaveTypeProvisioner::class)->provision($gb->id, 'GB');
        $this->assertSame([], $out['created']);
        $this->assertSame(0, LeaveType::withoutGlobalScopes()->where('company_id', $gb->id)->count());
    }

    public function test_a_validated_empty_catalog_creates_nothing(): void
    {
        $this->catalog([]);
        $out = app(ReferenceLeaveTypeProvisioner::class)->provision($this->company->id, 'FR');
        $this->assertSame(['market', []], [$out['source'], $out['created']]);
        $this->assertCount(0, $this->types());
    }
}
