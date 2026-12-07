// ADR-943 (ADR-937 P2-B finishing + P3) — the complete exit of a collaborator, from the person file — MARKED clone only.
// To prove the computed amounts in the browser WITHOUT any fictitious legal validation, the recipe uses an ISOLATED fixture :
// a recipe Market « XRCP » (inactive, never offered) whose rules are copies of the extracted Labour Code marked
// source = recipe_fixture (shown « Règle de démonstration — non validée juridiquement »), and ONE recipe company on it.
// The real FR rules of the clone stay « to review ». Every run creates new people (nothing is deleted).
//   DB_DATABASE=leezr_recipe935 E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> \
//     npx playwright test tests/e2e/adr943-exit-cycle.spec.js
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, apiRequest, loginCompany } from './helpers.js'
import { recipeEval, recipePhp } from './recipe.js'

const OUT = 'docs/bmad/exit-cycle-943'
fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(300_000)
test.describe.configure({ mode: 'serial' })

const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Core\Models\{Company, User, Membership}; use App\Core\Markets\{Market, MarketRuleSet}; use App\Core\Workforce\{Employee, PayrollRun, PayrollLine, TimesheetPeriod, LeaveType};
use Illuminate\Support\Facades\DB;
$pw = \Illuminate\Support\Facades\Hash::make(trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE'))));
$run = substr(uniqid(), -5);
// 1. the recipe Market : inactive, its rules = copies of the extracted law marked recipe_fixture (NEVER a legal validation)
Market::updateOrCreate(['key' => 'XRCP'], ['name' => 'Marché de recette ADR-943 (règles de démonstration)', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris',
  'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'FR', 'is_active' => false, 'is_default' => false, 'is_eu' => true, 'sort_order' => 999]);
foreach (MarketRuleSet::withoutGlobalScopes()->where('market_key', 'FR')->where('domain', 'workforce')->orderBy('effective_from')->get()->groupBy('rule_key') as $key => $versions) {
  $v = $versions->last();
  MarketRuleSet::withoutGlobalScopes()->updateOrCreate(['market_key' => 'XRCP', 'domain' => 'workforce', 'rule_key' => $key, 'effective_from' => $v->effective_from],
    ['value' => $v->value, 'reviewed_value' => $v->value, 'reference' => $v->reference, 'scope' => $v->scope, 'articulation' => $v->articulation, 'source' => 'recipe_fixture',
     'review_status' => 'validated', 'legal_reviewed_at' => now(), 'legal_review_note' => 'FIXTURE DE RECETTE ADR-943 — non validée juridiquement']);
}
foreach (DB::table('market_public_holidays')->where('market_key', 'FR')->where('scope', 'national')->whereBetween('date', ['2025-01-01', '2027-12-31'])->get() as $h) {
  DB::table('market_public_holidays')->updateOrInsert(['market_key' => 'XRCP', 'date' => $h->date, 'scope' => 'national'], ['name' => $h->name, 'source' => 'recipe_fixture', 'created_at' => now(), 'updated_at' => now()]);
}
\App\Core\Markets\PublicHolidays::flush();
// 2. the recipe company (created once, reused) : modules and subscription as company 1
$owner = User::firstOrCreate(['email' => 'owner943@leezr-test.invalid'], ['first_name' => 'Olga', 'last_name' => 'Recette', 'password' => $pw]);
$owner->update(['password' => $pw]);
$co = Company::where('slug', 'like', 'recette-adr-943%')->first();
if (! $co) {
  $co = \App\Core\Companies\CompanyProvisioner::create('Recette ADR-943', 'FR', 'logistique', Company::find(1)->plan_key);
  $co->update(['slug' => 'recette-adr-943-'.$run]);
  $co->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
  \App\Core\Companies\CompanyProvisioner::initializeActivity($co, 'logistique', $owner->id, []);
  foreach (DB::table('company_modules')->where('company_id', 1)->get() as $m) {
    DB::table('company_modules')->updateOrInsert(['company_id' => $co->id, 'module_key' => $m->module_key], ['is_enabled_for_company' => $m->is_enabled_for_company, 'config_json' => $m->config_json, 'created_at' => now(), 'updated_at' => now()]);
    \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $co->id, 'module_key' => $m->module_key], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
  }
  $sub = \App\Core\Billing\Subscription::where('company_id', 1)->latest('id')->first();
  if ($sub) { $copy = $sub->replicate(); $copy->company_id = $co->id; $copy->save(); }
}
$co->forceFill(['market_key' => 'XRCP'])->save();
// a manager WITHOUT the pay permission
$role = \App\Company\RBAC\CompanyRole::firstOrCreate(['company_id' => $co->id, 'key' => 'manager943'], ['name' => 'Manager sans paie (recette)', 'is_system' => false, 'is_administrative' => false]);
$role->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.manage', 'workforce.view_all', 'members.view'])->pluck('id')->all());
$mgr = User::firstOrCreate(['email' => 'manager943@leezr-test.invalid'], ['first_name' => 'Marc', 'last_name' => 'Manager', 'password' => $pw]);
$mgr->update(['password' => $pw]);
Membership::withoutGlobalScopes()->updateOrCreate(['company_id' => $co->id, 'user_id' => $mgr->id], ['role' => 'user', 'company_role_id' => $role->id, 'suspended_at' => null]);
$staff = \App\Company\RBAC\CompanyRole::firstOrCreate(['company_id' => $co->id, 'key' => 'staff943'], ['name' => 'Collaborateur (recette)', 'is_system' => false, 'is_administrative' => false]);
// 3. people of this run, with contracts and pre-payroll history (monthly runs reused, their status reset)
$person = function (string $first, string $last, string $hire, string $type, int $monthly, ?string $end = null) use ($co) {
  $e = Employee::withoutGlobalScopes()->create(['company_id' => $co->id, 'first_name' => $first, 'last_name' => $last, 'status' => 'active', 'hire_date' => $hire]);
  $c = app(\App\Modules\Workforce\UseCases\CreateContractUseCase::class)->execute(employee: $e, contractType: $type, workModelKey: 'horaire', startDate: $hire, weeklyHours: 35.0, endDate: $end, baseSalaryCents: $monthly);
  app(\App\Modules\Workforce\UseCases\ActivateContractUseCase::class)->execute($c);
  return $e->fresh();
};
$line = function (Employee $e, string $start, int $gross, string $status) use ($co) {
  $end = \Carbon\Carbon::parse($start)->endOfMonth()->toDateString();
  $r = PayrollRun::withoutGlobalScopes()->where('company_id', $co->id)->whereDate('period_start', $start)->first()
    ?? PayrollRun::withoutGlobalScopes()->create(['company_id' => $co->id, 'period_start' => $start, 'period_end' => $end, 'pay_frequency_scope' => 'monthly', 'status' => $status, 'currency' => 'EUR', 'idempotency_key' => 'r943:'.$start]);
  $r->forceFill(['status' => $status])->save();
  $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $co->id, 'employee_id' => $e->id, 'period_start' => $start, 'period_end' => $end, 'status' => 'locked']);
  PayrollLine::withoutGlobalScopes()->create(['company_id' => $co->id, 'payroll_run_id' => $r->id, 'employee_id' => $e->id, 'timesheet_period_id' => $ts->id,
    'worked_minutes' => 9100, 'break_minutes' => 0, 'daily_overtime_minutes' => 0, 'weekly_overtime_minutes' => 0, 'total_overtime_minutes' => 0, 'planned_minutes' => 9100,
    'leave_days_hundredths' => 0, 'paid_leave_days_hundredths' => 0, 'unpaid_leave_days_hundredths' => 0, 'leave_minutes' => 0, 'base_salary_cents' => $gross,
    'overtime_rate_bps' => 2500, 'gross_basis_cents' => $gross, 'gross_breakdown' => ['base_salary_cents' => $gross, 'gross_basis_cents' => $gross],
    'compensation_snapshot' => ['compensation_type' => 'monthly', 'base_salary_cents' => $gross], 'timesheet_snapshot' => ['timesheet_period_ids' => [$ts->id]], 'anomalies' => []]);
  return $r;
};
$cp = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $co->id, 'code' => 'annual_leave'], ['name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true]);
$leave = function (Employee $e, int $acquired, int $taken) use ($co, $cp, $run) {
  \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $co->id, employeeId: $e->id, leaveTypeId: $cp->id, amount: $acquired, entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026', correlationId: "f943a{$e->id}");
  if ($taken) { \App\Core\Workforce\Services\LeaveLedger::debit(companyId: $co->id, employeeId: $e->id, leaveTypeId: $cp->id, amount: $taken, entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_CONSUMPTION, periodKey: '2026', correlationId: "f943b{$e->id}"); }
};
// Lina : CDI since 01/05/2014, 3 000 €, twelve exported months, the December run open (computed)
$lina = $person('Lina', "Licenciement $run", '2014-05-01', 'cdi', 300000);
for ($m = \Carbon\Carbon::parse('2025-12-01'); $m->lt('2026-12-01'); $m->addMonth()) { $line($lina, $m->toDateString(), 300000, 'exported'); }
$dec = $line($lina, '2026-12-01', 300000, 'computed');
$leave($lina, 1750, 750);
// Chloé : fixed-term 01/06 → 30/11/2026, 2 000 €
$chloe = $person('Chloé', "CDD $run", '2026-06-01', 'cdd', 200000, '2026-11-30');
for ($m = \Carbon\Carbon::parse('2026-06-01'); $m->lt('2026-12-01'); $m->addMonth()) { $line($chloe, $m->toDateString(), 200000, 'exported'); }
$leave($chloe, 1500, 0);
// Damien (resignation) and Rémi (mutual termination) : planned in the browser
$damien = $person('Damien', "Démission $run", '2019-03-01', 'cdi', 250000);
$remi = $person('Rémi', "Rupture $run", '2016-09-01', 'cdi', 280000);
// Fanny : left on 30/11/2026, personal access kept ; her certificate validated (v1) then corrected (v2 draft, unseen by her)
$fu = User::create(['email' => "fanny943-$run@leezr-test.invalid", 'first_name' => 'Fanny', 'last_name' => 'Ancienne', 'password' => $pw]);
Membership::withoutGlobalScopes()->create(['company_id' => $co->id, 'user_id' => $fu->id, 'role' => 'user', 'company_role_id' => $staff->id]);
$fanny = $person('Fanny', "Ancienne $run", '2018-02-01', 'cdi', 260000);
$fanny->forceFill(['user_id' => $fu->id])->save();
$svc = app(\App\Modules\Workforce\Departures\DepartureService::class);
$svc->schedule($fanny, ['termination_date' => '2026-11-30', 'end_kind' => 'resignation', 'notified_at' => '2026-10-30', 'reason' => 'Recette ADR-943', 'access_policy' => 'keep_until', 'access_until' => '2027-03-31'], $owner);
$svc->applyDue();
$fanny = $fanny->fresh();
$docs = app(\App\Modules\Workforce\Departures\Documents\ExitDocumentService::class);
$docs->correct($fanny, 'work_certificate', 'jobs_text', 'Préparatrice de commandes du 1 février 2018 au 30 novembre 2026', 'Intitulé du contrat', $owner);
$docs->correct($fanny, 'work_certificate', 'place', 'Lyon', 'Siège de la société', $owner);
$docs->generate($co, $fanny->fresh(), 'work_certificate', $owner);
$docs->validate($co, $fanny->fresh(), 'work_certificate', $owner);
$docs->correct($fanny->fresh(), 'work_certificate', 'place', 'Villeurbanne', 'Établissement', $owner);
$docs->generate($co, $fanny->fresh(), 'work_certificate', $owner);
$pdf = sys_get_temp_dir()."/attestation-france-travail-$run.pdf";
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF");
echo json_encode(['co' => $co->id, 'run' => $run, 'lina' => $lina->id, 'chloe' => $chloe->id, 'damien' => $damien->id, 'remi' => $remi->id, 'fanny' => $fanny->id,
  'fannyEmail' => $fu->email, 'dec' => $dec->id, 'pdf' => $pdf]);
`).trim().split('\n').pop())

const typeIn = (page, sel, v) => page.locator(`[data-test="${sel}"] input, [data-test="${sel}"] textarea:not([readonly])`).first().fill(v)
const pick = async (page, sel, text) => {
  await page.locator(`[data-test="${sel}"]`).click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: text }).first().click()
  await page.waitForTimeout(400)
}
const eur = s => new RegExp(s.replace(/ /g, '\\s?').replace('-', '[-−]'))
const openFile = async (page, id) => {
  await page.goto(`/company/people/employee-${id}`, { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="person-header"]')).toBeVisible()
}
const plan = async (page, id, { kind, date, extra = async () => {} }) => {
  await openFile(page, id)
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator('[data-test="person-action-terminate"]').click()
  await expect(page.locator('[data-test="departure-assistant"]')).toBeVisible()
  await page.waitForTimeout(400)
  if (kind) await pick(page, 'departure-kind', kind)
  if (date) await typeIn(page, 'departure-date', date)
  await extra()
  await typeIn(page, 'departure-reason', 'Recette ADR-943')
  await page.waitForTimeout(900)
  if (await page.locator('[data-test="departure-notice-decision"]').count()) await pick(page, 'departure-notice-decision', /Dispens|waived/i)
  for (let i = 0; i < 3; i++) { await page.locator('[data-test="departure-next"]').click(); await page.waitForTimeout(300) }
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-exit-journey"]')).toBeVisible()
}
const input = async (page, key, value, reason, { select = false } = {}) => {
  await page.locator(`[data-test="exit-input-${key}"]`).first().click()
  if (select) await pick(page, 'exit-input-value', value)
  else await typeIn(page, 'exit-input-value', value)
  await typeIn(page, 'exit-input-reason', reason)
  await page.locator('[data-test="exit-input-save"]').click()
  await page.waitForTimeout(1000)
}
const correct = async (page, kind, field, value, reason) => {
  await page.locator(`[data-test="exit-doc-correct-${kind}"]`).click()
  await page.locator(`[data-test="exit-doc-field-${kind}-${field}"]`).click()
  await typeIn(page, 'exit-doc-correction-value', value)
  await typeIn(page, 'exit-doc-correction-reason', reason)
  await page.locator('[data-test="exit-doc-correction-save"]').click()
  await page.waitForTimeout(900)
}
const state = (page, key) => page.locator(`[data-test="exit-state-${key}"]`)
const row = (page, key) => page.locator(`[data-test="exit-item-${key}"]`)

test('dismissal with a paid notice and untaken leave : amounts computed, justified, corrected, validated, transmitted ; a locked period refuses', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner943@leezr-test.invalid', FIXTURE_PASSWORD)
  await plan(page, FIX.lina, { kind: /Licenciement/, date: '2026-12-15', extra: async () => {
    await typeIn(page, 'departure-interview_at', '2026-11-06')
    await typeIn(page, 'departure-notified_at', '2026-11-16')
  } })
  await page.screenshot({ path: `${OUT}/1-file-journey.png`, fullPage: true })
  await page.locator('[data-test="person-open-settlement"]').click()
  await expect(page.locator('[data-test="exit-settlement"]')).toBeVisible()
  await page.waitForTimeout(1000)
  // the incomplete month and the incomplete notice wait for the pro rata method : never a guessed divisor
  await expect(row(page, 'exit_month_proration')).toContainText(/méthode de prorata/)
  await expect(page.locator('[data-test="exit-demo-rule"]').first()).toBeVisible() // the fixture rules are SAID to be demonstration rules
  await input(page, 'proration_method', /ouvrés/, 'Jours ouvrés réels, pratique de la société', { select: true })
  await input(page, 'maintained_pay', '1200', 'Salaire maintenu sur 10 jours (planning)')
  // reference cases (computed by hand in Adr943ExitCycleTest) : December 22 working days, 11 paid ; notice 16/12 → 16/01
  await expect(row(page, 'exit_month_proration')).toContainText(eur('-1 500,00'))
  await expect(row(page, 'notice_indemnity')).toContainText(eur('3 000,00'))
  await expect(row(page, 'notice_paid_leave')).toContainText(eur('300,00'))
  await expect(row(page, 'dismissal_indemnity')).toContainText(eur('10 166,67'))
  await expect(row(page, 'paid_leave_indemnity')).toContainText(eur('1 200,00'))
  await expect(state(page, 'final_pay')).toContainText(/pré-paie|paie/i)
  await page.locator('[data-test="exit-detail-notice_indemnity"]').click()
  await expect(page.locator('[data-test="exit-justification-notice_indemnity"]')).toContainText(/11\/22/)
  await page.screenshot({ path: `${OUT}/2-settlement-computed.png`, fullPage: true })
  // correction of an input : traced, the amount follows
  await page.locator('[data-test="exit-detail-paid_leave_indemnity"]').click()
  await page.locator('[data-test="exit-correct-maintained_pay"]').click()
  await typeIn(page, 'exit-input-value', '1000')
  await typeIn(page, 'exit-input-reason', 'Correction : 8,5 jours seulement')
  await page.locator('[data-test="exit-input-save"]').click()
  await page.waitForTimeout(1000)
  await expect(row(page, 'paid_leave_indemnity')).toContainText(eur('1 114,28'))
  // ADR-944 : the employer's stated method is never presented as compliant — manual verification, explicit confirmation
  for (const k of ['exit_month_proration', 'notice_indemnity', 'notice_paid_leave', 'paid_leave_indemnity'])
    await expect(page.locator(`[data-test="exit-manual-check-${k}"]`)).toBeVisible()
  await expect(page.locator('[data-test="exit-manual-check-dismissal_indemnity"]')).toHaveCount(0)
  for (const k of ['exit_month_proration', 'paid_leave_indemnity', 'notice_indemnity', 'notice_paid_leave', 'dismissal_indemnity', 'compensatory_rest']) {
    await page.locator(`[data-test="exit-validate-${k}"]`).click()
    await page.waitForTimeout(500)
    if (await page.locator('[data-test="exit-manual-validate"]').isVisible()) {
      await expect(page.locator('[data-test="exit-manual-validate"]')).toBeDisabled()
      await page.locator('[data-test="exit-manual-confirm"] input').check()
      await page.locator('[data-test="exit-manual-validate"]').click()
      await page.waitForTimeout(700)
    }
  }
  await expect(page.locator('[data-test="exit-total"]')).toContainText(eur('13 080,95'))
  // the reconciliation : December stays in the pre-payroll (3 000) ; −1 500 + 14 580,95 of indemnities = 13 080,95 ; nothing paid yet
  const rec = page.locator('[data-test="exit-reconciliation"]')
  await expect(rec).toContainText(eur('3 000,00'))
  await expect(rec).toContainText(eur('-1 500,00'))
  await expect(rec).toContainText(eur('1 500,00'))
  await expect(page.locator('[data-test="exit-rec-exit-sums"]')).toContainText(eur('13 080,95'))
  await expect(page.locator('[data-test="exit-rec-paid-basis"]')).toContainText(eur('0,00'))
  await page.locator('[data-test="exit-transmit"]').click()
  await page.waitForTimeout(1200)
  await expect(page.locator('[data-test="exit-rec-transmitted"]')).toContainText(eur('13 080,95'))
  await rec.scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${OUT}/3b-reconciliation.png`, fullPage: true })
  await expect(row(page, 'dismissal_indemnity')).toContainText(/Transmis|transmis/)
  await page.screenshot({ path: `${OUT}/3-settlement-transmitted.png`, fullPage: true })
  // the payroll period is validated : a transmitted item can no longer be reopened
  recipeEval(`\\App\\Core\\Workforce\\PayrollRun::withoutGlobalScopes()->whereKey(${FIX.dec})->update(['status' => 'validated']); echo 'ok';`)
  const r = await apiRequest(page, { method: 'POST', path: `/api/workforce/employees/${FIX.lina}/exit-settlement/items/dismissal_indemnity/reopen`, body: { reason: 'Recette : période verrouillée' } })
  expect(r.status).toBe(422)
  expect(JSON.stringify(r.json || r.body || {})).toMatch(/validée ou exportée|validated or exported/)
  await page.locator('[data-test="departure-close"]').click()
  await page.reload({ waitUntil: 'networkidle' })
  await page.locator('[data-test="person-open-settlement"]').click()
  await page.waitForTimeout(1000)
  await expect(page.locator('[data-test="exit-reopen-dismissal_indemnity"]')).toHaveCount(0)
  await page.screenshot({ path: `${OUT}/4-locked-period.png`, fullPage: true })
})

