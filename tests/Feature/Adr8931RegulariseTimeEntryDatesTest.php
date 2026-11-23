<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** ADR-893.1 — reversible regularisation of punches recorded on the UTC day instead of the company's local day. */
class Adr8931RegulariseTimeEntryDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_apply_revert_and_refusal_inside_an_approved_period(): void
    {
        Storage::fake('local');
        Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $c = Company::create(['name' => 'R', 'slug' => 'r-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'market_key' => 'FR']);
        Model::unguard();
        $a = Employee::create(['company_id' => $c->id, 'first_name' => 'A', 'last_name' => 'X', 'status' => 'active', 'hire_date' => '2024-01-01']);
        $b = Employee::create(['company_id' => $c->id, 'first_name' => 'B', 'last_name' => 'X', 'status' => 'active', 'hire_date' => '2024-01-01']);
        // 22:39 UTC on 20 Oct = 00:39 in Paris on 21 Oct, stored on the UTC day
        $wrong = TimeEntry::create(['company_id' => $c->id, 'employee_id' => $a->id, 'date' => '2026-10-20', 'clock_in' => '2026-10-20 22:39:34', 'status' => 'working', 'source' => 'manual']);
        $ok = TimeEntry::create(['company_id' => $c->id, 'employee_id' => $a->id, 'date' => '2026-10-26', 'clock_in' => '2026-10-26 22:00:00', 'clock_out' => '2026-10-27 06:00:00', 'status' => 'completed', 'source' => 'manual']);
        $locked = TimeEntry::create(['company_id' => $c->id, 'employee_id' => $b->id, 'date' => '2026-10-20', 'clock_in' => '2026-10-20 22:10:00', 'status' => 'working', 'source' => 'manual']);
        TimesheetPeriod::create(['company_id' => $c->id, 'employee_id' => $b->id, 'period_start' => '2026-10-19', 'period_end' => '2026-10-25', 'status' => TimesheetPeriod::STATUS_APPROVED]);
        Model::reguard();

        // dry run : two candidates (the 26/10 one is already on its local day — winter time), nothing written
        $this->artisan('workforce:regularise-time-entry-dates', ['--company' => $c->id])->expectsOutputToContain('2 punch(es). Nothing written')->assertSuccessful();
        $this->assertSame('2026-10-20', $wrong->fresh()->date->toDateString());

        // a punch inside an approved period is refused
        $this->artisan('workforce:regularise-time-entry-dates', ['--company' => $c->id, '--apply' => true, '--ids' => (string) $locked->id])->assertFailed();
        $this->assertSame('2026-10-20', $locked->fresh()->date->toDateString());

        $this->artisan('workforce:regularise-time-entry-dates', ['--company' => $c->id, '--apply' => true, '--ids' => (string) $wrong->id])->assertSuccessful();
        $this->assertSame('2026-10-21', $wrong->fresh()->date->toDateString());
        $this->assertSame('2026-10-26', $ok->fresh()->date->toDateString());
        $this->assertSame('2026-10-20 22:39:34', $wrong->fresh()->clock_in->format('Y-m-d H:i:s')); // the instant never changes
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $c->id, 'action' => 'time_entry.date_regularised', 'target_id' => (string) $wrong->id]);

        $backup = collect(Storage::disk('local')->files('regularisations'))->first();
        $this->artisan('workforce:regularise-time-entry-dates', ['--company' => $c->id, '--revert' => $backup])->assertSuccessful();
        $this->assertSame('2026-10-20', $wrong->fresh()->date->toDateString());
    }
}
