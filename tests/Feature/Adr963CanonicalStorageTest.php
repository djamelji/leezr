<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentRequest;
use App\Core\Documents\DocumentSubject;
use App\Core\Documents\DocumentType;
use App\Core\Documents\MemberDocument;
use App\Core\Documents\Services\SubjectDocumentUploadService;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\CompanyStorageUsage;
use App\Core\Storage\StoragePurpose;
use App\Core\Storage\StorageQuotaExceeded;
use App\Core\Storage\StorageQuotaService;
use App\Core\Storage\StoredFile;
use App\Core\Storage\TenantStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-963 (Lot 5 bis-1) — canonical storage : one registry row per physical file, one counter per company, quota
 * decided at the FINAL size including reservations, server-side exemption of requested / legally due deposits,
 * release only when no reference remains, recovery of interrupted uploads, reconciliation (preview, idempotent apply,
 * never deletes, never guesses an owner).
 */
class Adr963CanonicalStorageTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        \App\Core\Documents\DocumentTypeCatalog::sync();
        Storage::fake('local');
        config(['documents.storage_canonical' => true]);
        $this->company = Company::create(['name' => 'Store Co', 'slug' => 'store-co', 'plan_key' => 'starter', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->user = User::factory()->create();
        $this->type = DocumentType::query()->firstOrFail();
    }

    private function storage(): TenantStorage
    {
        return app(TenantStorage::class);
    }

    private function usage(): CompanyStorageUsage
    {
        return CompanyStorageUsage::query()->findOrFail($this->company->id);
    }

    private function fillTo(int $bytes): void
    {
        // a counted file already occupying the space (registered as the backfill would)
        Storage::disk('local')->put('documents/'.$this->company->id.'/big.bin', str_repeat('x', 10));
        $f = $this->storage()->adopt($this->company->id, 'local', 'documents/'.$this->company->id.'/big.bin', 'documents', StoragePurpose::Optional);
        DB::table('stored_files')->where('id', $f->id)->update(['size_bytes' => $bytes]);
        TenantStorage::recount($this->company->id, true);
    }

    private function deposit(?User $user = null): MemberDocument
    {
        return app(SubjectDocumentUploadService::class)->store($this->company, DocumentSubject::user($this->user->id), $this->user, $this->type,
            [UploadedFile::fake()->createWithContent('id.pdf', random_bytes(200 * 1024))], null, $this->user->id, $this->user);
    }

    public function test_a_deposit_is_counted_once_at_its_final_size_and_the_quota_includes_reservations(): void
    {
        $doc = $this->deposit();
        $file = StoredFile::query()->where('path', $doc->file_path)->firstOrFail();
        $this->assertSame(['active', (int) $doc->file_size_bytes], [$file->status, $file->size_bytes]);
        $this->assertSame([(int) $doc->file_size_bytes, ['documents' => (int) $doc->file_size_bytes]], [$this->usage()->quota_bytes, $this->usage()->by_category]);
        $this->assertSame($this->usage()->quota_bytes, StorageQuotaService::usage($this->company)['used_bytes'], 'the quota reads the canonical counter');

        // another upload in progress holds a reservation : a deposit that only fits WITHOUT it is refused
        $limit = TenantStorage::limitBytes($this->company);
        $this->fillTo($limit - (int) $doc->file_size_bytes - 300 * 1024);
        $pending = $this->storage()->reserve($this->company, 'local', 'documents/'.$this->company->id.'/pending.bin', 150 * 1024, 'documents', StoragePurpose::Optional);
        $this->assertThrows(fn () => $this->deposit(), StorageQuotaExceeded::class);
        $this->storage()->cancel($pending);
        $this->assertSame(0, $this->usage()->reserved_bytes);
        $this->assertNotNull($this->deposit(), 'once the reservation is gone the same deposit fits');
    }

    public function test_an_open_employer_request_or_a_legally_due_document_is_counted_but_never_refused(): void
    {
        $this->fillTo(TenantStorage::limitBytes($this->company));
        $this->assertThrows(fn () => $this->deposit(), StorageQuotaExceeded::class);

        DocumentRequest::create(['company_id' => $this->company->id, 'document_subject_type' => DocumentSubject::TYPE_USER, 'document_subject_id' => $this->user->id,
            'user_id' => $this->user->id, 'document_type_id' => $this->type->id, 'status' => DocumentRequest::STATUS_REQUESTED]);
        $doc = $this->deposit();
        $this->assertSame('requested', StoredFile::query()->where('path', $doc->file_path)->value('purpose'));
        $this->assertGreaterThan(TenantStorage::limitBytes($this->company), $this->usage()->quota_bytes, 'counted : an overage, shown, never a refusal');
        $this->assertGreaterThan(0, StorageQuotaService::usage($this->company)['over_bytes']);
    }

    public function test_a_kept_version_stays_counted_a_duplicate_is_not_counted_twice_a_delete_releases_only_unreferenced_files(): void
    {
        $first = $this->deposit();
        $firstPath = $first->file_path;
        $second = $this->deposit(); // different random content : the first file is kept as a version
        $this->assertNotSame($firstPath, $second->file_path);
        $this->assertSame(2, StoredFile::query()->where('status', 'active')->count());
        $this->assertSame((int) StoredFile::query()->where('status', 'active')->sum('size_bytes'), $this->usage()->quota_bytes);

        // the same physical file also referenced by another business row : deleting the vault row keeps it
        $ref = \App\Core\Documents\CompanyDocument::create(['company_id' => $this->company->id, 'document_type_id' => $this->type->id, 'file_path' => $second->file_path,
            'file_name' => 's', 'file_size_bytes' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id]);
        $this->assertFalse($this->storage()->release('local', $second->file_path));
        $this->assertTrue(Storage::disk('local')->exists($second->file_path));
        $this->assertSame('active', StoredFile::query()->where('path', $second->file_path)->value('status'), 'still counted');
        $ref->delete();

        // unreferenced : deleted, then uncounted ; a second release is a no-op
        MemberDocument::query()->whereKey($second->id)->delete();
        $before = $this->usage()->quota_bytes;
        $this->assertTrue($this->storage()->release('local', $second->file_path));
        $this->assertFalse(Storage::disk('local')->exists($second->file_path));
        $this->assertSame('released', StoredFile::query()->where('path', $second->file_path)->value('status'));
        $this->assertLessThan($before, $this->usage()->quota_bytes);
        $after = $this->usage()->quota_bytes;
        $this->assertTrue($this->storage()->release('local', $second->file_path));
        $this->assertSame($after, $this->usage()->quota_bytes, 'double release changes nothing');
    }

    public function test_an_interrupted_upload_is_recovered_never_counted_without_its_file(): void
    {
        $path = 'documents/'.$this->company->id.'/crash.bin';
        $written = $this->storage()->reserve($this->company, 'local', $path, 999, 'documents', StoragePurpose::Optional);
        Storage::disk('local')->put($path, str_repeat('y', 1234)); // the process died after writing, before confirming
        $lost = $this->storage()->reserve($this->company, 'local', 'documents/'.$this->company->id.'/never.bin', 500, 'documents', StoragePurpose::Optional);
        $this->assertSame(1499, $this->usage()->reserved_bytes);

        $this->travel(TenantStorage::RESERVATION_MINUTES + 1)->minutes();
        Artisan::call('storage:reservations-recover');

        $this->assertSame(['active', 1234, 'recovered'], [$written->fresh()->status, $written->fresh()->size_bytes, $written->fresh()->source], 'registered at its ACTUAL size');
        $this->assertFalse($written->fresh()->counts_quota, 'no document refers to it : on the disk, never billed');
        $this->assertNull($lost->fresh(), 'no file : reservation cancelled');
        $this->assertSame([0, 0, 1234], [$this->usage()->reserved_bytes, $this->usage()->quota_bytes, $this->usage()->total_bytes]);

        // a partial write (only the .part sibling exists) is never confirmed : cancelled, the partial bytes removed
        $partial = $this->storage()->reserve($this->company, 'local', 'documents/'.$this->company->id.'/partial.bin', 800, 'documents', StoragePurpose::Optional);
        Storage::disk('local')->put(TenantStorage::partOf($partial->path), 'half');
        $this->travel(TenantStorage::RESERVATION_MINUTES + 1)->minutes();
        Artisan::call('storage:reservations-recover');
        $this->assertNull($partial->fresh());
        $this->assertFalse(Storage::disk('local')->exists(TenantStorage::partOf($partial->path)));

        // a late cancel never touches a file that was confirmed meanwhile
        $this->storage()->cancel($written);
        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame('active', $written->fresh()->status);
    }

    public function test_a_file_larger_than_its_reservation_never_slips_past_the_quota(): void
    {
        $this->fillTo(TenantStorage::limitBytes($this->company) - 1000);
        $path = 'documents/'.$this->company->id.'/grown.bin';
        $f = $this->storage()->reserve($this->company, 'local', $path, 500, 'documents', StoragePurpose::Optional); // fits
        Storage::disk('local')->put($path, str_repeat('g', 5000)); // but the bytes written are larger
        $this->assertThrows(fn () => $this->storage()->confirm($f), StorageQuotaExceeded::class);
        $this->assertNull($f->fresh(), 'cancelled');
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(0, $this->usage()->reserved_bytes);
    }

    public function test_reconcile_previews_without_writing_applies_idempotently_and_never_deletes_or_guesses(): void
    {
        config(['documents.storage_canonical' => false]); // before the switch : legacy rows exist, registry empty
        Storage::disk('local')->put('documents/'.$this->company->id.'/legacy.pdf', str_repeat('a', 300));
        MemberDocument::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'document_type_id' => $this->type->id,
            'file_path' => 'documents/'.$this->company->id.'/legacy.pdf', 'file_name' => 'l.pdf', 'file_size_bytes' => 300, 'mime_type' => 'application/pdf']);
        MemberDocument::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'document_type_id' => DocumentType::query()->where('id', '!=', $this->type->id)->value('id'),
            'file_path' => 'documents/'.$this->company->id.'/gone.pdf', 'file_name' => 'g.pdf', 'file_size_bytes' => 50, 'mime_type' => 'application/pdf']);
        $other = Company::create(['name' => 'Other', 'slug' => 'other', 'plan_key' => 'starter', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        Storage::disk('local')->put('shared.pdf', 'zz');
        foreach ([$this->company, $other] as $c) {
            \App\Core\Documents\CompanyDocument::create(['company_id' => $c->id, 'document_type_id' => $this->type->id, 'file_path' => 'shared.pdf', 'file_name' => 's', 'file_size_bytes' => 2, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id]);
        }
        Storage::disk('local')->put('documents/'.$this->company->id.'/orphan.bin', 'o');

        Artisan::call('storage:reconcile', ['--json' => true, '--scan' => true]);
        $preview = json_decode(Artisan::output(), true);
        $types = collect($preview['anomalies'])->pluck('type');
        foreach (['unregistered_file', 'reference_without_file', 'contradictory_attribution', 'orphan_file'] as $t) {
            $this->assertContains($t, $types, $t);
        }
        $this->assertSame(0, StoredFile::count(), 'preview writes nothing');
        $this->assertSame(0, CompanyStorageUsage::count());

        Artisan::call('storage:reconcile', ['--apply' => true, '--json' => true]);
        $this->assertSame(1, StoredFile::count(), 'only the attributable existing file ; the contradictory one is never attributed');
        $this->assertSame(300, $this->usage()->quota_bytes);
        $this->assertSame(352, collect(json_decode(Artisan::output(), true)['counters'])->firstWhere('company_id', $this->company->id)['legacy_bytes'],
            'the legacy measure counted a missing file (50) and a file shared with another company (2) — the registry counts what is physically there and attributable');
        Artisan::call('storage:reconcile', ['--apply' => true, '--json' => true]);
        $this->assertSame(0, json_decode(Artisan::output(), true)['registered'], 'idempotent');
        $this->assertTrue(Storage::disk('local')->exists('documents/'.$this->company->id.'/orphan.bin'), 'never deletes');
    }
}
