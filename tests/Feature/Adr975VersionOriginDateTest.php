<?php

namespace Tests\Feature;

use App\Core\Documents\CompanyDocument;
use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Documents\DocumentTypeCatalog;
use App\Core\Documents\DocumentVersion;
use App\Core\Documents\Services\DocumentVersioningService;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Storage\StoredFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-975 — the three dates of a document version, kept apart:
 * - the date the historical file was uploaded: `metadata.file_stored_at`, ONLY when demonstrated;
 * - the date it became a version, i.e. the archiving: `created_at`, exposed as « archived_at », never reassigned;
 * - the date the row was recorded: the same as the archiving date (immutable row).
 * A missing upload date is never invented, and historical rows are never corrected retroactively.
 */
class Adr975VersionOriginDateTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        DocumentTypeCatalog::sync();
        $this->owner = User::factory()->create();
        $this->company = Company::create(['name' => 'Dates 975', 'slug' => 'dates-975', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        $this->activateCompanyModules($this->company);
        $this->setUpCompanyRbac($this->company);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        foreach (DocumentType::where('is_system', true)->get() as $i => $t) {
            DocumentTypeActivation::create(['company_id' => $this->company->id, 'document_type_id' => $t->id, 'enabled' => true, 'order' => $i * 10]);
        }
    }

    private function upload(string $content): void
    {
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->company->id])
            ->postJson('/api/company/documents/kbis', ['file' => UploadedFile::fake()->createWithContent('kbis.pdf', "%PDF-1.4\n$content\n%%EOF")])
            ->assertOk();
    }

    public function test_a_new_version_keeps_the_demonstrated_upload_date_and_its_archiving_date_apart(): void
    {
        $t0 = Carbon::parse('2026-10-01 09:00:00');
        $this->travelTo($t0);
        $this->upload('A');
        $doc = CompanyDocument::where('company_id', $this->company->id)->firstOrFail();
        // a later change of the document row that is NOT a new file (a review, a status) : its updated_at moves
        $this->travelTo($t0->copy()->addDays(3));
        $doc->touch();
        $this->travelTo($t0->copy()->addDays(5));
        $this->upload('B');

        $v = DocumentVersion::where('documentable_id', $doc->id)->sole();
        $this->assertSame($t0->toIso8601String(), $v->metadata['file_stored_at'], 'the upload of the historical file, from its storage registry entry');
        $this->assertTrue($v->created_at->equalTo($t0->copy()->addDays(5)), 'created_at : the archiving, as before');
        $this->assertSame('replacement', $v->metadata['archived_from']);

        $r = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->company->id])->getJson('/api/company/documents/kbis/versions')->assertOk();
        $this->assertSame($v->created_at->toIso8601String(), $r->json('versions.0.archived_at'), 'the exposed meaning is unchanged');
    }

    public function test_an_upload_date_that_is_not_demonstrated_is_never_invented(): void
    {
        $this->upload('A');
        $doc = CompanyDocument::where('company_id', $this->company->id)->firstOrFail();
        $entry = StoredFile::where('path_hash', StoredFile::hashOf('local', $doc->file_path))->firstOrFail();

        foreach (['backfill', 'recovered', 'system'] as $source) {
            $entry->forceFill(['source' => $source])->save();
            $this->assertSame([], DocumentVersioningService::fileStoredAt($this->company->id, $doc->file_path), "$source : its date is not the upload's");
        }
        $entry->forceFill(['source' => 'upload'])->save();
        $other = Company::create(['name' => 'Autre 975', 'slug' => 'autre-975', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        $this->assertSame([], DocumentVersioningService::fileStoredAt($other->id, $doc->file_path), 'another company\'s entry proves nothing');
        $this->assertSame([], DocumentVersioningService::fileStoredAt($this->company->id, $doc->file_path.'x'), 'no entry : unknown');
        $this->assertSame([], DocumentVersioningService::fileStoredAt($this->company->id, null));
        $this->assertArrayHasKey('file_stored_at', DocumentVersioningService::fileStoredAt($this->company->id, $doc->file_path));

        // a replaced file without a demonstrated date : the version has none — not the document's updated_at
        $entry->delete();
        $this->upload('B');
        $v = DocumentVersion::where('documentable_id', $doc->id)->sole();
        $this->assertSame(['archived_from' => 'replacement'], $v->metadata);
    }

    public function test_historical_versions_are_never_corrected_retroactively(): void
    {
        $this->upload('A');
        $doc = CompanyDocument::where('company_id', $this->company->id)->firstOrFail();
        $legacy = DocumentVersion::create(['company_id' => $this->company->id, 'documentable_type' => $doc->getMorphClass(), 'documentable_id' => $doc->id,
            'version_no' => 1, 'file_path' => $doc->file_path, 'file_sha256' => $doc->file_sha256, 'source' => DocumentVersion::SOURCE_UPLOAD,
            'metadata' => ['archived_from' => 'replacement']]);
        $before = (array) DB::table('document_versions')->where('id', $legacy->id)->first();
        $this->travel(2)->days();
        $this->upload('B');

        $this->assertEquals($before, (array) DB::table('document_versions')->where('id', $legacy->id)->first(), 'untouched');
        $this->assertSame(2, DocumentVersion::where('documentable_id', $doc->id)->count());
    }
}
