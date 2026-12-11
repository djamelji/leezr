<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\StoragePurpose;
use App\Core\Storage\StorageQuotaService;
use App\Core\Storage\TenantStorage;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-963 addendum 3 (Lot 5 bis-3) — the storage screens read the canonical counters : one quota state computed by
 * the server, commercial categories, out-of-quota retention and anomalies for the Platform, measures dated by the last
 * surveillance run, permissions, tenant isolation and no path / document name in any projection.
 */
class Adr963StorageScreensTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.storage_canonical' => true]);
        $this->company = Company::create(['name' => 'Screens Co', 'slug' => 'screens-co', 'plan_key' => 'starter', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->other = Company::create(['name' => 'Other Co', 'slug' => 'other-co', 'plan_key' => 'starter', 'status' => 'active', 'jobdomain_key' => 'logistique']);
    }

    private function store(Company $c, string $path, int $bytes, string $category, StoragePurpose $purpose = StoragePurpose::Optional)
    {
        return app(TenantStorage::class)->putContents($c, 'local', $path, str_repeat('x', $bytes), $category, $purpose);
    }

    private function platform(array $perms): PlatformUser
    {
        $u = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'S', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $r = PlatformRole::create(['key' => 'r'.Str::lower(Str::random(6)), 'name' => 'R '.Str::random(4)]);
        $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u->roles()->attach($r);

        return $u;
    }

    public function test_the_quota_state_is_decided_by_the_server_for_every_situation(): void
    {
        $gb = 1024 ** 3;
        $this->assertSame(
            ['unlimited', 'empty', 'normal', 'near', 'full', 'over'],
            [StorageQuotaService::state(5, 0), StorageQuotaService::state(0, $gb), StorageQuotaService::state(10, $gb),
                StorageQuotaService::state((int) (0.85 * $gb), $gb), StorageQuotaService::state($gb, $gb), StorageQuotaService::state($gb + 1, $gb)],
        );
    }

    public function test_the_company_sees_its_commercial_use_by_category_and_a_withdrawn_document_leaves_its_quota(): void
    {
        $this->store($this->company, 'documents/'.$this->company->id.'/a.pdf', 3000, 'documents');
        $this->store($this->company, 'documents/generated/'.$this->company->id.'/b.pdf', 1000, 'generated', StoragePurpose::SystemMandatory);
        $withdrawn = $this->store($this->company, 'documents/'.$this->company->id.'/c.pdf', 500, 'documents');
        $this->store($this->other, 'documents/'.$this->other->id.'/z.pdf', 9000, 'documents');

        app(TenantStorage::class)->retain('local', $withdrawn->path); // ADR-771 withdrawal : kept, out of quota

        $u = StorageQuotaService::usage($this->company);
        $this->assertSame([4000, 'normal'], [$u['used_bytes'], $u['state']]);
        $this->assertSame([['documents', 3000], ['generated', 1000]], collect($u['categories'])->map(fn ($c) => [$c['key'], $c['bytes']])->all());
        $this->assertSame($u['limit_bytes'] - 4000, $u['remaining_bytes']);
    }

    public function test_the_platform_sees_one_company_with_its_retention_and_anomalies_without_any_path(): void
    {
        $this->store($this->company, 'documents/'.$this->company->id.'/a.pdf', 3000, 'documents');
        $kept = $this->store($this->company, 'documents/'.$this->company->id.'/secret-contract.pdf', 700, 'documents');
        app(TenantStorage::class)->retain('local', $kept->path);
        Storage::disk('local')->put('documents/'.$this->company->id.'/orphan-payslip.pdf', str_repeat('o', 50)); // no reference, never registered
        DB::table('company_documents')->insert(['company_id' => $this->company->id, 'document_type_id' => \App\Core\Documents\DocumentType::query()->value('id'),
            'file_path' => 'documents/'.$this->company->id.'/a.pdf', 'file_name' => 'a.pdf', 'file_size_bytes' => 10, 'mime_type' => 'application/pdf',
            'uploaded_by' => \App\Core\Models\User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]); // recorded 10 o, 3000 o on disk
        Artisan::call('storage:reconcile', ['--scan' => true]);

        $this->actingAs($this->platform(['view_usage_monitoring']), 'platform')->getJson('/api/platform/companies/'.$this->company->id.'/storage')->assertForbidden();
        $res = $this->actingAs($this->platform(['view_companies']), 'platform')->getJson('/api/platform/companies/'.$this->company->id.'/storage')->assertOk();

        $res->assertJsonPath('commercial.used_bytes', 3000)->assertJsonPath('physical_bytes', 3700)->assertJsonPath('retained_bytes', 700);
        $this->assertSame(['orphan_file', 'size_mismatch'], collect($res->json('anomalies'))->pluck('type')->sort()->values()->all(), 'each anomaly of the company is attributed to it');
        $this->assertNotNull($res->json('measured_at'));
        $this->assertStringNotContainsString('secret-contract', $res->getContent());
        $this->assertStringNotContainsString('orphan-payslip', $res->getContent());
    }

    public function test_the_platform_overview_finds_the_companies_to_watch_without_opening_each_page(): void
    {
        $this->store($this->company, 'documents/'.$this->company->id.'/a.pdf', 3000, 'documents');
        $this->store($this->other, 'documents/'.$this->other->id.'/z.pdf', 100, 'documents');
        DB::table('company_storage_usage')->where('company_id', $this->other->id)->update(['quota_bytes' => TenantStorage::limitBytes($this->other) + 10]); // over quota
        Storage::disk('quarantine')->put('absences/1/pending.bin', str_repeat('q', 40));
        Artisan::call('storage:reconcile');

        $this->actingAs($this->platform(['view_companies']), 'platform')->getJson('/api/platform/storage/overview')->assertForbidden();
        $res = $this->actingAs($this->platform(['view_usage_monitoring']), 'platform')->getJson('/api/platform/storage/overview')->assertOk();

        $res->assertJsonPath('totals.commercial_bytes', 3100)->assertJsonPath('totals.companies_over_quota', 1)
            ->assertJsonPath('last_run.quarantine_bytes', 40);
        $states = collect($res->json('companies'))->pluck('state', 'id');
        $this->assertSame(['over', 'normal'], [$states[$this->other->id], $states[$this->company->id]]);
        $this->assertStringNotContainsString('pending.bin', $res->getContent());
        $this->assertStringNotContainsString('a.pdf', $res->getContent());
    }

    public function test_an_absence_justification_is_exempt_only_when_the_absence_policy_requires_it(): void
    {
        $svc = app(\App\Modules\Workforce\Absences\AbsenceFileService::class);
        $purpose = function (string $policy) use ($svc) {
            $type = \App\Core\Workforce\LeaveType::create(['company_id' => $this->company->id, 'code' => 'T'.Str::random(4), 'name' => 'T', 'enabled' => true, 'justification_policy' => $policy]);

            return $svc->storagePurpose((new \App\Core\Workforce\LeaveRequest)->forceFill(['company_id' => $this->company->id, 'leave_type_id' => $type->id]));
        };

        $this->assertSame([StoragePurpose::Requested, StoragePurpose::Optional, StoragePurpose::Optional],
            [$purpose('required'), $purpose('optional'), $purpose('none')]);
        $this->assertFalse(StoragePurpose::Requested->blockable());
        $this->assertTrue(StoragePurpose::Optional->blockable(), 'a voluntary justification is refused when the quota is full');
    }
}
