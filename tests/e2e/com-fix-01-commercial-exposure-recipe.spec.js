// @ts-check
// COM-FIX-01 — commercial exposure, on the reference recipe clone (scripts/recipe/reference-env.sh).
//  CF1 : GET /api/modules carries catalogue prices / pricing modes / contracted amounts ONLY for modules.manage or
//        billing.manage (ADR-986 §2.4, §12) — proved on the real network payload of each persona, not on the UI.
//  CF2 : Discipline (« preview ») is not offered, quoted nor activated by a company that does not hold it.
// Two personas are added to Leezr Logistics on the marked clone (e2e:php, guarded) : billing.manage only, modules.manage only.
// Their password is the campaign's fixture secret (LEEZR_SEED_PASSWORD_FILE = AUDIT_PASSWORD_FILE), never printed.
// Payload proofs are written to COMFIX_PROOF_DIR when set.
import fs from 'node:fs'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers'
import { recipePhp } from './recipe.js'

const COMMERCIAL = ['addon_pricing', 'pricing_mode', 'purchasable', 'purchase_mode', 'category', 'is_subscribed', 'contracted_amount_cents', 'subscribed_interval',
  'presentable', 'min_plan', 'upgrade_target_plan', 'is_entitled', 'entitlement_source', 'entitlement_reason', 'is_included', 'recommended_for_jobdomain',
  'is_featured', 'commercial_status']
const PROOF = process.env.COMFIX_PROOF_DIR || ''

test.beforeAll(() => {
  recipePhp(String.raw`<?php
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\System\SeedCredentials;
$c = Company::where('slug', 'leezr-logistics')->firstOrFail();
foreach (['comfix-billing@leezr.test' => 'billing.manage', 'comfix-modules@leezr.test' => 'modules.manage'] as $email => $perm) {
    $r = CompanyRole::updateOrCreate(['company_id' => $c->id, 'key' => 'comfix-'.str_replace('.', '-', $perm)], ['name' => 'COM-FIX '.$perm, 'is_system' => false, 'is_administrative' => true]);
    $r->syncPermissionsSafe(CompanyPermission::where('key', $perm)->pluck('id')->all());
    $u = SeedCredentials::upsert(User::class, ['email' => $email], ['first_name' => 'Com', 'last_name' => 'Fix', 'password' => SeedCredentials::NEW, 'password_set_at' => now()]);
    $c->memberships()->updateOrCreate(['user_id' => $u->id], ['role' => 'user', 'company_role_id' => $r->id]);
}
echo "ok\n";
`)
})

/**
 * Logs in, opens a page, then reads GET /api/modules through the authenticated session (the very request the module store
 * makes ; the store may serve its 5-minute cache, so the network call is made explicitly).
 */
async function modulesPayload(page, email, landing) {
  await loginCompany(page, email)
  await page.goto(landing, { waitUntil: 'networkidle' })
  const { status, body } = await api(page, 'GET', '/api/modules')
  expect(status).toBe(200)

  return body
}

