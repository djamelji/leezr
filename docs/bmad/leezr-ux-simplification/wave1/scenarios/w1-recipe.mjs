// ADR-912 wave 1 (U0/U1/U4/U5) — browser recipe on the MARKED clone only (served on 127.0.0.1:8885).
// Matrix : for each persona built from explicit permissions → menu, « À décider » badge / home / page / API (same
// number), direct addresses, API refusals. Then the journeys after the redesign, counted. Writes only on the clone.
import fs from 'node:fs'
import { login, note, browser, BASE, sql, shot, api, save, R, errors } from '../../../leezr-workforce-6/audit-global/scenarios/lib.mjs'

const wait = (p, ms = 1200) => p.waitForTimeout(ms)
const go = async (p, path) => { await p.goto(BASE + path, { waitUntil: 'networkidle' }).catch(() => {}); await wait(p) }
const menu = async p => (await p.locator('.layout-vertical-nav .nav-item-title, .layout-vertical-nav .nav-section-title').allInnerTexts().catch(() => [])).map(s => s.trim()).filter(Boolean)
const badge = async p => (await p.locator('.layout-vertical-nav .nav-item-badge').allInnerTexts().catch(() => [])).map(s => s.trim())
const landed = async p => {
  const path = new URL(p.url()).pathname
  const forbidden = path.includes('403') || /accès refusé|access denied|n'avez pas accès/i.test(await p.locator('.layout-page-content').innerText().catch(() => ''))

  return forbidden ? `403 (${path})` : path
}

const RUN_ID = Number(sql("select id from workforce_payroll_runs where company_id=1 order by period_start desc limit 1") || 0)
const COMPANY = [
  ['owner', 'owner@leezr.test'],
  ['admin-all', 'u-admin-all@leezr-test.invalid'],
  ['planning-only', 'u-planning@leezr-test.invalid'],
  ['rh-nopay', 'u-rh-nopay@leezr-test.invalid'],
  ['pay-read', 'u-pay-read@leezr-test.invalid'],
  ['manager', 'manager@leezr.test'],
  ['abs-noconf', 'u-abs-noconf@leezr-test.invalid'],
  ['employee', 'salarie@leezr.test'],
  ['employee-manager', 'u-emp-mgr@leezr-test.invalid'],
  ['independent', 'ilyes.l1@leezr-test.invalid'],
]
const URLS = ['/company/workforce/requests', '/company/workforce/payroll', '/company/workforce/planning', '/company/workforce/time/timesheets', '/company/settings']

const matrix = {}
for (const [key, email] of COMPANY) {
  const p = await login(email); const ctx = p.context()
  const m = { email }
  try {
    await go(p, '/home')
    m.menu = await menu(p)
    m.badge = await badge(p)
    const d = await api(p, 'GET', '/api/decisions')
    m.decisions = { status: d.s, total: d.j?.total, counts: d.j?.counts, unavailable: d.j?.unavailable }
    m.home_block = await p.locator('[data-test="home-decisions"]').count()
    m.home_total = (await p.locator('[data-test="home-decisions-total"]').innerText().catch(() => '')).trim() || null
    const prio = await api(p, 'GET', '/api/dashboard/priorities')
    m.home_watch = (prio.j?.priorities || []).map(x => `${x.key}:${x.count}`)
    await shot(p, `w1-home-${key}`)
    await go(p, '/company/workforce/requests')
    m.requests_page = await landed(p)
    m.requests_all_chip = (await p.locator('[data-test="requests-filter-all"]').innerText().catch(() => '')).trim() || null
    m.urls = {}
    for (const u of URLS) { await go(p, u); m.urls[u] = await landed(p) }
    m.api = {
      batch_preview: (await api(p, 'POST', '/api/workforce/timesheets/approve-batch', { dry_run: true })).s,
      payroll_list: (await api(p, 'GET', '/api/workforce/payroll')).s,
      requests_inbox: (await api(p, 'GET', '/api/workforce/requests')).s,
    }
    // a validation by someone who may only prepare : refused by the server (never sent for a validating persona)
    if (key === 'pay-read' && RUN_ID) m.api.payroll_validate = (await api(p, 'POST', `/api/workforce/payroll/${RUN_ID}/validate`, { validation_note: 'recette' })).s
    // coherence : the same number in the menu badge, the home block, the inbox page and the API
    const n = m.decisions.total ?? 0
    const nums = [m.badge.find(b => /^\d+$/.test(b)) ?? (n ? null : '0'), m.home_total ?? (n ? null : '0'), (m.requests_all_chip || '').split('·').pop()?.trim() || (n ? null : '0')]
    m.coherent = m.requests_page.startsWith('403') ? (n === 0 || null) : nums.every(x => x === null || Number(x) === n || (n > 99 && x === '99+'))
  }
  catch (e) { m.error = String(e).slice(0, 200) }
  matrix[key] = m
  note(`M ${key}`, { total: m.decisions?.total, badge: m.badge, home: m.home_total, page: m.requests_page, chip: m.requests_all_chip, coherent: m.coherent, api: m.api })
  await ctx.close()
}

