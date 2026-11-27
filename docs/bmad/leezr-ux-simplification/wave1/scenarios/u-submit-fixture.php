<?php
// ADR-912 wave 1 recipe — MARKED clone only. Submits the draft timesheets of the owner's company through the EXISTING
// use case (same rules, audit), as their own employee would, so the batch approval can be measured on a real volume.
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Support\Facades\DB;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_audit_') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) {
    throw new RuntimeException("refused: $db");
}
$owner = DB::table('users')->where('email', 'owner@leezr.test')->value('id');
$ok = 0; $refused = [];
foreach (TimesheetPeriod::withoutGlobalScopes()->where('company_id', 1)->where('status', 'draft')->get() as $p) {
    try { app(\App\Modules\Workforce\UseCases\SubmitTimesheetUseCase::class)->execute($p, (int) $owner); $ok++; }
    catch (\DomainException $e) { $refused[$e->getMessage()] = ($refused[$e->getMessage()] ?? 0) + 1; }
}
echo json_encode(['submitted' => $ok, 'refused' => $refused], JSON_UNESCAPED_UNICODE).PHP_EOL;
