<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\Legacy\LegacyCompanyDataExportBuilder;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;
use ZipArchive;

/**
 * P1a (Data Extract Engine) — the datasets moved from the builder to the modules (manifest key `dataExtract`) : the archive
 * must be IDENTICAL, entry by entry and byte by byte (manifest included), to the one of the historical builder frozen in
 * tests/Support/Legacy, on a company exercising every dataset, failures and the document budget ; isolation between two
 * companies ; the registry contract (prefixed keys, owning module, no duplicate, explicit columns).
 */
class DataExtractEngineTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        // P1c-1 (ADR-966.19) : a payslip inherits the lock of its domain — the identity with the historical archive is checked
        // with the owner's decision opening it (the default, closed, is checked by test_payslips_are_withheld_until_the_owner_opens_them)
        config(['data_extract.exposure' => array_merge(config('data_extract.exposure'), ['core.documents:payslip_imports' => ['decision' => 'test : the owner opened payslips']])]);

        $this->company = Company::create(['name' => 'Archive Identique', 'slug' => 'archive-identique', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'siret' => '12345678900011',
            'address_street' => '1 rue du Port', 'address_city' => 'Marseille', 'address_postal_code' => '13001', 'address_country_code' => 'FR']);
        $this->activateCompanyModules($this->company);
        $role = $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create(['first_name' => 'Olga', 'last_name' => 'Owner']);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $suspended = User::factory()->create(['first_name' => '=Formule', 'last_name' => 'Suspendue']);
        $this->company->memberships()->create(['user_id' => $suspended->id, 'role' => 'user', 'company_role_id' => $role->id, 'suspended_at' => now()]);

        $c = $this->company->id;
        $e = Employee::create(['company_id' => $c, 'first_name' => 'Émile', 'last_name' => 'Données', 'employee_number' => 'E-1', 'status' => 'active', 'hire_date' => '2024-06-01', 'phone' => '+33 6 12 34 56 78']);
        $f = Employee::create(['company_id' => $c, 'first_name' => 'Zoé', 'last_name' => 'Ancienne', 'employee_number' => 'E-2', 'status' => 'terminated', 'hire_date' => '2023-01-01', 'termination_date' => '2025-12-31']);
        DB::table('workforce_employment_contracts')->insert([
            ['company_id' => $c, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2024-06-01', 'end_date' => null, 'weekly_hours' => 35, 'status' => 'active', 'is_current' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $c, 'employee_id' => $f->id, 'contract_type' => 'cdd', 'work_model_key' => 'horaire', 'start_date' => '2023-01-01', 'end_date' => '2025-12-31', 'weekly_hours' => 24.5, 'status' => 'terminated', 'is_current' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);
        // two years of time (one file per dataset and year)
        foreach (['2025-11-03', '2026-03-10'] as $day) {
            TimeEntry::create(['company_id' => $c, 'employee_id' => $e->id, 'date' => $day, 'clock_in' => "$day 08:00:00", 'clock_out' => "$day 12:30:00", 'status' => 'completed', 'total_worked_minutes' => 255, 'total_break_minutes' => 15]);
        }
        DB::table('shipments')->insert([
            ['company_id' => $c, 'created_by_user_id' => $this->owner->id, 'assigned_to_user_id' => $this->owner->id, 'assigned_employee_id' => null, 'reference' => 'SHP-1', 'status' => 'delivered', 'origin_address' => 'Dépôt', 'destination_address' => 'Client ; Nord', 'scheduled_at' => '2026-03-02 07:00:00', 'notes' => '@SUM(1)', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $c, 'created_by_user_id' => $this->owner->id, 'assigned_to_user_id' => null, 'assigned_employee_id' => $e->id, 'reference' => 'SHP-2', 'status' => 'planned', 'origin_address' => 'Dépôt', 'destination_address' => 'Client "Sud"', 'scheduled_at' => null, 'notes' => null, 'created_at' => now()->subDay(), 'updated_at' => now()],
        ]);
        DB::table('invoices')->insert(['company_id' => $c, 'number' => 'INV-2026-001', 'amount' => 3480, 'subtotal' => 2900, 'tax_amount' => 580, 'amount_due' => 3480, 'currency' => 'EUR', 'status' => 'paid',
            'issued_at' => '2026-03-01', 'due_at' => '2026-03-01', 'paid_at' => '2026-03-01', 'period_start' => '2026-03-01', 'period_end' => '2026-04-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('subscriptions')->insert(['company_id' => $c, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'plan_price_cents' => 2900, 'plan_price_source' => 'catalog', 'is_current' => 1,
            'current_period_start' => '2026-03-01', 'current_period_end' => '2026-04-01', 'created_at' => now(), 'updated_at' => now()]);
        \App\Core\Audit\CompanyAuditLog::create(['company_id' => $c, 'actor_id' => $this->owner->id, 'actor_type' => 'user', 'action' => 'member.invited', 'target_type' => 'user', 'target_id' => (string) $suspended->id,
            'severity' => 'info', 'ip_address' => '203.0.113.7', 'user_agent' => 'Secret-Agent/1.0', 'created_at' => now()]);
        // documents : included, a dotted file name, a missing file, a superseded payslip (never exported)
        // P1b-4 bis : real tenant paths (ownership provable) and the real SHA-256 of each content
        $content = ['e1-2026-02.pdf' => '%PDF-1.4 fictive payslip', 'e1-2026-01.pdf' => '%PDF-1.4 old payslip', 'absent.pdf' => 'never written'];
        Storage::disk('local')->put("payslip-imports/$c/1/e1-2026-02.pdf", $content['e1-2026-02.pdf']);
        Storage::disk('local')->put("payslip-imports/$c/1/e1-2026-01.pdf", $content['e1-2026-01.pdf']);
        foreach ([['e1-2026-02.pdf', 'bulletin..février.pdf', null], ['e1-2026-01.pdf', 'ancien.pdf', now()], ['absent.pdf', 'absent.pdf', null]] as $i => [$file, $name, $superseded]) {
            DB::table('published_payslips')->insert(['company_id' => $c, 'document_subject_type' => 'employee', 'document_subject_id' => $e->id, 'period' => '2026-0'.($i + 1),
                'file_path' => "payslip-imports/$c/1/$file", 'file_name' => $name, 'file_sha256' => hash('sha256', $content[$file]), 'file_size_bytes' => 24, 'source' => 'import', 'version_no' => 1, 'superseded_at' => $superseded, 'created_at' => now()]);
        }

        // another company's data : must never appear
        $other = Company::create(['name' => 'Voisine', 'slug' => 'voisine', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $x = Employee::create(['company_id' => $other->id, 'first_name' => 'Secret', 'last_name' => 'Voisin', 'employee_number' => 'X-9', 'status' => 'active', 'hire_date' => '2025-01-01']);
        DB::table('shipments')->insert(['company_id' => $other->id, 'created_by_user_id' => $this->owner->id, 'reference' => 'SHP-VOISIN', 'status' => 'delivered', 'origin_address' => 'A', 'destination_address' => 'B', 'created_at' => now(), 'updated_at' => now()]);
        TimeEntry::create(['company_id' => $other->id, 'employee_id' => $x->id, 'date' => '2026-03-10', 'clock_in' => '2026-03-10 08:00:00', 'clock_out' => '2026-03-10 09:00:00', 'status' => 'completed', 'total_worked_minutes' => 60, 'total_break_minutes' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> entries of the archive, in archive order */
    private function archive(object $builder): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id]);
        $result = $builder->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        return $out;
    }

    /** P1b datasets : appended AFTER the historical files, under their own paths — never replacing or altering one. */
    private const P1B_PATHS = ['documents/payslip_imports/', 'settings/integrations/', 'settings/modules/', 'settings/workflows.csv', 'support/', 'workforce/organisation/convention_', 'workforce/organisation/act_types.csv', 'workforce/hr/', 'workforce/referral/', 'workforce/contracts/amendments.csv', 'workforce/planning/', 'workforce/time/details/', 'documents/details/', 'signature/', 'workforce/leave/', 'workforce/organisation/', 'organisation/', 'fields/', 'settings/', 'members/', 'billing/invoice_lines.csv', 'billing/credit_notes.csv', 'billing/payments.csv', 'billing/refunds.csv', 'billing/wallet.csv', 'billing/addons.csv', 'billing/payment_methods.csv',
        'LISEZMOI.txt', 'SHA256SUMS']; // P1c-3 (ADR-966.27) : the readable documentation and the checksums of the contract v2

    /**
     * The historical archive is preserved : every historical entry byte for byte, in the same order ; new P1b files only appended
     * under their own paths ; the manifest identical except the files and exclusions lists, which only GROW (historical prefix kept).
     */
    private function assertIdentical(string $why): array
    {
        $legacy = $this->archive(new LegacyCompanyDataExportBuilder($this->company));
        $engine = $this->archive(new CompanyDataExportBuilder($this->company));
        $added = array_values(array_filter(array_keys($engine), fn ($n) => collect(self::P1B_PATHS)->contains(fn ($p) => str_starts_with($n, $p))));
        $this->assertSame(array_keys($legacy), array_values(array_diff(array_keys($engine), $added)), "$why : the historical entries, same order");
        foreach ($legacy as $name => $bytes) {
            if ($name === 'workforce/employees.csv') {
                // P1c-3 (ADR-966.27) — the ONE intended change : hire / termination dates normalised to YYYY-MM-DD (their declared
                // type). On MySQL a DATE column already reads so (bytes identical) ; SQLite returned what was inserted.
                $bytes = preg_replace('/"(\d{4}-\d{2}-\d{2}) 00:00:00"/', '$1', $bytes);
            }
            if ($name !== 'manifest.json') {
                $this->assertSame($bytes, $engine[$name], "$why : $name byte for byte");
            }
        }
        $old = json_decode($legacy['manifest.json'], true);
        $now = json_decode($engine['manifest.json'], true);
        // P1c-3 (ADR-966.27) : the contract v2 ADDS sections and raises format_version ; every v1 key stays identical
        $this->assertSame([1, 2], [$old['format_version'], $now['format_version']]);
        unset($old['format_version'], $now['format_version']);
        foreach (['contract', 'software_version', 'extraction', 'scope', 'conventions', 'datasets', 'integrity'] as $v2) {
            $this->assertArrayHasKey($v2, $now, "$why : manifest v2 section $v2");
            unset($now[$v2]);
        }
        foreach (['files', 'exclusions'] as $grows) {
            $this->assertSame($old[$grows], array_slice($now[$grows], 0, count($old[$grows])), "$why : manifest $grows keeps the historical prefix");
            unset($old[$grows], $now[$grows]);
        }
        $this->assertSame($old, $now, "$why : rest of the manifest identical");

        return $engine;
    }

    public function test_the_archive_is_identical_to_the_historical_builder(): void
    {
        $files = $this->assertIdentical('full company');
        // the comparison is meaningful : every dataset is really there
        foreach (['company.json', 'members.csv', 'workforce/employees.csv', 'workforce/contracts.csv', 'workforce/time/entries_2025.csv', 'workforce/time/entries_2026.csv',
            'workforce/time/breaks_2026.csv', 'logistics/shipments.csv', 'billing/invoices.csv', 'billing/subscriptions.csv', 'audit/company_audit_log.csv', 'documents/index.csv'] as $f) {
            $this->assertArrayHasKey($f, $files);
        }
        $this->assertNotNull(collect(array_keys($files))->first(fn ($n) => str_starts_with($n, 'documents/payslips/') && str_contains($n, 'bulletin..f')), 'a dotted file name is kept');
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertSame('partial', $manifest['outcome'], 'the missing file makes it partial, as before');
        $this->assertSame([['part' => 'documents', 'reason' => 'missing_file', 'count' => 1]], $manifest['missing']);
        $this->assertStringContainsString("'=Formule", $files['members.csv'], 'CSV formula guard kept');
    }

    public function test_identical_on_failures_and_beyond_the_document_budget(): void
    {
        config(['company_lifecycle.export.max_document_bytes' => 10]);
        Schema::drop('shipments');
        $files = $this->assertIdentical('a dataset failing + documents over budget');
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertSame([['part' => 'shipments', 'reason' => 'generation_failed']], $manifest['errors']);
        $this->assertContains('over_size_budget', array_column($manifest['missing'], 'reason'));
    }

    public function test_identical_for_an_empty_company_and_after_a_module_was_deactivated(): void
    {
        $owner = $this->company;
        $this->company = Company::create(['name' => 'Vide', 'slug' => 'vide', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']); // the requester is a member (ADR-966.8)
        $files = $this->assertIdentical('empty company');
        $this->assertSame('complete', json_decode($files['manifest.json'], true)['outcome']);

        // the shipments module is switched off : its history stays in the archive (never filtered by the module state)
        $this->company = $owner;
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $owner->id)->where('module_key', 'logistics_shipments')->delete();
        DB::table('company_modules')->where('company_id', $owner->id)->where('module_key', 'logistics_shipments')->update(['is_enabled_for_company' => false]);
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($owner->fresh(), 'logistics_shipments'));
        $files = $this->assertIdentical('module deactivated');
        $this->assertStringContainsString('SHP-1', $files['logistics/shipments.csv']);
        $this->assertNotContains('logistics_shipments', json_decode($files['company.json'], true)['active_modules']);
    }

    public function test_isolation_between_two_companies_with_similar_data(): void
    {
        // a twin company : same employee number, same names, same shipment reference — only its own marker differs
        $twin = Company::create(['name' => 'Jumelle', 'slug' => 'jumelle', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Employee::create(['company_id' => $twin->id, 'first_name' => 'Émile', 'last_name' => 'Données', 'employee_number' => 'E-1', 'email' => 'jumelle@twin.test', 'status' => 'active', 'hire_date' => '2024-06-01']);
        DB::table('shipments')->insert(['company_id' => $twin->id, 'created_by_user_id' => $this->owner->id, 'reference' => 'SHP-1', 'status' => 'delivered', 'origin_address' => 'Dépôt jumeau', 'destination_address' => 'Client', 'created_at' => now(), 'updated_at' => now()]);
        $files = $this->assertIdentical('with a twin company');
        $this->assertSame(3, substr_count($files['workforce/employees.csv'], "\n"), 'header + our 2 employees, never the twin');
        $this->assertSame(3, substr_count($files['logistics/shipments.csv'], "\n"), 'header + our 2 shipments');
        $all = \Tests\Support\ArchiveText::of($files);
        $this->assertStringNotContainsString('jumelle@twin.test', $all);
        $this->assertStringNotContainsString('Dépôt jumeau', $all);
    }

    public function test_never_another_companys_data_nor_a_secret(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive(new CompanyDataExportBuilder($this->company)));
        foreach (['Secret', 'Voisin', 'SHP-VOISIN', 'X-9', '$2y$', 'remember_token', '203.0.113.7', 'Secret-Agent'] as $leak) {
            $this->assertStringNotContainsString($leak, $all, "never in the archive : $leak");
        }
    }

    public function test_registry_contract(): void
    {
        $datasets = DataExtractRegistry::datasets();
        $this->assertSame(['core.settings:company', 'core.members:members', 'workforce:employees', 'workforce:contracts', 'workforce:time', 'logistics_shipments:shipments',
            'core.billing:billing', 'core.audit:audit', 'core.documents:documents'], array_slice(array_map(fn ($d) => $d->key, $datasets), 0, 9), 'historical archive order, P1b datasets after');
        foreach ($datasets as $d) {
            $this->assertArrayHasKey($d->module(), ModuleRegistry::definitions(), "{$d->key} belongs to a declared module");
            $this->assertNotEmpty($d->columns, "{$d->key} : explicit columns, never SELECT *");
            $this->assertNotEmpty($d->tables, "{$d->key} : covered tables declared");
            $this->assertNotEmpty($d->paths);
        }
        // a key must carry its module ; a yearly partition needs a time column
        $this->expectException(\InvalidArgumentException::class);
        new DatasetDefinition(key: 'no-module', order: 1, format: 'csv', paths: ['x.csv'], columns: ['a'], sensitivity: 'standard', tables: ['x'], produce: fn () => null);
    }

    public function test_a_provider_cannot_declare_another_modules_dataset(): void
    {
        $this->app->bind('FakeExtract', fn () => new class implements DataExtractProvider
        {
            public function datasets(): array
            {
                return [new DatasetDefinition(key: 'workforce:stolen', order: 1, format: 'csv', paths: ['x.csv'], columns: ['a'], sensitivity: 'standard', tables: ['x'], produce: fn () => null)];
            }
        });
        $defs = ModuleRegistry::definitions();
        $audit = $defs['core.audit'];
        $ref = new \ReflectionClass($audit);
        $args = [];
        foreach ($ref->getConstructor()->getParameters() as $p) {
            $args[$p->getName()] = $p->getName() === 'dataExtract' ? ['FakeExtract'] : $audit->{$p->getName()};
        }
        $prop = (new \ReflectionClass(ModuleRegistry::class))->getProperty('cache');
        $prop->setValue(null, ['core.audit' => new \App\Core\Modules\ModuleManifest(...$args)] + $defs);
        try {
            $this->expectException(\LogicException::class);
            DataExtractRegistry::datasets();
        } finally {
            ModuleRegistry::clearCache();
        }
    }

    /**
     * P1c-1 (ADR-966.19) — closed by default (option A) : the payslips inherit the lock of their domain. They are absent from
     * the files, from documents/index.csv and from the metadata ; the manifest counts them as a declared exclusion (by
     * reason, never by domain or person), which never makes the archive « partial ».
     */
    public function test_payslips_are_withheld_until_the_owner_opens_them(): void
    {
        $exposure = config('data_extract.exposure');
        unset($exposure['core.documents:payslip_imports']);
        config(['data_extract.exposure' => $exposure]);
        $files = $this->archive(new CompanyDataExportBuilder($this->company));
        $this->assertSame([], array_values(array_filter(array_keys($files), fn ($n) => str_starts_with($n, 'documents/payslips/'))));
        $this->assertStringNotContainsString('payslip;', $files['documents/index.csv']);
        $this->assertStringNotContainsString('bulletin', $files['documents/index.csv'].($files['documents/details/metadata.csv'] ?? ''));
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertContains(['what' => 'document files and their metadata', 'reason' => \App\Modules\Core\Documents\Extract\DocumentsExtract::WITHHELD_GENERIC], $manifest['exclusions']);
        $this->assertSame('complete', $manifest['outcome'], 'a decided withholding is not a delivery failure');
    }

    /**
     * P1c-3 (ADR-966.27) — columns whose type is not declared yet, per dataset : this baseline only SHRINKS. A dataset not
     * listed here (every new provider) declares the type of every column, or the invariant fails.
     */
    private const UNDECLARED_BASELINE = [
        'workforce:contracts' => 7, 'workforce:time' => 40, 'logistics_shipments:shipments' => 8, 'core.billing:billing' => 17, 'workforce_leave:leave_types' => 29,
        'workforce_leave:leave_ledger' => 17, 'workforce_leave:leave_balances' => 8, 'workforce_leave:leave_regularisations' => 9, 'workforce_leave:leave_requests' => 22,
        'core.billing:billing_details' => 36, 'core.roles:roles' => 14, 'core.jobdomain:jobdomain' => 4, 'workforce:organisation' => 33, 'core.settings:fields_policies' => 50,
        'core.documents:document_details' => 105, 'workforce_planning:planning' => 64, 'workforce:time_details' => 117, 'workforce_referral:referrals' => 33,
        'workforce_contract:amendments' => 19, 'core.workflows:integrations_ai' => 39, 'core.modules:decisions' => 12, 'core.support:tickets' => 15, 'core.workflows:rules' => 12,
        'workforce:conventions_acts' => 25, 'workforce_payroll:payroll' => 96, 'workforce_payroll:dsn' => 28, 'core.documents:payslip_imports' => 35,
        'workforce_contract:compensation' => 22, 'workforce:acts' => 26, 'workforce:exit_pay' => 27, 'workforce_discipline:discipline' => 94, 'workforce_incidents:incidents' => 30,
        'workforce_leave:absence_files' => 26, 'workforce_payroll:tax_profiles' => 10, 'workforce:time_positions' => 13,
    ];

    /** @param  list<\App\Core\DataExtract\DatasetDefinition>  $datasets  @return list<string> */
    private static function undeclaredViolations(array $datasets): array
    {
        $out = [];
        foreach ($datasets as $d) {
            $n = $d->format === 'csv' ? count(array_filter($d->columnDescriptors(), fn ($c) => $c['type'] === 'undeclared')) : 0;
            if ($n > (self::UNDECLARED_BASELINE[$d->key] ?? 0)) {
                $out[] = "{$d->key} : $n undeclared column(s), baseline ".(self::UNDECLARED_BASELINE[$d->key] ?? 0);
            }
        }

        return $out;
    }

    /** @return list<array<string, string>> rows of a CSV entry keyed by the stable column keys of its dataset */
    private static function csvRows(string $content, array $keys): array
    {
        $lines = array_values(array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $content)), fn ($l) => $l !== ''));
        array_shift($lines); // the translated header
        $rows = [];
        foreach ($lines as $line) {
            $cells = str_getcsv($line, ';', '"', '');
            $names = array_merge($keys, array_map(fn ($i) => "#$i", range(count($keys), max(count($keys), count($cells)) - 1 + 1)));
            $rows[] = array_combine(array_slice($names, 0, count($cells)), $cells);
        }

        return $rows;
    }

    /** P1c-3 — the contract v2 : every described dataset, file, row count and column matches the archive really written */
    public function test_contract_v2_describes_exactly_what_the_archive_holds(): void
    {
        $files = $this->archive(new CompanyDataExportBuilder($this->company));
        $m = json_decode($files['manifest.json'], true);
        $this->assertSame(['leezr.extract', 2], [$m['contract']['name'], $m['contract']['version']]);
        $this->assertSame(2, $m['format_version']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $m['extraction']['id']);
        $this->assertLessThanOrEqual($m['extraction']['generation']['finished_at'], $m['extraction']['generation']['started_at']);
        $this->assertStringContainsString('NOT a transactional snapshot', $m['extraction']['consistency'], 'never claimed atomic');
        $registry = collect(\App\Core\DataExtract\DataExtractRegistry::datasets())->keyBy('key');
        foreach ($m['datasets'] as $d) {
            $this->assertTrue($registry->has($d['key']), "{$d['key']} is a registered dataset");
            foreach (array_column($d['files'], 'path') as $path) {
                $this->assertArrayHasKey($path, $files, "{$d['key']} : $path is in the archive");
                if (str_ends_with($path, '.csv') && isset($d['columns'])) {
                    $keys = array_column($d['columns'], 'key');
                    $header = str_getcsv(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $files[$path]))[0], ';', '"', '');
                    $this->assertLessThanOrEqual(count($keys), count($header), "$path : its columns are described");
                }
            }
            foreach ($d['files'] as $f) {
                if (str_ends_with($f['path'], '.csv')) {
                    $this->assertSame($f['rows'], count(self::csvRows($files[$f['path']], ['x'])), "{$f['path']} : declared rows = rows written");
                }
            }
            $this->assertSame($d['rows'], array_sum(array_column($d['files'], 'rows')), "{$d['key']} : rows = sum of its files");
        }
        $this->assertArrayHasKey('LISEZMOI.txt', $files);
        $this->assertStringContainsString('sha256sum -c SHA256SUMS', $files['LISEZMOI.txt']);
        $this->assertStringNotContainsString('/Users/', $files['manifest.json'].$files['LISEZMOI.txt'], 'never a physical path');
        $this->assertStringNotContainsString('company-exports/', $files['manifest.json'], 'never the storage path');
    }

    /** P1c-3 — every cell of a typed column satisfies its declared type (a declaration never lies) */
    public function test_declared_column_types_hold_cell_by_cell(): void
    {
        $files = $this->archive(new CompanyDataExportBuilder($this->company));
        $m = json_decode($files['manifest.json'], true);
        $registry = collect(\App\Core\DataExtract\DataExtractRegistry::datasets())->keyBy('key');
        $checked = 0;
        foreach ($m['datasets'] as $d) {
            $types = $registry[$d['key']]->columnTypes;
            if ($types === []) {
                continue;
            }
            foreach (array_column($d['files'], 'path') as $path) {
                foreach (self::csvRows($files[$path], array_column($d['columns'], 'key')) as $i => $row) {
                    foreach ($types as $col => $spec) {
                        if (array_key_exists($col, $row)) {
                            $this->assertTrue(\App\Core\DataExtract\ColumnType::accepts($spec, $row[$col]), "$path line $i : $col « {$row[$col]} » is not $spec");
                            $checked++;
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(10, $checked, 'the check is meaningful');
        $this->assertFalse(\App\Core\DataExtract\ColumnType::accepts('date', '01/02/2026'));
        $this->assertFalse(\App\Core\DataExtract\ColumnType::accepts('decimal_comma', '9.90'));
        $this->assertFalse(\App\Core\DataExtract\ColumnType::accepts('enum:a|b', 'c'));
        $this->assertFalse(\App\Core\DataExtract\ColumnType::accepts('integer', ''), 'not nullable');
        $this->assertTrue(\App\Core\DataExtract\ColumnType::accepts('integer?', ''));
    }

    /** P1c-3 — fingerprints recomputed independently ; an altered file is detected ; SHA256SUMS covers all but itself */
    public function test_integrity_is_verifiable_independently_and_detects_an_alteration(): void
    {
        $files = $this->archive(new CompanyDataExportBuilder($this->company));
        $sums = [];
        foreach (array_filter(explode("\n", $files['SHA256SUMS'])) as $line) {
            [$hash, $path] = explode('  ', $line, 2);
            $sums[$path] = $hash;
        }
        $this->assertSame(array_values(array_diff(array_keys($files), ['SHA256SUMS'])), array_keys($sums), 'every entry but SHA256SUMS, in archive order');
        foreach ($sums as $path => $hash) {
            $this->assertSame(hash('sha256', $files[$path]), $hash, "$path fingerprint");
        }
        $m = json_decode($files['manifest.json'], true);
        foreach ($m['integrity']['files'] as $f) {
            $this->assertSame([hash('sha256', $files[$f['path']]), strlen($files[$f['path']])], [$f['sha256'], $f['bytes']], "{$f['path']} in the manifest");
        }
        $this->assertStringContainsString('not prove who produced', $m['integrity']['not_a_signature']);
        $altered = $files['workforce/employees.csv'].'x';
        $this->assertNotSame($sums['workforce/employees.csv'], hash('sha256', $altered), 'an altered file no longer matches');
        $this->assertNotEmpty(array_filter(array_keys($sums), fn ($p) => str_starts_with($p, 'documents/payslips/')), 'stored documents are fingerprinted too');
    }

    /** P1c-3 — a withheld dataset is never described ; the manifest respects the exposure policy */
    public function test_a_withheld_dataset_is_never_described(): void
    {
        config(['data_extract.exposure' => []]);
        $m = json_decode($this->archive(new CompanyDataExportBuilder($this->company))['manifest.json'], true);
        $described = array_column($m['datasets'], 'key');
        foreach (['core.documents:payslip_imports', 'core.documents:protected_personal_files', 'workforce_payroll:tax_profiles'] as $locked) {
            $this->assertNotContains($locked, $described, "$locked locked : never described");
        }
    }

    /** P1c-3 — the ratchet : undeclared column types only shrink ; a new provider declares every type */
    public function test_undeclared_column_types_only_shrink_and_a_new_provider_declares_them_all(): void
    {
        $this->assertSame([], self::undeclaredViolations(\App\Core\DataExtract\DataExtractRegistry::datasets()));
        $incomplete = new \App\Core\DataExtract\DatasetDefinition(key: 'acme:things', order: 999, format: 'csv', paths: ['acme/things.csv'], columns: ['ref', 'label'],
            sensitivity: 'standard', tables: [], produce: fn () => null, columnTypes: ['ref' => 'identifier']);
        $this->assertSame(['acme:things : 1 undeclared column(s), baseline 0'], self::undeclaredViolations([$incomplete]));
        $this->expectException(\InvalidArgumentException::class);
        new \App\Core\DataExtract\DatasetDefinition(key: 'acme:bad', order: 999, format: 'csv', paths: ['a.csv'], columns: ['ref'], sensitivity: 'standard', tables: [],
            produce: fn () => null, columnTypes: ['ref' => 'money']); // an unknown type fails at declaration
    }
}
