import { login, browser, BASE, note } from './jlib.mjs'
import { save } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const [who, ...paths] = process.argv.slice(2)
const p = await login(who, { platform: who.endsWith('leezr.com') })
for (const u of paths) {
  await p.goto(BASE + u, { waitUntil: 'networkidle' }).catch(() => {}); await p.waitForTimeout(1800)
  const d = await p.evaluate(() => { const v = e => e.getBoundingClientRect().width > 0
    return { dt: [...new Set([...document.querySelectorAll('.layout-page-content [data-test]')].filter(v).map(e => e.dataset.test.replace(/-\d+$/, '-N')))].join(' '),
      btn: [...new Set([...document.querySelectorAll('.layout-page-content button, .layout-page-content a.v-btn')].filter(v).map(b => (b.innerText || b.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ')).filter(Boolean))].join(' | ') } })
  console.log('##', u, '\nDT', d.dt.slice(0, 1500), '\nBTN', d.btn.slice(0, 900))
}
await browser.close()
