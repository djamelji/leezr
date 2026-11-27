<?php
// ADR-914 phase A (FA-34) — the files859 recipe proves « a requirement differs by position » with a COMPANY decision :
// the position « Livreur » of company 1 requires the field « Nationalité ». That decision existed only in the old clone
// leezr_audit842 (requirement #684, made by hand on 2026-11-22) ; this fixture records it on a fresh clone (idempotent,
// same columns as #684, source = company). MARKED audit clone only.
//   php scripts/audit842-livreur-requirement-fixture.php [<password-file>]
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_audit') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) { fwrite(STDERR, "refused: $db\n"); exit(2); }
$company = 1;
$role = DB::table('workforce_job_roles')->where('company_id', $company)->where('title', 'Livreur')->value('id');
$field = DB::table('field_definitions')->where('code', 'nationality')->whereNull('company_id')->value('id');
if (! $role || ! $field) { fwrite(STDERR, "position Livreur or field nationality missing\n"); exit(2); }
$applicability = json_encode(['job_role_ids' => [(int) $role]]);
$exists = DB::table('requirements')->where('company_id', $company)->where('field_definition_id', $field)->where('source', 'company')
    ->where('status', 'active')->where('applicability', 'like', '%"job_role_ids": ['.$role.']%')->exists()
    || DB::table('requirements')->where('company_id', $company)->where('field_definition_id', $field)->where('source', 'company')
        ->where('status', 'active')->whereJsonContains('applicability->job_role_ids', (int) $role)->exists();
if (! $exists) {
    DB::table('requirements')->insert(['company_id' => $company, 'target_kind' => 'field', 'subject_scope' => 'person', 'field_definition_id' => $field,
        'effect' => 'require', 'level' => 'configurable_required', 'applicability' => $applicability, 'source' => 'company', 'is_template' => false,
        'status' => 'active', 'reason' => 'recipe files859 (ADR-914 A)', 'created_at' => now(), 'updated_at' => now()]);
}
echo json_encode(['company' => $company, 'job_role' => (int) $role, 'created' => ! $exists]), "\n";
