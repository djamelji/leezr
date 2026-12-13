// Finalisation (ADR-908) — rights and isolation of the new features, in the browser, on the MARKED clone (FICTITIOUS) :
// owner (desktop, dark), manager@ (team manager, desktop), salarie@ (employee, mobile, dark), the hairdresser of
// another company (tenant isolation). Each probe is the same request the screens send.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false, dark = false } = {}) {
  const p = await (await b.newContext({ locale: 'fr-FR', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })).newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const probe = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch('/api' + path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return r.status }, { m, path, body })
const matrix = async (who, p) => note(`droits ${who}`, {
  'GET acts Bob': await probe(p, 'GET', '/workforce/employees/3/acts'),
  'GET acts autre équipe (Lucie 1220? non — Sal 1237)': await probe(p, 'GET', '/workforce/employees/1237/acts'),
  'POST fonction (manage)': await probe(p, 'POST', '/workforce/employees/3/functions', { job_role_id: 999999, starts_on: '2026-12-01' }),
  'POST bascule décompte (manage)': await probe(p, 'POST', '/workforce/counting/switch', { engine: 'legacy', from: '2027-01-01', reason: 'probe' }),
  'POST simulation (payroll_prepare)': await probe(p, 'POST', '/workforce/counting/simulate', { from: '2026-11-16', to: '2026-11-22' }),
  'POST tarif (manage)': await probe(p, 'POST', '/workforce/acts/rates', { act_type_id: 999999, scope: 'company', amount: 1, effective_from: '2026-12-01' }),
  'GET mes prestations': await probe(p, 'GET', '/workforce/me/acts'),
  'GET justificatif inconnu': await probe(p, 'GET', '/workforce/absences/999999/justification'),
})
const o = await login('owner@leezr.test', { dark: true })
await matrix('owner', o)
await o.goto(BASE + '/company/workforce/settings/timetracking', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(o, 'owner-sombre-reglages-prestations')
const m = await login('manager@leezr.test')
await matrix('manager (équipe : Bob, Collab)', m)
await m.goto(BASE + '/company/people/employee-3/time', { waitUntil: 'networkidle' }); await m.waitForTimeout(3000)
note('manager — boutons visibles fiche Bob', { declarer_absence: await m.locator('[data-test="person-declare-absence"]').count(), changer_statut: await m.locator('[data-test="acts-status-edit"]').count() })
await m.locator('[data-test="acts-panel"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(m, 'manager-fiche-bob')
const s = await login('salarie@leezr.test', { mobile: true, dark: true })
await matrix('salarié (Sal)', s)
await s.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await s.waitForTimeout(2500); await shot(s, 'salarie-mobile-sombre-mon-activite')
const c = await login('cu-coiffure@leezr.invalid')
note('isolation — autre société', { 'GET acts Bob (société 1)': await probe(c, 'GET', '/workforce/employees/3/acts'), 'GET fonctions Bob': await probe(c, 'GET', '/workforce/employees/3/functions') })
note('errors', errors)
fs.writeFileSync(`${OUT}/rights-recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