test('exit documents : certificate, settlement receipt of the sums PAID, France Travail with the official certificate ; generated, corrected, handed', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner943@leezr-test.invalid', FIXTURE_PASSWORD)
  await openFile(page, FIX.lina)
  await page.locator('[data-test="person-open-documents"]').click()
  await expect(page.locator('[data-test="exit-documents"]')).toBeVisible()
  await page.waitForTimeout(1000)
  await expect(page.locator('[data-test="exit-doc-state-work_certificate"]')).toContainText('Informations manquantes')
  await expect(page.locator('[data-test="exit-doc-missing-settlement_receipt"]')).toContainText(/pas exportée/)
  await page.screenshot({ path: `${OUT}/5-documents-missing.png`, fullPage: true })
  // certificate : the job title is not known by Leezr → stated once, reasoned
  await correct(page, 'work_certificate', 'jobs_text', 'Préparatrice de commandes du 1 mai 2014 au 16 janvier 2027', 'Intitulé du contrat papier')
  await correct(page, 'work_certificate', 'place', 'Lyon', 'Siège de la société')
  await expect(page.locator('[data-test="exit-doc-state-work_certificate"]')).toContainText('À préparer')
  await page.locator('[data-test="exit-doc-preview-work_certificate"]').click()
  const frame = page.frameLocator('[data-test="exit-doc-preview-frame"]')
  await expect(frame.locator('body')).toContainText('Certificat de travail')
  await expect(frame.locator('body')).toContainText('16 janvier 2027') // the contract ends at the end of the paid notice
  await page.screenshot({ path: `${OUT}/6-certificate-preview.png` })
  await page.keyboard.press('Escape')
  await page.locator('[data-test="exit-doc-generate-work_certificate"]').click()
  await page.waitForTimeout(1500)
  await expect(page.locator('[data-test="exit-doc-state-work_certificate"]')).toContainText('Prêt à vérifier')
  await page.locator('[data-test="exit-doc-validate-work_certificate"]').click()
  await page.waitForTimeout(900)
  await page.locator('[data-test="exit-doc-handover-btn-work_certificate"]').click()
  await pick(page, 'exit-doc-handover-method', /main propre/)
  await page.locator('[data-test="exit-doc-handover-save"]').click()
  await page.waitForTimeout(900)
  await expect(page.locator('[data-test="exit-doc-state-work_certificate"]')).toContainText('Remis')
  // receipt : only after the payroll export (the sums are then paid) and the actual payment date
  recipeEval(`\\App\\Core\\Workforce\\PayrollRun::withoutGlobalScopes()->whereKey(${FIX.dec})->update(['status' => 'exported']); \\App\\Modules\\Workforce\\Departures\\Settlement\\ExitSettlementService::markExported(${FIX.co}, ${FIX.dec}); echo 'ok';`)
  await correct(page, 'settlement_receipt', 'place', 'Lyon', 'Siège de la société')
  await correct(page, 'settlement_receipt', 'payment_date', '2026-12-05', 'Virement du 05/12 (relevé bancaire)')
  await page.locator('[data-test="exit-doc-preview-settlement_receipt"]').click()
  const rf = page.frameLocator('[data-test="exit-doc-preview-frame"]')
  await expect(rf.locator('body')).toContainText(eur('10 166,67'))
  await expect(rf.locator('body')).toContainText(eur('16 080,95')) // 3 000 (December) − 1 500 + 1 114,28 + 3 000 + 300 + 10 166,67
  await expect(rf.locator('body')).toContainText('dans les 6 mois')
  await page.screenshot({ path: `${OUT}/7-receipt-preview.png` })
  await page.keyboard.press('Escape')
  await page.locator('[data-test="exit-doc-generate-settlement_receipt"]').click()
  await page.waitForTimeout(1500)
  await page.locator('[data-test="exit-doc-validate-settlement_receipt"]').click()
  await page.waitForTimeout(900)
  // ADR-944 : exported ≠ paid ; a declared payment is not a bank proof ; confirmed = a recorded bank reconciliation
  await expect(page.locator('[data-test="exit-doc-payment-status"]')).toContainText(/déclaré/i)
  await page.locator('[data-test="exit-doc-payment-confirm"]').click()
  await typeIn(page, 'exit-doc-payment-reference', 'VIR-2026-1205-LINA')
  await page.locator('[data-test="exit-doc-payment-date"] input').fill('2026-12-05')
  await page.locator('[data-test="exit-doc-payment-save"]').click()
  await page.waitForTimeout(900)
  await expect(page.locator('[data-test="exit-doc-payment-status"]')).toContainText(/confirmé/i)
  await expect(page.locator('[data-test="exit-doc-payment"]')).toContainText('VIR-2026-1205-LINA')
  await page.screenshot({ path: `${OUT}/7b-payment-confirmed.png`, fullPage: true })
  // France Travail : the preparation sheet, then the official certificate attached (never a claimed transmission)
  await correct(page, 'unemployment_certificate', 'jobs_text', 'Préparatrice de commandes du 1 mai 2014 au 16 janvier 2027', 'Intitulé du contrat papier')
  await correct(page, 'unemployment_certificate', 'place', 'Lyon', 'Siège de la société')
  await expect(page.locator('[data-test="exit-doc-unemployment_certificate"]')).toContainText(/ne transmet rien/)
  await page.locator('[data-test="exit-doc-generate-unemployment_certificate"]').click()
  await page.waitForTimeout(1500)
  await expect(page.locator('[data-test="exit-doc-validate-unemployment_certificate"]')).toHaveCount(0) // the official certificate first
  await page.locator('[data-test="exit-doc-official"]').click()
  await page.locator('[data-test="exit-doc-official-file"] input[type="file"]').setInputFiles(FIX.pdf)
  await page.locator('[data-test="exit-doc-official-save"]').click()
  await page.waitForTimeout(1500)
  await page.locator('[data-test="exit-doc-validate-unemployment_certificate"]').click()
  await page.waitForTimeout(900)
  await page.screenshot({ path: `${OUT}/8-documents-validated.png`, fullPage: true })
  // a correction after the hand-over : a new version, the handed one stays archived
  await correct(page, 'work_certificate', 'place', 'Villeurbanne', 'Adresse de l\'établissement')
  await expect(page.locator('[data-test="exit-doc-work_certificate"]')).toContainText(/Version 1/)
  await page.locator('[data-test="exit-doc-generate-work_certificate"]').click()
  await page.waitForTimeout(1500)
  await expect(page.locator('[data-test="exit-doc-download-work_certificate-2"]')).toBeVisible()
  // finalisation : the documents still to hand over are a follow-up, the departure is not blocked
  await page.locator('[data-test="journey-next"]').click()
  await expect(page.locator('[data-test="journey-step-finalize"]')).toBeVisible()
  await expect(page.locator('[data-test="journey-check-documents"]')).toContainText(/remis sur 3/)
  await page.screenshot({ path: `${OUT}/9-finalize.png`, fullPage: true })
})

