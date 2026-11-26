// ADR-910 R7 — visual pass of the screens changed by R1.1 → R7 : desktop / mobile × light / dark, MARKED clone only.
import { login, shot, note, save, browser, BASE, sql, metrics } from '../../scenarios/lib.mjs'
const RUN = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))
const pages = [['payroll', `/company/workforce/payroll/${RUN}`], ['absences-files', '/company/workforce/leave/files'], ['time', '/company/workforce/time'],
  ['planning', '/company/workforce/planning'], ['me', '/company/workforce/me'], ['person-ilyes', '/company/people/employee-1818']]
for (const [mobile, dark] of [[false, false], [false, true], [true, false], [true, true]]) {
  const p = await login('owner@leezr.test', { mobile, dark })
  const tag = `${mobile ? 'mobile' : 'desktop'}-${dark ? 'dark' : 'light'}`
  for (const [k, path] of pages) {
    await p.goto(BASE + path, { waitUntil: 'networkidle' }).catch(() => {}); await p.waitForTimeout(2200)
    const m = await metrics(p).catch(() => null)
    await shot(p, `${k}-${tag}`)
    note(`${k} ${tag}`, { overflowX: m?.overflowX ?? null, unnamed: m?.unnamed, trunc: m?.trunc, raw: m?.raw })
  }
  // keyboard : the first Tab reaches the skip link
  await p.keyboard.press('Tab'); note(`first-tab ${tag}`, await p.evaluate(() => document.activeElement?.className + ' ' + (document.activeElement?.textContent || '').trim().slice(0, 40)))
}
save('r7-visual'); await browser.close()
