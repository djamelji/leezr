<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DocumentGate;
use App\Core\DataExtract\ExtractSink;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;
use ZipArchive;

/**
 * P1c-1 (ADR-966.19) — a document never loses the restrictions of the domain that produced it. Adversarial cases on
 * fictive data : every producer (contract, amendment, payslip, exit pay document, discipline letter), the vault copy,
 * typed and untyped deposits, protected papers, an unknown subject type (a future module that declared nothing), a copy
 * of an unknown original, cumulative claims, the twin company, the recipient who is the subject of a procedure, a team
 * manager, the metadata and versions of withheld documents, and the download of old, revoked or no-longer-allowed archives.
 * The whole archive is searched for every forbidden content, not only the documents.
 */
class DataExtractDocumentProvenanceTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

    private Company $company;

    private User $owner;

    /** @var array<string, int> */
    private array $doc = [];

    private int $subject;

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
        [$this->company, $this->owner, $this->doc, $this->subject] = $this->seedCompany('Provenance', 'PRV');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function open(array $keys): void
    {
        config(['data_extract.exposure' => array_fill_keys(['core.documents:documents', ...$keys], ['decision' => 'owner, test'])]);
    }

    private function file(int $c, string $path, string $content): array
    {
        Storage::disk('local')->put($path, $content);

        return ['file_path' => $path, 'file_sha256' => hash('sha256', $content), 'file_size_bytes' => strlen($content)];
    }

    private function generated(int $c, int $owner, string $subjectType, int $subjectId, string $content, array $extra = []): int
    {
        static $n = 0;
        $n++;

        $tpl = DB::table('document_templates')->where('company_id', $c)->value('id') ?? DB::table('document_templates')->insertGetId(['company_id' => $c, 'code' => "tpl$c", 'name' => 'Modèle',
            'subject_type' => 'employee', 'body_html' => '<p></p>', 'variables_schema' => '[]', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('generated_documents')->insertGetId(['company_id' => $c, 'document_template_id' => $tpl, 'generation_snapshot' => '{}', 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'generated_by' => $owner, 'generated_at' => now(),
            'template_version' => 1, 'created_at' => now(), 'updated_at' => now()] + array_diff_key($this->file($c, "documents/generated/$c/g$n.pdf", $content), ['file_sha256' => 1]) + $extra);
    }

    private function deposit(int $c, ?string $type, int $userId, string $name, string $content): int
    {
        static $n = 0;
        $n++;

        return DB::table('member_documents')->insertGetId(['company_id' => $c, 'user_id' => $userId, 'document_subject_type' => 'user', 'document_subject_id' => $userId,
            'document_type_id' => $type ? DB::table('document_types')->where('code', $type)->value('id') : null, 'file_name' => $name, 'mime_type' => 'application/pdf',
            'created_at' => now(), 'updated_at' => now()] + $this->file($c, "documents/$c/m$n.pdf", $content));
    }

    /** @return array{0: Company, 1: User, 2: array<string, int>, 3: int} */
    private function seedCompany(string $name, string $m): array
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $co = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $c = $co->id;
        $owner = User::factory()->create(['first_name' => "Olga $m", 'last_name' => 'Owner']);
        $co->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $person = User::factory()->create();
        // a non-owner member always holds a company role (MySQL trigger, ADR « membership role ») : an ordinary one
        $co->memberships()->create(['user_id' => $person->id, 'role' => 'user', 'company_role_id' => CompanyRole::create(['company_id' => $c, 'key' => "employee-$m", 'name' => 'Employé', 'is_administrative' => false])->id]);
        $e = Employee::create(['company_id' => $c, 'first_name' => 'Émile', 'last_name' => "Sujet $m", 'employee_number' => "MAT-$m", 'status' => 'active', 'hire_date' => '2024-06-01', 'user_id' => $person->id]);
        $contract = DB::table('workforce_employment_contracts')->insertGetId(['company_id' => $c, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2024-06-01'] + $at);
        $amendment = DB::table('workforce_contract_amendments')->insertGetId(['company_id' => $c, 'contract_id' => $contract, 'employee_id' => $e->id, 'type' => 'salary', 'effective_date' => '2026-03-01', 'status' => 'applied', 'changes' => '[]'] + $at);
        $d = [];
        $d['company'] = DB::table('company_documents')->insertGetId(['company_id' => $c, 'document_type_id' => DB::table('document_types')->where('code', 'kbis')->value('id'), 'file_name' => "kbis-$m.pdf", 'mime_type' => 'application/pdf', 'uploaded_by' => $owner->id] + $at
            + $this->file($c, "documents/$c/kbis-$m.pdf", "COMPANY-KBIS-$m"));
        $d['id_card'] = $this->deposit($c, 'id_card', $person->id, "carte-$m.pdf", "ID-CARD-$m");
        $d['medical'] = $this->deposit($c, 'medical_certificate', $person->id, "arret-maladie-$m.pdf", "MEDICAL-$m");
        $d['untyped'] = $this->deposit($c, null, $person->id, "inconnu-$m.pdf", "UNTYPED-$m");
        $d['contract'] = $this->generated($c, $owner->id, 'contract', $contract, "CONTRACT-SALARY-$m");
        $d['amendment'] = $this->generated($c, $owner->id, 'contract_amendment', $amendment, "AMENDMENT-SALARY-$m");
        $d['future'] = $this->generated($c, $owner->id, 'future_thing', 1, "FUTURE-MODULE-$m");
        $d['letter'] = $this->generated($c, $owner->id, 'employee', $e->id, "DISCIPLINE-LETTER-$m");
        $case = DB::table('workforce_discipline_cases')->insertGetId(['company_id' => $c, 'employee_id' => $e->id, 'status' => 'decided', 'origin' => 'manual', 'opened_by' => $owner->id, 'path' => 'standard', 'summary' => "Faits $m"] + $at);
        DB::table('workforce_discipline_case_documents')->insert(['company_id' => $c, 'case_id' => $case, 'kind' => 'letter', 'generated_document_id' => $d['letter'], 'path' => "discipline/$c/l.pdf", 'name' => 'lettre.pdf', 'sha256' => hash('sha256', 'lettre'), 'uploaded_by' => $owner->id, 'created_at' => now()]);
        $d['receipt'] = $this->generated($c, $owner->id, 'employee', $e->id, "EXIT-RECEIPT-PAY-$m", ['metadata' => json_encode(['exit_document' => ['kind' => 'settlement_receipt']])]);
        $d['certificate'] = $this->generated($c, $owner->id, 'employee', $e->id, "WORK-CERTIFICATE-$m");
        DB::table('workforce_exit_documents')->insert(['company_id' => $c, 'employee_id' => $e->id, 'termination_date' => '2026-03-31', 'kind' => 'settlement_receipt', 'status' => 'open',
            'versions' => json_encode([['version' => 1, 'generated_document_id' => $d['receipt']]])] + $at);
        $d['copy'] = $this->deposit($c, 'work_contract', $person->id, "contrat-signe-$m.pdf", "CONTRACT-COPY-SALARY-$m");
        DB::table('generated_documents')->where('id', $d['contract'])->update(['member_document_id' => $d['copy']]);
        $d['orphan_copy'] = $this->deposit($c, 'diploma', $person->id, "copie-$m.pdf", "ORPHAN-COPY-$m");
        DB::table('generated_documents')->where('id', $d['future'])->update(['member_document_id' => $d['orphan_copy']]);
        DB::table('document_versions')->insert(['company_id' => $c, 'documentable_type' => 'member_document', 'documentable_id' => $d['medical'], 'version_no' => 1, 'file_name' => "ancien-arret-$m.pdf",
            'file_path' => "documents/$c/old.pdf", 'source' => 'upload', 'created_at' => now()]);

        return [$co, $owner, $d, $e->id];
    }

    private function member(string $key, array $permissions, ?int $employeeOf = null, bool $admin = true): User
    {
        $u = $employeeOf ? User::find(Employee::find($employeeOf)->user_id) : User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => $key, 'name' => $key, 'is_administrative' => $admin]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id'));
        $this->company->memberships()->updateOrCreate(['user_id' => $u->id], ['role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    /** @return array<string, string> */
    private function archive(?User $recipient = null): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => ($recipient ?? $this->owner)->id]);
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = ['__guarded' => json_encode($result['guarded'])];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        \Tests\Support\ExtractContract::assertConforms($out); // P1c-3 bis : the contract v2 on every archive built

        return $out;
    }

    private function assertAbsent(array $files, array $markers, string $why): void
    {
        $all = \Tests\Support\ArchiveText::of($files);
        foreach ($markers as $marker) {
            $this->assertStringNotContainsString($marker, $all, "$why : « $marker » nowhere in the archive");
        }
    }

    /** classification, claims and unknown origins, as the gate sees them */
    public function test_every_producer_is_claimed_and_unknown_origins_are_refused(): void
    {
        $this->open([]);
        $sink = new ExtractSink(new ZipArchive);
        $sink->holderId = $this->owner->id;
        $gate = DocumentGate::for($this->company, $sink);
        $d = $this->doc;
        $this->assertSame(['core.documents:documents'], $gate->claimants('company_documents', $d['company']));
        $this->assertSame(['core.documents:identity_files'], $gate->claimants('member_documents', $d['id_card']), 'ADR-982 (O1) : identity / financial, its own rule');
        $this->assertSame(['core.documents:protected_personal_files'], $gate->claimants('member_documents', $d['medical']));
        $this->assertSame([], $gate->claimants('member_documents', $d['untyped']), 'a deposit without a type is claimed by nobody');
        $this->assertSame(['workforce_contract:compensation'], $gate->claimants('generated_documents', $d['contract']));
        $this->assertSame(['workforce_contract:compensation'], $gate->claimants('generated_documents', $d['amendment']));
        $this->assertSame([], $gate->claimants('generated_documents', $d['future']), 'a future module that declared nothing');
        $this->assertEqualsCanonicalizing(['workforce:hr_details', 'workforce_discipline:discipline'], $gate->claimants('generated_documents', $d['letter']), 'cumulative claims');
        $this->assertEqualsCanonicalizing(['workforce:hr_details', 'workforce:exit_pay'], $gate->claimants('generated_documents', $d['receipt']));
        $this->assertSame(['workforce:hr_details'], $gate->claimants('generated_documents', $d['certificate']));
        $this->assertEqualsCanonicalizing(['core.documents:personal_files', 'workforce_contract:compensation'], $gate->claimants('member_documents', $d['copy']), 'the vault copy carries its original\'s claims');
        $this->assertNull($gate->claimants('member_documents', $d['orphan_copy']), 'the copy of an unknown original is of unknown origin');
        foreach (['untyped', 'orphan_copy'] as $k) {
            $this->assertSame(DocumentGate::UNKNOWN, $gate->refusal('member_documents', $d[$k]));
        }
        $this->assertSame(DocumentGate::UNKNOWN, $gate->refusal('generated_documents', $d['future']));
    }

    /** option A : the owner's archive keeps ordinary documents ; every locked domain's document is withheld, with its metadata */
    public function test_the_owner_gets_ordinary_documents_and_never_a_locked_domains_document(): void
    {
        $this->open([]);
        $files = $this->archive();
        foreach (['COMPANY-KBIS-PRV', 'ID-CARD-PRV', 'WORK-CERTIFICATE-PRV'] as $ok) {
            $this->assertStringContainsString($ok, \Tests\Support\ArchiveText::of($files), "$ok delivered");
        }
        $this->assertAbsent($files, ['MEDICAL-PRV', 'UNTYPED-PRV', 'CONTRACT-SALARY-PRV', 'AMENDMENT-SALARY-PRV', 'FUTURE-MODULE-PRV', 'DISCIPLINE-LETTER-PRV', 'EXIT-RECEIPT-PAY-PRV',
            'CONTRACT-COPY-SALARY-PRV', 'ORPHAN-COPY-PRV', 'arret-maladie', 'inconnu-PRV', 'contrat-signe', 'copie-PRV', 'ancien-arret', 'TWIN'], 'option A');
        $manifest = json_decode($files['manifest.json'], true);
        $this->assertSame('complete', $manifest['outcome'], 'decided withholdings are declared exclusions');
        $reasons = array_column($manifest['exclusions'], 'reason', 'what');
        // ADR-966.25 : one generic line, no count, no reason per domain (a count could reveal a confidential file)
        $this->assertCount(1, array_filter($manifest['exclusions'], fn ($e) => ($e['code'] ?? '') === 'documents_withheld'));
        $this->assertSame(__('dataExtract.exclusions.documents_withheld.reason'), array_column($manifest['exclusions'], 'reason', 'code')['documents_withheld']);
        $this->assertSame([], array_filter(array_keys($reasons), fn ($w) => preg_match('/\d+ document/', $w)), 'never a count');
        foreach ($manifest['exclusions'] as $x) {
            if (str_contains($x['what'], 'document file(s)')) {
                $this->assertDoesNotMatchRegularExpression('/discipline|contract|compensation|exit|medical|PRV/i', $x['what'].' '.$x['reason'], 'the withholding never names the domain nor the person');
            }
        }
    }

    /** once a domain is opened, its documents follow its rights : permission, whole-company perimeter, never about oneself */
    public function test_opened_domains_follow_their_rights_never_about_the_recipient(): void
    {
        $this->open(['workforce_contract:compensation', 'workforce_discipline:discipline', 'workforce:exit_pay']);
        $owner = $this->archive();
        foreach (['CONTRACT-SALARY-PRV', 'AMENDMENT-SALARY-PRV', 'CONTRACT-COPY-SALARY-PRV', 'DISCIPLINE-LETTER-PRV', 'EXIT-RECEIPT-PAY-PRV'] as $ok) {
            $this->assertStringContainsString($ok, \Tests\Support\ArchiveText::of($owner), "$ok delivered to the owner once its domain is opened");
        }
        $this->assertContains('workforce_contract:compensation', json_decode($owner['__guarded'], true), 'its domain is re-checked at download');
        $this->assertAbsent($owner, ['MEDICAL-PRV', 'FUTURE-MODULE-PRV', 'UNTYPED-PRV', 'ORPHAN-COPY-PRV'], 'still closed or unknown');

        // an exceptional recipient without the business permissions : only what its rights open
        $plain = $this->archive($this->member('plain', ['documents.view']));
        // ADR-982 (O1) : an identity card needs the application's confidential right, documents.view alone never opens it
        $this->assertStringNotContainsString('ID-CARD-PRV', \Tests\Support\ArchiveText::of($plain));
        $this->assertStringContainsString('ID-CARD-PRV', \Tests\Support\ArchiveText::of($this->archive($this->member('confidential', ['documents.view', 'documents.view_confidential']))));
        $this->assertAbsent($plain, ['CONTRACT-SALARY-PRV', 'DISCIPLINE-LETTER-PRV', 'EXIT-RECEIPT-PAY-PRV', 'WORK-CERTIFICATE-PRV'], 'no business permission');

        // a team manager with the pay right : the domain needs the whole company
        $team = $this->archive($this->member('team', ['documents.view', 'workforce.view', 'workforce.compensation_read']));
        $this->assertAbsent($team, ['CONTRACT-SALARY-PRV', 'EXIT-RECEIPT-PAY-PRV'], 'team perimeter');

        // the discipline officer who is the subject of the procedure : never their own letter (said as a permission)
        $officer = $this->archive($this->member('officer', ['documents.view', 'workforce.view', 'workforce.view_all', 'workforce_discipline.view'], $this->subject));
        $this->assertAbsent($officer, ['DISCIPLINE-LETTER-PRV'], 'never about the recipient');
        $this->assertStringNotContainsString('about you', strtolower($officer['manifest.json']));
        $other = $this->archive($this->member('officer2', ['documents.view', 'workforce.view', 'workforce.view_all', 'workforce_discipline.view']));
        $this->assertStringContainsString('DISCIPLINE-LETTER-PRV', \Tests\Support\ArchiveText::of($other), 'another officer receives it');
    }

    /** the download re-checks the inherited domains ; an archive without provenance is refused ; a revoked one stays refused */
    public function test_download_of_old_revoked_or_no_longer_allowed_archives(): void
    {
        $this->open(['workforce_contract:compensation']);
        $as = fn (User $u) => tap($this->leaveBrowser(), fn () => $this->app['auth']->forgetGuards())->actingAs($u, 'web')->withHeaders(['X-Company-Id' => $this->company->id, 'X-Locale' => 'fr']);
        $mk = function (array $manifest, ?int $recipient = null, string $status = CompanyDataExport::READY) {
            Storage::disk('local')->put($path = "company-exports/{$this->company->id}/fixture/x.zip", 'zip');
            $e = CompanyDataExport::forceCreate(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $recipient, 'status' => $status,
                'disk' => 'local', 'path' => $path, 'size_bytes' => 3, 'origin' => $recipient ? CompanyDataExport::ORIGIN_EXCEPTIONAL : 'company', 'expires_at' => now()->addDay(), 'manifest' => $manifest]);
            $this->publishSingleVolume($e); // as the builder publishes it (ADR-974.4, 974.8)

            return $e;
        };
        $docs = ['files' => [['path' => 'documents/index.csv']]];

        $old = $mk($docs + ['guarded_datasets' => ['core.documents:documents']]);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$old->id}/download")->assertForbidden()->assertJsonPath('reason', 'regeneration_required');
        $this->assertTrue(DB::table('company_audit_logs')->where('company_id', $this->company->id)->where('metadata', 'like', '%refused_provenance%')->exists());
        $this->assertSame(CompanyDataExport::READY, $old->fresh()->status, 'kept, never deleted nor altered');
        $noDocs = $mk(['files' => [['path' => 'members.csv']]]);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$noDocs->id}/download")->assertOk();

        $hr = $this->member('hr', ['documents.view', 'workforce.view', 'workforce.manage', 'workforce.compensation_read']);
        $recent = $mk($docs + ['document_provenance' => CompanyDataExportBuilder::DOCUMENT_PROVENANCE, 'dataset_rights' => CompanyDataExportBuilder::DATASET_RIGHTS, 'guarded_datasets' => ['core.documents:documents', 'workforce_contract:compensation']], $hr->id);
        $this->downloader($hr, $this->company->id)->get("/api/company/data-exports/{$recent->id}/download")->assertOk();
        CompanyRole::where('key', 'hr')->first()->permissions()->detach(CompanyPermission::where('key', 'workforce.compensation_read')->value('id'));
        $this->downloader($hr->fresh(), $this->company->id)->get("/api/company/data-exports/{$recent->id}/download")->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');

        $revoked = $mk($docs + ['document_provenance' => CompanyDataExportBuilder::DOCUMENT_PROVENANCE, 'dataset_rights' => CompanyDataExportBuilder::DATASET_RIGHTS], null, CompanyDataExport::REVOKED);
        $this->downloader($this->owner, $this->company->id)->get("/api/company/data-exports/{$revoked->id}/download")->assertStatus(410);
    }

    /** ADR-966.23 — retrieving a delivered archive is not a billing right ; only an exceptional export's active recipient */
    public function test_retrieval_is_not_a_billing_right(): void
    {
        $this->open([]);
        $as = fn (User $u) => tap($this->leaveBrowser(), fn () => $this->app['auth']->forgetGuards())->actingAs($u, 'web')->withHeaders(['X-Company-Id' => $this->company->id, 'X-Locale' => 'fr']);
        Storage::disk('local')->put($path = "company-exports/{$this->company->id}/fixture/y.zip", 'zip');
        $mk = fn (int $recipient, string $origin) => tap(CompanyDataExport::forceCreate(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $recipient,
            'status' => CompanyDataExport::READY, 'disk' => 'local', 'path' => $path, 'size_bytes' => 3, 'origin' => $origin, 'expires_at' => now()->addDay(),
            'manifest' => ['files' => [['path' => 'members.csv']], 'document_provenance' => CompanyDataExportBuilder::DOCUMENT_PROVENANCE, 'dataset_rights' => CompanyDataExportBuilder::DATASET_RIGHTS]]), fn ($e) => $this->publishSingleVolume($e));
        $reader = $this->member('reader', ['documents.view']); // no billing right
        $exceptional = $mk($reader->id, CompanyDataExport::ORIGIN_EXCEPTIONAL);
        $this->downloader($reader, $this->company->id)->get("/api/company/data-exports/{$exceptional->id}/download")->assertOk();
        $list = $as($reader)->getJson('/api/company/data-exports')->assertOk()->json();
        $this->assertSame([$exceptional->id], array_column($list['exports'], 'id'));
        $this->assertSame(['exports'], array_keys($list), 'no billing nor lifecycle data');
        $as($reader)->getJson('/api/company/lifecycle')->assertForbidden(); // the commercial state stays a billing right

        $notExceptional = $mk($reader->id, 'company');
        $this->downloader($reader, $this->company->id)->get("/api/company/data-exports/{$notExceptional->id}/download")->assertForbidden();

        $this->company->memberships()->where('user_id', $reader->id)->update(['suspended_at' => now()]);
        $this->downloader($reader->fresh(), $this->company->id)->get("/api/company/data-exports/{$exceptional->id}/download")->assertForbidden();
    }

    /** ADR-966.25 — every delivered document passes the gate again at download, with the rights and classification of now */
    public function test_delivered_documents_are_rechecked_one_by_one_at_download(): void
    {
        $this->open(['workforce_contract:compensation']);
        $hr = $this->member('hr2', ['documents.view', 'workforce.view', 'workforce.manage', 'workforce.compensation_read']);
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $hr->id]);
        $r = (new CompanyDataExportBuilder($this->company))->build($export);
        $this->assertContains('generated_documents#'.$this->doc['contract'], $r['delivered_documents']);
        $stored = CompanyDataExport::forceCreate(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $hr->id,
            'status' => CompanyDataExport::READY, 'disk' => 'local', 'path' => $r['path'], 'size_bytes' => $r['size'], 'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL,
            'expires_at' => now()->addDay(), 'manifest' => $r['manifest'] + ['guarded_datasets' => $r['guarded'], 'self_scopes' => $r['self_scopes'],
                'document_provenance' => $r['document_provenance'], 'dataset_rights' => $r['dataset_rights'], 'delivered_documents' => $r['delivered_documents']]]);
        $this->publishSingleVolume($stored);
        $get = fn () => $this->downloader($hr->fresh(), $this->company->id)->get("/api/company/data-exports/{$stored->id}/download");
        $get()->assertOk();

        // the template version the contract was rendered from is no longer provable : refused, though every right is unchanged
        $tpl = DB::table('generated_documents')->where('id', $this->doc['contract'])->value('document_template_id');
        DB::table('document_templates')->where('id', $tpl)->update(['version' => 2]);
        $get()->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');
        $this->assertTrue(DB::table('company_audit_logs')->where('metadata', 'like', '%refused_document%')->exists());
        DB::table('document_templates')->where('id', $tpl)->update(['version' => 1]);
        $get()->assertOk();

        // the recipient has since become the person a delivered disciplinary letter is about : never about the recipient
        // (a domain that declares it — their own contract stays legitimately theirs)
        $this->open(['workforce_contract:compensation', 'workforce_discipline:discipline']);
        $officer = $this->member('officer3', ['documents.view', 'workforce.view', 'workforce.view_all', 'workforce_discipline.view']);
        $r = (new CompanyDataExportBuilder($this->company))->build((new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $officer->id]));
        $this->assertContains('generated_documents#'.$this->doc['letter'], $r['delivered_documents']);
        $letterExport = CompanyDataExport::forceCreate(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'recipient_user_id' => $officer->id,
            'status' => CompanyDataExport::READY, 'disk' => 'local', 'path' => $r['path'], 'size_bytes' => $r['size'], 'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL,
            'expires_at' => now()->addDay(), 'manifest' => $r['manifest'] + ['guarded_datasets' => $r['guarded'], 'document_provenance' => $r['document_provenance'], 'dataset_rights' => $r['dataset_rights'],
                'delivered_documents' => $r['delivered_documents']]]); // no self_scopes fingerprint : the document re-check alone must refuse
        $this->publishSingleVolume($letterExport);
        $fetch = fn () => $this->downloader($officer->fresh(), $this->company->id)->get("/api/company/data-exports/{$letterExport->id}/download");
        $fetch()->assertOk();
        Employee::whereKey($this->subject)->update(['user_id' => $officer->id]);
        $fetch()->assertForbidden();
    }

    /** ADR-966.25 — an incomplete manifest, or documents built with an older provenance version, cannot be shown to comply */
    public function test_old_or_incomplete_manifests_are_never_downloaded(): void
    {
        $as = fn () => tap($this->leaveBrowser(), fn () => $this->app['auth']->forgetGuards())->actingAs($this->owner, 'web')->withHeaders(['X-Company-Id' => $this->company->id]);
        Storage::disk('local')->put('exports/z.zip', 'zip');
        $mk = fn (array $manifest) => CompanyDataExport::forceCreate(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::READY,
            'disk' => 'local', 'path' => 'exports/z.zip', 'size_bytes' => 3, 'origin' => 'company', 'expires_at' => now()->addDay(), 'manifest' => $manifest]);
        foreach ([['guarded_datasets' => []], ['files' => [['path' => 'documents/details/metadata.csv']], 'document_provenance' => 1]] as $manifest) {
            $this->downloader($this->owner, $this->company->id)->get('/api/company/data-exports/'.$mk($manifest)->id.'/download')->assertForbidden()->assertJsonPath('reason', 'regeneration_required');
        }
        // never offered as available : the list says « to regenerate » (no download button, the closure advises a new export)
        $this->assertSame(['regeneration_required'], array_unique(array_column($as()->getJson('/api/company/data-exports')->json('exports'), 'status')));
    }

    /** ADR-966.25 — a circular chain of copies proves nothing : unknown origin, never a wider right */
    public function test_circular_copies_are_of_unknown_origin(): void
    {
        $this->open([]);
        $a = $this->doc['id_card'];
        $b = DB::table('member_documents')->insertGetId(['company_id' => $this->company->id, 'user_id' => $this->owner->id, 'document_subject_type' => 'user', 'document_subject_id' => $this->owner->id,
            'document_type_id' => DB::table('document_types')->where('code', 'driving_license')->value('id'), 'file_name' => 'b.pdf', 'mime_type' => 'application/pdf',
            'file_path' => 'documents/x/b.pdf', 'file_size_bytes' => 1, 'parent_document_id' => $a, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('member_documents')->where('id', $a)->update(['parent_document_id' => $b]);
        // a dangling reference cannot exist : parent_document_id is a foreign key (the original's deletion is handled by the schema)
        $sink = new ExtractSink(new ZipArchive);
        $sink->holderId = $this->owner->id;
        $gate = DocumentGate::for($this->company, $sink);
        foreach ([$a, $b] as $id) {
            $this->assertSame(DocumentGate::UNKNOWN, $gate->refusal('member_documents', $id), "member_documents#$id");
        }

        // the original of a vault contract disappears : the copy is still the pay's (its type), never an ordinary paper
        DB::table('generated_documents')->where('id', $this->doc['contract'])->delete();
        $again = DocumentGate::for($this->company, tap(new ExtractSink(new ZipArchive), fn ($k) => $k->holderId = $this->owner->id));
        $this->assertContains('workforce_contract:compensation', $again->claimants('member_documents', $this->doc['copy']));
        $this->assertNotNull($again->refusal('member_documents', $this->doc['copy']), 'the pay stays closed (option A)');
    }
}
