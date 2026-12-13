<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineFactRegistry;
use App\Modules\Workforce\Discipline\DisciplineSanctionCatalogValidator;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-962.81 (D5a) — the disciplinary groundwork : the sanction catalogue checked entry by entry, the company scale
 * confirmed from the VALIDATED catalogue only, cases opened from admissible facts (eligible, not contested, date of
 * knowledge confirmed, not time-barred) with an ATOMIC reservation, the simplified path only for a measure that admits
 * it, the interview path (dated convocation, interview held), exits that release or dismiss the facts, never about
 * oneself, the module and tenant boundaries. Nothing pronounced, nothing on pay, time or contract.
 */
class Adr96281DisciplineCasesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private User $mgr;

    private User $salU;

    private User $hr;

    private Employee $sal;

    private Employee $hrEmp;

    private const CATALOG = ['sanctions' => [
        ['code' => 'written_warning', 'kind' => 'sanction', 'name' => 'Avertissement', 'gravity' => 1, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
        ['code' => 'blame', 'kind' => 'sanction', 'name' => 'Blâme', 'gravity' => 2, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
        ['code' => 'suspension', 'kind' => 'sanction', 'name' => 'Mise à pied disciplinaire', 'gravity' => 3, 'interview' => 'required', 'notification_modes' => ['registered_mail']],
        ['code' => 'precautionary_suspension', 'kind' => 'conservatory', 'name' => 'Mise à pied conservatoire', 'gravity' => 0, 'interview' => 'not_applicable', 'notification_modes' => ['registered_mail']],
    ]];

    private function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id, 'Accept' => 'application/json']);
    }

    private function role(string $key, array $perms, bool $admin = false): CompanyRole
    {
        $r = CompanyRole::create(['company_id' => $this->co->id, 'key' => $key, 'name' => $key, 'is_administrative' => $admin]);
        $r->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

        return $r;
    }

    private function scene(): void
    {
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline']]);
        foreach (['workforce_incidents', 'workforce_discipline'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->mgr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->mgr->id, 'role' => 'user', 'company_role_id' => $this->role('chef', ['workforce.view', 'workforce_incidents.declare'])->id]);
        $boss = $this->presenceEmployee('Chef', null, true, $this->mgr);
        $this->salU = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->salU->id, 'role' => 'user', 'company_role_id' => $this->role('staff', [])->id]);
        $this->sal = $this->presenceEmployee('Sal', $boss->id, true, $this->salU);
        $this->hr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hr->id, 'role' => 'user', 'company_role_id' => $this->role('rh', ['workforce.view', 'workforce_incidents.declare',
            'workforce_incidents.review', 'workforce_incidents.view', 'workforce_discipline.facts_review', 'workforce_discipline.view', 'workforce_discipline.open', 'workforce_discipline.settings'], true)->id]);
        $this->hrEmp = $this->presenceEmployee('RH', null, true, $this->hr);
    }

    private function validatedCatalog(): void
    {
        MarketRuleSet::create(['market_key' => 'FR', 'domain' => 'workforce', 'source' => 'law', 'rule_key' => 'discipline_sanctions', 'value' => self::CATALOG,
            'effective_from' => '2026-01-01', 'review_status' => 'validated', 'reviewed_value' => self::CATALOG]);
    }

    private function scale(array $enabled = ['written_warning', 'blame']): void
    {
        $this->api($this->hr)->putJson('/api/workforce/discipline/settings', ['four_eyes' => false, 'scale' => collect(self::CATALOG['sanctions'])
            ->map(fn ($e) => ['code' => $e['code'], 'label' => $e['code'] === 'blame' ? 'Blâme écrit' : null, 'enabled' => in_array($e['code'], $enabled, true)])->all()])->assertOk();
    }

    /** an established professional incident → an eligible fact, its date of knowledge confirmed by the examination */
    private function workFact(Employee $e, string $title = 'Chariot sans ceinture', ?User $as = null): DisciplineFact
    {
        $as ??= $this->hr;
        $id = $this->api($as)->post('/api/workforce/work-incidents', ['employee_id' => $e->id, 'category' => 'safety', 'occurred_on' => '2026-11-20',
            'known_on' => '2026-11-21', 'title' => $title, 'description' => 'Vu par le chef de quai.', 'employee_summary' => 'Conduite sans ceinture.'])->assertCreated()->json('incident.id');
        $this->api($as)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();

        return DisciplineFact::where('source_type', 'work_incident')->where('source_id', $id)->sole();
    }

    private function open(array $factIds, string $path = 'simplified', ?string $planned = 'written_warning', ?User $as = null, ?int $employeeId = null)
    {
        return $this->api($as ?? $this->hr)->postJson('/api/workforce/discipline-cases', ['employee_id' => $employeeId ?? $this->sal->id, 'fact_ids' => $factIds,
            'path' => $path, 'planned_sanction' => $planned, 'summary' => 'Deux manquements à la sécurité en novembre.']);
    }

    public function test_the_catalogue_is_checked_entry_by_entry(): void
    {
        $v = new DisciplineSanctionCatalogValidator;
        $v->validate(self::CATALOG);
        foreach ([
            ['code' => 'Bad Code'] + self::CATALOG['sanctions'][0],
            ['kind' => 'other'] + self::CATALOG['sanctions'][0],
            ['interview' => 'optional'] + self::CATALOG['sanctions'][3], // a conservatory measure never has an interview of its own
            ['notification_modes' => ['email']] + self::CATALOG['sanctions'][0],
        ] as $bad) {
            try {
                $v->validate(['sanctions' => [$bad]]);
                $this->fail('accepted an invalid entry');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $v->validate(['sanctions' => [self::CATALOG['sanctions'][0], self::CATALOG['sanctions'][0]]]); // duplicate code
    }

    public function test_the_scale_is_confirmed_from_the_validated_catalogue_only(): void
    {
        $this->scene();
        $this->api($this->mgr)->getJson('/api/workforce/discipline/settings')->assertForbidden();
        $this->assertNull($this->api($this->hr)->getJson('/api/workforce/discipline/settings')->assertOk()->json('catalog'), 'not validated : said');
        $this->api($this->hr)->putJson('/api/workforce/discipline/settings', ['four_eyes' => false, 'scale' => [['code' => 'written_warning', 'enabled' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors('scale');

        $this->validatedCatalog();
        $r = $this->api($this->hr)->getJson('/api/workforce/discipline/settings')->assertOk();
        $this->assertSame([true, true, false, false], collect($r->json('catalog.sanctions'))->pluck('supported')->all(), 'only warning and blame are carried by the engine');
        $this->assertNull($r->json('confirmed'));
        $this->api($this->hr)->putJson('/api/workforce/discipline/settings', ['four_eyes' => false, 'scale' => [['code' => 'invented', 'enabled' => true]]])->assertStatus(422);
        $this->api($this->hr)->putJson('/api/workforce/discipline/settings', ['four_eyes' => false, 'scale' => [['code' => 'blame', 'enabled' => false]]])->assertStatus(422);
        $this->scale();
        $r = $this->api($this->hr)->getJson('/api/workforce/discipline/settings')->assertOk();
        $this->assertNotNull($r->json('confirmed.at'));
        $this->assertSame('Blâme écrit', collect($r->json('catalog.sanctions'))->firstWhere('code', 'blame')['label']);
        $this->assertFalse($r->json('four_eyes'));
    }

    public function test_opening_reserves_admissible_facts_atomically(): void
    {
        $this->scene();
        $this->validatedCatalog();
        $this->scale(['written_warning', 'blame', 'suspension']);
        $a = $this->workFact($this->sal);
        $b = $this->workFact($this->sal, 'Badge prêté');
        $this->assertNotNull($a->known_on_confirmed_at, 'the examination confirmed the date of knowledge');

        // path rules
        $this->open([$a->id], 'simplified', null)->assertStatus(422)->assertJsonValidationErrors('planned_sanction');
        $this->open([$a->id], 'simplified', 'suspension')->assertStatus(422)->assertJsonValidationErrors('path'); // interview required
        $this->open([$a->id], 'simplified', 'precautionary_suspension')->assertStatus(422)->assertJsonValidationErrors('planned_sanction'); // not in the scale
        // perimeters : a manager without the right, oneself
        $this->open([$a->id], as: $this->mgr)->assertForbidden();
        $own = $this->workFact($this->hrEmp, 'Retard réunion', $this->owner); // never about oneself : declared by the owner
        $this->assertSame(403, $this->open([$own->id], as: $this->hr, employeeId: $this->hrEmp->id)->status());

        // a contested fact must be examined first
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$b->id}/contest", ['reason' => 'Je ne l\'ai pas prêté.'])->assertOk();
        $this->open([$a->id, $b->id])->assertStatus(422)->assertJsonValidationErrors('fact_ids');
        $this->assertSame(0, DisciplineCase::count());

        $caseId = $this->open([$a->id])->assertCreated()->json('case.id');
        $this->assertSame(['reserved', $caseId], [$a->fresh()->state, (int) $a->fresh()->procedure_id]);
        $this->open([$a->id])->assertStatus(422); // already held by a case : never two
        $listed = collect($this->api($this->hr)->getJson("/api/workforce/work-incidents?employee_id={$this->sal->id}")->json('facts'))->keyBy('id');
        $this->assertSame(['not_eligible', 'contested'], [$listed[$a->id]['opening_refusal'], $listed[$b->id]['opening_refusal']]);

        // the reservation is atomic : one fact already taken → nothing reserved
        $c = $this->workFact($this->sal, 'Casque absent');
        try {
            DB::transaction(fn () => app(DisciplineFactRegistry::class)->reserve([$c->id, $a->id], 999, $this->hr->id));
            $this->fail('a taken fact was shared');
        } catch (\DomainException) {
            $this->assertSame(['eligible', null], [$c->fresh()->state, $c->fresh()->procedure_id]);
        }
    }

    public function test_a_detection_date_is_confirmed_before_founding_a_case(): void
    {
        $this->scene();
        $this->validatedCatalog();
        $this->scale();
        $this->presenceShift($this->sal, '2026-11-23', '09:00', '17:00');
        Carbon::setTestNow('2026-11-23 17:00:00');
        app(PresenceIncidentDetector::class)->runCompany($this->co, CarbonImmutable::parse('2026-11-23 17:00:00', 'UTC'), true, '2026-11-23');
        $id = PresenceIncident::withoutGlobalScopes()->where('employee_id', $this->sal->id)->value('id');
        $this->api($this->owner)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'unjustified_absence', 'reason' => 'Aucune nouvelle'])->assertOk();
        Carbon::setTestNow();
        $fact = DisciplineFact::sole();
        $this->assertSame('known_on_unconfirmed', $this->api($this->hr)->getJson("/api/workforce/work-incidents?employee_id={$this->sal->id}")->json('facts.0.opening_refusal'));
        $this->open([$fact->id])->assertStatus(422)->assertJsonValidationErrors('fact_ids');
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/confirm-known-on")->assertOk()->assertJsonPath('fact.known_on_confirmed', true);
        $this->open([$fact->id])->assertCreated();
    }

    public function test_interview_path_and_exits(): void
    {
        $this->scene();
        $this->validatedCatalog();
        $this->scale(['written_warning', 'blame', 'suspension']);
        $a = $this->workFact($this->sal);
        $b = $this->workFact($this->sal, 'Badge prêté');

        // a draft abandoned before any engagement : the facts are released
        $draft = $this->open([$b->id])->json('case.id');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$draft}/abandon", ['reason' => ''])->assertStatus(422);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$draft}/abandon", ['reason' => 'Faits trop anciens pour être retenus.'])->assertOk();
        $this->assertSame(['eligible', null], [$b->fresh()->state, $b->fresh()->procedure_id]);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$draft}/convoke", ['sent_on' => '2026-12-01', 'mode' => 'registered_mail', 'interview_on' => '2026-12-09'])->assertStatus(409); // closed

        $id = $this->open([$a->id], 'interview', 'suspension')->assertCreated()->json('case.id');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/interview", ['held_on' => '2026-12-05', 'report' => 'x'])->assertStatus(409); // no convocation
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-01'])->assertStatus(422);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-01', 'mode' => 'registered_mail', 'interview_on' => '2026-12-09'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/abandon", ['reason' => 'Changement d\'avis'])->assertStatus(409); // engaged
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/interview", ['held_on' => '2026-12-09', 'report' => 'Le salarié reconnaît les faits.', 'expected_version' => 0])->assertStatus(409); // stale
        $v = $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case.lock_version');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/interview", ['held_on' => '2026-12-09', 'report' => 'Le salarié reconnaît les faits.', 'expected_version' => $v])->assertOk();
        $r = $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/close", ['reason' => 'Explications admises, rappel oral.'])->assertOk();
        $this->assertSame(['closed_without_sanction', 'dismissed', null], [$r->json('case.status'), $a->fresh()->state, $a->fresh()->procedure_id]);
        $this->assertSame(['opened', 'convoked', 'interview_held', 'closed_without_sanction'], collect($r->json('case.events'))->pluck('event')->all());
        $this->assertCount(1, $r->json('case.facts'), 'the case keeps the facts it held');

        // never a pronouncement, nothing on the contract
        $this->assertSame(0, DisciplineFact::where('state', 'sanctioned')->count());
        $this->assertSame('active', $this->sal->fresh()->status);
    }

    public function test_module_and_tenant_boundaries(): void
    {
        $this->scene();
        $this->validatedCatalog();
        $this->scale();
        $a = $this->workFact($this->sal);
        $id = $this->open([$a->id])->json('case.id');
        $this->assertSame([$id], collect($this->api($this->hr)->getJson('/api/workforce/discipline-cases')->assertOk()->json('cases'))->pluck('id')->all());
        $this->api($this->mgr)->getJson("/api/workforce/discipline-cases/{$id}")->assertForbidden();

        // another company : nothing
        $other = \App\Core\Models\Company::create(['name' => 'Autre', 'slug' => 'adr96281-other', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        DisciplineCase::whereKey($id)->update(['company_id' => $other->id]);
        $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->assertNotFound();
        DisciplineCase::whereKey($id)->update(['company_id' => $this->co->id]);

        // Discipline off : its cases stay readable (P3, D-P3-1 : archived history), nothing else — settings included
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->co->id)->where('module_key', 'workforce_discipline')->delete();
        $this->api($this->hr)->getJson('/api/workforce/discipline-cases')->assertOk()->assertHeader('X-Leezr-Module-State', 'archived');
        $this->api($this->hr)->getJson('/api/workforce/discipline/settings')->assertForbidden();
    }
}
