<?php

namespace Tests\Feature;

use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use App\Modules\Workforce\Contract\Amendments\DatedContract;
use App\Core\Workforce\ShiftTime;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C2 (ADR-907) — contract regime, classification, establishment and the regulatory context at a date : one canonical
 * source per term, amendments dated, older contracts proposed (never imposed), five notions kept apart, nothing deduced
 * from the JobDomain, no legal rule invented.
 */
class C2ContractRegimeTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Establishment $paris;

    private Establishment $lyon;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function setUpCompany(): void
    {
        $this->presenceCompany();
        $this->paris = Establishment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Siège Paris', 'timezone' => 'Europe/Paris', 'is_primary' => true]);
        $this->lyon = Establishment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Entrepôt Réunion', 'timezone' => 'Indian/Reunion', 'is_primary' => false]);
        Carbon::setTestNow('2026-11-25 10:00:00');
    }

    private function hire(string $name, array $terms): array
    {
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'C2', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", $terms + ['contract_type' => 'cdi', 'start_date' => '2026-01-01'])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();

        return [$e, EmploymentContract::withoutGlobalScopes()->find($c['id'])];
    }

    private function amend(Employee $e, EmploymentContract $c, string $type, string $date, array $changes): array
    {
        $a = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c->id}/amendments", ['type' => $type, 'effective_date' => $date, 'changes' => $changes, 'reason' => 'C2', 'regularisation' => $date < '2026-11-25'])->assertCreated()->json('amendment');
        $a = $this->api()->postJson("/api/workforce/employees/{$e->id}/amendments/{$a['id']}/submit", ['expected_version' => $a['version']])->assertOk()->json('amendment');

        return $this->api()->postJson("/api/workforce/employees/{$e->id}/amendments/{$a['id']}/sign", ['expected_version' => $a['version']])->assertOk()->json('amendment');
    }

    private function context(Employee $e, string $date): array
    {
        return $this->api()->getJson("/api/workforce/employees/{$e->id}/regulatory-context?date={$date}")->assertOk()->json();
    }

    public function test_hiring_records_each_term_once_and_the_context_shows_origin_and_status(): void
    {
        $this->setUpCompany();
        [$e, $c] = $this->hire('Ana', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'establishment_id' => $this->paris->id,
            'professional_category' => 'Employé', 'classification_coefficient' => '150', 'classification' => 'Préparatrice de commandes']);
        $this->assertSame(['full_time', $this->paris->id, 'Employé', '150'], [$c->time_basis, $c->establishment_id, $c->professional_category, $c->classification_coefficient]);
        $this->assertNull($c->convention_collective_id, 'the company\'s convention is not copied onto the contract');

        $ctx = $this->context($e, '2026-06-01');
        $this->assertSame('confirmed', $ctx['regime']['time_basis_status']);
        $this->assertSame('contract', $ctx['regime']['origin']['kind']);
        $this->assertSame('confirmed', $ctx['establishment']['status']);
        $this->assertSame('unverified', $ctx['classification']['status'], 'no validated grid : free entry, never presented as verified');
        $this->assertFalse($ctx['trade']['regulatory_effect']);
        $this->assertFalse($ctx['access']['regulatory_effect']);
        $this->assertSame(['market' => 'indicative', 'convention' => 'none'], $ctx['coverage'], 'ADR-954 : national rules in review are indicative, never « compliant »');
        $this->assertNull($ctx['convention']['id'], 'no convention confirmed : none deduced from the JobDomain');
        $this->assertContains('convention_unconfirmed', $ctx['warnings']);
        $this->assertSame('market_law', $ctx['rules']['weekly_hours_reference']['source']);
    }

    public function test_part_time_and_packages_keep_only_the_terms_of_their_model(): void
    {
        $this->setUpCompany();
        [, $part] = $this->hire('Paul', ['work_model_key' => 'horaire', 'weekly_hours' => 24, 'time_basis' => 'part_time', 'forfait_days' => 218]);
        $this->assertSame(['part_time', null], [$part->time_basis, $part->forfait_days], 'a days cap means nothing on an hourly contract');
        [$cadre, $days] = $this->hire('Clara', ['work_model_key' => 'forfait_jours', 'forfait_days' => 218, 'time_basis' => 'full_time', 'compensation_type' => 'monthly']);
        $this->assertSame([218, null], [$days->forfait_days, $days->time_basis]);
        [, $hours] = $this->hire('Hugo', ['work_model_key' => 'forfait_heures', 'weekly_hours' => 38.5, 'forfait_days' => 200]);
        $this->assertSame(['38.50', null, null], [(string) $hours->weekly_hours, $hours->forfait_days, $hours->time_basis], 'an hours package keeps its volume in weekly_hours, once');
        $this->assertSame(218, $this->context($cadre, '2026-06-01')['regime']['forfait_days']);
        $this->api()->postJson("/api/workforce/employees/{$cadre->id}/contracts", ['contract_type' => 'cdd', 'work_model_key' => 'horaire', 'start_date' => '2027-01-01', 'establishment_id' => 999999])
            ->assertStatus(422);
    }

    public function test_amendments_change_regime_establishment_and_classification_at_their_date_and_keep_the_past(): void
    {
        $this->setUpCompany();
        [$e, $c] = $this->hire('Bob', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'establishment_id' => $this->paris->id, 'professional_category' => 'Ouvrier']);
        $this->amend($e, $c, 'working_time', '2026-10-01', ['weekly_hours' => 28, 'time_basis' => 'part_time']);
        $this->amend($e, $c, 'establishment', '2026-11-01', ['establishment_id' => $this->lyon->id]);
        $this->amend($e, $c, 'classification', '2026-11-15', ['professional_category' => 'Agent de maîtrise', 'classification_coefficient' => '200']);

        $before = $this->context($e, '2026-09-30');
        $this->assertSame([35.0, 'full_time', 'Siège Paris', 'Ouvrier'], [(float) $before['regime']['weekly_hours'], $before['regime']['time_basis'], $before['establishment']['name'], $before['classification']['category']]);
        $after = $this->context($e, '2026-11-20');
        $this->assertSame([28.0, 'part_time', 'Entrepôt Réunion', 'Agent de maîtrise', '200'], [(float) $after['regime']['weekly_hours'], $after['regime']['time_basis'], $after['establishment']['name'], $after['classification']['category'], $after['classification']['coefficient']]);
        $this->assertSame('amendment', $after['regime']['hours_origin']['kind']);
        $this->assertSame('2026-10-01', $after['regime']['hours_origin']['date']);

        // the original signed terms are frozen : a past date never reads an amended value
        $this->assertSame('Siège Paris', $this->context($e, '2026-06-01')['establishment']['name']);
        $this->assertSame($this->paris->id, ContractSituation::at($e, '2026-06-01')['values']['establishment_id']);
        // zone and dated engines follow the establishment and the hours at the date
        $this->assertSame('Indian/Reunion', ShiftTime::employeeZone($this->co->id, $e->id));
        $this->assertSame(35.0, (float) DatedContract::at($e, '2026-09-15')->weekly_hours);
        $this->assertSame(28.0, (float) DatedContract::at($e, '2026-10-15')->weekly_hours);
        $this->assertSame(['weekly_hours' => ['from' => 35.0, 'to' => 28.0], 'time_basis' => ['from' => 'full_time', 'to' => 'part_time']],
            DatedContract::regimeChanges($e, '2026-09-15', '2026-10-15'));
        // an invalid value is refused, never stored
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c->id}/amendments", ['type' => 'working_time', 'effective_date' => '2026-12-01', 'changes' => ['time_basis' => 'half']])->assertStatus(422);
    }

    public function test_an_older_contract_gets_proposals_hr_confirms_once_never_overwritten(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Legacy'); // created as before C2 : no base, no establishment
        $c = EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->first();
        $this->assertNull($c->time_basis);
        $ctx = $this->context($e, '2026-11-25');
        $this->assertSame(['full_time', 'deduced'], [$ctx['regime']['time_basis'], $ctx['regime']['time_basis_status']], 'ADR-954.2 : 35 h against the resolved reference DEDUCES the regime');
        $this->assertSame(['Siège Paris', 'proposed_primary'], [$ctx['establishment']['name'], $ctx['establishment']['status']]);
        $this->assertNotContains('regime_to_confirm', $ctx['warnings'], 'a deduced regime is not a task');

        $url = "/api/workforce/employees/{$e->id}/contracts/{$c->id}/confirm-terms";
        $this->api()->postJson($url, ['time_basis' => 'full_time', 'establishment_id' => $this->paris->id])->assertOk();
        $this->assertSame(['full_time', $this->paris->id], [$c->fresh()->time_basis, $c->fresh()->establishment_id]);
        $this->api()->postJson($url, ['establishment_id' => $this->lyon->id])->assertStatus(422); // already carried : an amendment changes it
        $this->assertSame($this->paris->id, $c->fresh()->establishment_id);
        $this->assertSame(1, DB::table('company_audit_logs')->where('action', 'workforce.contract_terms_confirmed')->count());
        $ctx = $this->context($e, '2026-11-25');
        $this->assertSame(['confirmed', 'confirmed'], [$ctx['regime']['time_basis_status'], $ctx['establishment']['status']]);
    }

    public function test_convention_origin_contract_only_when_different_and_two_establishments_share_one_company(): void
    {
        $this->setUpCompany();
        $cc1 = \App\Core\Workforce\ConventionCollective::query()->create(['idcc' => '9001', 'full_name' => 'CC test A', 'short_name' => 'CC A', 'market_key' => 'FR', 'is_active' => true]);
        $cc2 = \App\Core\Workforce\ConventionCollective::query()->create(['idcc' => '9002', 'full_name' => 'CC test B', 'short_name' => 'CC B', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc1->id, 'convention_confirmed_at' => now()])->save();
        [$a] = $this->hire('Alice', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'establishment_id' => $this->paris->id]);
        [$b] = $this->hire('Bruno', ['work_model_key' => 'horaire', 'weekly_hours' => 39, 'time_basis' => 'full_time', 'establishment_id' => $this->lyon->id, 'convention_collective_id' => $cc2->id, 'convention_exception_reason' => 'Activité réelle différente (C2.1 : motif exigé)']);

        $ca = $this->context($a, '2026-11-25');
        $cb = $this->context($b, '2026-11-25');
        $this->assertSame(['9001', 'company_confirmed'], [$ca['convention']['idcc'], $ca['convention']['origin']['kind']]);
        $this->assertSame(['9002', 'contract_exception'], [$cb['convention']['idcc'], $cb['convention']['origin']['kind']]);
        $this->assertSame(['Siège Paris', 'Entrepôt Réunion'], [$ca['establishment']['name'], $cb['establishment']['name']]);
        $this->assertSame(['Europe/Paris', 'Indian/Reunion'], [ShiftTime::employeeZone($this->co->id, $a->id), ShiftTime::employeeZone($this->co->id, $b->id)]);
        $this->assertSame('logistique', $ca['trade']['key'], 'one JobDomain for the whole company');
        $this->assertSame(0, $ca['convention']['rules']['validated']);
    }

    /** ADR-954.4 — one establishment : the person belongs to it (deduced, not a task) ; two : still a question */
    public function test_a_single_establishment_is_deduced_not_asked(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Seul');
        $ctx = $this->context($e, '2026-11-25');
        $this->assertSame('proposed_primary', $ctx['establishment']['status'], 'two establishments : a question');
        $this->lyon->forceFill(['archived_at' => now()])->save();
        $ctx = $this->context($e, '2026-11-25');
        $this->assertSame(['Siège Paris', 'deduced_single'], [$ctx['establishment']['name'], $ctx['establishment']['status']]);
        $this->assertNotContains('establishment_to_confirm', $ctx['warnings']);
    }

    /** ADR-954.6 — no establishment : one answer « yes, the head office » creates it for the whole team ; never twice */
    public function test_the_head_office_answer_creates_the_first_establishment_once(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Siege');
        foreach ([$this->paris, $this->lyon] as $x) {
            $x->forceFill(['archived_at' => now(), 'is_primary' => false])->save();
        }
        $this->assertSame('none', $this->context($e, '2026-11-25')['establishment']['status']);
        $this->co->forceFill(['siret' => '12345678900011', 'address_street' => '1 rue du Test', 'address_postal_code' => '75001', 'address_city' => 'Paris'])->save();

        $made = $this->api()->postJson('/api/workforce/establishments/from-head-office')->assertCreated()->json('establishment');
        $this->assertSame([$this->co->name, '12345678900011', '1 rue du Test 75001 Paris', true], [$made['name'], $made['legal_identifier'], $made['address'], (bool) $made['is_primary']]);
        $this->assertSame('deduced_single', $this->context($e, '2026-11-25')['establishment']['status'], 'the whole team belongs to it, nothing to confirm per person');
        $this->api()->postJson('/api/workforce/establishments/from-head-office')->assertStatus(422);
    }
}
