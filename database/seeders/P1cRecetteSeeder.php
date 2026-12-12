<?php

namespace Database\Seeders;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use App\Modules\Workforce\Documents\Provenance\TemplateProvenance;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Recette navigateur P1c / extraction (ADR-966.19 → 966.25). LOCAL/DEV only — never production. Entirely fictitious
 *
 * company, people and documents ; re-runnable (the company is rebuilt). Accounts : *@recette-p1c.test, password below
 * (a test value of this seeder, never a real one).
 *
 *  - owner     : the owner (exports, old archive refused, regeneration) ;
 *  - rh        : documents.view only — designated recipient of an exceptional export, NO billing right ;
 *  - officier  : discipline reader (letters of the cases) ;
 *  - salarie   : the employee (own documents ; a prepared-only letter never shown) ;
 *  - gestion   : workforce.manage WITHOUT pay rights (no act-rate action, amounts masked — D3).
 */
class P1cRecetteSeeder extends Seeder
{
    public const PASSWORD = 'Recette-P1c-2026!';

    public const DOMAIN = 'recette-p1c.test';

    public function run(): void
    {
        if (App::environment('production')) {
            $this->command?->warn('P1cRecetteSeeder skipped on production.');

            return;
        }
        $old = Company::where('slug', 'recette-p1c')->first();
        if ($old) { // only what this seeder wrote, in foreign-key order — the company is fictitious
            foreach (['workforce_discipline_case_documents', 'workforce_discipline_cases', 'generated_documents', 'document_templates', 'member_documents',
                'workforce_employment_contracts', 'workforce_employees', 'company_data_exports', 'company_audit_logs', 'company_modules', 'memberships'] as $table) {
                DB::table($table)->where('company_id', $old->id)->delete();
            }
            CompanyRole::where('company_id', $old->id)->get()->each(fn ($r) => tap($r->permissions()->detach(), fn () => $r->delete()));
            $old->delete();
        }
        User::where('email', 'like', '%@'.self::DOMAIN)->get()->each->delete();

        $at = ['created_at' => now(), 'updated_at' => now()];
        $co = Company::create(['name' => '[RECETTE] P1c Extraction', 'slug' => 'recette-p1c', 'plan_key' => 'business', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'address_country_code' => 'FR']);
        $c = $co->id;
        foreach (['core.documents', 'workforce', 'workforce_contract', 'workforce_documents'] as $key) {
            $r = ModuleActivationEngine::enable($co, $key);
            $this->command?->line("module $key : ".($r['success'] ? 'ok' : ($r['data']['message'] ?? 'refused')));
        }

        $user = fn (string $login, string $first, string $last) => User::create(['first_name' => $first, 'last_name' => $last, 'email' => $login.'@'.self::DOMAIN,
            'password' => Hash::make(self::PASSWORD), 'email_verified_at' => now()]);
        $role = function (string $key, string $name, array $perms, bool $admin = true) use ($c) {
            $r = CompanyRole::create(['company_id' => $c, 'key' => $key, 'name' => $name, 'is_administrative' => $admin]);
            $r->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id'));

            return $r;
        };

        $owner = $user('owner', 'Odile', 'Fictive');
        $co->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $rh = $user('rh', 'Rémi', 'Recette');
        $co->memberships()->create(['user_id' => $rh->id, 'role' => 'user', 'company_role_id' => $role('recette_rh', 'RH consultation', ['documents.view', 'workforce.view'])->id]);
        $officer = $user('officier', 'Oscar', 'Discipline');
        $co->memberships()->create(['user_id' => $officer->id, 'role' => 'user', 'company_role_id' => $role('recette_officier', 'Discipline (lecture)',
            ['documents.view', 'workforce.view', 'workforce.view_all', 'workforce_discipline.view', 'workforce_documents.view'])->id]);
        $manager = $user('gestion', 'Gaëlle', 'Gestion');
        $co->memberships()->create(['user_id' => $manager->id, 'role' => 'user', 'company_role_id' => $role('recette_gestion', 'Gestion sans paie',
            ['workforce.view', 'workforce.view_all', 'workforce.manage'])->id]);
        $self = $user('salarie', 'Émile', 'Salarié');
        $co->memberships()->create(['user_id' => $self->id, 'role' => 'user', 'company_role_id' => $role('recette_salarie', 'Salarié', ['workforce_documents.employee'], false)->id]);

        $e = Employee::create(['company_id' => $c, 'first_name' => 'Émile', 'last_name' => 'Salarié', 'employee_number' => 'RCT-001', 'status' => 'active', 'hire_date' => '2024-06-01', 'user_id' => $self->id]);
        $contract = DB::table('workforce_employment_contracts')->insertGetId(['company_id' => $c, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2024-06-01'] + $at);

        // stored where the application stores them (the archive proves a file's ownership by its location)
        $file = function (string $name, string $content, bool $generated = false) use ($c) {
            $path = ($generated ? "documents/generated/$c/" : "documents/$c/")."recette-$name";
            Storage::disk('local')->put($path, "%PDF-1.4\n% fictitious recette document : $content\n");

            return $path;
        };
        $template = function (string $code, string $name, string $body) use ($c, $at) {
            $id = DB::table('document_templates')->insertGetId(['company_id' => $c, 'code' => $code, 'name' => $name, 'subject_type' => 'employee', 'body_html' => $body,
                'variables_schema' => '[]', 'version' => 1] + $at);

            return [$id, TemplateProvenance::ofTemplate(DB::table('document_templates')->find($id))];
        };
        $generated = function (int $tpl, array $provenance, string $subjectType, int $subjectId, string $name) use ($c, $owner, $file, $at) {
            return DB::table('generated_documents')->insertGetId(['company_id' => $c, 'document_template_id' => $tpl, 'generation_snapshot' => '{}', 'subject_type' => $subjectType,
                'subject_id' => $subjectId, 'generated_by' => $owner->id, 'generated_at' => now(), 'template_version' => 1, 'file_path' => $file("$name.pdf", $name, true), 'file_size_bytes' => 64,
                'metadata' => json_encode(['provenance' => $provenance])] + $at);
        };

        [$ordinary, $pOrdinary] = $template('recette_attestation', 'Attestation employeur (ordinaire)', '<p>{{ employee.full_name }} travaille chez {{ company.name }}.</p>');
        [$custom, $pCustom] = $template('recette_salaire', 'Attestation de salaire (modèle personnalisé)', '<p>{{ employee.full_name }} : {{ compensation.base_salary }} €.</p>');
        $docs = [
            'attestation' => $generated($ordinary, $pOrdinary, 'employee', $e->id, 'attestation-employeur'),
            'salary' => $generated($custom, $pCustom, 'employee', $e->id, 'attestation-salaire'),
            'contract' => $generated($ordinary, $pOrdinary, 'contract', $contract, 'contrat-de-travail'),
            'letter' => $generated($ordinary, $pOrdinary, 'employee', $e->id, 'lettre-avertissement'),
            'draft' => $generated($ordinary, $pOrdinary, 'employee', $e->id, 'projet-de-lettre'),
        ];
        $case = fn (string $status, string $kind, int $doc) => DB::table('workforce_discipline_case_documents')->insert(['company_id' => $c,
            'case_id' => DB::table('workforce_discipline_cases')->insertGetId(['company_id' => $c, 'employee_id' => $e->id, 'status' => $status, 'origin' => 'manual', 'opened_by' => $owner->id,
                'path' => 'standard', 'summary' => 'Faits fictifs de recette'] + $at),
            'kind' => $kind, 'generated_document_id' => $doc, 'path' => "recette-p1c/$c/$kind.pdf", 'name' => "$kind.pdf", 'sha256' => hash('sha256', "recette-p1c-$kind"), 'uploaded_by' => $owner->id, 'created_at' => now()]);
        $case('decided', 'letter', $docs['letter']);          // communicated : the employee sees it
        $case('in_progress', 'prepared_letter', $docs['draft']); // internal draft : never shown to the employee

        $type = fn (string $code) => DB::table('document_types')->where('code', $code)->value('id');
        foreach (['id_card' => 'carte-identite', 'medical_certificate' => 'arret-maladie'] as $code => $name) {
            DB::table('member_documents')->insert(['company_id' => $c, 'user_id' => $self->id, 'document_subject_type' => 'user', 'document_subject_id' => $self->id,
                'document_type_id' => $type($code), 'file_name' => "$name.pdf", 'mime_type' => 'application/pdf', 'file_path' => $file("$name.pdf", $name), 'file_size_bytes' => 64] + $at);
        }

        // an archive built before P1c-1 : documents without provenance — refused, a new one is generated
        Storage::disk('local')->put("recette-p1c/$c/ancienne-archive.zip", 'fictitious old archive');
        CompanyDataExport::forceCreate(['company_id' => $c, 'requested_by_user_id' => $owner->id, 'status' => CompanyDataExport::READY, 'disk' => 'local',
            'path' => "recette-p1c/$c/ancienne-archive.zip", 'size_bytes' => 22, 'origin' => 'company', 'expires_at' => now()->addDays(7), 'created_at' => now()->subDays(2),
            'manifest' => ['files' => [['path' => 'members.csv'], ['path' => 'documents/index.csv']]]]);

        // an approved exceptional export delivered to the HR reader (no billing right), built for HIS rights
        $export = (new CompanyDataExport)->forceFill(['company_id' => $c, 'disk' => 'local', 'requested_by_user_id' => $owner->id, 'recipient_user_id' => $rh->id, 'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL]);
        $r = (new CompanyDataExportBuilder($co))->build($export);
        CompanyDataExport::forceCreate(['company_id' => $c, 'requested_by_user_id' => $owner->id, 'recipient_user_id' => $rh->id, 'status' => CompanyDataExport::READY, 'disk' => 'local',
            'path' => $r['path'], 'size_bytes' => $r['size'], 'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'expires_at' => now()->addDays(7),
            'manifest' => $r['manifest'] + ['guarded_datasets' => $r['guarded'], 'self_scopes' => $r['self_scopes'] ?? [], 'document_provenance' => $r['document_provenance'],
                'delivered_documents' => $r['delivered_documents']]]);

        $this->command?->info("[RECETTE] P1c Extraction #$c : 5 accounts *@".self::DOMAIN.', exceptional archive delivers '.count($r['delivered_documents']).' document(s)');
    }
}