test('fixed-term end, resignation and mutual termination on the same journey', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner943@leezr-test.invalid', FIXTURE_PASSWORD)
  // fixed-term end : 10 % of the 12 000 € paid (pre-payroll lines), once the HR answered « no exception »
  await plan(page, FIX.chloe, { kind: /Fin de CDD|durée déterminée/ })
  await page.locator('[data-test="person-open-settlement"]').click()
  await page.waitForTimeout(1000)
  await input(page, 'fixed_term_exception', /Aucune/, 'Aucun CDI proposé à l\'issue', { select: true })
  await expect(row(page, 'end_of_fixed_term_indemnity')).toContainText(eur('1 200,00'))
  await expect(state(page, 'paid_leave_indemnity')).toContainText('À vérifier')
  await page.screenshot({ path: `${OUT}/10-fixed-term.png`, fullPage: true })
  // resignation : the notice is the employee's ; the receipt waits for a validated, paid settlement (incomplete)
  await plan(page, FIX.damien, { kind: /Démission/, date: '2027-01-31', extra: () => typeIn(page, 'departure-notified_at', '2026-12-01') })
  await page.locator('[data-test="person-open-documents"]').click()
  await page.waitForTimeout(1000)
  await expect(page.locator('[data-test="exit-doc-missing-settlement_receipt"]')).toContainText(/pas validés|pas exportée/)
  await page.screenshot({ path: `${OUT}/11-resignation-incomplete.png`, fullPage: true })
  // mutual termination : not final without the approval
  await plan(page, FIX.remi, { kind: /Rupture conventionnelle/, date: '2027-02-15', extra: () => typeIn(page, 'departure-agreement_signed_at', '2026-12-01') })
  await page.locator('[data-test="person-open-settlement"]').click()
  await page.waitForTimeout(1000)
  await expect(row(page, 'conventional_break_indemnity')).toContainText(/Homologation/)
  await page.screenshot({ path: `${OUT}/12-mutual-termination.png`, fullPage: true })
})

