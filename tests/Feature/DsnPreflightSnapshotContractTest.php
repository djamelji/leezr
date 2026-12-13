<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Dsn\DsnPreflightChecker;
use App\Core\Workforce\DsnDeclaration;
use App\Core\Workforce\PayrollRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-976 — the DSN preflight reads the snapshot as DsnEmployeeBlock::toArray() writes it (snake_case) :
 * names in its messages, and its CTP mapping check (step 8) actually runs. Fictive data only ; no submission.
 */
class DsnPreflightSnapshotContractTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private const NIR_OK = '185057800608491'; // fictive, valid modulo-97 key

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Model::unguard();
        \App\Core\Markets\Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000,
            'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->company = Company::withoutGlobalScopes()->create(['name' => 'DSN Fictive', 'slug' => 'dsn-fictive-976', 'jobdomain_key' => 'tech', 'market_key' => 'FR', 'siret' => '73282932000074']);
        Model::reguard();
        $this->user = User::factory()->create();
    }

    private function employee(string $last, string $first, ?string $nir, array $lines): array
    {
        return ['employee_id' => 1, 'payroll_line_id' => 1, 'identity' => ['nir' => $nir, 'last_name' => $last, 'first_name' => $first],
            'contract' => [], 'payment' => [], 'remuneration_lines' => [], 'csg_crds_lines' => [], 'contribution_lines' => $lines];
    }

    private function check(array $employees, array $extra = []): \App\Core\Workforce\Dsn\PreflightResult
    {
        $snapshot = ['period_start' => '2026-01-01', 'company' => ['siret' => '73282932000074'], 'employees' => $employees] + $extra;
        Storage::disk('local')->put($path = 'workforce/dsn/'.uniqid().'.dsn', 'DSN');
        Model::unguard();
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
            'status' => PayrollRun::STATUS_VALIDATED, 'currency' => 'EUR', 'employee_count' => 1, 'total_worked_minutes' => 0, 'total_gross_cents' => 0,
            'total_overtime_minutes' => 0, 'total_leave_days_hundredths' => 0, 'idempotency_key' => 'pf976:'.uniqid()]);
        $d = DsnDeclaration::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'payroll_run_id' => $run->id, 'declaration_type' => 'monthly',
            'period_month' => '2026-01', 'status' => DsnDeclaration::STATUS_EXPORTED, 'generated_by' => $this->user->id, 'generated_at' => now(),
            'file_path' => $path, 'payload_hash' => hash('sha256', 'DSN'), 'payload_snapshot' => $snapshot]);
        Model::reguard();

        return (new DsnPreflightChecker)->check($d);
    }

    public function test_the_identity_is_named_in_the_messages(): void
    {
        $r = $this->check([$this->employee('Fictif', 'Alain', null, []), $this->employee('Exemple', 'Bea', '123', [])]);
        $this->assertContains('Employee Fictif Alain: NIR missing.', $r->blockingErrors);
        $this->assertContains("Employee Exemple Bea: NIR '123' fails modulo-97 check.", $r->blockingErrors);
    }

    public function test_a_mapped_contribution_passes_and_the_check_really_runs(): void
    {
        $ok = $this->check([$this->employee('Fictif', 'Alain', self::NIR_OK, [['code' => 'urssaf_maladie', 'base_cents' => 1, 'employee_cents' => 0, 'employer_cents' => 1]])]);
        $this->assertSame([], $ok->blockingErrors);
        $ko = $this->check([$this->employee('Fictif', 'Alain', self::NIR_OK, [['code' => 'urssaf_maladie'], ['code' => 'cotisation_inconnue_976'], ['code' => 'autre_inconnue_976']])]);
        $this->assertSame(["Contribution code 'cotisation_inconnue_976' has no CTP mapping.", "Contribution code 'autre_inconnue_976' has no CTP mapping."], $ko->blockingErrors);
    }

    public function test_every_employee_and_every_line_is_checked(): void
    {
        $r = $this->check([
            $this->employee('Un', 'A', self::NIR_OK, [['code' => 'urssaf_maladie']]),
            $this->employee('Deux', 'B', self::NIR_OK, [['code' => 'urssaf_maladie'], ['code' => 'inconnue_b']]),
        ]);
        $this->assertSame(["Contribution code 'inconnue_b' has no CTP mapping."], $r->blockingErrors);
    }

    public function test_a_line_without_a_code_blocks(): void
    {
        $r = $this->check([$this->employee('Fictif', 'Alain', self::NIR_OK, [['base_cents' => 100], 'not-a-line'])]);
        $this->assertSame(['Contribution line without a code.', 'Contribution line without a code.'], $r->blockingErrors);
    }

    public function test_a_missing_or_incomplete_payload_never_crashes(): void
    {
        $r = $this->check([['identity' => null, 'contribution_lines' => 'x'], []]);
        $this->assertContains('Employee #1: NIR missing.', $r->blockingErrors);
        $this->assertContains('Employee #2: NIR missing.', $r->blockingErrors);
        $this->assertFalse($r->isReady);
    }

    public function test_the_old_camel_case_keys_are_not_the_contract(): void
    {
        // the keys the checker used to read : never written by the DSN generator, so never trusted as names or lines
        $block = ['identity' => ['nir' => self::NIR_OK, 'lastName' => 'Ancien', 'firstName' => 'Format'], 'contributionLines' => [['code' => 'inconnue_camel']]];
        $r = $this->check([$block]);
        $this->assertSame([], $r->blockingErrors, 'no snake_case lines : nothing to map ; the camelCase list is not read');
        $snake = $this->check([$this->employee('Fictif', 'Alain', self::NIR_OK, [['code' => 'inconnue_snake']])]);
        $this->assertSame(["Contribution code 'inconnue_snake' has no CTP mapping."], $snake->blockingErrors, 'with the old keys this error was never raised');
    }
}
