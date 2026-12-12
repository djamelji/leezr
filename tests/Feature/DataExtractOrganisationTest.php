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
 * P1b-3 (ADR-966) — organisation, roles, jobdomain, custom fields, policies and membership detail really in the archive ;
 * custom field values follow the EXISTING classification (ordinary only) and the CURRENT one (a history never bypasses a
 * field that became sensitive) ; values held on the person stay out ; pay elements, secrets and a twin company never leak.
 */
class DataExtractOrganisationTest extends TestCase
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
        $this->company = $this->seedCompany('Organisée', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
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
        $jd = DB::table('jobdomains')->where('key', 'logistique')->value('id') ?? DB::table('jobdomains')->insertGetId(['key' => 'logistique', 'label' => 'Logistique'] + $at);
        DB::table('company_jobdomain')->updateOrInsert(['company_id' => $c->id], ['jobdomain_id' => $jd] + $at);
        // roles + permissions
        $role = DB::table('company_roles')->insertGetId(['company_id' => $c->id, 'key' => "chef-$m", 'name' => "Chef d'équipe $m", 'archetype' => 'management', 'field_config' => json_encode([['code' => "cfg-$m"]])] + $at);
        $perm = DB::table('company_permissions')->where('key', 'workforce.leave_approve')->value('id') ?? DB::table('company_permissions')->insertGetId(['key' => 'workforce.leave_approve', 'label' => 'Approve Leave', 'module_key' => 'workforce_leave'] + $at);
        DB::table('company_role_permission')->insert(['company_role_id' => $role, 'company_permission_id' => $perm]);
        // members : an active one invited, the twin's person must never appear
        $u = User::factory()->create(['first_name' => "Inès $m", 'last_name' => 'Invitée', 'email' => strtolower($m).'@membre.test']);
        $boss = User::factory()->create(['first_name' => "Paul $m", 'last_name' => 'Patron']);
        $mem = DB::table('memberships')->insertGetId(['user_id' => $u->id, 'company_id' => $c->id, 'role' => 'user', 'company_role_id' => $role, 'invited_by' => $boss->id,
            'invitation_delivery_status' => 'delivered', 'invitation_delivery_error' => "smtp-error-$m", 'suspended_at' => now(), 'suspended_by' => $boss->id, 'suspension_reason' => "Absence prolongée $m"] + $at);
        // organisation
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => "Org $m", 'employee_number' => "E-$m", 'status' => 'active', 'hire_date' => '2024-06-01']);
        DB::table('workforce_establishments')->insert(['company_id' => $c->id, 'name' => "Entrepôt $m", 'legal_identifier' => "SIRET-$m", 'address' => json_encode(['city' => "Ville $m"]), 'is_primary' => true] + $at);
        $parent = DB::table('workforce_departments')->insertGetId(['company_id' => $c->id, 'name' => "Direction $m"] + $at);
        $dept = DB::table('workforce_departments')->insertGetId(['company_id' => $c->id, 'name' => "Quai $m", 'parent_id' => $parent, 'manager_id' => $e->id] + $at);
        $job = DB::table('workforce_job_roles')->insertGetId(['company_id' => $c->id, 'title' => "Cariste $m", 'department_id' => $dept, 'default_hourly_rate_cents' => 1777] + $at);
        DB::table('workforce_employee_functions')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'job_role_id' => $job, 'status' => 'active', 'starts_on' => '2026-01-01',
            'permanent' => true, 'allowance_cents' => 9393, 'currency' => 'EUR', 'reason' => "Renfort $m", 'created_by' => $boss->id,
            'history' => json_encode([['action' => 'added', 'date' => '2026-01-01', 'at' => '2026-01-01T08:00:00+00:00', 'by' => $boss->id, 'reason' => "Renfort $m", 'secret' => "hist-$m"]])] + $at);
        // custom fields : ordinary, sensitive, encrypted, role-restricted ; one that BECAME sensitive (its history must not leak)
        $def = fn (string $code, array $extra = []) => DB::table('field_definitions')->insertGetId(['company_id' => $c->id, 'code' => "$code-$m", 'scope' => 'company_user', 'label' => "Champ $code $m", 'type' => 'text'] + $extra + $at);
        $ordinary = $def('taille');
        $sensitive = $def('nir', ['validation_rules' => json_encode(['sensitive' => true])]);
        $encrypted = $def('chiffre', ['encrypted' => true]);
        $restricted = $def('restreint', ['visibility_roles' => json_encode(['owner'])]);
        $became = $def('devenu', ['validation_rules' => json_encode(['sensitive' => true])]);
        foreach ([$ordinary => "XL-$m", $sensitive => "NIR-$m", $encrypted => "CHIFFRE-$m", $restricted => "RESTREINT-$m", $became => "DEVENU-$m"] as $d => $value) {
            DB::table('field_values')->insert(['field_definition_id' => $d, 'model_type' => 'employee', 'model_id' => $e->id, 'value' => json_encode($value)] + $at);
        }
        DB::table('field_values')->insert(['field_definition_id' => $ordinary, 'model_type' => 'membership', 'model_id' => $mem, 'value' => json_encode("M-$m")] + $at);
        DB::table('field_values')->insert(['field_definition_id' => $ordinary, 'model_type' => 'user', 'model_id' => $u->id, 'value' => json_encode("PERSON-$m")] + $at);
        DB::table('field_value_changes')->insert(['company_id' => $c->id, 'field_definition_id' => $ordinary, 'model_type' => 'employee', 'model_id' => $e->id, 'old_value' => json_encode("L-$m"),
            'new_value' => json_encode("XL-$m"), 'masked' => false, 'source' => 'hr_edit', 'changed_by' => $boss->id, 'created_at' => now()]);
        DB::table('field_value_changes')->insert(['company_id' => $c->id, 'field_definition_id' => $became, 'model_type' => 'employee', 'model_id' => $e->id, 'old_value' => json_encode("AVANT-$m"),
            'new_value' => json_encode("DEVENU-$m"), 'masked' => false, 'source' => 'hr_edit', 'created_at' => now()]); // recorded when the field was ordinary
        DB::table('person_field_disclosures')->insert(['user_id' => $u->id, 'field_definition_id' => $ordinary, 'company_id' => $c->id, 'source' => 'hr', 'purpose' => "Gestion des tenues $m", 'legal_basis' => 'contract'] + $at);
        DB::table('company_policies')->insert(['company_id' => $c->id, 'domain' => 'workforce', 'policy_key' => 'break_target_minutes', 'value' => json_encode($m === 'EXP' ? 35 : 51), 'effective_from' => '2026-01-01', 'source' => 'admin_manual'] + $at);

        return $c;
    }

    /** @return array<string, string> */
    private function archive(): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => (DB::table('memberships')->where('company_id', $this->company->id)->where('role', 'owner')->value('user_id')
            ?? tap(User::factory()->create(), fn ($u) => $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'owner']))->id)]); // the recipient is the owner (ADR-966.10)
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        return $out;
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    private function find(array $rows, string $col, string $value): array
    {
        $hit = array_values(array_filter($rows, fn ($r) => $r[$col] === $value));
        $this->assertCount(1, $hit, "one row with $col = $value");

        return $hit[0];
    }

    public function test_organisation_roles_fields_policies_and_memberships_are_really_exported(): void
    {
        $f = $this->archive();
        $role = $this->find($this->rows($f['organisation/roles.csv']), 'Clé', 'chef-EXP');
        $this->assertSame(["Chef d'équipe EXP", 'management', 'workforce.leave_approve'], [$role['Libellé'] ?? $role['Nom'] ?? '', $role['Archétype'], $role['Permissions']]);
        $this->assertStringContainsString('cfg-EXP', $role['Configuration des champs (JSON)']);
        $this->find($this->rows($f['organisation/permissions.csv']), 'Clé', 'workforce.leave_approve');
        $this->assertSame('logistique', $this->rows($f['organisation/jobdomain.csv'])[0]['Clé']);

        $est = $this->rows($f['workforce/organisation/establishments.csv'])[0];
        $this->assertSame(['Entrepôt EXP', 'SIRET-EXP', 'yes'], [$est['Libellé'] ?? $est['Nom'] ?? '', $est['Identifiant légal'], $est['Principal']]);
        $this->assertStringContainsString('Ville EXP', $est['Adresse']);
        $quai = $this->find($this->rows($f['workforce/organisation/departments.csv']), 'Service parent', 'Direction EXP');
        $this->assertSame('E-EXP', $quai['Responsable (matricule)']);
        $this->assertSame('Quai EXP', $this->rows($f['workforce/organisation/job_roles.csv'])[0]['Service']);
        $fn = $this->rows($f['workforce/organisation/functions.csv'])[0];
        $this->assertSame(['E-EXP', 'Cariste EXP', 'active', 'yes', 'Renfort EXP', 'Paul EXP Patron'], [$fn['Matricule'], $fn['Poste'], $fn['Statut'], $fn['Permanente'], $fn['Motif'], $fn['Créé par']]);
        $this->assertStringContainsString('"action":"added"', $fn['Historique (JSON)']);

        $codes = array_column($this->rows($f['fields/definitions.csv']), 'Code');
        foreach (['taille-EXP', 'nir-EXP', 'chiffre-EXP'] as $code) {
            $this->assertContains($code, $codes, 'every definition the company uses is described (even the sensitive ones : the definition, never the value)');
        }
        $values = $this->rows($f['fields/values.csv']);
        $this->assertSame([['taille-EXP', 'employee', 'E-EXP'], ['taille-EXP', 'membership', 'exp@membre.test']],
            array_map(fn ($r) => [$r['Code'], $r['Objet'], $r['Concerné']], $values), 'only the ordinary field, on this company\'s subjects');
        $change = $this->rows($f['fields/changes.csv']);
        $this->assertCount(1, $change, 'the change of a field that became sensitive is never exported');
        $this->assertSame(['taille-EXP', 'Paul EXP Patron'], [$change[0]['Code'], $change[0]['Modifié par']]);
        $this->assertSame('Gestion des tenues EXP', $this->rows($f['fields/disclosures.csv'])[0]['Finalité']);
        $this->assertSame(['workforce', 'break_target_minutes', '35'], array_values(array_intersect_key($this->rows($f['settings/policies.csv'])[0], array_flip(['Domaine', 'Règle', 'Valeur']))));

        $mem = $this->find($this->rows($f['members/memberships.csv']), 'E-mail', 'exp@membre.test');
        $this->assertSame(['chef-EXP', 'Paul EXP Patron', 'Absence prolongée EXP', 'Paul EXP Patron', 'delivered'],
            [$mem['Rôle (clé)'], $mem['Invité par'], $mem['Motif de suspension'], $mem['Suspendu par'], $mem["Envoi de l'invitation"]]);
        $what = array_column(json_decode($f['manifest.json'], true)['exclusions'], 'what');
        $this->assertContains('5 custom field value(s) or change(s) of sensitive, encrypted or role-restricted fields', $what, 'withheld values (4 values + the change of the field that became sensitive) are counted and declared');
        $this->assertContains('pay elements of the organisation : function allowances, job role default hourly rates', $what);
    }

    public function test_never_a_classified_value_a_person_held_value_a_pay_element_a_secret_or_the_twin(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive());
        foreach (['NIR-EXP', 'CHIFFRE-EXP', 'RESTREINT-EXP', 'DEVENU-EXP', 'AVANT-EXP', 'PERSON-EXP', '93,93', '9393', '1777', '17,77', 'hist-EXP', 'smtp-error',
            'TWIN', 'twin@membre.test', '"51"'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }
}
