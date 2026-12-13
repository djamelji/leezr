<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyRole;
use App\Core\Audit\CompanyAuditLog;
use App\Core\Billing\Subscription;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Platform\RBAC\PlatformPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\DownloadsCompanyExports;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-7 (ADR-966.8) — the lock on confidential and sensitive datasets : closed by default, opened dataset by dataset by
 * the owner's exposure policy only (never from a request), combined with membership and the business permission,
 * re-checked during the build (a revocation wins) and at download.
 */
class DataExtractExposurePolicyTest extends TestCase
{
    use ActivatesCompanyModules, DownloadsCompanyExports, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        PlatformPermissionCatalog::sync();
        Storage::fake('local');
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));

        $this->company = Company::create(['name' => 'Fin De Contrat', 'slug' => 'fin-de-contrat', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'siret' => '12345678900011']);
        $this->activateCompanyModules($this->company);
        $adminRole = $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create(['password' => bcrypt('password'), 'first_name' => 'Olga', 'last_name' => 'Owner']);
        $this->admin = User::factory()->create(['password' => bcrypt('password')]);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->company->memberships()->create(['user_id' => $this->admin->id, 'role' => 'user', 'company_role_id' => $adminRole->id]);
        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'plan_price_cents' => 2900, 'plan_price_source' => 'catalog', 'is_current' => 1,
            'current_period_start' => '2026-03-01', 'current_period_end' => '2026-04-01']);

        $e = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Émile', 'last_name' => 'Données', 'employee_number' => 'E-1', 'status' => 'active', 'hire_date' => '2025-06-01']);
        TimeEntry::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'date' => '2026-03-10', 'clock_in' => '2026-03-10 08:00:00', 'clock_out' => '2026-03-10 12:00:00', 'status' => 'completed', 'total_worked_minutes' => 240, 'total_break_minutes' => 0]);
        DB::table('shipments')->insert(['company_id' => $this->company->id, 'created_by_user_id' => $this->owner->id, 'reference' => 'SHP-1', 'status' => 'delivered', 'origin_address' => 'Dépôt', 'destination_address' => 'Client', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('invoices')->insert(['company_id' => $this->company->id, 'number' => 'INV-2026-001', 'amount' => 3480, 'subtotal' => 2900, 'tax_amount' => 580, 'amount_due' => 3480, 'currency' => 'EUR', 'status' => 'open', 'issued_at' => '2026-03-01', 'created_at' => now(), 'updated_at' => now()]);
        $payslip = "payslip-imports/{$this->company->id}/1/e1-2026-02.pdf"; // P1b-4 bis : a real tenant path, ownership provable
        Storage::disk('local')->put($payslip, '%PDF-1.4 fictive payslip');
        DB::table('published_payslips')->insert(['company_id' => $this->company->id, 'document_subject_type' => 'employee', 'document_subject_id' => $e->id, 'period' => '2026-02',
            'file_path' => $payslip, 'file_name' => 'bulletin-fevrier.pdf', 'file_sha256' => hash('sha256', '%PDF-1.4 fictive payslip'), 'file_size_bytes' => 24, 'source' => 'import', 'version_no' => 1, 'created_at' => now()]);

        // another company's data : must never appear
        $other = Company::create(['name' => 'Voisine', 'slug' => 'voisine', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Employee::create(['company_id' => $other->id, 'first_name' => 'Secret', 'last_name' => 'Voisin', 'employee_number' => 'X-9', 'status' => 'active', 'hire_date' => '2025-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $u)
    {
        $this->leaveBrowser();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'web')->withHeaders(['X-Company-Id' => $this->company->id, 'X-Locale' => 'fr']);
    }

    private function readyExport(array $extra = []): CompanyDataExport
    {
        $id = $this->as($this->owner)->postJson('/api/company/data-exports', ['password' => 'password'] + $extra)->assertStatus(202)->json('export.id');

        return CompanyDataExport::findOrFail($id)->fresh();
    }

    private function zipEntries(CompanyDataExport $export): array
    {
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($export->path));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        \Tests\Support\ExtractContract::assertConforms($out); // P1c-3 bis : the contract v2 on every archive built

        return $out;
    }

    private function locked(?string $permission = 'documents.manage', string $sensitivity = 'sensitive'): DatasetDefinition
    {
        return new DatasetDefinition(key: 'core.documents:fictive_sensitive', scope: 'company', order: 999, format: 'csv', paths: ['x.csv'], columns: ['a'], sensitivity: $sensitivity,
            tables: [], produce: fn () => null, permission: $permission);
    }

    public function test_closed_by_default_and_a_request_cannot_open_it(): void
    {
        config(['data_extract.exposure' => []]);
        $export = $this->readyExport(['exposure' => ['core.documents:documents' => ['decision' => 'forged']], 'datasets' => ['core.documents:documents']]);
        $this->assertSame(CompanyDataExport::READY, $export->status, 'a withholding decided by policy is a declared exclusion, not a delivery failure');
        $files = $this->zipEntries($export);
        $this->assertEmpty(array_filter(array_keys($files), fn ($n) => str_starts_with($n, 'documents/payslips/')));
        $this->assertStringNotContainsString('fictive payslip', \Tests\Support\ArchiveText::of($files), 'the locked content is in no other dataset');
        $manifest = json_decode($files['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'dataset_locked_by_policy', 'core.documents:documents', 'confidential', 'locked_by_policy');
        $this->assertSame([], $manifest['missing']);
        $this->assertArrayNotHasKey('exposed_datasets', $manifest);
    }

    public function test_opened_dataset_by_dataset_and_recorded_for_the_download_check(): void
    {
        $export = $this->readyExport();
        $files = $this->zipEntries($export);
        // P1c-1 (ADR-966.19) : the documents dataset is open, but a payslip inherits the lock of its own domain (payslip imports)
        $this->assertEmpty(array_filter(array_keys($files), fn ($n) => str_starts_with($n, 'documents/payslips/')), 'the payslip keeps its domain\'s lock');
        $this->assertArrayNotHasKey('exposed_datasets', json_decode($files['manifest.json'], true), 'the archive\'s manifest is unchanged');
        $this->assertContains('core.documents:documents', $export->manifest['guarded_datasets'], 'kept with the export for the download check');
        $this->assertSame(\App\Modules\Core\DataExport\CompanyDataExportBuilder::DOCUMENT_PROVENANCE, $export->manifest['document_provenance']);

        // the owner opens payslips : delivered, and their domain is re-checked at download like any guarded dataset
        config(['data_extract.exposure' => array_merge(config('data_extract.exposure'), ['core.documents:payslip_imports' => ['decision' => 'test : the owner opened payslips']]),
            'company_lifecycle.export.cooldown_minutes' => 0]);
        $opened = $this->readyExport();
        $this->assertNotEmpty(array_filter(array_keys($this->zipEntries($opened)), fn ($n) => str_starts_with($n, 'documents/payslips/')));
        $this->assertContains('core.documents:payslip_imports', $opened->manifest['guarded_datasets']);
    }

    public function test_refusal_combines_policy_membership_and_permission(): void
    {
        $c = $this->company;
        $this->assertNull(ExposurePolicy::refusal($this->locked(null, 'personal'), $c, null), 'an ordinary dataset without permission : unchanged (historical content)');
        $this->assertSame('permission_denied', ExposurePolicy::refusal($this->locked('documents.manage', 'personal'), $c, null), 'an ordinary dataset requiring a permission is guarded too (ADR-966.10)');
        $this->assertNull(ExposurePolicy::refusal($this->locked('documents.manage', 'standard'), $c, $this->owner), 'no exposure decision needed for an ordinary dataset');
        $this->assertSame('locked_by_policy', ExposurePolicy::refusal($this->locked(), $c, $this->owner), 'not opened : locked even for the owner');
        config(['data_extract.exposure' => ['core.documents:fictive_sensitive' => ['decision' => ' ']]]);
        $this->assertSame('locked_by_policy', ExposurePolicy::refusal($this->locked(), $c, $this->owner), 'an empty decision opens nothing');
        config(['data_extract.exposure' => ['core.documents:fictive_sensitive' => ['decision' => 'owner, test']]]);
        $this->assertNull(ExposurePolicy::refusal($this->locked(), $c, $this->owner));
        $this->assertNull(ExposurePolicy::refusal($this->locked(), $c, $this->admin), 'admin role holds the permission');
        $this->assertSame('locked_by_policy', ExposurePolicy::refusal(new DatasetDefinition(scope: 'company', key: 'core.documents:other', order: 1, format: 'csv', paths: [], columns: [],
            sensitivity: 'confidential', tables: [], produce: fn () => null), $c, $this->owner), 'opening one dataset opens no other');

        $reader = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'reader', 'name' => 'Lecteur']);
        $m = $c->memberships()->create(['user_id' => $reader->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->assertSame('permission_denied', ExposurePolicy::refusal($this->locked(), $c, $reader->fresh()), 'member without the business permission');
        $this->assertNull(ExposurePolicy::refusal($this->locked(null), $c, $reader->fresh()), 'no business permission declared : membership suffices');
        $m->update(['suspended_at' => now()]);
        $this->assertSame('permission_denied', ExposurePolicy::refusal($this->locked(null), $c, $reader->fresh()), 'suspended member');
        $this->assertSame('permission_denied', ExposurePolicy::refusal($this->locked(null), $c, User::factory()->create()), 'not a member');
        $this->assertSame('permission_denied', ExposurePolicy::refusal($this->locked(null), $c, null), 'nobody to deliver to');
        $other = Company::where('slug', 'voisine')->first();
        $this->assertSame('permission_denied', ExposurePolicy::refusal($this->locked(), $other, $this->owner), 'tenant : owner here is nobody there');
    }

    public function test_a_revocation_during_the_build_wins(): void
    {
        $this->app->bind(CompanyDataExportBuilder::class, fn ($app, $p) => new class($p['company'])
        {
            public function __construct(private Company $company) {}

            public function build(CompanyDataExport $export): array
            {
                $result = (new CompanyDataExportBuilder($this->company))->build($export);
                CompanyDataExport::whereKey($export->id)->update(['status' => CompanyDataExport::REVOKED, 'path' => null]); // operator, meanwhile
                $this->kept = $result['path'];

                return $result;
            }

            public ?string $kept = null;
        });
        $export = $this->readyExport();
        $this->assertSame(CompanyDataExport::REVOKED, $export->status);
        $this->assertNull($export->path);
        $this->assertSame([], Storage::disk('local')->files("company-exports/{$this->company->id}"), 'the built archive is deleted');
        Notification::assertNothingSent();
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$export->id}/download")->assertStatus(410);
    }

    public function test_revoked_before_a_locked_dataset_stops_the_build(): void
    {
        $export = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::REVOKED, 'disk' => 'local']);
        try {
            (new CompanyDataExportBuilder($this->company))->build($export);
            $this->fail('the build must stop');
        } catch (\App\Modules\Core\DataExport\ExportWithdrawn) {
        }
        $this->assertSame([], Storage::disk('local')->files("company-exports/{$this->company->id}"));
    }

    public function test_download_refused_once_the_policy_is_closed(): void
    {
        $export = $this->readyExport();
        config(['data_extract.exposure' => []]);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$export->id}/download")->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');
        $this->assertSame(0, $export->fresh()->download_count);
        $this->assertTrue(CompanyAuditLog::where('action', 'company_export.downloaded')->where('metadata->result', 'refused_exposure')->exists());
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test']]]);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$export->id}/download")->assertOk();
    }

    public function test_an_ordinary_dataset_requiring_a_permission_is_withheld_for_a_member_without_it(): void
    {
        $reader = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'reader', 'name' => 'Lecteur']);
        $this->company->memberships()->create(['user_id' => $reader->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $reader->id]);
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        \Tests\Support\ExtractContract::assertExcluded($result['manifest'], 'dataset_permission_denied', 'core.billing:billing_details', 'standard', 'permission_denied'); // billing.manage missing : withheld, declared
        $this->assertContains('core.documents:documents', $result['guarded']);
        $this->assertNotContains('core.billing:billing_details', $result['guarded']);
    }

    public function test_a_revoked_export_is_never_resurrected_by_reopening_the_policy(): void
    {
        $export = $this->readyExport();
        app(\App\Modules\Core\DataExport\CompanyDataExportService::class)->revoke($export);
        config(['data_extract.exposure' => []]);
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'reopened']]]);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$export->id}/download")->assertStatus(410);
        $this->assertSame(CompanyDataExport::REVOKED, $export->fresh()->status);
    }

    /** ADR-966.16 — fail closed : no declared scope, or a perimeter dataset without its rule, or one individual : never built */
    public function test_an_undeclared_or_individual_scope_is_never_built(): void
    {
        $make = fn (?string $scope, ?\Closure $perimeter = null) => new DatasetDefinition(key: 'core.documents:fictive_scope', scope: $scope, order: 999, format: 'csv',
            paths: ['x.csv'], columns: ['a'], sensitivity: 'standard', tables: [], produce: fn () => null, perimeter: $perimeter);
        $this->assertSame('scope_undeclared', ExposurePolicy::refusal($make(null), $this->company, $this->owner));
        $this->assertSame('scope_undeclared', ExposurePolicy::refusal($make('business_perimeter'), $this->company, $this->owner));
        $this->assertSame('individual_scope', ExposurePolicy::refusal($make('individual'), $this->company, $this->owner));
        $this->assertNull(ExposurePolicy::refusal($make('business_perimeter', fn () => true), $this->company, $this->owner));
        $this->assertNull(ExposurePolicy::refusal($make('company'), $this->company, $this->owner));
        $this->assertTrue(ExposurePolicy::isGuarded($make(null)), 'an undeclared scope is re-checked at download too');
        $this->expectException(\InvalidArgumentException::class);
        $make('everyone');
    }
}
