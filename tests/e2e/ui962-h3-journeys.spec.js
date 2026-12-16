// ADR-962 (H3) — daily journeys measured per profile, desktop + phone, from the home : clicks until the action is done
// (the action itself counts one), intermediate screens (distinct addresses), and actions impossible on a phone.
// Nothing is submitted : the journey stops on the visible, enabled action control. Clone + fixture users.
import fs from 'node:fs'
import path from 'node:path'
import { test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const LABEL = process.env.UI962_H3_LABEL || 'after'
const OUT = path.resolve(`docs/bmad/ui-audit-962/captures/h3-${LABEL}`)

fs.mkdirSync(OUT, { recursive: true })

const JOURNEYS = [
  { profile: 'salarie', email: 'salarie@leezr.test', key: 'clock-in', label: 'Pointer', steps: [], target: '[data-test="home-clock-in"]' },
  { profile: 'salarie', email: 'salarie@leezr.test', key: 'send-sheet', label: 'Envoyer sa feuille de temps', steps: [{ nav: '/company/workforce/time' }, { click: '[data-test="asn-tab-timesheets"]:visible, [data-test="asn-mtab-timesheets"]:visible' }], target: '[data-test="ts-row-submit"]' },
  { profile: 'salarie', email: 'salarie@leezr.test', key: 'request-leave', label: 'Demander une absence', steps: [{ nav: '/company/my-space' }, { click: '[data-test="asn-tab-absences"]:visible, [data-test="asn-mtab-absences"]:visible' }], target: '[data-test="me-request-leave"]' },
  { profile: 'salarie', email: 'salarie@leezr.test', key: 'find-document', label: 'Retrouver un document', steps: [{ nav: '/company/my-space' }, { click: '[data-test="asn-tab-documents"]:visible, [data-test="asn-mtab-documents"]:visible' }], target: 'text=/Mes documents|À fournir/' },

  // MF-2 : the home card « feuilles à envoyer » leads to « Mon espace › Mes heures », where the sheet is sent
  { profile: 'salarie', email: 'salarie@leezr.test', key: 'send-sheet-home', label: 'Envoyer sa feuille (raccourci accueil)', steps: [{ click: '[data-test="home-card-sheets"]' }], target: '[data-test="my-hours"]:visible' },
  { profile: 'salarie', email: 'salarie@leezr.test', key: 'request-leave-home', label: 'Demander une absence (raccourci)', steps: [{ click: '[data-test="home-card-request-leave"]' }], target: '[data-test="me-leave-from"]:visible' },
  { profile: 'manager', email: 'manager@leezr.test', key: 'decide-leave', label: 'Traiter une absence', steps: [{ click: '[data-test^="home-decision-leave"]' }], target: 'button:has-text("Valider")' },
  { profile: 'rh', email: 'rh-nopay@leezr.test', key: 'open-contract', label: 'Ouvrir un contrat', steps: [{ nav: '/company/workforce/contracts' }, { click: '[data-test="contracts-table"] tbody tr:has(td + td):visible, [data-test="contracts-mobile-list"] .v-list-item:visible' }], target: '[data-test="contract-sheet"]:visible', needs: '[data-test="contracts-table"] tbody tr:has(td + td), [data-test="contracts-mobile-list"] .v-list-item' },
]

async function navTo(page, href, mobile, count) {
  // R2.2 LEEZR ONE : on a phone the navigation is the bottom bar + its « Plus » sheet (the off-canvas drawer is gone) ;
  // same journey : the entry is reached from the navigation, one tap more when it sits in the sheet
  if (mobile) {
    const tab = page.locator(`[data-test="shell-bottom-bar"] a[href^="${href}"]`).first()
    if (!(await tab.isVisible().catch(() => false))) {
      await page.locator('[data-test="shell-bottom-more"]').click({ timeout: 3000 })
      count()
      await page.waitForTimeout(400)
    }
    const target = (await tab.isVisible().catch(() => false)) ? tab : page.locator(`[data-test="shell-bottom-sheet"] a[href^="${href}"]`).first()

    await target.click({ timeout: 5000 })
    count()

    return
  }
  const link = page.locator(`.layout-vertical-nav a[href^="${href}"]`).first()
  if (!(await link.isVisible())) {
    await page.locator(`.layout-vertical-nav .nav-group:has(a[href^="${href}"]) > .nav-group-label`).first().click({ timeout: 3000 })
    count()
    await page.waitForTimeout(300)
  }
  await link.click({ timeout: 5000 })
  count()
}

for (const device of ['desktop', 'mobile']) {
  test(`h3 journeys — ${device}`, async ({ browser }) => {
    test.setTimeout(420000)

    const results = []
    for (const j of JOURNEYS) {
      const page = await browser.newPage(device === 'mobile' ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } })
      let clicks = 0
      const count = () => { clicks++ }
      const screens = new Set()

      page.on('framenavigated', f => { if (f === page.mainFrame()) screens.add(new URL(f.url()).pathname) })
      let outcome = 'ok'
      try {
        await loginCompany(page, j.email, FIXTURE_PASSWORD)
        await page.goto('/home', { waitUntil: 'load' })
        await page.waitForTimeout(2000)
        screens.clear()
        for (const [i, s] of j.steps.entries()) {
          // a journey that needs data (a contract to open) says so instead of a false « ok » on an empty list
          if (j.needs && i === j.steps.length - 1 && !(await page.locator(j.needs).count())) throw new Error('aucune donnée dans le périmètre sur le clone')
          if (s.nav) await navTo(page, s.nav, device === 'mobile', count)
          else if (s.tab) { await page.getByRole('tab', { name: s.tab }).first().click({ timeout: 8000 }); count() }
          else if (s.click) { await page.locator(s.click).first().click({ timeout: 8000 }); count() }
          await page.waitForTimeout(1500)
        }
        const target = page.locator(j.target).first()

        await target.waitFor({ state: 'visible', timeout: 10000 })
        if (await target.isDisabled().catch(() => false)) outcome = 'disabled'
        clicks++ // the action itself
      }
      catch (e) {
        outcome = `impossible : ${String(e.message).split('\n')[0].slice(0, 120)}`
      }
      await page.screenshot({ path: path.join(OUT, `journey-${j.key}-${device}.png`) }).catch(() => {})
      results.push({ profile: j.profile, journey: j.label, clicks, screens: screens.size, outcome })
      await page.close()
    }
    fs.writeFileSync(path.join(OUT, `journeys-${device}.json`), `${JSON.stringify(results, null, 2)}\n`)
  })
}