function api(page, method, url) {
  return page.evaluate(async ([m, u]) => {
    const get = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]
    const r = await fetch(u, { method: m, credentials: 'include', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json',
      'X-XSRF-TOKEN': decodeURIComponent(get('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(get('currentCompanyId') || '') } })

    return { status: r.status, body: await r.json() }
  }, [method, url])
}

function proof(name, body) {
  if (!PROOF) return
  fs.mkdirSync(PROOF, { recursive: true })
  fs.writeFileSync(path.join(PROOF, name), JSON.stringify(body, null, 2))
}

const commercialValues = body => (body.modules || []).flatMap(m => COMMERCIAL.filter(f => m[f] !== null && m[f] !== undefined).map(f => `${m.key}.${f}`))

test('CF1 — a plain employee receives no commercial data in GET /api/modules', async ({ page }) => {
  const body = await modulesPayload(page, 'salarie@leezr.test', '/')
  proof('employee-modules.json', body)
  expect(body.modules.length, 'activation states still served').toBeGreaterThan(0)
  expect(commercialValues(body), 'no commercial field carries a value').toEqual([])
  expect(body.addon_subscriptions).toEqual([])
  // R1 — no offer / plan / upsell hint : active, or not active with the reason withheld ; no plan
  expect(body.company_plan_key).toBeNull()
  expect(body.addon_deactivation_timing).toBeNull()
  for (const m of body.modules)
    expect(['active', 'inactive', 'market_not_ready'], `${m.key}.display_state`).toContain(m.display_state)
  const raw = JSON.stringify(body)
  for (const needle of ['pricing_model', 'pricing_params', 'price_monthly', 'locked_plan', 'locked_addon', 'contact_sales'])
    expect(raw, needle).not.toContain(needle)

  // the management page stays closed to the employee (no entry, no catalogue to buy from)
  await page.goto('/company/modules', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test^="module-activate-"]')).toHaveCount(0)
  if (PROOF) await page.screenshot({ path: path.join(PROOF, 'employee-company-modules.png'), fullPage: true })
})

for (const [who, email] of [['owner', 'owner@leezr.test'], ['billing.manage only', 'comfix-billing@leezr.test'], ['modules.manage only', 'comfix-modules@leezr.test']]) {
  test(`CF1 — ${who} sees catalogue prices`, async ({ page }) => {
    const body = await modulesPayload(page, email, '/company/modules')
    proof(`${email.split('@')[0]}-modules.json`, body)
    const priced = body.modules.filter(m => m.addon_pricing)
    expect(priced.length, `${who} : priced options are served`).toBeGreaterThan(0)
    expect(priced.every(m => m.pricing_mode), 'pricing mode served with the price').toBe(true)
    if (PROOF) await page.screenshot({ path: path.join(PROOF, `${email.split('@')[0]}-company-modules.png`), fullPage: true })
  })
}

test('CF2 — Discipline is not offered, quoted nor activated by a company that does not hold it', async ({ page }) => {
  const body = await modulesPayload(page, 'owner@leezr.test', '/company/modules')
  expect(body.modules.find(m => m.key === 'workforce_discipline'), 'absent from the catalogue (ADR-818)').toBeUndefined()
  expect(body.modules.find(m => m.key === 'workforce_incidents'), 'Incidents (preview) absent for a company without any right').toBeUndefined()

  const quote = await api(page, 'GET', '/api/modules/quote?keys[]=workforce_discipline')
  const enable = await api(page, 'PUT', '/api/modules/workforce_discipline/enable')
  proof('discipline-refusals.json', { quote, enable })
  expect(quote.status).toBe(422)
  expect(quote.body.reason).toBe('not_commercialisable')
  expect(enable.status).toBe(422)
  expect(enable.body.reason).toBe('not_commercialisable')
})

// Holders keep their right (« non commercialisable ≠ non utilisable ») : the activity profile of Leezr Logistics grants Incidents
// (Platform grant) — it is listed, put back in service from the page, and the grant is restored afterwards.
test('R3 — a company granted Incidents sees it, puts it in service from the page, without any price', async ({ page }) => {
  const original = recipePhp(String.raw`<?php
$jd = App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->firstOrFail();
echo json_encode($jd->default_modules);
$jd->update(['default_modules' => array_values(array_unique(array_merge((array) $jd->default_modules, ['workforce_incidents'])))]);
`).trim()
  try {
    await loginCompany(page, 'owner@leezr.test')
    await page.goto('/company/modules', { waitUntil: 'networkidle' })
    const { body } = await api(page, 'GET', '/api/modules')
    const inc = body.modules.find(m => m.key === 'workforce_incidents')
    proof('holder-incidents-entry.json', inc)
    expect(inc, 'listed for a holder').toBeTruthy()
    expect(inc.reactivatable).toBe(true)
    expect(inc.addon_pricing).toBeNull()
    // a PRICED module off sale the company has (Fleet / Tracking) is never put back in service (ADR-732) : not re-activatable
    for (const k of ['logistics_fleet', 'logistics_tracking']) {
      const m = body.modules.find(x => x.key === k)
      if (m && !m.is_active) expect(m.reactivatable, k).toBe(false)
    }
    await page.reload({ waitUntil: 'networkidle' })
    const btn = page.locator('[data-test="module-activate-workforce_incidents"]')
    await expect(btn).toBeVisible()
    if (PROOF) await page.screenshot({ path: path.join(PROOF, 'holder-incidents-catalogue.png'), fullPage: true })
    await btn.click()
    // the activation preview (ADR-821) : nothing blocked, no purchase — confirmed
    const confirm = page.locator('[data-test="activation-confirm"]')
    await expect(confirm).toBeEnabled({ timeout: 15000 })
    if (PROOF) await page.screenshot({ path: path.join(PROOF, 'holder-incidents-activation-preview.png') })
    await confirm.click()
    await expect.poll(async () => (await api(page, 'GET', '/api/modules')).body.modules.find(m => m.key === 'workforce_incidents')?.is_active, { timeout: 20000 }).toBe(true)
  }
  finally {
    recipePhp(String.raw`<?php
$c = App\Core\Models\Company::where('slug', 'leezr-logistics')->firstOrFail();
App\Core\Modules\ModuleActivationEngine::disable($c, 'workforce_incidents');
App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => json_decode(${JSON.stringify(original)}, true)]);
echo "restored\n";
`)
  }
})
