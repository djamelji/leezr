// ADR-962 H2 — BASELINE of the company activation journey (before / after) : registration screens, fields typed,
// clicks, dead ends, then the first home. Fictitious company on the recipe clone ; no official lookup (no SIRET sent).
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { expect, test } from '@playwright/test'

const LABEL = process.env.UI962_H2_LABEL || 'before'
const OUT = path.resolve(`docs/bmad/ui-audit-962/captures/h2-${LABEL}`)
fs.mkdirSync(OUT, { recursive: true })

async function fillVisible(page, counters, secret) {
  // text-like inputs still empty, inside the active step only
  const scope = page.locator('.v-window-item--active')
  const inputs = scope.locator('input:visible:not([type=checkbox]):not([type=radio]):not([readonly]), textarea:visible')
  for (let i = 0; i < await inputs.count(); i++) {
    const el = inputs.nth(i)
    if (await el.inputValue().catch(() => 'x')) continue
    const type = (await el.getAttribute('type')) || 'text'
    const label = ((await el.evaluate(n => {
      const wrap = n.closest('.v-input')
      const own = wrap?.querySelector('.v-label, label')?.textContent
      const prev = wrap?.parentElement?.querySelector(':scope > label, :scope > .v-label')?.textContent

      return own || prev || n.getAttribute('aria-label') || n.getAttribute('placeholder') || n.id || ''
    })) || '').toLowerCase()
    const MAP = [
      [/^siret/, '73282932000074'], [/^n° tva|^tva/, 'FR40732829320'], [/code ape|naf/, '4941A'], [/^rue|adresse$/, '12 rue de la Gare'],
      [/compl|ligne 2|région|promo|coupon/, null], [/^ville/, 'Lyon'], [/postal/, '69001'], [/téléphone/, '601020304'], [/mail/, `h2-${Date.now()}@leezr.test`],
      [/prénom/, 'Camille'], [/^nom$|^nom de famille/, 'Martin'], [/mot de passe|password/, secret], [/entreprise|société|raison/, 'Transports Recette H2'],
    ]
    const hit = MAP.find(([re]) => re.test(label.trim()))
    if (hit && hit[1] === null) continue
    let v = hit ? hit[1] : (type === 'password' ? secret : 'Transports Recette H2')
    if (type === 'email') v = `h2-${Date.now()}@leezr.test`
    await el.fill(v).catch(() => {})
    counters.typed++
  }
  // selects still empty : take the first proposal (e.g. legal status)
  const selects = scope.locator('.v-select:visible')
  for (let i = 0; i < await selects.count(); i++) {
    const sel = selects.nth(i)
    if ((await sel.locator('.v-select__selection').count()) > 0) continue
    await sel.click().catch(() => {})
    await page.locator('.v-overlay--active .v-list-item').first().click().catch(() => {})
    counters.clicks += 2
  }
  const radios = scope.locator('input[type=radio]')
  if ((await radios.count()) > 0 && !(await scope.locator('input[type=radio]:checked').count())) {
    await radios.first().check({ force: true }).catch(() => {}); counters.clicks++
  }
  // check-boxes only when the step stays blocked without them (consent, confirmation) — never an option to buy
  const next = page.locator('[data-test="register-next"]')
  const blocked = !(await next.isVisible().catch(() => false)) || await next.isDisabled().catch(() => true)
  if (blocked) {
    const boxes = scope.locator('input[type=checkbox]:visible')
    for (let i = 0; i < await boxes.count(); i++) {
      if (!(await boxes.nth(i).isChecked())) { await boxes.nth(i).check({ force: true }).catch(() => {}); counters.clicks++ }
      if (await next.isVisible().catch(() => false) && !(await next.isDisabled())) break
    }
  }
}

for (const device of ['desktop', 'mobile']) {
  test(`activation journey ${LABEL} (${device})`, async ({ browser }) => {
    test.setTimeout(300000)
    const page = await browser.newPage({ locale: 'fr-FR', ...(device === 'mobile' ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } }) })
    const secret = `${crypto.randomBytes(12).toString('base64url')}Aa1!`
    const counters = { typed: 0, clicks: 0 }
    const steps = []
    await page.goto('/register', { waitUntil: 'networkidle' })
    for (let n = 1; n <= 9; n++) {
      await page.waitForTimeout(800)
      const title = (await page.locator('.v-window-item--active h4, .v-window-item--active h5, .v-window-item--active .text-h4, .v-window-item--active .text-h5').first().textContent().catch(() => '') || '').trim()
      // activity step : pick the transport trade
      const trade = page.locator('.v-window-item--active').getByText(/logisti|transport/i).first()
      if (await trade.isVisible().catch(() => false) && n === 1) { await trade.click(); counters.clicks++ }
      await fillVisible(page, counters, secret)
      const fields = await page.locator('.v-window-item--active input:visible, .v-window-item--active textarea:visible').count()
      await page.screenshot({ path: path.join(OUT, `${device}-${String(n).padStart(2, '0')}.png`), fullPage: device === 'mobile' })
      steps.push({ n, title, fields, height: await page.evaluate(() => document.documentElement.scrollHeight) })
      const next = page.locator('[data-test="register-next"]')
      if (!(await next.isVisible().catch(() => false))) break
      if (await next.isDisabled()) { steps.push({ n, deadEnd: 'next disabled after generic filling' }); break }
      await next.click(); counters.clicks++
    }
    // last step : create
    const submit = page.getByRole('button', { name: /créer|commencer|valider|create/i }).last()
    if (await submit.isVisible().catch(() => false) && await submit.isEnabled()) {
      await submit.click(); counters.clicks++
      await page.waitForURL(u => !u.pathname.startsWith('/register'), { timeout: 60000 }).catch(() => {})
      await page.waitForLoadState('networkidle')
      await page.waitForTimeout(1500)
      await page.screenshot({ path: path.join(OUT, `${device}-home.png`), fullPage: device === 'mobile' })
    }
    const result = { device, label: LABEL, landed: new URL(page.url()).pathname, screens: steps.filter(s => !s.deadEnd).length, ...counters, steps }
    fs.writeFileSync(path.join(OUT, `journey-${device}.json`), JSON.stringify(result, null, 1))
    expect(steps.length).toBeGreaterThan(0)
  })
}
