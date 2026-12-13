<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\DsnDeclaration;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\ReadModels\DsnDeclarationReadModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * ADR-978 — the declared DSN (NIR, names, pay and tax of every employee) never leaves in an API response nor in the
 * console ; a list carries what a list needs ; a validation message never carries the NIR's value. Fictive data only.
 */
class Adr978DsnMinimisationTest extends TestCase
{
    use RefreshDatabase;

    private const NIR = '185057800608491';        // fictive, valid key

    private const BAD_NIR = '185057800608400';    // fictive, wrong key

    private const NET = 395123;

    private Company $company;

    private DsnDeclaration $declaration;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'default_modules' => ['workforce', 'workforce_payroll']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlatformModule::create(['key' => 'workforce', 'name' => 'Workforce', 'is_enabled_globally' => true]);
        PlatformModule::create(['key' => 'workforce_payroll', 'name' => 'Payroll', 'is_enabled_globally' => true]);
        CompanyPermissionCatalog::sync();
        $this->company = Company::create(['name' => 'DSN 978', 'slug' => 'dsn-978', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        foreach (['workforce', 'workforce_payroll'] as $m) {
            CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Core\Modules\ModuleRegistry::clearCache();
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
            'currency' => 'EUR', 'status' => PayrollRun::STATUS_EXPORTED, 'employee_count' => 1, 'total_gross_cents' => 520000, 'total_worked_minutes' => 9000]);
        $this->declaration = DsnDeclaration::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'payroll_run_id' => $run->id, 'declaration_type' => 'monthly', 'period_month' => '2026-01', 'status' => 'draft',
            'payload_hash' => str_repeat('b', 64), 'generated_at' => now(),
            'payload_snapshot' => ['employees' => [['employee_id' => 7, 'identity' => ['nir' => self::NIR, 'last_name' => 'Fictivenom', 'first_name' => 'Fictiveprenom'],
                'payment' => ['net_payable_cents' => self::NET, 'tax_rate_bps' => 412]]]],
            // a row stored BEFORE ADR-978 : the NIR check copied the NIR into its message
            'validation_errors' => [
                ['severity' => 'error', 'category' => 'nir', 'rubrique' => 'S21.G00.30.001', 'field' => 'employee.nir', 'employee_id' => 7,
                    'message' => "Employee Fictivenom Fictiveprenom: NIR '".self::BAD_NIR."' fails modulo-97 check"],
                ['severity' => 'warning', 'category' => 'contract', 'rubrique' => 'S21.G00.40.001', 'field' => 'contract.start_date', 'employee_id' => 7,
                    'message' => 'Employee Fictivenom Fictiveprenom: contract start date missing'],
            ],
        ]);
        Model::reguard();
    }

    public function test_no_dsn_response_carries_the_declared_content_whatever_the_permissions(): void
    {
        foreach ([
            'payroll_export only' => [['workforce.payroll_export'], 200],
            'payroll_export + compensation_read' => [['workforce.payroll_export', 'workforce.compensation_read'], 200],
            'compensation_read only' => [['workforce.compensation_read'], 403],
        ] as $case => [$perms, $status]) {
            $u = $this->userWith($perms);
            foreach (['/workforce/dsn', "/workforce/dsn/{$this->declaration->id}", "/workforce/dsn/{$this->declaration->id}/validation"] as $path) {
                $r = $this->actingAs($u)->getJson('/api'.$path, ['X-Company-Id' => $this->company->id])->assertStatus($status);
                $body = (string) $r->getContent();
                foreach ([self::NIR, self::BAD_NIR, 'payload_snapshot', (string) self::NET, 'Fictiveprenom'.'"'] as $secret) {
                    $this->assertStringNotContainsString($secret, $body, "$case $path : $secret");
                }
            }
        }
    }

    public function test_the_list_carries_what_the_list_screen_reads_and_nothing_of_one_declaration(): void
    {
        $u = $this->userWith(['workforce.payroll_export', 'workforce.compensation_read']);
        $row = $this->actingAs($u)->getJson('/api/workforce/dsn', ['X-Company-Id' => $this->company->id])->assertOk()->json('data.0');
        foreach (['id', 'period_month', 'status', 'gateway_status', 'submitted_at'] as $read) { // _PayrollDeclarations.vue
            $this->assertArrayHasKey($read, $row);
        }
        foreach (['payload_snapshot', 'validation_errors', 'file_path', 'technical_receipt_path', 'business_report_path', 'gateway_metadata', 'gateway_error_message'] as $never) {
            $this->assertArrayNotHasKey($never, $row);
        }
        $this->assertSame(DsnDeclarationReadModel::LIST_COLUMNS, array_values(array_intersect(DsnDeclarationReadModel::LIST_COLUMNS, array_keys($row))));
    }

    public function test_a_validation_message_keeps_what_it_says_without_the_nir_value(): void
    {
        $u = $this->userWith(['workforce.payroll_export']);
        $entries = $this->actingAs($u)->getJson("/api/workforce/dsn/{$this->declaration->id}/validation", ['X-Company-Id' => $this->company->id])->assertOk()->json('entries');
        $this->assertSame('Employee Fictivenom Fictiveprenom: NIR fails modulo-97 check', $entries[0]['message']);
        $this->assertSame(['S21.G00.30.001', 'employee.nir', 7], [$entries[0]['rubrique'], $entries[0]['field'], $entries[0]['employee_id']]);
        $this->assertSame('Employee Fictivenom Fictiveprenom: contract start date missing', $entries[1]['message'], 'another message is left as it is');
        // the stored row is not modified (no retroactive change)
        $this->assertStringContainsString(self::BAD_NIR, json_encode(DsnDeclaration::withoutGlobalScopes()->find($this->declaration->id)->validation_errors));
        // and the validator no longer writes it
        $this->assertNotSame('', $this->validatorNirMessage());
        $this->assertStringNotContainsString('nir}', $this->validatorNirMessage(), 'no NIR value interpolated in a validator message');
    }

    public function test_the_model_never_serializes_the_declared_content_and_the_code_still_reads_it(): void
    {
        $d = DsnDeclaration::withoutGlobalScopes()->find($this->declaration->id);
        $this->assertArrayNotHasKey('payload_snapshot', $d->toArray());
        $this->assertStringNotContainsString(self::NIR, $d->toJson());
        // through a collection too (no model embeds a declaration through a relation : checked, ADR-978)
        $this->assertStringNotContainsString(self::NIR, DsnDeclaration::withoutGlobalScopes()->get()->toJson());
        $this->assertStringNotContainsString(self::BAD_NIR, DsnDeclaration::withoutGlobalScopes()->get()->toJson(), 'validation messages leave without the value');
        $this->assertSame(self::NIR, $d->payload_snapshot['employees'][0]['identity']['nir'], 'the pre-submission check still reads it');
    }

    public function test_the_console_inspection_masks_the_identity(): void
    {
        Artisan::call('dsn:inspect', ['declaration_id' => $this->declaration->id, '--payload' => true]);
        $out = Artisan::output();
        $this->assertStringContainsString('Payload Snapshot', $out);
        $this->assertStringContainsString((string) self::NET, $out, 'the rest of the declaration is still shown for diagnosis');
        foreach ([self::NIR, 'Fictivenom', 'Fictiveprenom'] as $secret) {
            $this->assertStringNotContainsString($secret, preg_replace('/Validation.*?(?=Payload Snapshot)/s', '', $out), $secret);
        }
        $this->assertStringContainsString('[masked — see employee 7]', $out);
    }

    // ── helpers ────────────────────────────────────────────────────

    private function validatorNirMessage(): string
    {
        $src = file_get_contents(base_path('app/Core/Workforce/Dsn/DsnValidator.php'));
        preg_match_all('/\'message\' => "([^"]*NIR[^"]*)"/', $src, $m);

        return implode("\n", $m[1]);
    }

    private function userWith(array $permKeys): User
    {
        $user = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permKeys)->pluck('id')->toArray());
        Membership::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $user;
    }
}
