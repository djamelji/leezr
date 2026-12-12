<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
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
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-4 (ADR-966) — document metadata, types, templates, versions, requests, campaigns, requirements, and electronic
 * signatures (requests, signers, evidence log, certificates, enrolments, the signed file itself, checked against its
 * recorded SHA-256) really in the archive ; never a token, challenge, raw cryptographic material, IP, OCR text, AI analysis,
 * Platform catalogue link, delivery error, an altered signed file, nor a twin company's row.
 */
class DataExtractDocumentsSignatureTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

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
        app()->setLocale('fr');
        $this->company = $this->seedCompany('Documentée', 'EXP');
        $twin = $this->seedCompany('Jumelle', 'TWIN');
        // EXP references a signed file registered (stored_files) to the twin : forbidden, never shipped, declared
        Storage::disk('local')->put('signed/twin-only.pdf', '%PDF belongs to TWIN only');
        DB::table('stored_files')->insert(['company_id' => $twin->id, 'disk' => 'local', 'path' => 'signed/twin-only.pdf',
            'path_hash' => \App\Core\Storage\StoredFile::hashOf('local', 'signed/twin-only.pdf'), 'size_bytes' => 25, 'category' => 'signature', 'purpose' => 'signed_document', 'created_at' => now(), 'updated_at' => now()]);
        $base = (array) DB::table('workforce_signature_requests')->where('company_id', $this->company->id)->first();
        unset($base['id']);
        DB::table('workforce_signature_requests')->insert(['signed_document_path' => 'signed/twin-only.pdf', 'signed_document_sha256' => null, 'metadata' => null] + $base);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCompany(string $name, string $m): Company
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $hr = User::factory()->create(['first_name' => "Rita $m", 'last_name' => 'RH']);
        DB::table('memberships')->insert(['user_id' => $hr->id, 'company_id' => $c->id, 'role' => 'owner'] + $at);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => "Doc $m", 'employee_number' => "E-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        $type = DB::table('document_types')->insertGetId(['company_id' => $c->id, 'code' => "permis-$m", 'scope' => 'member', 'label' => "Permis $m", 'requires_expiration' => true] + $at);
        Storage::disk('local')->put("docs/$m.pdf", "%PDF permis $m");
        $doc = DB::table('member_documents')->insertGetId(['company_id' => $c->id, 'document_subject_type' => 'employee', 'document_subject_id' => $e->id, 'document_type_id' => $type,
            'file_path' => "docs/$m.pdf", 'file_name' => "permis-$m.pdf", 'file_size_bytes' => 20, 'mime_type' => 'application/pdf', 'file_sha256' => str_repeat('b', 64), 'uploaded_by' => $hr->id,
            'expires_at' => '2027-01-31 00:00:00', 'ocr_text' => "OCR-SECRET-$m", 'ai_analysis' => json_encode(['note' => "IA-SECRET-$m"])] + $at);
        DB::table('document_versions')->insert(['company_id' => $c->id, 'documentable_type' => 'member_document', 'documentable_id' => $doc, 'version_no' => 1, 'file_path' => "docs/old-path-$m.pdf",
            'file_name' => "ancien-$m.pdf", 'file_sha256' => str_repeat('c', 64), 'uploaded_by' => $hr->id, 'created_at' => now()]);
        $req = DB::table('document_requests')->insertGetId(['company_id' => $c->id, 'document_subject_type' => 'employee', 'document_subject_id' => $e->id, 'document_type_id' => $type, 'status' => 'approved',
            'message' => "Merci de fournir votre permis $m", 'reviewer_id' => $hr->id, 'review_note' => "Conforme $m"] + $at);
        DB::table('document_request_events')->insert(['company_id' => $c->id, 'document_request_id' => $req, 'event' => 'approved', 'actor_id' => $hr->id, 'note' => "Validé $m",
            'metadata' => json_encode(['new_status' => 'approved', 'performed_by' => 4242, 'future_key' => "fk-$m"]), 'created_at' => now()]);
        $camp = DB::table('document_campaigns')->insertGetId(['company_id' => $c->id, 'document_type_id' => $type, 'name' => "Campagne permis $m", 'targeting' => json_encode(['all' => true]), 'created_by' => $hr->id] + $at);
        DB::table('document_campaign_recipients')->insert(['company_id' => $c->id, 'document_campaign_id' => $camp, 'document_subject_type' => 'employee', 'document_subject_id' => $e->id,
            'document_request_id' => $req, 'state' => 'sent', 'error' => "mail-error-$m"] + $at);
        $tpl = DB::table('document_templates')->insertGetId(['company_id' => $c->id, 'platform_template_id' => null, 'code' => "contrat-$m", 'name' => "Contrat $m", 'subject_type' => 'employee',
            'body_html' => "<p>Contrat {{name}} $m</p>", 'variables_schema' => json_encode([]), 'metadata' => json_encode(['contract_type' => 'cdi', 'origin_platform_id' => 777])] + $at);
        DB::table('requirements')->insert(['company_id' => $c->id, 'target_kind' => 'document', 'document_type_id' => $type, 'source' => 'company', 'effect' => 'required', 'reason' => "Conduite $m"] + $at);
        // signatures : one signed file intact, one altered on disk (never shipped)
        $gen = DB::table('generated_documents')->insertGetId(['company_id' => $c->id, 'document_template_id' => $tpl, 'template_version' => 1, 'subject_type' => 'employee', 'subject_id' => $e->id,
            'generated_by' => $hr->id, 'generated_at' => now(), 'file_path' => "gen/$m.pdf", 'generation_snapshot' => json_encode(['salary' => "SNAPSHOT-PAY-$m"])] + $at);
        $dir = "documents/signed/{$c->id}"; // the tenant convention : ownership provable without a registry entry
        Storage::disk('local')->put("$dir/$m-ok.pdf", "%PDF signed $m");
        Storage::disk('local')->put("$dir/$m-bad.pdf", "%PDF tampered $m");
        Storage::disk('local')->put("shared/$m-unproven.pdf", "%PDF unproven $m"); // neither registered nor under the company : never shipped
        $sig = fn (string $file, ?string $sha) => DB::table('workforce_signature_requests')->insertGetId(['company_id' => $c->id, 'generated_document_id' => $gen, 'subject_type' => 'employee',
            'subject_id' => $e->id, 'document_sha256' => str_repeat('d', 64), 'initiator_id' => $hr->id, 'provider' => 'native', 'signature_level' => 'advanced', 'status' => 'completed',
            'signed_document_path' => $file, 'signed_document_sha256' => $sha, 'metadata' => json_encode(['signature_format' => 'pades'])] + $at);
        $ok = $sig("$dir/$m-ok.pdf", hash('sha256', "%PDF signed $m"));
        $sig("$dir/$m-bad.pdf", hash('sha256', "%PDF original $m"));
        $sig("$dir/$m-gone.pdf", null);
        $sig("shared/$m-unproven.pdf", null);
        DB::table('workforce_signature_requests')->where('id', $ok)->update(['metadata' => json_encode(['signature_format' => 'pades_external',
            'revisions' => [['path' => "documents/signed/internal-rev-$m.pdf", 'order' => 1, 'sha256' => str_repeat('f', 64), 'signer_cn' => "Émile Doc $m"]]])]);
        $signer = DB::table('workforce_signature_signers')->insertGetId(['company_id' => $c->id, 'signature_request_id' => $ok, 'role' => 'employee', 'party_type' => 'employee', 'party_id' => $e->id,
            'name' => "Émile Doc $m", 'email' => strtolower($m).'@signer.test', 'status' => 'signed', 'token_hash' => "TOKEN-$m", 'challenge' => "CHALLENGE-$m", 'signing_prep' => json_encode(['prep' => "PREP-$m"]),
            'personal_signature' => "RAWSIG-$m", 'signer_certificate_pem' => "PEM-SIGNER-$m", 'signer_cert_serial' => "SER-$m", 'acted_at' => now()] + $at);
        DB::table('workforce_signature_events')->insert(['company_id' => $c->id, 'signature_request_id' => $ok, 'signature_signer_id' => $signer, 'type' => 'signed', 'actor_type' => 'signer',
            'occurred_at' => now(), 'payload' => json_encode(['level' => 'advanced', 'public_key_id' => "PK-$m"])] + $at);
        DB::table('workforce_signature_certificates')->insert(['company_id' => $c->id, 'signature_request_id' => $ok, 'signature_signer_id' => $signer, 'serial' => "SER-$m", 'fingerprint_sha256' => hash('sha256', "fp-$m"),
            'public_key_id' => "PK-$m", 'subject_cn' => "Émile Doc $m", 'issuer_dn' => 'CN=Leezr CA', 'not_before' => now(), 'not_after' => now()->addYear(), 'certificate_pem' => "PEM-CERT-$m"] + $at);
        DB::table('workforce_signature_enrollments')->insert(['company_id' => $c->id, 'signature_signer_id' => $signer, 'public_key_id' => "PK-$m", 'assurance' => 'substantial', 'ip' => '198.51.100.23'] + $at);

        return $c;
    }

    /** @return array<string, string> */
    private function archive(): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => DB::table('memberships')->where('company_id', $this->company->id)->orderBy('id')->value('user_id')]); // a member : confidential datasets are for members only (ADR-966.8)
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        \Tests\Support\ExtractContract::assertConforms($out); // P1c-3 bis : the contract v2 on every archive built

        return $out;
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    public function test_documents_and_signatures_are_really_exported(): void
    {
        $f = $this->archive();
        $meta = collect($this->rows($f['documents/details/metadata.csv']))->firstWhere('Nature', 'personal_document');
        $index = collect($this->rows($f['documents/index.csv']))->firstWhere('Nature', 'personal_document');
        $this->assertSame($index['Identifiant'], $meta['Identifiant'], 'metadata joins the historical index by kind and id');
        $this->assertSame(['unproven_ownership', ''], [$index['Statut'], $index['Fichier dans l’archive']], 'historical documents follow the shared rule : a file neither registered nor under the company is withheld, declared');
        $this->assertContains(['part' => 'documents', 'reason' => 'unproven_ownership', 'count' => 1], json_decode($f['manifest.json'], true)['missing']);
        $this->assertSame(['permis-EXP', 'E-EXP', 'permis-EXP.pdf', '2027-01-31', 'Rita EXP RH'], [$meta['Type de document'], $meta['Concerné'], $meta['Nom du fichier'], substr($meta['Expire le'], 0, 10), $meta['Déposé par']]);
        $this->assertSame('ancien-EXP.pdf', $this->rows($f['documents/details/versions.csv'])[0]['Nom du fichier']);
        $req = $this->rows($f['documents/details/requests.csv'])[0];
        $this->assertSame(['Merci de fournir votre permis EXP', 'Conforme EXP', 'Rita EXP RH'], [$req['Message'], $req['Note du valideur'], $req['Valideur']]);
        $event = $this->rows($f['documents/details/request_events.csv'])[0];
        $this->assertSame(['Validé EXP', '{"new_status":"approved"}'], [$event['Note'], $event['Métadonnées (JSON)']]);
        $this->assertSame('Campagne permis EXP', $this->rows($f['documents/details/campaigns.csv'])[0]['Libellé']);
        $this->assertSame('sent', $this->rows($f['documents/details/campaign_recipients.csv'])[0]['État']);
        $tpl = $this->rows($f['documents/details/templates.csv'])[0];
        $this->assertSame(['contrat-EXP', '{"contract_type":"cdi"}'], [$tpl['Code'], $tpl['Métadonnées (JSON)']]);
        $this->assertStringContainsString('Contrat {{name}} EXP', $tpl['Corps (HTML)']);
        $this->assertSame('Conduite EXP', $this->rows($f['documents/details/requirements.csv'])[0]['Motif']);

        $requests = $this->rows($f['signature/requests.csv']);
        $this->assertSame(['included', 'integrity_mismatch', 'missing_file', 'unproven_ownership', 'foreign_reference'], array_column($requests, 'Fichier signé (statut)'));
        \Tests\Support\ExtractContract::assertSameJson('{"signature_format":"pades_external","revisions":[{"order":1,"sha256":"'.str_repeat('f', 64).'","signer_cn":"Émile Doc EXP"}]}', $requests[0]['Métadonnées (JSON)'],
            'PAdES revisions kept without their internal storage path');
        $this->assertSame('%PDF signed EXP', $f[$requests[0]["Fichier signé dans l'archive"]], 'the signed file itself, identical to its recorded SHA-256');
        $this->assertSame('', $requests[1]["Fichier signé dans l'archive"], 'an altered file is never shipped');
        $signer = $this->rows($f['signature/signers.csv'])[0];
        $this->assertSame(['E-EXP', 'exp@signer.test', 'signed', 'SER-EXP'], [$signer['Partie'], $signer['E-mail'], $signer['Statut'], $signer['Certificat (numéro)']]);
        $this->assertSame('{"level":"advanced"}', $this->rows($f['signature/events.csv'])[0]['Détail (JSON)']);
        $this->assertSame(['SER-EXP', 'CN=Leezr CA'], array_values(array_intersect_key($this->rows($f['signature/certificates.csv'])[0], array_flip(['Numéro de série', 'Émetteur']))));
        $this->assertSame(['RAWSIG-EXP', 'PEM-SIGNER-EXP'], [$signer['Signature personnelle'], $signer['Certificat (PEM)']], 'public proof material : needed for an independent verification');
        $this->assertSame('PEM-CERT-EXP', $this->rows($f['signature/certificates.csv'])[0]['Certificat (PEM)']);
        $this->assertSame('substantial', $this->rows($f['signature/enrollments.csv'])[0]['Niveau']);

        $manifest = json_decode($f['manifest.json'], true);
        foreach (['integrity_mismatch', 'missing_file', 'unproven_ownership', 'foreign_reference'] as $reason) {
            $this->assertContains(['part' => 'signatures', 'reason' => $reason, 'count' => 1], $manifest['missing'], "absent, altered and forbidden files are told apart : $reason");
        }
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'unclassified_keys', 'document_request_events.metadata', 'future_key'); // unknown JSON key declared
        $this->assertStringNotContainsString('performed_by', json_encode($manifest['exclusions']), 'a classified excluded key is not');
    }

    public function test_never_a_secret_raw_crypto_ip_derived_text_internal_link_altered_file_or_the_twin(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive());
        foreach (['TOKEN-EXP', 'CHALLENGE-EXP', 'PREP-EXP', 'PK-EXP', '%PDF unproven', '198.51.100.23', 'OCR-SECRET', 'IA-SECRET', 'SNAPSHOT-PAY', 'old-path-EXP',
            'mail-error', 'origin_platform_id', 'internal-rev-', 'belongs to TWIN', '4242', 'fk-EXP', '%PDF tampered', 'TWIN', 'twin@signer.test'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }
}
