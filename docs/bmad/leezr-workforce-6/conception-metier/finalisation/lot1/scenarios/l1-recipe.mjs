// Finalisation Lot 1 (ADR-907) — browser recipe on the MARKED clone leezr_audit_wfl1 (FICTITIOUS data, l1-fixture.php).
// Company 1 with : livreur salarié qui pointe (1218), RH qui déclare ses heures (Sal 1237), cadre au forfait jours (Lucie
// 1220), livreur indépendant payé à la livraison (Ilyes), coiffeuse payée à la coupe (Nina), fixe + actes (Thomas 1219).
// Everything below is done IN THE INTERFACE (settings, files, self-service, decisions, exports) ; desktop, mobile, dark.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const E = { livreur: 1218, thomas: 1219, lucie: 1220, sal: 1237, ilyes: Number(process.env.ILYES), nina: Number(process.env.NINA) }
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false, dark = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile, acceptDownloads: true })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)
  if (dark) await p.evaluate(() => { try { document.cookie = 'vuexy-theme=dark; path=/' } catch {} })

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 300)
const toastText = async p => (await p.locator('.v-snackbar__content, .Vue-Toastification__toast-body, [role="status"]').last().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const today = new Date().toISOString().slice(0, 10)
// the date field is a flatpickr : set the date through its instance (the same path as a click in the calendar)
const fillDate = async (p, scope, value) => p.locator(scope).first().evaluate((root, v) => { const el = [...root.querySelectorAll('input')].find(i => i._flatpickr); el._flatpickr.setDate(v, true) }, value)

// ── 1. Owner : settings — catalogue (preset + custom), dated rates, policies ──
const o = await login('owner@leezr.test')
await o.goto(BASE + '/company/workforce/settings/timetracking', { waitUntil: 'networkidle' }); await o.waitForTimeout(2000)
await o.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded()
note('1a. préréglages proposés', await txt(o, '[data-test="acts-presets"]'))
if (await o.locator('[data-test="acts-preset-delivery"]').count()) { await o.locator('[data-test="acts-preset-delivery"]').click(); await o.waitForTimeout(1200) }
if (!(await o.locator('[data-test="acts-type-coupe"]').count())) {
  await o.locator('[data-test="acts-type-add"]').click(); await o.locator('[data-test="acts-type-name"] input').fill('Coupe'); await o.locator('[data-test="acts-type-unit"] input').fill('coupe')
  await o.locator('[data-test="acts-type-save"]').click(); await o.waitForTimeout(1200)
}
for (const [key, amount] of [['delivery', '3'], ['coupe', '5']]) {
  await o.locator(`[data-test="acts-rate-add-${key}"]`).click(); await o.waitForTimeout(400)
  await o.locator('[data-test="acts-rate-amount"] input').fill(amount) // from today (the default date)
  await o.locator('[data-test="acts-rate-save"]').click(); await o.waitForTimeout(1200)
  note(`1b. tarif ${key}`, await toastText(o))
}
note('1b. catalogue', await txt(o, '[data-test="acts-types"]'))
await o.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded(); await shot(o, '01-reglages-prestations')
// policies : « Pointage + prestations » (A + acts) and « Prestations (indépendants) » (D)
for (const [name, mode, acts] of [['Pointage + prestations', 'A', true], ['Prestations (indépendants)', 'D', false]]) {
  await o.locator('[data-test="time-policy-new"]').first().click(); await o.waitForTimeout(500)
  await o.locator('[data-test="time-policy-name"] input').fill(name)
  await o.locator(`[data-test="time-policy-mode-${mode}"] input`).check({ force: true })
  if (acts) await o.locator('[data-test="time-policy-acts"] input').check({ force: true })
  await o.locator('[data-test="time-policy-save"]').click(); await o.waitForTimeout(1500)
  note(`1c. politique « ${name} »`, await toastText(o))
}
await o.locator('[data-test="time-tracking-section"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(o, '02-reglages-politiques')

// ── 2. Owner : person files — status, individual tracking exception from today ──
async function exception(empId, policyName, reason) {
  await o.goto(BASE + `/company/people/employee-${empId}/time`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  await o.locator('[data-test="acts-panel"]').scrollIntoViewIfNeeded(); await o.mouse.wheel(0, 500); await o.waitForTimeout(800)
  await o.locator('[data-test="tracking-exception"]').scrollIntoViewIfNeeded(); await o.locator('[data-test="tracking-exception"]').click(); await o.waitForTimeout(500)
  await o.locator('[data-test="tracking-exception-policy"]').click(); await o.waitForTimeout(400)
  await o.locator('.v-overlay--active .v-list-item').filter({ hasText: new RegExp(`^\\s*${policyName.replace(/[()+]/g, m => `\\${m}`)} \\(`) }).first().click()
  await fillDate(o, '[data-test="tracking-exception-from"]', today)
  await o.locator('[data-test="tracking-exception-reason"] input').fill(reason)
  await o.locator('[data-test="tracking-exception-save"]').click(); await o.waitForTimeout(1500)
}
await o.goto(BASE + `/company/people/employee-${E.ilyes}/time`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test="acts-status-edit"]').click(); await o.locator('[data-test="acts-status-select"]').click(); await o.getByRole('option', { name: 'Indépendant' }).click()
await o.locator('[data-test="acts-status-save"]').click(); await o.waitForTimeout(1500)
note('2a. statut Ilyes', await txt(o, '[data-test="acts-worker-status"]'))
await exception(E.ilyes, 'Prestations (indépendants)', 'Livreur indépendant payé à la livraison')
await exception(E.nina, 'Pointage + prestations', 'Coiffeuse : pointage et coupes')
await exception(E.thomas, 'Pointage + prestations', 'Fixe + primes à la livraison')
// a salaried person set on « acts only » : refused by the engine (conflict shown, punching applies)
await exception(E.livreur, 'Prestations (indépendants)', 'Essai : prestations seules pour un salarié')
note('2b. salarié en prestations seules', await txt(o, '[data-test="tracking-warning-acts_only_for_salaried"]'))
await o.locator('[data-test="tracking-panel"]').scrollIntoViewIfNeeded(); await shot(o, '03-salarie-prestations-seules-refusees')
await exception(E.livreur, 'Pointage', 'Retour au pointage')

// ── 3. Ilyes (independent, mobile) declares deliveries ; a duplicate is refused ──
const il = await login('ilyes.l1@leezr-test.invalid', { mobile: true })
await il.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await il.waitForTimeout(2500)
note('3a. mobile Ilyes — pas de pointage', (await il.locator('[data-test="me-clock-in"]').count()) === 0)
await il.locator('[data-test="my-acts"]').scrollIntoViewIfNeeded()
await il.locator('[data-test="my-acts-type"]').click(); await il.getByRole('option', { name: /Livraison/ }).click()
await il.locator('[data-test="my-acts-quantity"] input').fill('12'); await il.locator('[data-test="my-acts-reference"] input').fill('TOURNEE-2611')
await il.locator('[data-test="my-acts-send"]').click(); await il.waitForTimeout(1200)
await il.locator('[data-test="my-acts-quantity"] input').fill('12'); await il.locator('[data-test="my-acts-reference"] input').fill('TOURNEE-2611')
await il.locator('[data-test="my-acts-send"]').click(); await il.waitForTimeout(800)
note('3b. doublon refusé', await toastText(il))
await il.waitForTimeout(800); await shot(il, '04-mobile-independant-prestations')

// ── 4. Nina (hairdresser, mobile, dark) declares cuts ; Thomas' deliveries entered by the owner ──
const ni = await login('nina.l1@leezr-test.invalid', { mobile: true, dark: true })
await ni.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await ni.waitForTimeout(2500)
await ni.locator('[data-test="my-acts"]').scrollIntoViewIfNeeded()
await ni.locator('[data-test="my-acts-type"]').click(); await ni.getByRole('option', { name: /Coupe/ }).click()
await ni.locator('[data-test="my-acts-quantity"] input').fill('6'); await ni.locator('[data-test="my-acts-send"]').click(); await ni.waitForTimeout(1500)
note('4a. Nina — coupes', await txt(ni, '[data-test="my-acts"]'))
await shot(ni, '05-mobile-coiffeuse-sombre')
await o.goto(BASE + `/company/people/employee-${E.thomas}/time`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test="acts-declare-for"]').click(); await o.waitForTimeout(400)
await o.locator('[data-test="acts-declare-type"]').click(); await o.getByRole('option', { name: /Livraison/ }).click()
await o.locator('[data-test="acts-declare-quantity"] input').fill('3'); await o.locator('[data-test="acts-declare-save"]').click(); await o.waitForTimeout(1500)
note('4b. Thomas — saisi par la RH', await txt(o, '[data-test="acts-records"]'))

// ── 5. Decisions (owner) : approve, the independent contests, rectification ──
for (const id of [E.ilyes, E.nina, E.thomas]) {
  await o.goto(BASE + `/company/people/employee-${id}/time`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  for (const btn of await o.locator('[data-test^="acts-approve-"]').all()) { await btn.click(); await o.waitForTimeout(900) }
  note(`5a. validé (${id})`, await txt(o, '[data-test="acts-total"]'))
}
await shot(o, '06-fiche-fixe-plus-actes')
await il.reload({ waitUntil: 'networkidle' }); await il.waitForTimeout(2000)
await il.locator('[data-test^="my-acts-contest-"]').first().click(); await il.locator('[data-test="my-acts-contest-reason"] input').fill('J\'ai fait 14 livraisons, bon n° 2611-B')
await il.locator('[data-test="my-acts-contest-send"]').click(); await il.waitForTimeout(1500)
note('5b. contestation', await txt(il, '[data-test="my-acts"]'))
await o.goto(BASE + `/company/people/employee-${E.ilyes}/time`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test^="acts-rectify-"]').first().click(); await o.locator('[data-test="acts-rectify-quantity"] input').fill('14')
await o.locator('[data-test="acts-act-reason"] input').fill('Bons de livraison vérifiés'); await o.locator('[data-test="acts-act-confirm"]').click(); await o.waitForTimeout(1500)
note('5c. rectifiée', await txt(o, '[data-test="acts-records"]'))
await o.locator('[data-test="acts-panel"]').scrollIntoViewIfNeeded(); await shot(o, '07-fiche-independant-rectification')

// ── 6. Exports (owner) : variables (salaried) and services to settle (independents) ──
await o.goto(BASE + '/company/workforce/settings/timetracking', { waitUntil: 'networkidle' }); await o.waitForTimeout(2000)
await o.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded()
for (const kind of ['payroll', 'settlement']) {
  const [dl] = await Promise.all([o.waitForEvent('download'), o.locator(`[data-test="acts-export-${kind}"]`).click()])
  const path = `${OUT}/export-${kind}.csv`; await dl.saveAs(path)
  note(`6. export ${kind}`, fs.readFileSync(path, 'utf8').trim().split('\n').map(l => l.split(';').slice(1, 9).join(' | ')))
}
await shot(o, '08-exports')
note('errors', errors)
fs.writeFileSync(`${OUT}/l1-recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