test('manager without the pay permission : states only ; another company reaches nothing', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'manager943@leezr-test.invalid', FIXTURE_PASSWORD)
  await openFile(page, FIX.lina)
  await page.locator('[data-test="person-open-settlement"]').click()
  await page.waitForTimeout(1000)
  await expect(page.locator('[data-test="exit-settlement-restricted"]')).toBeVisible()
  await expect(row(page, 'dismissal_indemnity')).not.toContainText('€')
  await page.locator('[data-test="journey-next"]').click()
  await page.waitForTimeout(1000)
  await expect(page.locator('[data-test="exit-doc-settlement_receipt"] [data-test="exit-doc-restricted"]')).toBeVisible()
  const pay = await apiRequest(page, { path: `/api/workforce/employees/${FIX.lina}/exit-documents/settlement_receipt/preview` })
  expect(pay.status).toBe(403)
  await page.screenshot({ path: `${OUT}/13-manager-no-pay.png`, fullPage: true })
  // company 1 : the recipe company's people do not exist there
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  // company 1 explicitly : the recipe company's person does not exist there (404) ; any other company context : refused (403)
  const leak = await page.evaluate(async id => {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')
    const r = await fetch(`/api/workforce/employees/${id}/exit-documents`, { headers: { 'X-Company-Id': '1', 'X-XSRF-TOKEN': xsrf, Accept: 'application/json' }, credentials: 'include' })

    return { status: r.status, body: await r.text() }
  }, FIX.lina)
  expect(leak.status).toBe(404)
  expect(leak.body).not.toContain('settlement_receipt')
})

