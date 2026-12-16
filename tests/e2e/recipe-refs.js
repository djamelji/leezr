// R0 (ChatGPT, 2026-12-16) — the ids of the recipe REFERENCE dataset (database/seeders/RecipeReferenceSeeder.php), resolved
// by STABLE keys on the marked clone of the campaign : a spec never hard-codes an id, so it runs on any environment built
// from an empty database (scripts/recipe/reference-env.sh), whatever the order rows were created in.
//
//   REF.company.{logistics, sec, beta, p59}      companies (slug, or name for Transports Fictifs 59)
//   REF.employee[email]  REF.membership[email]    HR record / membership of a person (Leezr Logistics first)
//   REF.jobRole  REF.payRun  REF.timesheet        the company's recipe job role, computed pay run, draft timesheet
//   REF.invoice[number]  REF.shipment[reference]  REF.template[code]  REF.jobdomain[key]  REF.leaveType[code]
// One `php artisan e2e:php` call (guarded : marked clone only), made the first time a value is read — loading a spec that
// is skipped never needs the clone.
import { recipePhp } from './recipe.js'

const PHP = String.raw`<?php
use Illuminate\Support\Facades\DB;
$company = fn (string $col, string $value) => DB::table('companies')->where($col, $value)->value('id');
$logistics = (int) $company('slug', 'leezr-logistics');
// key => id, the first row of a key wins (rows of Leezr Logistics come first)
$first = function ($rows) { $out = []; foreach ($rows as $r) { $out[$r->k] ??= (int) $r->id; } return $out; };
$people = fn (string $table) => $first(DB::table("$table as t")->join('users as u', 'u.id', '=', 't.user_id')
  ->orderByRaw('t.company_id = ? desc', [$logistics])->orderBy('t.id')->get(['u.email as k', 't.id']));
echo json_encode([
  'company' => ['logistics' => $logistics, 'sec' => (int) $company('slug', 'sec-recette'), 'beta' => (int) $company('slug', 'beta-services-e2e'), 'p59' => (int) $company('name', 'Transports Fictifs 59')],
  'employee' => $people('workforce_employees'),
  'membership' => $people('memberships'),
  'jobRole' => (int) DB::table('workforce_job_roles')->where('company_id', $logistics)->where('title', 'Préparateur de commandes (recette)')->value('id'),
  'payRun' => (int) DB::table('workforce_payroll_runs')->where('company_id', $logistics)->where('period_start', '2026-12-01')->value('id'),
  'timesheet' => (int) DB::table('workforce_timesheet_periods')->where('company_id', $logistics)->where('period_start', '2027-01-11')->orderBy('id')->value('id'),
  'invoice' => $first(DB::table('invoices')->whereNotNull('number')->orderByDesc('id')->get(['number as k', 'id'])),
  'shipment' => $first(DB::table('shipments')->where('company_id', $logistics)->get(['reference as k', 'id'])),
  // company templates of Leezr Logistics first (latest version), then Platform's
  'template' => $first(DB::table('document_templates')->where(fn ($q) => $q->where('company_id', $logistics)->orWhereNull('company_id'))
    ->orderByRaw('company_id is null')->orderByDesc('version')->get(['code as k', 'id'])),
  'jobdomain' => $first(DB::table('jobdomains')->get(['key as k', 'id'])),
  'leaveType' => $first(DB::table('workforce_leave_types')->where('company_id', $logistics)->get(['code as k', 'id'])),
]);`

let loaded = null

/** The reference ids of the campaign's clone (read once per process). */
export function refs() {
  if (!loaded) {
    loaded = JSON.parse(recipePhp(PHP).trim().split('\n').pop())
    if (!loaded.company?.logistics)
      throw new Error('recipe-refs : no « Leezr Logistics » on this clone — build it with scripts/recipe/reference-env.sh')
  }

  return loaded
}

/** REF.x reads refs().x lazily. */
export const REF = new Proxy({}, { get: (_, key) => refs()[key] })
