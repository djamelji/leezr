// exploration helper : open a page, click a button by its visible name, dump the overlay text. Clone only.
import { login, browser, BASE, shot } from './jlib.mjs'
const [who, path, ...names] = process.argv.slice(2)
const p = await login(who)
await p.goto(BASE + path, { waitUntil: 'networkidle' }).catch(() => {}); await p.waitForTimeout(1500)
for (const n of names) {
  const [kind, val] = n.includes('::') ? n.split('::') : ['btn', n]
  const loc = kind === 'btn' ? p.getByRole('button', { name: val }) : kind === 'text' ? p.getByText(val, { exact: false }) : kind === 'tab' ? p.locator('.v-tab', { hasText: val }) : p.locator(val)
  await loc.first().click({ timeout: 6000 }).catch(e => console.log('MISS', n))
  await p.waitForTimeout(1500)
}
console.log('URL', new URL(p.url()).pathname)
const ov = await p.locator('.v-overlay--active').last().innerText().catch(() => '')
console.log((ov || await p.locator('.layout-page-content').innerText()).replace(/\n+/g, ' ¦ ').slice(0, 2500))
console.log('DATATEST', (await p.evaluate(() => [...document.querySelectorAll('[data-test]')].filter(e => e.getBoundingClientRect().width > 0).map(e => e.dataset.test))).slice(0, 80).join(' '))
await shot(p, 'x-' + (process.env.TAG || 'last')); await browser.close()