// Platform personas : menus and API refusals (U9 not developed — regression of the current state only)
const PLATFORM = [['p-companies', 'p-companies@leezr-test.invalid'], ['p-modules', 'p-modules@leezr-test.invalid'], ['p-super', 'admin@leezr.com']]
for (const [key, email] of PLATFORM) {
  const p = await login(email, { platform: true }); const ctx = p.context()
  const m = { email }
  try {
    await go(p, '/platform')
    m.landing = await landed(p)
    m.menu = await menu(p)
    m.api = {}
    for (const path of ['/api/platform/companies', '/api/platform/modules', '/api/platform/billing/invoices', '/api/platform/markets', '/api/platform/users']) m.api[path] = (await api(p, 'GET', path)).s
    await shot(p, `w1-platform-${key}`)
  }
  catch (e) { m.error = String(e).slice(0, 200) }
  matrix[key] = m
  note(`P ${key}`, { landing: m.landing, menu: (m.menu || []).length, api: m.api })
  await ctx.close()
}
R.matrix = matrix

// ── Journeys after the redesign (counted) ───────────────────────────────────────────────────────
const J = {}
{ // J-a : approve the ready timesheets (owner) — batch preview then confirmation
  const p = await login('owner@leezr.test'); const ctx = p.context()
  await go(p, '/company/workforce/time/timesheets')
  let clicks = 1
  const t0 = Date.now()
  await p.locator('[data-test="ts-batch-open"]').click(); clicks++
  await p.locator('[data-test="ts-batch-summary"], [data-test="ts-batch-refused"]').first().waitFor({ timeout: 60000 }).catch(() => {})
  const summary = (await p.locator('[data-test="ts-batch-summary"]').innerText().catch(() => '')).trim()
  const left = await p.locator('[data-test^="ts-batch-refused-"]').count()
  await shot(p, 'w1-batch-preview')
  let approved = null
  if (await p.locator('[data-test="ts-batch-confirm"]').count()) {
    await p.locator('[data-test="ts-batch-confirm"]').click(); clicks++
    await p.locator('[data-test="ts-batch-result"]').waitFor({ timeout: 120000 }).catch(() => {})
    approved = (await p.locator('[data-test="ts-batch-result"]').innerText().catch(() => '')).trim()
    await shot(p, 'w1-batch-result')
  }
  J.batch = { clicks, summary, left_one_by_one: left, approved, seconds: Math.round((Date.now() - t0) / 1000) }
  await ctx.close()
}
{ // J-b : the day starts on the home — decide a leave in place
  const p = await login('owner@leezr.test'); const ctx = p.context()
  await go(p, '/home')
  const before = (await p.locator('[data-test="home-decisions-total"]').innerText().catch(() => '')).trim()
  const approve = p.locator('[data-test="home-decisions"] [data-test^="request-approve-leave-"]').first()
  let decided = false
  if (await approve.count()) { await approve.click(); await wait(p, 2500); decided = true }
  const after = (await p.locator('[data-test="home-decisions-total"]').innerText().catch(() => '')).trim()
  J.home_decide = { clicks: 1 + (decided ? 1 : 0), screens: 1, before, after, decided }
  await shot(p, 'w1-home-after-decision')
  await ctx.close()
}
{ // J-c : a punch to correct, from « À décider » to the correction dialog of THAT punch
  const p = await login('owner@leezr.test'); const ctx = p.context()
  await go(p, '/company/workforce/requests')
  let clicks = 1
  const open = p.locator('[data-test^="request-open-time_correction-"]').first()
  let dialog = false
  if (await open.count()) {
    await open.click(); clicks++; await wait(p, 3000)
    dialog = await p.locator('.v-overlay--active .v-card').filter({ hasText: /Corriger|Clôturer|Correct|Close/ }).count() > 0
  }
  J.correct_punch = { clicks, landed: new URL(p.url()).pathname + new URL(p.url()).search, correction_dialog_open: dialog }
  await shot(p, 'w1-correct-punch')
  await ctx.close()
}
{ // J-d : replacement candidates never contain the holder (API, the shift prepared by the fixture)
  const p = await login('owner@leezr.test'); const ctx = p.context()
  const shift = Number(sql("select id from workforce_shifts where company_id=1 and status='published' and id in (select replaces_shift_id from workforce_shifts where replaces_shift_id is not null) order by id desc limit 1") || 0)
  if (shift) {
    const holder = Number(sql(`select employee_id from workforce_shifts where id=${shift}`))
    const c = await api(p, 'GET', `/api/workforce/planning/shifts/${shift}/replacement-candidates`)
    J.replacement = { shift, status: c.s, candidates: (c.j?.candidates || []).length, holder_listed: (c.j?.candidates || []).some(x => x.employee_id === holder) }
  }
  await ctx.close()
}
{ // J-e : the guided pre-payroll (pay role) — default step, a correction per cause, exclusion behind ⋯
  const p = await login('pay@leezr.test'); const ctx = p.context()
  if (RUN_ID) {
    await go(p, `/company/workforce/payroll/${RUN_ID}`)
    await wait(p, 2500)
    const step = new URL(p.url()).searchParams.get('step')
    const fixes = await p.locator('[data-test^="pop-fix-"]').count()
    const visibleExclude = await p.locator('[data-test^="pop-person-"] [data-test^="pop-exclude-"]').count()
    const stale = await p.locator('[data-test="pr-stale"]').count()
    await shot(p, 'w1-payroll-step')
    let fixLanded = null
    const fix = p.locator('[data-test^="pop-fix-"]').first()
    if (await fix.count()) { await fix.click(); await wait(p, 2000); fixLanded = new URL(p.url()).pathname + new URL(p.url()).search }
    await shot(p, 'w1-payroll-after-fix')
    J.payroll = { run: RUN_ID, default_step: step, fix_buttons: fixes, exclude_visible_in_row: visibleExclude, stale_banner: stale, fix_landed: fixLanded }
  }
  await ctx.close()
}
{ // J-f : one « Absence » button
  const p = await login('owner@leezr.test'); const ctx = p.context()
  await go(p, '/company/workforce/leave/requests')
  J.absence_button = { menu: await p.locator('[data-test="leave-absence-menu"]').count(), separate_new: await p.locator('[data-test="leave-new"]:visible').count(), separate_declare: await p.locator('[data-test="leave-declare-absence"]:visible').count() }
  await ctx.close()
}
{ // J-g : incident panel — no raw key, one line per punch ; language selector ; permissions in French
  const p = await login('owner@leezr.test'); const ctx = p.context()
  await go(p, '/company/workforce/requests')
  const h = p.locator('[data-test^="request-handle-presence-"]').first()
  if (await h.count()) {
    await h.click(); await wait(p, 2500)
    const txt = await p.locator('.v-navigation-drawer--active, .v-overlay--active').last().innerText().catch(() => '')
    J.incident = { raw_key: /presence\.history/.test(txt), punch_lines: await p.locator('[data-test^="presence-incident-punch-"]').count() }
    await shot(p, 'w1-incident')
    await p.keyboard.press('Escape')
  }
  await go(p, '/home')
  const langBtn = p.locator('[aria-label="Langue"], [aria-label="Language"]').first()
  if (await langBtn.count()) { await langBtn.click(); await wait(p, 600) }
  J.languages = (await p.locator('.v-overlay--active .v-list-item-title').allInnerTexts().catch(() => [])).map(s => s.trim())
  await p.keyboard.press('Escape')
  const person = sql("select id from workforce_employees where company_id=1 and user_id is not null and status='active' order by id limit 1")
  await go(p, `/company/people/employee-${person}/access`)
  const perms = await p.locator('[data-test="person-permissions"]').innerText().catch(() => '')
  J.permissions_fr = { shown: perms.length > 0, english_hits: (perms.match(/\b(View|Manage|Request|Approve|Submit|Export|Import)\b/g) || []).length }
  await shot(p, 'w1-person-access')
  await ctx.close()
}
R.journeys = J
note('journeys', J)

// mobile + dark captures of the redesigned screens
for (const [label, opt] of [['mobile-light', { mobile: true }], ['mobile-dark', { mobile: true, dark: true }], ['desktop-dark', { dark: true }]]) {
  const p = await login('owner@leezr.test', opt); const ctx = p.context()
  for (const [n, u] of [['home', '/home'], ['requests', '/company/workforce/requests'], ['timesheets', '/company/workforce/time/timesheets'], ['payroll', RUN_ID ? `/company/workforce/payroll/${RUN_ID}` : '/company/workforce/payroll']]) {
    await go(p, u); await wait(p, 1500)
    R[`overflow-${label}-${n}`] = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
    await shot(p, `w1-${label}-${n}`)
  }
  await ctx.close()
}
note('errors', errors.slice(0, 20))
save('w1-recipe')
await browser.close()
fs.writeFileSync(`${process.env.TRACES}/w1-matrix.json`, JSON.stringify(matrix, null, 1))
