<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Absences\AbsenceCategory;
use App\Modules\Workforce\Absences\AbsenceFileService;
use App\Modules\Workforce\Absences\AbsencePolicyReview;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;

/**
 * ADR-962.70 — one definition of the absence natures (AbsenceCategory, with maternity / paternity / adoption and
 * occupational disease, owner's decision) and the EXACT origin of each type (legacy_seed / convention / company /
 * unknown — never an invented « market »), recorded without changing anything else.
 */
class Adr96270AbsenceCategoriesOriginTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->company = Company::create(['name' => 'A', 'slug' => 'c-a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($this->company);
    }

    public function test_one_definition_of_the_natures_with_the_new_ones_and_the_stoppage_ones(): void
    {
        foreach (['maternity', 'paternity', 'adoption', 'occupational_disease', 'family_event', 'paid_leave'] as $v) {
            $this->assertContains($v, AbsenceCategory::values());
        }
        $this->assertSame(['sickness', 'occupational_disease', 'work_accident', 'commute_accident'], AbsenceCategory::stoppageValues());
        $this->assertTrue(AbsenceCategory::isStoppageValue('occupational_disease'));
        $this->assertFalse(AbsenceCategory::isStoppageValue('maternity'));
        $this->assertFalse(AbsenceCategory::isStoppageValue(null));
        $this->assertSame(['salary_certificate', 'dsn_event'], AbsenceFileService::formalities('occupational_disease'));
        foreach (AbsenceCategory::values() as $v) {
            $this->assertNotSame("absences.categories.$v", __("absences.categories.$v"), "label for $v");
        }

        // maternity / paternity are proposed as their own nature, no longer as a family event ; a confirmed type is untouched
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');
        $mat = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'maternity')->first();
        $this->assertSame('maternity', AbsencePolicyReview::state($mat)['proposal']['category']);
        $pat = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'paternity')->first();
        $pat->forceFill(['category' => 'family_event', 'metadata' => (array) $pat->metadata + ['policy' => ['status' => 'confirmed']]])->save();
        $this->assertSame('confirmed', AbsencePolicyReview::state($pat->fresh())['state']);
        $this->assertSame('family_event', $pat->fresh()->category, 'a Company decision is never re-categorised');
    }

    public function test_the_exact_origin_is_recorded_once_without_changing_anything_else(): void
    {
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');
        $types = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id);
        $this->assertSame(['legacy_seed'], $types->clone()->get()->pluck('metadata.origin')->unique()->values()->all(), 'new provisioning records its origin');

        // historical rows without origin
        $types->clone()->get()->each(fn ($t) => $t->forceFill(['metadata' => collect((array) $t->metadata)->except('origin')->all() ?: null])->save());
        $own = LeaveType::create(['company_id' => $this->company->id, 'code' => 'OWN', 'name' => 'Maison', 'accrual_mode' => 'none', 'enabled' => true]);
        $conv = LeaveType::create(['company_id' => $this->company->id, 'code' => 'conv_deces', 'name' => 'Décès', 'accrual_mode' => 'none', 'enabled' => true,
            'is_system' => false, 'metadata' => ['origin' => 'convention', 'provenance' => 'inherited']]);
        $odd = LeaveType::create(['company_id' => $this->company->id, 'code' => 'ODD', 'name' => 'Ancien', 'accrual_mode' => 'none', 'enabled' => true, 'is_system' => true]);
        $before = $types->clone()->orderBy('id')->get(['id', 'name', 'category', 'enabled', 'annual_entitlement_hundredths', 'justification_policy'])->toArray();

        $migration = require database_path('migrations/2026_12_31_000090_adr96270_leave_type_origin.php');
        $migration->up();
        $migration->up(); // idempotent

        $origin = fn ($t) => $t->fresh()->metadata['origin'] ?? null;
        $this->assertSame('legacy_seed', $origin($types->clone()->where('code', 'annual_leave')->first()));
        $this->assertSame('company', $origin($own));
        $this->assertSame('convention', $origin($conv), 'a recorded origin is kept');
        $this->assertSame('inherited', $conv->fresh()->metadata['provenance']);
        $this->assertSame('unknown', $origin($odd), 'never guessed as market');
        $this->assertSame($before, $types->clone()->orderBy('id')->get(['id', 'name', 'category', 'enabled', 'annual_entitlement_hundredths', 'justification_policy'])->toArray(), 'nothing else changes');

        $migration->down();
        $this->assertNull($origin($own));
        $this->assertSame('convention', $origin($conv), 'down removes only what it wrote');
    }

    /** ADR-962.71 — the coded list becomes a PENDING Market proposal : nothing published, nothing applied */
    public function test_the_reference_list_is_proposed_to_review_never_published(): void
    {
        $migration = require database_path('migrations/2026_12_31_000091_adr96271_propose_absence_type_catalog.php');
        $migration->up();
        $migration->up(); // idempotent
        $p = \App\Modules\Platform\Markets\Rules\MarketRuleProposal::query()->where(['market_key' => 'FR', 'rule_key' => 'absence_type_catalog'])->get();
        $this->assertCount(1, $p);
        $this->assertSame('pending', $p[0]->status);
        $types = collect($p[0]->value['types'])->keyBy('code');
        $this->assertSame(['paid_leave', 'always'], [$types['annual_leave']['category'], $types['annual_leave']['applicability']]);
        $this->assertSame(['maternity', 'always'], [$types['maternity']['category'], $types['maternity']['applicability']]);
        $this->assertSame('if_agreement', $types['rtt']['applicability']);
        $this->assertSame('optional', $types['unpaid']['applicability']);
        \App\Core\Rules\RuleDefinitionRegistry::assertValue('workforce', 'absence_type_catalog', $p[0]->value);
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('market_rule_sets')->where('rule_key', 'absence_type_catalog')->exists(), 'never published here');

        $migration->down();
        $this->assertSame(0, \App\Modules\Platform\Markets\Rules\MarketRuleProposal::query()->where('rule_key', 'absence_type_catalog')->count());
    }
}
