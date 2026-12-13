// Finalisation Lot 5 (C4) + multi-JobDomain (ADR-908) — browser recipe on the MARKED clone (FICTITIOUS data).
//   platform  : gov-mgr@ (never Platform account #1) — Markets › FR › Règles shows the C4 definitions WITHOUT value ;
//               JobDomains Restauration and Coiffure created in the catalogue when missing ;
//   companies : after cu-fixture.php (Restaurant FR / Salon FR / Services GB) — the salon's owner sees the JobDomain act
//               suggestions (names only), adds them, sets a dated rate ; GB : Workforce refused (incomplete referential) ;
//   counting  : company 1 — Préparation de paie › Décompte du temps : simulation (FR rules « to review » → not
//               verifiable, said per person), a dated switch refused without date in the future, accepted from tomorrow.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { platform = false, dark = false } = {}) {
  const p = await (await b.newContext({ locale: 'fr-FR', colorScheme: dark ? 'dark' : 'light', viewport: { width: 1440, height: 900 } })).newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + (platform ? '/platform/login' : '/login'), { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1200)

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const txt = async (p, sel = 'main') => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const phase = process.argv[2]

if (phase === 'platform') {
  const p = await login('gov-mgr@leezr.com', { platform: true })
  await p.goto(BASE + '/platform/markets/FR', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.getByRole('tab', { name: /Règles/ }).first().click().catch(() => {}); await p.waitForTimeout(2000)
  const t = await txt(p)
  note('P1 Market FR › Règles : définitions C4 visibles', ['overtime_scale', 'complementary_hours_scale', 'night_work_premium', 'forfait_review_frequency'].map(k => [k, t.includes(k)]))
  await shot(p, 'p1-market-fr-regles')
  for (const [key, label] of [['restauration', 'Restauration'], ['coiffure', 'Coiffure']]) {
    await p.goto(BASE + '/platform/catalog/jobdomains', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
    if ((await txt(p)).includes(label)) { note(`P2 JobDomain ${label}`, 'existe'); continue }
    await p.getByRole('button', { name: /Ajouter|JobDomain|métier/i }).first().click(); await p.waitForTimeout(600)
    const dlg = p.locator('.v-dialog').last()
    await dlg.locator('input').nth(0).fill(key); await dlg.locator('input').nth(1).fill(label)
    const [r] = await Promise.all([p.waitForResponse(x => /\/jobdomains$/.test(x.url()) && x.request().method() === 'POST', { timeout: 15000 }).catch(() => null), dlg.getByRole('button', { name: /Créer/ }).click()])
    note(`P2 création JobDomain ${label}`, r ? r.status() : 'aucune requête'); await p.waitForTimeout(1500)
  }
}

if (phase === 'companies') {
  for (const [tag, presetKeys] of [['coiffure', ['haircut', 'colouring']], ['resto', ['catering_event']]]) {
    const o = await login(`cu-${tag}@leezr.invalid`, { dark: tag === 'resto' })
    await o.goto(BASE + '/company/workforce/settings/timetracking', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
    await o.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded().catch(() => {})
    note(`C1 ${tag} — suggestions du JobDomain`, await txt(o, '[data-test="acts-presets"]'))
    for (const k of presetKeys) {
      if (await o.locator(`[data-test="acts-preset-${k}"]`).count()) { await o.locator(`[data-test="acts-preset-${k}"]`).click(); await o.waitForTimeout(1200) }
    }
    const first = presetKeys[0]
    await o.locator(`[data-test="acts-rate-add-${first}"]`).click().catch(() => {}); await o.waitForTimeout(500)
    await o.locator('[data-test="acts-rate-amount"] input').fill(tag === 'coiffure' ? '5' : '40').catch(() => {})
    await o.locator('[data-test="acts-rate-save"]').click().catch(() => {}); await o.waitForTimeout(1500)
    note(`C2 ${tag} — catalogue`, await txt(o, '[data-test="acts-types"]'))
    await o.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(o, `c-${tag}-prestations`)
  }
  const g = await login('cu-gb@leezr.invalid')
  const r = await g.evaluate(async () => { const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]; const x = await fetch('/api/workforce/acts/catalogue', { headers: { Accept: 'application/json', 'X-Company-Id': decodeURIComponent(cid || '') }, credentials: 'include' }); return x.status })
  note('C3 GB — Workforce sur un Market sans référentiel', r)
  await g.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await g.waitForTimeout(2000)
  note('C3 GB — écran', (await txt(g)).slice(0, 200)); await shot(g, 'c-gb-workforce')
}

if (phase === 'counting') {
  const o = await login('owner@leezr.test')
  const runs = await o.evaluate(async () => { const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]; return (await (await fetch('/api/workforce/payroll', { headers: { Accept: 'application/json', 'X-Company-Id': decodeURIComponent(cid || '') }, credentials: 'include' })).json()) })
  const run = (Array.isArray(runs) ? runs : runs?.data || []).find(r => String(r.period_start).startsWith('2026-11-01'))
  await o.goto(BASE + `/company/workforce/payroll/${run.id}`, { waitUntil: 'networkidle' }); await o.waitForTimeout(3000)
  await o.locator('[data-test="counting-panel"]').scrollIntoViewIfNeeded()
  note('D1 état', await txt(o, '[data-test="counting-panel"]'))
  await Promise.all([o.waitForResponse(r => /counting\/simulate/.test(r.url())), o.locator('[data-test="counting-simulate"]').click()]); await o.waitForTimeout(1500)
  note('D2 simulation', await txt(o, '[data-test="counting-summary"]'))
  note('D3 lignes', (await o.locator('[data-test^="counting-row-"]').allInnerTexts()).slice(0, 4).map(x => x.replace(/\s+/g, ' ')))
  await shot(o, 'd-paie-simulation-decompte')
  await o.locator('[data-test="counting-switch"]').click(); await o.waitForTimeout(500)
  const tomorrow = new Date(Date.now() + 864e5).toISOString().slice(0, 10)
  await o.locator('[data-test="counting-switch-from"]').evaluate((root, v) => { const el = [...root.querySelectorAll('input')].find(i => i._flatpickr); el._flatpickr.setDate(v, true) }, tomorrow)
  await o.locator('[data-test="counting-switch-reason"] input').fill('Bascule après simulation (recette)')
  const [sw] = await Promise.all([o.waitForResponse(r => /counting\/switch/.test(r.url())), o.locator('[data-test="counting-switch-confirm"]').click()])
  note('D4 bascule datée', sw.status()); await o.waitForTimeout(1500)
  note('D5 état après bascule', await txt(o, '[data-test="counting-panel"]'))
  await shot(o, 'd-paie-bascule')
}
note('errors', errors)
fs.writeFileSync(`${OUT}/l5-recipe-${phase}-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
