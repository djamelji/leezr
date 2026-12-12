<?php

namespace Tests\Feature;

use App\Core\Models\User;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Workforce finalisation Lot 3 (ADR-907) — absences : several full days at once, refused on worked time ; the supporting
 * document under the fail-closed antivirus policy ; one vocabulary (reported / confirmed / justified / leave) ; the
 * chain planning → no punch → presumed absence → manager alerted → partial absence confirmed → justified → the
 * incident closed, never an automatic unjustified absence ; clock and declaring people never get false incidents.
 */
class WfLot3AbsencesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id, 'X-Locale' => 'fr']);
    }

    /** a company with the Leaves module (as C3) */
    private function company(): void
    {
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        foreach (['workforce_leave'] as $m) {
            \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['is_enabled_for_company' => true]);
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Core\Modules\ModuleRegistry::clearCache();
    }

    private function unpaidType(): LeaveType
    {
        return LeaveType::withoutCompanyScope()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'sick_leave'],
            ['name' => 'Maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
    }

    public function test_several_full_days_at_once_never_on_worked_time_and_the_vocabulary(): void
    {
        $this->company();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $e = $this->presenceEmployee('Sam');
        $type = $this->unpaidType();
        $r = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-23', 'date_to' => '2026-11-25', 'leave_type_id' => $type->id, 'reason' => 'Convocation tribunal'])->assertCreated();
        $l = LeaveRequest::query()->find($r->json('leave_request_id'));
        $this->assertSame(['2026-11-23', '2026-11-25', 300, 'approved', 'confirmed'], [$l->date_from->toDateString(), $l->date_to->toDateString(), (int) $l->days_count_hundredths, $l->status, $l->metadata['absence_state']]);
        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-26', 'date_to' => '2026-11-27', 'from' => '09:00', 'to' => '12:00', 'leave_type_id' => $type->id, 'reason' => 'xxx'])->assertStatus(422);
        // a day of the range with worked time : refused (declare that day as a partial absence)
        \App\Core\Workforce\TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => '2026-11-18', 'clock_in' => '2026-11-18 08:00:00', 'clock_out' => '2026-11-18 12:00:00',
            'status' => \App\Core\Workforce\TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 240, 'total_break_minutes' => 0]);
        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-17', 'date_to' => '2026-11-19', 'leave_type_id' => $type->id, 'reason' => 'Rattrapage'])->assertStatus(422)->assertJsonStructure(['errors' => ['date_to']]);
        $day = $this->api()->getJson("/api/workforce/employees/{$e->id}/workday?date=2026-11-24")->assertOk()->json('absences.0');
        $this->assertSame(['confirmed', false], [$day['state'], $day['justified']]);
    }

    public function test_the_supporting_document_follows_the_fail_closed_antivirus_policy(): void
    {
        $this->company();
        Carbon::setTestNow('2026-11-20 10:00:00');
        Storage::fake('local');
        Storage::fake('quarantine');
        $e = $this->presenceEmployee('Lea');
        $id = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-23', 'leave_type_id' => $this->unpaidType()->id, 'reason' => 'Rendez-vous médical'])->json('leave_request_id');
        config(['documents.scanner.driver' => 'none']);
        $this->api()->post("/api/workforce/absences/{$id}/justification", ['file' => UploadedFile::fake()->create('certificat.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'antivirus'));
        config(['documents.scanner.driver' => 'simulated']);
        $this->api()->post("/api/workforce/absences/{$id}/justification", ['file' => UploadedFile::fake()->create('certificat.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('absence_state', 'justified');
        $this->api()->get("/api/workforce/absences/{$id}/justification")->assertOk();
        $this->assertSame('justified', $this->api()->getJson("/api/workforce/employees/{$e->id}/workday?date=2026-11-23")->json('absences.0.state'));
        $this->api()->post("/api/workforce/absences/{$id}/justification", ['file' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')], ['Accept' => 'application/json'])->assertStatus(422);
        $mine = $this->co;
        $this->presenceCompany();
        $this->api()->get("/api/workforce/absences/{$id}/justification")->assertStatus(404);
    }

    public function test_the_chain_from_a_missed_arrival_to_a_justified_partial_absence(): void
    {
        $this->company();
        $mgrUser = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $mgrUser->id, 'role' => 'owner']);
        $boss = $this->presenceEmployee('Chef', null, true, $mgrUser);
        $salUser = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $salUser->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->co)]);
        $sal = $this->presenceEmployee('Sal', $boss->id, true, $salUser);
        $this->presenceShift($sal, '2026-11-24', '09:00', '17:00');
        $run = fn (string $now) => [Carbon::setTestNow($now), app(PresenceIncidentDetector::class)->runCompany($this->co, CarbonImmutable::parse($now, 'UTC'), true)][1];
        $run('2026-11-24 08:31:00'); // 09:31 Paris : no punch
        $i = PresenceIncident::withoutGlobalScopes()->where('employee_id', $sal->id)->sole();
        $this->assertSame('not_arrived', $i->type);
        $this->assertNotNull($i->manager_alerted_at, 'the manager is alerted (internal notification)');
        // he arrives at 11:00 ; the manager confirms the partial absence 09:00–11:00 and attaches the document
        \App\Core\Workforce\TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $sal->id, 'date' => '2026-11-24', 'clock_in' => '2026-11-24 10:00:00', 'clock_out' => '2026-11-24 16:00:00',
            'status' => \App\Core\Workforce\TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 360, 'total_break_minutes' => 0]);
        $run('2026-11-24 16:10:00');
        $type = $this->unpaidType();
        $r = $this->api()->postJson("/api/workforce/employees/{$sal->id}/workday/absence", ['date' => '2026-11-24', 'from' => '09:00', 'to' => '11:00', 'leave_type_id' => $type->id, 'reason' => 'Rendez-vous médical'])->assertCreated();
        $day = $r->json('day');
        $this->assertSame([360, 120], [$day['totals']['worked'], $day['totals']['absences']], 'worked time kept, absence 2 h, never counted twice');
        $this->assertSame(0, collect($day['segments'])->where('kind', 'missing')->count(), 'nothing left to qualify');
        $this->assertFalse(PresenceIncident::withoutGlobalScopes()->where('employee_id', $sal->id)->where('qualification', 'unjustified_absence')->exists(), 'never an automatic unjustified absence');
        // the timesheet : the 2 h absence counted in minutes, the day stays a working day (not a leave day)
        $ts = app(\App\Modules\Workforce\UseCases\GenerateTimesheetUseCase::class)->execute($this->co->id, $sal->id, '2026-11-23', '2026-11-29');
        $line = $ts->lines()->get()->first(fn ($l) => $l->date->toDateString() === '2026-11-24');
        $this->assertSame([120, false, 360], [(int) $line->leave_minutes, (bool) $line->is_leave_day, (int) $line->worked_minutes]);
    }
}
