<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyRole;
use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Documents\DocumentTypeCatalog;
use App\Core\Documents\MemberDocument;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\TagDictionary;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Jobs\Documents\ProcessDocumentAiJob;
use App\Modules\Core\Documents\Services\DocumentAiAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * M-D.3 (TRM-0) — driver qualification documents in the existing catalogue (FIMO, FCO, driver card, ADR) : never
 * required, the end date is the one read on the document (no validity computed), and the medical fitness notice keeps
 * no content (no OCR text, no AI analysis).
 */
class MD3Trm0DriverDocumentsTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        DocumentTypeCatalog::sync();

        $this->user = User::factory()->create();
        $this->company = Company::create(['name' => 'Trm0 Co', 'slug' => 'trm0-co', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        $this->activateCompanyModules($this->company);
        $this->setUpCompanyRbac($this->company);
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'driver', 'name' => 'Driver', 'archetype' => 'driver', 'required_tags' => [TagDictionary::DRIVING], 'doc_config' => null]);
        $this->company->memberships()->create(['user_id' => $this->user->id, 'role' => 'user', 'company_role_id' => $role->id]);
        foreach (DocumentType::where('is_system', true)->get() as $i => $t) {
            DocumentTypeActivation::create(['company_id' => $this->company->id, 'document_type_id' => $t->id, 'enabled' => true, 'order' => $i * 10]);
        }
    }

    public function test_driver_qualifications_are_in_the_catalogue_and_never_required(): void
    {
        foreach (['fimo' => false, 'fco' => true, 'driver_card' => true, 'adr_certificate' => true] as $code => $expiry) {
            $t = DocumentType::where('code', $code)->firstOrFail();
            $this->assertSame(DocumentType::SCOPE_COMPANY_USER, $t->scope);
            $this->assertTrue($t->is_system);
            $this->assertSame($expiry, $t->requires_expiration, $code);
            $this->assertContains(TagDictionary::DRIVING, $t->validation_rules['tags']);
            $this->assertArrayNotHasKey('required_by_modules', $t->validation_rules, $code);
        }
        $defaults = collect(JobdomainRegistry::get('logistique')['default_documents'])->keyBy('code');
        foreach (['fimo', 'fco', 'driver_card', 'adr_certificate'] as $code) {
            $this->assertFalse($defaults[$code]['required'], $code);
        }
        // the end date is never computed : a qualification that needs one refuses an upload without it
        $this->actingAs($this->user)->withHeaders(['X-Company-Id' => $this->company->id])
            ->postJson('/api/profile/documents/fco', ['file' => UploadedFile::fake()->create('fco.pdf', 50, 'application/pdf')])
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->actingAs($this->user)->withHeaders(['X-Company-Id' => $this->company->id])
            ->postJson('/api/profile/documents/fco', ['file' => UploadedFile::fake()->create('fco.pdf', 50, 'application/pdf'), 'expires_at' => now()->addYears(3)->toDateString()])
            ->assertOk();
        $doc = MemberDocument::where('document_type_id', DocumentType::where('code', 'fco')->value('id'))->firstOrFail();
        $this->assertSame(now()->addYears(3)->toDateString(), $doc->expires_at->toDateString());
    }

    public function test_the_medical_notice_keeps_no_content_and_is_never_analysed(): void
    {
        $medical = DocumentType::where('code', 'medical_certificate')->firstOrFail();
        $this->assertFalse($medical->extractsContent());
        $this->assertTrue(DocumentType::where('code', 'fco')->firstOrFail()->extractsContent());

        // whatever the write path, no OCR text is kept for it
        $doc = MemberDocument::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'document_type_id' => $medical->id,
            'document_subject_type' => 'user', 'document_subject_id' => $this->user->id,
            'file_path' => 'x/medical.pdf', 'file_name' => 'medical.pdf', 'file_size_bytes' => 10, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id,
            'ocr_text' => 'APTE — restrictions ...', 'ai_status' => 'pending']);
        $this->assertNull($doc->fresh()->ocr_text);
        $other = MemberDocument::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'document_type_id' => DocumentType::where('code', 'fimo')->value('id'),
            'document_subject_type' => 'user', 'document_subject_id' => $this->user->id,
            'file_path' => 'x/fimo.pdf', 'file_name' => 'fimo.pdf', 'file_size_bytes' => 10, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id,
            'ocr_text' => 'ATTESTATION FIMO', 'ai_status' => 'pending']);
        $this->assertSame('ATTESTATION FIMO', $other->fresh()->ocr_text);

        // the AI job never reads it : the analysis service is not called
        $service = $this->createMock(DocumentAiAnalysisService::class);
        $service->expects($this->never())->method('analyze');
        (new ProcessDocumentAiJob(MemberDocument::class, $doc->id, $medical->id))->handle($service);
        $fresh = $doc->fresh();
        $this->assertSame('completed', $fresh->ai_status);
        $this->assertNull($fresh->ai_analysis);
        $this->assertNull($fresh->ai_suggestions);
    }

    public function test_the_migration_adds_the_types_flags_the_medical_notice_and_corrects_only_unedited_help_articles(): void
    {
        // an existing database : the new types missing, the medical notice without the flag, two seeded articles
        DB::table('document_types')->whereIn('code', ['fimo', 'fco', 'driver_card', 'adr_certificate'])->delete();
        DB::table('document_types')->where('code', 'medical_certificate')->update(['validation_rules' => json_encode(['tags' => [TagDictionary::DRIVING]])]);
        $group = DB::table('documentation_groups')->insertGetId(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'title' => 'G', 'slug' => 'g', 'audience' => 'public', 'is_published' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $topic = DB::table('documentation_topics')->insertGetId(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'group_id' => $group, 'title' => 'T', 'slug' => 't', 'audience' => 'public', 'is_published' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $seeded = '<li>Zéro oubli — Les alertes progressives (60, 30, 7 jours avant expiration) garantissent qu\'aucun permis, FIMO ou contrôle technique n\'expire sans action. Vous évitez les sanctions et immobilisations.</li>';
        $edited = '<li>Les alertes progressives (60, 30, 7 jours) — texte réécrit par la plateforme.</li>';
        $a1 = DB::table('documentation_articles')->insertGetId(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'topic_id' => $topic, 'title' => 'A', 'slug' => 'a', 'content' => $seeded, 'audience' => 'public', 'created_at' => now(), 'updated_at' => now()]);
        $a2 = DB::table('documentation_articles')->insertGetId(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'topic_id' => $topic, 'title' => 'B', 'slug' => 'b', 'content' => $edited, 'audience' => 'public', 'created_at' => now(), 'updated_at' => now()]);

        $migration = require base_path('database/migrations/2027_01_22_000300_trm0_transport_documents.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame(1, DB::table('document_types')->where('code', 'driver_card')->count());
        $this->assertTrue((bool) DB::table('document_types')->where('code', 'fco')->value('requires_expiration'));
        $this->assertFalse(DocumentType::where('code', 'medical_certificate')->firstOrFail()->extractsContent());
        $content = DB::table('documentation_articles')->where('id', $a1)->value('content');
        $this->assertStringNotContainsString('60, 30, 7', $content);
        $this->assertStringContainsString('par défaut 30 et 7 jours avant', $content);
        $this->assertSame($edited, DB::table('documentation_articles')->where('id', $a2)->value('content'));
    }
}
