<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentSubject;
use App\Core\Documents\DocumentType;
use App\Core\Documents\MemberDocument;
use App\Core\Documents\Services\SubjectDocumentUploadService;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-962.93 — the single deposit path of a personal document (HR person file, onboarding portal) respects the plan's
 * storage quota like the other upload paths ; a document the employer MUST hand over (server-side flag only) is never
 * blocked — it stays counted.
 */
class Adr96293StorageQuotaVoluntaryDepositTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_voluntary_deposit_is_refused_when_the_storage_is_full_a_legally_due_one_is_not(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        \App\Core\Documents\DocumentTypeCatalog::sync();
        Storage::fake('local');

        $company = Company::create(['name' => 'Full Co', 'slug' => 'full-co', 'plan_key' => 'starter', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $user = User::factory()->create();
        $type = DocumentType::query()->firstOrFail();
        $other = DocumentType::query()->where('id', '!=', $type->id)->firstOrFail();
        // the starter plan's 1 GB is used
        MemberDocument::create(['company_id' => $company->id, 'user_id' => $user->id, 'document_type_id' => $other->id, 'file_path' => 'x', 'file_name' => 'x.pdf',
            'file_size_bytes' => 1024 * 1024 * 1024, 'mime_type' => 'application/pdf', 'uploaded_by' => $user->id]);

        $service = app(SubjectDocumentUploadService::class);
        $file = UploadedFile::fake()->createWithContent('id.pdf', random_bytes(200 * 1024)); // real bytes : the canonical measure reads the disk

        try {
            $service->store($company, DocumentSubject::user($user->id), $user, $type, [$file], null, $user->id, $user);
            $this->fail('a voluntary deposit over the quota must be refused');
        } catch (\App\Core\Storage\StorageQuotaExceeded $e) { // ADR-963 : one canonical refusal (422 on `file`)
            $this->assertSame(__('storage.quota_exceeded'), $e->getMessage());
        }
        $this->assertSame([], Storage::disk('local')->allFiles(), 'nothing stored');
        $this->assertSame(1, MemberDocument::where('company_id', $company->id)->count());

        $doc = $service->store($company, DocumentSubject::user($user->id), $user, $type, [$file], null, $user->id, $user, legallyDue: true);
        $this->assertTrue($doc->exists, 'a legally due document is never blocked by the quota');
        $this->assertGreaterThan(0, (int) $doc->file_size_bytes, 'and it is counted in the storage');
    }
}
