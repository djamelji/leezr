<?php

namespace Tests\Feature;

use App\Core\Models\Shipment;
use App\Core\Models\User;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\Conventions\PopulationInference;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\ContractTermsConfirmation;
use App\Modules\Workforce\Contract\RegulatoryContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * M-D.3 (TRM-0) — the transport populations (who drives, which driving activity incl. messagerie / parcel delivery, which
 * vehicle : van up to 3.5 t or heavier) are confirmed by the company per contract, on the existing population dimensions.
 * A job title or the deliveries only PROPOSE ; the vehicle is never deduced ; nothing is a blocking task ; a historical
 * contract is never reclassified.
 */
class MD3Trm0PopulationsTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
        PopulationInference::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rows(Employee $e): array
    {
        $ctx = app(RegulatoryContext::class)->at($e->fresh(), '2026-12-01');

        return [collect($ctx['population'])->keyBy('key'), $ctx['warnings']];
    }

    public function test_a_title_only_proposes_and_the_vehicle_is_asked_never_deduced(): void
    {
        $e = $this->presenceEmployee('Lina');
        $e->forceFill(['job_role_id' => JobRole::create(['company_id' => $this->co->id, 'title' => 'Chauffeur livreur'])->id])->save();
        [$rows, $warnings] = $this->rows($e);

        $this->assertSame(['to_confirm', 'roulant', 'function'], [$rows['staff_group']['status'], $rows['staff_group']['proposal'], $rows['staff_group']['source']]);
        $this->assertSame(['to_confirm', null], [$rows['driving_job']['status'], $rows['driving_job']['proposal']], 'the title does not say the activity');
        $this->assertContains('messagerie', $rows['driving_job']['choices']);
        $this->assertSame(['to_confirm', null, ['light', 'heavy']], [$rows['vehicle_class']['status'], $rows['vehicle_class']['proposal'], $rows['vehicle_class']['choices']]);
        $this->assertNotContains('population_to_complete', $warnings, 'a question to confirm is never a blocking task');

        // a sedentary title asks only the staff group
        $clerk = $this->presenceEmployee('Sam');
        $clerk->forceFill(['job_role_id' => JobRole::create(['company_id' => $this->co->id, 'title' => 'Assistant administratif'])->id])->save();
        [$rows] = $this->rows($clerk);
        $this->assertSame(['to_confirm', null], [$rows['staff_group']['status'], $rows['staff_group']['proposal']]);
        $this->assertSame('not_needed', $rows['vehicle_class']['status']);

        // outside transport nothing is asked, and a « Chauffeur » title deduces nothing (no sector pattern in the generic engine)
        $this->co->forceFill(['jobdomain_key' => 'services'])->save();
        PopulationInference::flush();
        [$rows] = $this->rows($e);
        $this->assertSame(['not_needed', null], [$rows['staff_group']['status'] ?? 'not_needed', $rows['staff_group']['value'] ?? null]); // MF-4 : undeclared = not listed
        $this->assertSame('not_needed', $rows['vehicle_class']['status'] ?? 'not_needed');
    }

    public function test_recent_deliveries_propose_roulant(): void
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'logistics_shipments']]); // a real logistics offer includes Shipments
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'logistics_shipments'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $user = User::factory()->create();
        $e = $this->presenceEmployee('Yan', null, true, $user);
        Shipment::create(['company_id' => $this->co->id, 'created_by_user_id' => $this->owner->id, 'reference' => 'SHP-TRM0-1', 'status' => 'planned',
            'origin_address' => 'A', 'destination_address' => 'B', 'scheduled_at' => now(), 'assigned_employee_id' => $e->id, 'assigned_to_user_id' => $user->id]);
        [$rows] = $this->rows($e);

        $this->assertSame(['to_confirm', 'roulant', 'activity'], [$rows['staff_group']['status'], $rows['staff_group']['proposal'], $rows['staff_group']['source']]);
        $this->assertNull($rows['staff_group']['value'], 'a proposal, never applied before confirmation');
        $this->assertSame('to_confirm', $rows['vehicle_class']['status']);
        $this->assertNull(ConventionPopulation::profile($e->currentContract, $this->co)['staff_group']);
    }

    public function test_the_company_confirms_a_last_mile_van_driver_on_the_current_contract_only(): void
    {
        $e = $this->presenceEmployee('Ines');
        $old = $e->currentContract;
        $old->forceFill(['status' => EmploymentContract::STATUS_TERMINATED, 'end_date' => '2026-06-30'])->save();
        $old->refresh();
        $current = app(\App\Modules\Workforce\UseCases\ActivateContractUseCase::class)->execute(app(\App\Modules\Workforce\UseCases\CreateContractUseCase::class)
            ->execute(employee: $e->fresh(), contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-07-01', weeklyHours: 35.0));

        app(ContractTermsConfirmation::class)->confirm($current, ['population' => ['staff_group' => 'roulant', 'driving_job' => 'messagerie', 'vehicle_class' => 'light']], $this->owner);

        $profile = ConventionPopulation::profile($current->fresh(), $this->co);
        $this->assertSame(['roulant', 'messagerie', 'light'], [$profile['staff_group'], $profile['driving_job'], $profile['vehicle_class']]);
        $this->assertSame([], (array) (($old->fresh()->metadata ?? [])['population'] ?? []), 'a historical contract is never reclassified');
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'workforce.contract_terms_confirmed', 'target_id' => (string) $current->id]);

        $this->expectException(ValidationException::class);
        app(ContractTermsConfirmation::class)->confirm($current, ['population' => ['vehicle_class' => 'bike']], $this->owner);
    }
}
