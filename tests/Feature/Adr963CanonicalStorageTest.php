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

    public function test_a_withdrawn_document_kept_by_leezr_leaves_the_quota_and_a_late_reference_brings_it_back(): void
    {
        $doc = \App\Core\Documents\CompanyDocument::create(['company_id' => $this->company->id, 'document_type_id' => $this->type->id,
            'file_path' => 'documents/'.$this->company->id.'/company/kbis.pdf', 'file_name' => 'k.pdf', 'file_size_bytes' => 640, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id]);
        Storage::disk('local')->put($doc->file_path, str_repeat('k', 640));
        $this->storage()->adopt($this->company->id, 'local', $doc->file_path, 'documents', StoragePurpose::Optional);
        $this->assertFalse($this->storage()->retain('local', $doc->file_path), 'still referenced : stays chargeable');

        $path = $doc->file_path;
        $doc->delete(); // the ADR-771 withdrawal : the row leaves the vault, the file stays
        $this->assertTrue($this->storage()->retain('local', $path));
        $this->assertTrue($this->storage()->retain('local', $path), 'idempotent');
        $this->assertSame([0, 640], [$this->usage()->quota_bytes, $this->usage()->total_bytes], 'out of the commercial quota, physically counted');
        $this->assertTrue(Storage::disk('local')->exists($path), 'never deleted');
        $this->assertSame('retained', StoredFile::query()->where('path', $path)->value('quota_exclusion'));

        Artisan::call('storage:reconcile', ['--apply' => true, '--json' => true]);
        $out = json_decode(Artisan::output(), true);
        $this->assertSame(1, $out['retained']);
        $this->assertNotContains('file_without_reference', collect($out['anomalies'])->pluck('type'), 'intentional, not an anomaly');
        $this->assertSame(0, $this->usage()->quota_bytes, 'the recount keeps the exclusion');

        // a business row uses it again : the reconciliation puts it back in the quota (no unlimited active storage)
        \App\Core\Documents\CompanyDocument::create(['company_id' => $this->company->id, 'document_type_id' => $this->type->id, 'file_path' => $path,
            'file_name' => 'k.pdf', 'file_size_bytes' => 640, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id]);
        Artisan::call('storage:reconcile', ['--apply' => true]);
        $this->assertSame(640, $this->usage()->quota_bytes);
        $this->assertNull(StoredFile::query()->where('path', $path)->value('quota_exclusion'));
    }

    public function test_the_recovery_never_cancels_a_write_still_in_progress(): void
    {
        $f = $this->storage()->reserve($this->company, 'local', 'documents/'.$this->company->id.'/slow.bin', 900, 'documents', StoragePurpose::Optional);
        $this->travel(TenantStorage::RESERVATION_MINUTES + 1)->minutes();
        Storage::disk('local')->put(TenantStorage::partOf($f->path), 'still coming'); // written to just now (slow disk)
        touch(Storage::disk('local')->path(TenantStorage::partOf($f->path)), now()->getTimestamp()); // the test clock is travelled
        Artisan::call('storage:reservations-recover');
        $this->assertSame('reserved', $f->fresh()->status, 'a recently written .part means a live writer');
        $this->travel(\App\Console\Commands\StorageReservationsRecoverCommand::QUIET_MINUTES + 1)->minutes();
        Artisan::call('storage:reservations-recover');
        $this->assertNull($f->fresh(), 'quiet for long enough : cancelled');
    }

    public function test_a_generation_is_blocked_by_the_quota_only_when_no_obligation_needs_it(): void
    {
        $template = new \App\Core\Documents\DocumentTemplate(['body_html' => '<p>Bonjour {{ employee.first_name }}</p>', 'paper_size' => 'a4', 'paper_orientation' => 'portrait']);
        $gen = app(\App\Core\Documents\Services\DocumentPdfGenerator::class);
        $this->fillTo(TenantStorage::limitBytes($this->company));

        $this->assertThrows(fn () => $gen->generate($template, ['employee.first_name' => 'Ana'], $this->company->id), StorageQuotaExceeded::class);
        $this->assertSame([], Storage::disk('local')->allFiles('documents/generated'), 'an on-demand generation over quota writes nothing');

        $out = $gen->generate($template, ['employee.first_name' => 'Ana'], $this->company->id, StoragePurpose::SystemMandatory);
        $file = StoredFile::query()->where('path', $out['file_path'])->firstOrFail();
        $this->assertSame(['generated', 'system_mandatory', true, $out['file_size_bytes']], [$file->category, $file->purpose, $file->counts_quota, $file->size_bytes]);
        $this->assertStringStartsWith('documents/generated/'.$this->company->id.'/', $out['file_path'], 'company prefix');
        $this->assertSame($out['file_size_bytes'], $this->usage()->by_category['generated']);
    }

    public function test_a_file_replaced_in_place_counts_its_net_growth_only(): void
    {
        $path = 'payslip-imports/'.$this->company->id.'/1/segment-1-rebuilt.pdf';
        $this->storage()->writeContents($this->company, 'local', $path, str_repeat('a', 1000), 'payroll', StoragePurpose::SystemMandatory);
        $this->storage()->writeContents($this->company, 'local', $path, str_repeat('b', 400), 'payroll', StoragePurpose::SystemMandatory);
        $this->assertSame(1, StoredFile::query()->where('path', $path)->count(), 'one physical file, one row');
        $this->assertSame([400, 400], [$this->usage()->quota_bytes, (int) Storage::disk('local')->size($path)], 'net : never the sum');
        $this->assertSame(str_repeat('b', 400), Storage::disk('local')->get($path));
        $this->assertSame([], array_values(array_filter(Storage::disk('local')->allFiles('payslip-imports'), fn ($f) => str_contains($f, '.part'))), 'no temporary left');

        // a blockable file growing over the quota keeps its previous bytes intact
        $opt = 'documents/'.$this->company->id.'/opt.bin';
        $this->storage()->writeContents($this->company, 'local', $opt, 'small', 'documents', StoragePurpose::Optional);
        $this->fillTo(TenantStorage::limitBytes($this->company) - 400 - 5);
        $this->assertThrows(fn () => $this->storage()->writeContents($this->company, 'local', $opt, str_repeat('x', 900), 'documents', StoragePurpose::Optional), StorageQuotaExceeded::class);
        $this->assertSame('small', Storage::disk('local')->get($opt));
    }

    public function test_a_replacement_whose_confirmation_failed_is_detected_and_corrected_and_the_measures_are_kept(): void
    {
        $path = 'payslip-imports/'.$this->company->id.'/1/segment-9-rebuilt.pdf';
        $this->storage()->writeContents($this->company, 'local', $path, str_repeat('a', 500), 'payroll', StoragePurpose::SystemMandatory);
        Storage::disk('local')->put($path, str_repeat('b', 1200)); // renamed in place, then the SQL confirmation never landed

        Artisan::call('storage:reconcile', ['--json' => true]);
        $this->assertContains('registry_size_drift', collect(json_decode(Artisan::output(), true)['anomalies'])->pluck('type'));
        $this->assertSame(500, $this->usage()->quota_bytes, 'preview corrects nothing');

        Artisan::call('storage:reconcile', ['--apply' => true]);
        $this->assertSame([1200, 1200], [(int) StoredFile::query()->where('path', $path)->value('size_bytes'), $this->usage()->quota_bytes]);
        $this->assertSame(str_repeat('b', 1200), Storage::disk('local')->get($path), 'the file is never touched');

        $run = DB::table('storage_reconcile_runs')->latest('id')->first();
        $summary = json_decode($run->summary, true);
        $this->assertSame(['apply', 1200], [$run->mode, $summary['commercial_bytes']]);
        $this->assertStringNotContainsString('segment-9', $run->summary.$run->companies, 'no document path in the measures');
    }
}
