<?php
// Finalisation Lot 2 — RECIPE FIXTURE (marked clone only). FICTITIOUS : the livreur Collab Interne (1218) gets his main
// position « Livreur » (job role 3) and the company a position « Formateur interne ». Functions, shifts and removal
// are made IN THE INTERFACE.
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;

$co = 1;
$trainer = JobRole::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'title' => 'Formateur interne'], ['source' => 'company']);
Employee::withoutGlobalScopes()->where('company_id', $co)->where('id', 1218)->update(['job_role_id' => 3]);
echo json_encode(['trainer' => $trainer->id]), "\n";
