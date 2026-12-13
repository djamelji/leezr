<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\Documents\DocumentSubject;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Storage\StoragePurpose;
use App\Core\Storage\TenantStorage;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\ArchiveConformity;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Core\Documents\Extract\VersionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * ADR-974.7 (P1c-5.8) — the historical versions of documents in the extraction. Each version is validated on its own:
 * - a copy of its parent: every restriction of the parent's domain; a deleted parent leaves it of unknown origin;
 * - receivable under OP_VERSIONS as every subject it concerns, the historical subject of a folded version included;
 * - delivered only with a recorded SHA-256, verified with the recorded size on the bytes actually copied;
 * - identity established: never two versions under one number;
 * - file ownership, links, foreign references, missing files: FileInclusion's rule;
 * - an unauthorised version is absent everywhere, and only a generic exclusion says something was withheld;
 * - re-checked at every download.
 */
class Adr9747HistoricalVersionsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private User $person;

    private int $employee;

    private int $kbis;

    private int $idCard;

    private int $diploma;

    /** the last build's result : what is kept with the export (delivered documents, re-checked at download) */
    private array $built = [];

    private const COLUMNS = [
        'documents/index.csv' => ['kind', 'id', 'file', 'status'],
        'documents/details/versions.csv' => ['documentable', 'member_document_id', 'subject', 'version_no', 'file_name', 'file_size_bytes', 'mime_type', 'file_sha256', 'source', 'uploaded_by',
            'metadata', 'created_at', 'version_id', 'delivered_path', 'delivery_status', 'reason_code'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        CompanyPermissionCatalog::sync();
        \App\Core\Documents\DocumentTypeCatalog::sync();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        app()->setLocale('fr');
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test']]]);
        $this->company = Company::create(['name' => 'Versions 9747', 'slug' => 'versions-9747', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $c = $this->company->id;
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->person = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->person->id, 'role' => 'user', 'company_role_id' => CompanyRole::create(['company_id' => $c, 'key' => 'emp', 'name' => 'Employé', 'is_administrative' => false])->id]);
        $this->employee = Employee::create(['company_id' => $c, 'first_name' => 'Hélène', 'last_name' => 'Historique', 'employee_number' => 'MAT-V', 'status' => 'active', 'hire_date' => '2024-06-01', 'user_id' => $this->person->id])->id;
        $this->kbis = DB::table('company_documents')->insertGetId(['company_id' => $c, 'document_type_id' => $this->type('kbis'), 'file_name' => 'kbis-courant.pdf', 'mime_type' => 'application/pdf',
            'uploaded_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()] + $this->file("documents/$c/company/kbis-current.pdf", 'KBIS-CURRENT'));
        $this->idCard = $this->deposit('id_card', 'carte.pdf', 'ID-CURRENT');
        $this->diploma = $this->deposit('diploma', 'diplome.pdf', 'DIPLOMA-CURRENT');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────────────────────────────────────────────

    private function type(string $code): int
    {
        return (int) DB::table('document_types')->where('code', $code)->value('id');
    }

    private function file(string $path, string $content, bool $register = true): array
    {
        Storage::disk('local')->put($path, $content);
        if ($register) {
            app(TenantStorage::class)->adopt($this->company->id, 'local', $path, 'documents', StoragePurpose::Optional, 'upload');
        }

        return ['file_path' => $path, 'file_sha256' => hash('sha256', $content), 'file_size_bytes' => strlen($content)];
    }

    private function deposit(string $type, string $name, string $content): int
    {
        $c = $this->company->id;

        return DB::table('member_documents')->insertGetId(['company_id' => $c, 'user_id' => $this->person->id, 'document_subject_type' => 'user', 'document_subject_id' => $this->person->id,
            'document_type_id' => $this->type($type), 'file_name' => $name, 'mime_type' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()]
            + $this->file("documents/$c/".Str::random(8).'.pdf', $content));
    }

    /** a historical version ; $row overrides what the DMS recorded (sha, size, path, subject…) */
    private function version(string $kind, int $parent, int $no, string $content, array $row = [], bool $register = true): int
    {
        $c = $this->company->id;
        $subject = $kind === 'company_document' ? ['subject_type' => 'company', 'subject_id' => $c] : ['subject_type' => 'user', 'subject_id' => $this->person->id];

        return DB::table('document_versions')->insertGetId(array_merge(['company_id' => $c, 'documentable_type' => $kind, 'documentable_id' => $parent,
            'member_document_id' => $kind === 'member_document' ? $parent : null, 'version_no' => $no, 'file_name' => "ancienne-v$no.pdf", 'mime_type' => 'application/pdf',
            'source' => 'upload', 'uploaded_by' => $this->owner->id, 'metadata' => json_encode(['archived_from' => 'replacement']), 'created_at' => now()],
            $subject, $this->file("documents/$c/old-".Str::random(8).'.pdf', $content, $register), $row));
    }

    private function member(array $permissions): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.Str::random(5), 'name' => 'Rôle', 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id'));
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    /** @return array<string, string> */
    private function archive(?User $recipient = null): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => ($recipient ?? $this->owner)->id]);
        $result = $this->built = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        \Tests\Support\ExtractContract::assertConforms($out); // the v2 contract on every archive (types, SHA256SUMS)

        return $out;
    }

    /** @return array<int, array<string, string>> rows of a CSV of the archive, by $key */
    /** @param  ?string  $kind  only the rows of that kind, BEFORE keying : ids of different kinds may be equal */
    private static function rows(array $files, string $path, string $key, ?string $kind = null): array
    {
        $lines = \Tests\Support\ExtractContract::rows($files[$path] ?? '');
        array_shift($lines); // the header is in the archive's language : the declared column order is the key
        $out = [];
        foreach ($lines as $l) {
            $r = array_combine(self::COLUMNS[$path], $l);
            if ($kind !== null && $r['kind'] !== $kind) {
                continue;
            }
            self::assertArrayNotHasKey((int) $r[$key], $out, 'one row per version');
            $out[(int) $r[$key]] = $r;
        }
        ksort($out);

        return $out;
    }

    /** a JSON column (MySQL) does not keep the order of keys : compared in key order */
    private static function sorted(?array $a): ?array
    {
        if ($a !== null) {
            ksort($a);
        }

        return $a;
    }

    private function index(array $files): array
    {
        return self::rows($files, 'documents/index.csv', 'id', 'document_version');
    }

    private static function manifest(array $files): array
    {
        return json_decode($files['manifest.json'], true);
    }

    // ── delivery ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_version_is_delivered_byte_for_byte_under_its_own_path_never_in_place_of_the_current_file(): void
    {
        $v1 = $this->version('company_document', $this->kbis, 1, 'KBIS-2024');
        $v3 = $this->version('company_document', $this->kbis, 3, 'KBIS-2025', ['metadata' => json_encode(['archived_from' => 'replacement', 'file_stored_at' => '2025-01-02T03:04:05+00:00'])]);
        $files = $this->archive();

        $this->assertSame('KBIS-2024', $files["documents/versions/company_document/{$this->kbis}/v1-ancienne-v1.pdf"]);
        $this->assertSame('KBIS-2025', $files["documents/versions/company_document/{$this->kbis}/v3-ancienne-v3.pdf"], 'a gap in the numbering is no conflict');
        $this->assertSame('KBIS-CURRENT', $files["documents/company/{$this->kbis}_kbis-courant.pdf"], 'the current file unchanged, where it was');
        $index = $this->index($files);
        $this->assertSame(['included', 'included'], [$index[$v1]['status'], $index[$v3]['status']]);
        $versions = self::rows($files, 'documents/details/versions.csv', 'version_id');
        $this->assertSame(["documents/versions/company_document/{$this->kbis}/v1-ancienne-v1.pdf", 'delivered', ''], [$versions[$v1]['delivered_path'], $versions[$v1]['delivery_status'], $versions[$v1]['reason_code']]);
        $this->assertSame('3', $versions[$v3]['version_no'], 'the number as recorded');
        $this->assertSame(['archived_from' => 'replacement', 'file_stored_at' => '2025-01-02T03:04:05+00:00'], json_decode($versions[$v3]['metadata'], true), 'the demonstrated upload date (ADR-975)');
        $m = self::manifest($files);
        $this->assertContains("document_versions#$v1", $this->built['delivered_documents'], 're-checked at download, as itself');
        $this->assertSame(CompanyDataExportBuilder::DOCUMENT_PROVENANCE, $this->built['document_provenance'], 'no new global contract version');
        $this->assertSame('complete', $m['outcome']);
        $this->assertNotContains('document_versions', array_column($m['exclusions'], 'code'), 'no longer a standing exclusion');
        $sums = collect(explode("\n", trim($files['SHA256SUMS'])))->mapWithKeys(fn ($l) => [explode('  ', $l, 2)[1] => explode('  ', $l, 2)[0]]);
        $this->assertSame(hash('sha256', 'KBIS-2024'), $sums["documents/versions/company_document/{$this->kbis}/v1-ancienne-v1.pdf"]);
    }

    public function test_a_version_without_a_recorded_fingerprint_is_never_delivered_nor_given_one_computed_today(): void
    {
        $v = $this->version('company_document', $this->kbis, 1, 'KBIS-NO-HASH', ['file_sha256' => null]);
        $files = $this->archive();

        $this->assertSame(FileInclusion::UNVERIFIABLE, $this->index($files)[$v]['status']);
        $this->assertStringNotContainsString('KBIS-NO-HASH', \Tests\Support\ArchiveText::of($files));
        $row = self::rows($files, 'documents/details/versions.csv', 'version_id')[$v];
        $this->assertSame(['', 'not_delivered', 'integrity_unverifiable', ''], [$row['delivered_path'], $row['delivery_status'], $row['reason_code'], $row['file_sha256']], 'its metadata, stated as such');
        $this->assertNull(DB::table('document_versions')->where('id', $v)->value('file_sha256'), 'never completed');
        $m = self::manifest($files);
        $this->assertContains(['part' => 'document_versions', 'reason' => 'integrity_unverifiable', 'count' => 1], $m['missing']);
        $this->assertSame('partial', $m['outcome'], 'a file not delivered is never presented as complete');
    }

    public function test_every_integrity_and_ownership_failure_keeps_the_file_out(): void
    {
        $c = $this->company->id;
        $other = Company::create(['name' => 'Autre', 'slug' => 'autre-9747', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $altered = $this->version('company_document', $this->kbis, 1, 'KBIS-A', ['file_sha256' => hash('sha256', 'something else')]);
        $resized = $this->version('company_document', $this->kbis, 2, 'KBIS-B', ['file_size_bytes' => 999]);
        $missing = $this->version('company_document', $this->kbis, 3, 'KBIS-C');
        Storage::disk('local')->delete(DB::table('document_versions')->where('id', $missing)->value('file_path'));
        $foreignPath = $this->version('company_document', $this->kbis, 4, 'KBIS-D', $this->file("documents/{$other->id}/stolen.pdf", 'KBIS-D', false));
        $foreignRegistry = $this->version('company_document', $this->kbis, 5, 'KBIS-E', $this->file('elsewhere/e.pdf', 'KBIS-E', false));
        app(TenantStorage::class)->adopt($other->id, 'local', 'elsewhere/e.pdf', 'documents', StoragePurpose::Optional, 'upload');
        $unproven = $this->version('company_document', $this->kbis, 6, 'KBIS-F', $this->file('elsewhere/f.pdf', 'KBIS-F', false));
        $outside = sys_get_temp_dir().'/leezr-v-'.Str::random(6);
        file_put_contents($outside, 'KBIS-LINK');
        symlink($outside, Storage::disk('local')->path("documents/$c/link.pdf"));
        $link = $this->version('company_document', $this->kbis, 7, 'x', ['file_path' => "documents/$c/link.pdf", 'file_sha256' => hash('sha256', 'KBIS-LINK'), 'file_size_bytes' => 9]);
        try {
            $files = $this->archive();
        } finally {
            @unlink($outside);
        }

        $status = array_map(fn ($r) => $r['status'], $this->index($files));
        $expected = [$altered => 'integrity_mismatch', $resized => 'integrity_mismatch', $missing => 'missing_file', $foreignPath => 'foreign_reference',
            $foreignRegistry => 'foreign_reference', $unproven => 'unproven_ownership', $link => 'unsafe_path'];
        ksort($expected);
        $this->assertSame($expected, array_intersect_key($status, array_flip([$altered, $resized, $missing, $foreignPath, $foreignRegistry, $unproven, $link])));
        foreach (['KBIS-A', 'KBIS-B', 'KBIS-D', 'KBIS-E', 'KBIS-F', 'KBIS-LINK'] as $marker) {
            $this->assertStringNotContainsString($marker, \Tests\Support\ArchiveText::of($files), $marker);
        }
        $this->assertSame([], array_filter(array_keys($files), fn ($n) => str_starts_with($n, 'documents/versions/')), 'nothing half-added : the size is checked before the entry exists');
    }

    public function test_two_versions_under_one_number_are_refused_and_names_never_collide(): void
    {
        $a = $this->version('company_document', $this->kbis, 2, 'KBIS-DUP-A');
        $b = $this->version('company_document', $this->kbis, 2, 'KBIS-DUP-B');
        $p = $this->version('company_document', $this->kbis, 4, 'KBIS-P', ['file_name' => 'a?b.pdf']);
        $q = $this->version('company_document', $this->kbis, 5, 'KBIS-Q', ['file_name' => 'a_b.pdf']);
        $files = $this->archive();

        $index = $this->index($files);
        $this->assertSame([FileInclusion::AMBIGUOUS, FileInclusion::AMBIGUOUS], [$index[$a]['status'], $index[$b]['status']], 'identity not established : neither');
        $this->assertStringNotContainsString('KBIS-DUP', \Tests\Support\ArchiveText::of($files));
        $this->assertSame(['KBIS-P', 'KBIS-Q'], [$files[$index[$p]['file']], $files[$index[$q]['file']]], 'names normalised to the same text : the number keeps them apart');
        $this->assertSame(['2', '2'], [self::rows($files, 'documents/details/versions.csv', 'version_id')[$a]['version_no'], self::rows($files, 'documents/details/versions.csv', 'version_id')[$b]['version_no']], 'never renumbered');
    }

    public function test_a_file_shared_by_two_references_follows_each_ones_own_rights(): void
    {
        $c = $this->company->id;
        $current = DB::table('company_documents')->where('id', $this->kbis)->first();
        $same = $this->version('company_document', $this->kbis, 1, 'x', ['file_path' => $current->file_path, 'file_sha256' => $current->file_sha256, 'file_size_bytes' => $current->file_size_bytes]);
        $lying = $this->version('company_document', $this->kbis, 2, 'x', ['file_path' => $current->file_path, 'file_sha256' => hash('sha256', 'other'), 'file_size_bytes' => $current->file_size_bytes]);
        // a medical paper's version (a locked domain) pointing at an ordinary file : the file never makes it receivable
        $medical = $this->deposit('medical_certificate', 'arret.pdf', 'MEDICAL-CURRENT');
        $locked = $this->version('member_document', $medical, 1, 'x', ['file_path' => $current->file_path, 'file_sha256' => $current->file_sha256, 'file_size_bytes' => $current->file_size_bytes, 'file_name' => 'arret-ancien.pdf']);
        $files = $this->archive();

        $index = $this->index($files);
        $this->assertSame(['included', "documents/company/{$this->kbis}_kbis-courant.pdf"], [$index[$same]['status'], $index[$same]['file']], 'validated on its own, then pointed to the delivered copy');
        $this->assertSame('integrity_mismatch', $index[$lying]['status'], 'its own record contradicts the delivered bytes');
        $this->assertArrayNotHasKey($locked, $index);
        $this->assertArrayNotHasKey($locked, self::rows($files, 'documents/details/versions.csv', 'version_id'));
        $this->assertStringNotContainsString('arret-ancien', \Tests\Support\ArchiveText::of($files));
        $this->assertSame(1, substr_count(implode('|', array_keys($files)), 'kbis-courant'), 'one copy in the archive');
    }

    // ── authorisation ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_deleted_parent_leaves_its_versions_out_without_revealing_them(): void
    {
        $v = $this->version('member_document', $this->diploma, 1, 'DIPLOMA-OLD', ['file_name' => 'diplome-confidentiel.pdf']);
        DB::table('member_documents')->where('id', $this->diploma)->delete(); // as CompanyDocumentController::destroy : file and versions stay
        $files = $this->archive();

        $this->assertArrayNotHasKey($v, $this->index($files));
        $this->assertArrayNotHasKey($v, self::rows($files, 'documents/details/versions.csv', 'version_id'), 'its metadata names nobody');
        $this->assertStringNotContainsString('DIPLOMA-OLD', \Tests\Support\ArchiveText::of($files));
        $this->assertStringNotContainsString('diplome-confidentiel', \Tests\Support\ArchiveText::of($files));
        $m = self::manifest($files);
        $withheld = array_values(array_filter($m['exclusions'], fn ($e) => ($e['code'] ?? '') === 'documents_withheld'));
        $this->assertCount(1, $withheld, 'one generic line');
        $this->assertDoesNotMatchRegularExpression('/\d|version|dipl/i', $withheld[0]['what'].' '.$withheld[0]['reason'], 'no count, no kind, no name');
        $this->assertNotContains('document_versions', array_column($m['missing'], 'part'), 'not even a count');
    }

    public function test_a_recipient_who_receives_the_current_document_but_not_its_history_never_gets_the_versions(): void
    {
        $id = $this->version('member_document', $this->idCard, 1, 'ID-OLD');
        $dip = $this->version('member_document', $this->diploma, 1, 'DIPLOMA-OLD');
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test'], 'core.documents:personal_files' => ['decision' => 'owner, test']]]);
        $hr = $this->member(['documents.view']); // ordinary documents ; identity papers need documents.view_confidential
        $files = $this->archive($hr);

        // ADR-982 (O1) : the current identity paper follows the application's rule too (documents.view_confidential) — it was
        // delivered on documents.view alone ; now neither it nor its history reaches an ordinary documents right
        $this->assertStringNotContainsString('ID-CURRENT', \Tests\Support\ArchiveText::of($files), 'the current identity paper : identity / financial, not opened by documents.view');
        $this->assertStringNotContainsString('ID-OLD', \Tests\Support\ArchiveText::of($files), 'its history : OP_VERSIONS is refused for that category');
        $this->assertArrayNotHasKey($id, $this->index($files));
        $this->assertSame('DIPLOMA-OLD', $files[$this->index($files)[$dip]['file']], 'a standard document\'s history : allowed');
        $this->assertNotContains("document_versions#$id", $this->built['delivered_documents'], 'never recorded as delivered : its own rule runs BEFORE the gate');
        $this->assertFalse(ArchiveConformity::documentsWithdrawn($this->company, $hr, ['delivered_documents' => $this->built['delivered_documents']]), 'so the archive stays downloadable');
    }

    public function test_a_version_whose_history_right_is_lost_after_the_build_is_refused_at_download(): void
    {
        $id = $this->version('member_document', $this->idCard, 1, 'ID-OLD');
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test'], 'core.documents:personal_files' => ['decision' => 'owner, test']]]);
        $hr = $this->member(['documents.view', 'documents.view_confidential']);
        $this->assertSame('ID-OLD', $this->archive($hr)[$this->index($this->archive($hr))[$id]['file']]);
        $kept = ['delivered_documents' => $this->built['delivered_documents']];
        $this->assertFalse(ArchiveConformity::documentsWithdrawn($this->company, $hr, $kept));
        // the confidential right is withdrawn : the parent's domain (documents.view) still opens, the history no longer does
        $role = CompanyRole::find($this->company->memberships()->where('user_id', $hr->id)->value('company_role_id'));
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['documents.view'])->pluck('id'));
        $this->assertTrue(ArchiveConformity::documentsWithdrawn($this->company, $hr->fresh(), $kept), 'refused at download');
    }

    /**
     * ADR-974.8 — the download re-checks every version in ONE evaluation (batched reads, a memo for that check only) :
     * it decides exactly as each version checked alone, whatever is shared between them (subject, type, parent).
     */
    public function test_one_evaluation_over_many_versions_decides_exactly_as_each_alone(): void
    {
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test'], 'core.documents:personal_files' => ['decision' => 'owner, test']]]);
        $hr = $this->member(['documents.view']); // diplomas' history : yes ; identity papers' history : no
        $other = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $other->id, 'role' => 'user', 'company_role_id' => CompanyRole::where('company_id', $this->company->id)->where('key', 'emp')->value('id')]);
        $otherDiploma = DB::table('member_documents')->insertGetId(['company_id' => $this->company->id, 'user_id' => $other->id, 'document_subject_type' => 'user', 'document_subject_id' => $other->id,
            'document_type_id' => $this->type('diploma'), 'file_name' => 'd2.pdf', 'mime_type' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()]
            + $this->file("documents/{$this->company->id}/d2.pdf", 'D2'));
        $diploma = $this->version('member_document', $this->diploma, 1, 'DIP-OLD');
        $diploma2 = $this->version('member_document', $this->diploma, 2, 'DIP-OLDER');
        $idCard = $this->version('member_document', $this->idCard, 1, 'ID-OLD');
        $theirs = $this->version('member_document', $otherDiploma, 1, 'D2-OLD', ['subject_type' => 'user', 'subject_id' => $other->id]);
        $gone = $this->version('member_document', $this->deposit('driving_license', 'parti.pdf', 'GONE'), 1, 'GONE-OLD');
        DB::table('member_documents')->where('id', DB::table('document_versions')->where('id', $gone)->value('documentable_id'))->delete();

        $alone = fn (User $u, array $ids) => collect($ids)->map(fn ($id) => VersionAccess::refusalById($this->company, $u, $id))->first(fn ($r) => $r !== null);
        foreach ([
            'same subject and type, several versions' => [$hr, [$diploma, $diploma2]],
            'another TYPE after an allowed one' => [$hr, [$diploma, $idCard]],
            'another PARENT, deleted, after an existing one' => [$hr, [$diploma, $gone]],
            'another SUBJECT after an allowed one (the person themself)' => [$this->person, [$diploma, $theirs]],
            'every receivable' => [$this->owner, [$diploma, $diploma2, $idCard, $theirs]],
        ] as $case => [$holder, $ids]) {
            $this->assertSame($alone($holder, $ids), VersionAccess::firstRefusal($this->company, $holder, $ids), $case);
        }
        $this->assertNotNull($alone($hr, [$idCard]));
        $this->assertNotNull($alone($hr, [$gone]));
        $this->assertNull($alone($this->owner, [$diploma, $diploma2, $idCard, $theirs]));
    }

    /** ADR-974.8 — the claims of one run share their reads : the people each version concerns stay exactly its own */
    public function test_the_people_a_version_concerns_are_the_same_with_a_shared_memo(): void
    {
        $other = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $other->id, 'role' => 'user', 'company_role_id' => CompanyRole::where('company_id', $this->company->id)->where('key', 'emp')->value('id')]);
        $otherEmployee = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Autre', 'last_name' => 'Personne', 'employee_number' => 'MAT-O', 'status' => 'active', 'hire_date' => '2024-06-01', 'user_id' => $other->id])->id;
        $otherDiploma = DB::table('member_documents')->insertGetId(['company_id' => $this->company->id, 'user_id' => $other->id, 'document_subject_type' => 'user', 'document_subject_id' => $other->id,
            'document_type_id' => $this->type('diploma'), 'file_name' => 'd2.pdf', 'mime_type' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()]
            + $this->file("documents/{$this->company->id}/d2.pdf", 'D2'));
        $ids = [
            $this->version('member_document', $this->diploma, 1, 'A1'),
            $this->version('member_document', $otherDiploma, 1, 'B1', ['subject_type' => 'user', 'subject_id' => $other->id]),
            $this->version('member_document', $this->idCard, 1, 'A2'),
            $this->version('company_document', $this->kbis, 1, 'K1'),
        ];
        $rows = DB::table('document_versions')->whereIn('id', $ids)->orderBy('id')->get();
        $memo = new \ArrayObject;
        $shared = $rows->map(fn ($v) => VersionAccess::employees($this->company, $v, $memo))->all();
        $alone = $rows->map(fn ($v) => VersionAccess::employees($this->company, $v))->all();
        $this->assertSame($alone, $shared);
        $this->assertSame([[$this->employee], [$otherEmployee], [$this->employee], []], $shared, 'each version : its own people');
    }

    public function test_a_version_pointing_to_another_companys_document_is_never_receivable(): void
    {
        $other = Company::create(['name' => 'Autre', 'slug' => 'autre-v', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $foreign = DB::table('company_documents')->insertGetId(['company_id' => $other->id, 'document_type_id' => $this->type('kbis'), 'file_name' => 'k.pdf', 'mime_type' => 'application/pdf', 'uploaded_by' => $this->owner->id,
            'created_at' => now(), 'updated_at' => now()] + $this->file("documents/{$other->id}/k.pdf", 'OTHER-KBIS', false));
        $v = $this->version('company_document', $foreign, 1, 'CROSS-TENANT');
        $this->assertSame(\App\Core\DataExtract\DocumentGate::UNKNOWN, VersionAccess::refusalById($this->company, $this->owner, $v), 'its own rule, without the gate');
        $files = $this->archive();
        $this->assertArrayNotHasKey($v, $this->index($files));
        $this->assertStringNotContainsString('CROSS-TENANT', \Tests\Support\ArchiveText::of($files));
    }

    public function test_a_folded_version_is_receivable_only_as_the_historical_subject_the_fold_recorded(): void
    {
        $meta = fn (array $h) => ['metadata' => json_encode(['archived_from' => 'subject_transition', 'folded_member_document_id' => 99, 'historical_subject' => $h])];
        $folded = $this->version('member_document', $this->diploma, 1, 'FOLDED-OLD', $meta(['type' => 'employee', 'id' => $this->employee]));
        $subjects = fn () => VersionAccess::subjects($this->company, 'member_documents', DB::table('member_documents')->where('id', $this->diploma)->first(), DB::table('document_versions')->where('id', $folded)->first());
        $this->assertEquals([DocumentSubject::user($this->person->id), DocumentSubject::employee($this->employee)], $subjects(), 'the account AND the recorded HR record');
        $this->assertSame('FOLDED-OLD', $this->archive()[$this->index($this->archive())[$folded]['file']]);

        // the link changes after the fold, a NEW record is linked to the account : the recorded subject stays, never today's link
        Employee::whereKey($this->employee)->update(['user_id' => null]);
        $other = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Autre', 'last_name' => 'Fiche', 'employee_number' => 'MAT-W', 'status' => 'active', 'hire_date' => '2025-01-01', 'user_id' => $this->person->id])->id;
        $this->assertEquals([DocumentSubject::user($this->person->id), DocumentSubject::employee($this->employee)], $subjects());
        $this->assertNotContains(DocumentSubject::employee($other), $subjects(), 'the record linked today is not its origin');
        $this->assertSame('FOLDED-OLD', $this->archive()[$this->index($this->archive())[$folded]['file']]);

        // the historical record is deleted : its provenance can no longer be shown — refused, nothing revealed
        Employee::whereKey($this->employee)->delete();
        $this->assertNull($subjects());
        $files = $this->archive();
        $this->assertArrayNotHasKey($folded, $this->index($files));
        $this->assertStringNotContainsString('FOLDED-OLD', \Tests\Support\ArchiveText::of($files));

        // a recorded account no longer member of the company, or an unknown kind : refused too
        $gone = $this->version('member_document', $this->idCard, 1, 'GONE-ACCOUNT', $meta(['type' => 'user', 'id' => User::factory()->create()->id]));
        $odd = $this->version('member_document', $this->idCard, 2, 'ODD-KIND', $meta(['type' => 'vehicle', 'id' => 1]));
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test'], 'core.documents:personal_files' => ['decision' => 'owner, test']]]);
        $index = $this->index($this->archive());
        $this->assertArrayNotHasKey($gone, $index);
        $this->assertArrayNotHasKey($odd, $index);

        // a version naming another subject than its document, without a fold : contradictory — refused
        $contra = $this->version('member_document', $this->diploma, 2, 'ODD-SUBJECT', ['subject_type' => 'employee', 'subject_id' => $other]);
        $this->assertArrayNotHasKey($contra, $this->index($this->archive()));
    }

    public function test_a_fold_recorded_without_its_historical_subject_refuses_every_unreferenced_version_of_that_document(): void
    {
        $legacy = $this->version('member_document', $this->diploma, 1, 'LEGACY-FOLD', ['metadata' => json_encode(['archived_from' => 'subject_transition', 'folded_member_document_id' => 99])]);
        $plain = $this->version('member_document', $this->diploma, 2, 'PLAIN-BUT-MIXED');
        $kept = $this->version('member_document', $this->idCard, 1, 'OTHER-DOCUMENT');
        config(['data_extract.exposure' => ['core.documents:documents' => ['decision' => 'owner, test'], 'core.documents:personal_files' => ['decision' => 'owner, test']]]);
        $files = $this->archive();
        $index = $this->index($files);
        $this->assertArrayNotHasKey($legacy, $index, 'its origin is not provable : never reconstructed from today\'s link');
        $this->assertArrayNotHasKey($plain, $index, 'which subject it concerned is no longer provable either');
        $this->assertSame('OTHER-DOCUMENT', $files[$index[$kept]['file']], 'another document\'s history is untouched');
        $this->assertStringNotContainsString('LEGACY-FOLD', \Tests\Support\ArchiveText::of($files));
        $this->assertSame(['archived_from' => 'subject_transition', 'folded_member_document_id' => 99], json_decode(DB::table('document_versions')->where('id', $legacy)->value('metadata'), true), 'the historical row is never completed (decoded : a JSON column may re-serialise)');
    }

    public function test_successive_folds_keep_the_origin_and_a_legacy_history_stays_unreferenced(): void
    {
        $fold = new \ReflectionMethod(\App\Core\Documents\Services\PersonDocumentContinuity::class, 'foldDocument');
        $c = $this->company->id;
        $doc = function (string $subjectType, int $subjectId, string $content) use ($c) {
            return \App\Core\Documents\MemberDocument::create(['company_id' => $c, 'user_id' => $subjectType === 'user' ? $subjectId : null, 'document_subject_type' => $subjectType, 'document_subject_id' => $subjectId,
                'document_type_id' => $this->type('driving_license'), 'file_name' => "$content.pdf", 'mime_type' => 'application/pdf', 'uploaded_by' => $this->owner->id, 'published_state' => 'published']
                + $this->file("documents/$c/".Str::random(8).'.pdf', $content));
        };
        $e2 = Employee::create(['company_id' => $c, 'first_name' => 'Deux', 'last_name' => 'Fiche', 'employee_number' => 'MAT-2', 'status' => 'active', 'hire_date' => '2025-01-01'])->id;

        // the HR record's document, with a version of its own, folds into the account's ; then the account's into a second record's
        $a = $doc('employee', $this->employee, 'A-CURRENT');
        $aOld = $this->version('member_document', $a->id, 1, 'A-OLD', ['subject_type' => 'employee', 'subject_id' => $this->employee]);
        $b = $doc('user', $this->person->id, 'B-CURRENT');
        $fold->invoke(null, $a, $b);
        $c2 = $doc('employee', $e2, 'C-CURRENT');
        $fold->invoke(null, $b->fresh(), $c2);

        $history = \App\Core\Documents\DocumentVersion::where('documentable_id', $c2->id)->where('documentable_type', $c2->getMorphClass())->get()->keyBy('file_name');
        $this->assertSame(['id' => $this->employee, 'type' => 'employee'], self::sorted(\App\Core\Documents\DocumentVersion::find($aOld)->metadata['historical_subject']), 'the origin survives the second fold');
        $this->assertSame(['id' => $this->employee, 'type' => 'employee'], self::sorted($history['A-CURRENT.pdf']->metadata['historical_subject']));
        $this->assertSame(['id' => $this->person->id, 'type' => 'user'], self::sorted($history['B-CURRENT.pdf']->metadata['historical_subject']));
        $moved = \App\Core\Documents\DocumentVersion::find($aOld);
        $this->assertSame([$c2->id, 'employee', $e2], [(int) $moved->documentable_id, $moved->subject_type, (int) $moved->subject_id], 'moved twice ; the current subject is the last one');

        // an incoming history holding a fold recorded before ADR-974.7 : nothing is stamped, its origin stays unprovable
        $d = $doc('user', $this->owner->id, 'D-CURRENT');
        $dOld = $this->version('member_document', $d->id, 1, 'D-LEGACY', ['subject_type' => 'user', 'subject_id' => $this->owner->id, 'metadata' => json_encode(['archived_from' => 'subject_transition'])]);
        $dPlain = $this->version('member_document', $d->id, 2, 'D-PLAIN', ['subject_type' => 'user', 'subject_id' => $this->owner->id]);
        $target = $doc('employee', $this->employee, 'TARGET'); // A was folded away : its slot is free
        $fold->invoke(null, $d, $target);
        $this->assertArrayNotHasKey('historical_subject', \App\Core\Documents\DocumentVersion::find($dOld)->metadata ?? []);
        $this->assertArrayNotHasKey('historical_subject', \App\Core\Documents\DocumentVersion::find($dPlain)->metadata ?? []);
        $this->assertTrue(\App\Core\Documents\Services\PersonDocumentContinuity::unreferencedFold(\App\Core\Documents\DocumentVersion::find($dOld)->metadata));
    }

    public function test_a_delivered_version_is_refused_at_download_once_its_authorisation_is_gone(): void
    {
        $v = $this->version('member_document', $this->diploma, 1, 'DIPLOMA-OLD');
        $this->archive();
        $manifest = ['files' => [['path' => 'documents/index.csv']], 'document_provenance' => $this->built['document_provenance'], 'delivered_documents' => $this->built['delivered_documents']]; // as kept with the export
        $this->assertContains("document_versions#$v", $manifest['delivered_documents']);
        $this->assertFalse(ArchiveConformity::documentsWithdrawn($this->company, $this->owner, $manifest));
        $this->assertFalse(ArchiveConformity::documentsWithdrawn($this->company, $this->owner, ['delivered_documents' => ["member_documents#{$this->diploma}"]]), 'an older archive without versions : unchanged');
        $this->assertFalse(ArchiveConformity::provenanceUnproven($manifest));

        DB::table('member_documents')->where('id', $this->diploma)->delete();
        $this->assertTrue(ArchiveConformity::documentsWithdrawn($this->company, $this->owner, $manifest), 'its parent is gone : refused');
        $this->assertTrue(ArchiveConformity::documentsWithdrawn($this->company, $this->owner, ['delivered_documents' => ['document_versions#999999']]), 'an unknown version : refused');
    }

    public function test_a_multi_volume_extraction_carries_the_versions_in_its_volumes_and_its_index(): void
    {
        $versions = [];
        for ($n = 1; $n <= 6; $n++) {
            $versions[$n] = $this->version('company_document', $this->kbis, $n, str_repeat("KBIS-V$n-", 400));
        }
        $lock = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(8).'/generation.lock';
        config(['company_lifecycle.export.machine_lock' => $lock, 'company_lifecycle.export.volume_target_bytes' => 4000, 'queue.default' => 'database',
            'data_extract.temp_root' => sys_get_temp_dir().'/leezr-test-xtmp-'.Str::random(8)]);
        \App\Core\DataExtract\ExtractCapacity::$freeSpace = fn () => (float) PHP_INT_MAX;
        try {
            $e = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::PENDING, 'disk' => 'local', 'dispatch_token' => 'v3']);
            app(\App\Modules\Core\DataExport\CompanyDataExportService::class)->deliver($e->id, 'v3');
            $e->refresh();
            $this->assertContains($e->status, CompanyDataExport::AVAILABLE);
            $volumes = \App\Core\DataExport\CompanyDataExportVolume::where('company_data_export_id', $e->id)->where('role', 'data')->orderBy('number')->get();
            $this->assertGreaterThan(1, $volumes->count(), 'several volumes');
            $where = [];
            foreach ($volumes as $vol) {
                $zip = new ZipArchive;
                $zip->open(Storage::disk('local')->path($vol->path));
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    if (str_starts_with($name = $zip->getNameIndex($i), 'documents/versions/')) {
                        $where[$name] = [$vol->number, $zip->getFromIndex($i)];
                    }
                }
                $zip->close();
            }
            $index = \App\Core\DataExport\CompanyDataExportVolume::where('company_data_export_id', $e->id)->where('role', 'index')->sole();
            $zip = new ZipArchive;
            $zip->open(Storage::disk('local')->path($index->path));
            $global = collect(explode("\n", trim((string) $zip->getFromName(\App\Core\DataExtract\ExtractManifest::CHECKSUMS))))
                ->mapWithKeys(fn ($l) => [explode('  ', $l, 2)[1] => explode('  ', $l, 2)[0]]);
            $zip->close();
            foreach ($versions as $n => $id) {
                $path = "documents/versions/company_document/{$this->kbis}/v$n-ancienne-v$n.pdf";
                $this->assertSame(str_repeat("KBIS-V$n-", 400), $where[$path][1] ?? null, "version $n in a volume");
                $this->assertSame(hash('sha256', str_repeat("KBIS-V$n-", 400)), $global[$path] ?? null, 'the index declares it with its digest');
            }
            $this->assertGreaterThan(1, max(array_column($where, 0)), 'beyond the first volume');
            $this->assertContains('document_versions#'.$versions[1], $e->manifest['delivered_documents'], 'kept with the export, re-checked at download');
        } finally {
            \App\Core\DataExtract\ExtractCapacity::$freeSpace = null;
            @unlink($lock);
            @rmdir(dirname($lock));
        }
    }

    public function test_the_locked_datasets_stay_closed(): void
    {
        $this->version('company_document', $this->kbis, 1, 'KBIS-OLD');
        $m = self::manifest($this->archive());
        $keys = array_column($m['datasets'], 'key');
        foreach (['workforce_payroll:payroll', 'workforce:acts', 'core.documents:protected_personal_files', 'workforce_discipline:discipline'] as $locked) {
            $this->assertSame([], array_filter($m['datasets'], fn ($d) => $d['key'] === $locked && ($d['status'] ?? '') === 'included'), "$locked never opened");
        }
        $this->assertContains('core.documents:documents', $keys);
        $this->assertSame(['core.documents:documents' => ['decision' => 'owner, test']], config('data_extract.exposure'), 'the exposure policy untouched');
    }

    public function test_the_copy_rejects_bytes_that_differ_in_size_from_the_record_before_anything_enters_the_archive(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'v9747');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);
        $sink = new ExtractSink($zip);
        $src = tempnam(sys_get_temp_dir(), 'v9747s');
        file_put_contents($src, 'twelve bytes');
        $this->assertNull($sink->verifiedFile($src, 'a.pdf', hash('sha256', 'twelve bytes'), 11));
        $this->assertNull($sink->lastDigest);
        $this->assertArrayNotHasKey('a.pdf', $sink->entries);
        $this->assertSame(12, $sink->verifiedFile($src, 'b.pdf', hash('sha256', 'twelve bytes'), 12));
        $this->assertSame(hash('sha256', 'twelve bytes'), $sink->lastDigest, 'the digest of the bytes copied');
        $zip->close();
        @unlink($zipPath);
        @unlink($src);
    }
}