test('a former employee reads her VALIDATED documents during her personal access ; phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, FIX.fannyEmail, FIXTURE_PASSWORD)
  const mine = await apiRequest(page, { path: '/api/workforce/me/documents' })
  expect(mine.status).toBe(200)
  const certs = (mine.json.documents || []).filter(d => d.metadata?.exit_document?.kind === 'work_certificate')
  expect(certs.map(d => d.metadata.exit_document.version)).toEqual([1]) // the v2 draft is not hers yet
  await page.goto('/company/my-space/overview', { waitUntil: 'networkidle' })
  await page.locator('[data-test="my-space-entry-exitDocuments"]').click()
  await expect(page.locator('[data-test="my-exit-documents"]')).toContainText('Certificat de travail')
  await expect(page.locator('[data-test^="my-exit-document-"]')).toHaveCount(1)
  await page.screenshot({ path: `${OUT}/14-former-employee-documents-mobile.png`, fullPage: true })
  // the HR journey on a phone
  await loginCompany(page, 'owner943@leezr-test.invalid', FIXTURE_PASSWORD)
  await openFile(page, FIX.lina)
  await page.locator('[data-test="person-open-settlement"]').click()
  await page.waitForTimeout(1200)
  await expect(page.locator('[data-test="departure-step-compact"]')).toContainText('Étape 2 sur 4')
  await page.screenshot({ path: `${OUT}/15-mobile-settlement.png`, fullPage: true })
  await page.locator('[data-test="journey-next"]').click()
  await page.waitForTimeout(1200)
  await page.screenshot({ path: `${OUT}/16-mobile-documents.png`, fullPage: true })
  const width = await page.evaluate(() => document.documentElement.scrollWidth)
  expect(width).toBeLessThanOrEqual(392)
})

test.afterAll(() => {
  try { fs.rmSync(FIX.pdf, { force: true }) } catch {}
  void os; void path
})
