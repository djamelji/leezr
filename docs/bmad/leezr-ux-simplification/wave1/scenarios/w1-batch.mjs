// ADR-912 (U4) — the batch approval measured on a real volume (57 submitted sheets on the clone) : clicks, ready vs
// left one by one with their reasons, approved, and the per-sheet refusals. Clone only.
import fs from 'node:fs'
import { login, api, browser, BASE, shot, sql } from '../../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const p = await login('owner@leezr.test')
await p.goto(BASE + '/company/workforce/time/timesheets', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
const before = sql("select status, count(*) from workforce_timesheet_periods where company_id=1 group by status")
const t0 = Date.now()
await p.locator('[data-test="ts-batch-open"]').click()
await p.locator('[data-test="ts-batch-summary"]').waitFor({ timeout: 120000 })
const summary = (await p.locator('[data-test="ts-batch-summary"]').innerText()).trim()
const left = await p.locator('[data-test^="ts-batch-refused-"]').count()
const reasons = (await p.locator('[data-test^="ts-batch-refused-"] .v-list-item-subtitle').allInnerTexts()).reduce((a, r) => ({ ...a, [r.trim()]: (a[r.trim()] || 0) + 1 }), {})
await shot(p, 'w1-batch-preview')
const previewSec = Math.round((Date.now() - t0) / 1000)
let approved = null
if (await p.locator('[data-test="ts-batch-confirm"]').count()) {
  await p.locator('[data-test="ts-batch-confirm"]').click()
  await p.locator('[data-test="ts-batch-result"]').waitFor({ timeout: 300000 })
  approved = (await p.locator('[data-test="ts-batch-result"]').innerText()).trim()
  await shot(p, 'w1-batch-result')
}
const after = sql("select status, count(*) from workforce_timesheet_periods where company_id=1 group by status")
const audit = sql("select count(*) from company_audit_logs where company_id=1 and action='timesheet.approved' and created_at > now() - interval 10 minute")
// a manager limited to a team : the same batch through the API, refusals per sheet
const m = await login('manager@leezr.test')
const mp = await api(m, 'POST', '/api/workforce/timesheets/approve-batch', { dry_run: true })
const out = { clicks: 2, summary, left_one_by_one: left, reasons, approved, preview_seconds: previewSec, total_seconds: Math.round((Date.now() - t0) / 1000), before, after, audit_rows: audit,
  manager_preview: { status: mp.s, ready: mp.j?.ready?.length, refused: (mp.j?.refused || []).reduce((a, r) => ({ ...a, [r.code]: (a[r.code] || 0) + 1 }), {}) } }
console.log(JSON.stringify(out))
fs.writeFileSync(`${process.env.TRACES}/w1-batch.json`, JSON.stringify(out, null, 1))
await browser.close()
