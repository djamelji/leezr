import { test } from '@playwright/test'
import fs from 'node:fs'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * M-E.3 UX/UI audit — interaction characterisation (recipe clone): empty search states, form validation, destructive
 * confirmations (opened then cancelled, never confirmed), toasts, and keyboard focus order on 3 pages.
 * Records screenshots and facts only; asserts nothing about target behaviour.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1440, height: 900 } })
test.setTimeout(900_000)

const OUT = '/private/tmp/claude-501/s/330569825461/scratchpad/me3/ux'
const NOW = new Date('2027-01-20T06:00:00Z')
fs.mkdirSync(OUT, { recursive: true })
const facts = {}
const shot = (page, n) => page.screenshot({ path: `${OUT}/IX-${n}.jpg`, type: 'jpeg', quality: 60 })
async function settle(page, ms = 1200) {
  await page.waitForLoadState('networkidle', { timeout: 10_000 }).catch(() => {})
  await page.waitForTimeout(ms)
}
async function dialogText(page) {
  return page.locator('.v-overlay--active .v-card, .v-overlay--active .v-navigation-drawer, [role="dialog"]').last().innerText({ timeout: 3000 }).then(t => t.slice(0, 600)).catch(() => '')
}
async function toastText(page) {
  return page.locator('.v-snackbar--active, .v-snackbar .v-snackbar__content, [role="status"], .v-snackbar').allInnerTexts().then(a => a.map(t => t.trim()).filter(Boolean).join(' || ').slice(0, 300)).catch(() => '')
}

async function focusWalk(page, n = 22) {
  const out = []
  for (let i = 0; i < n; i++) {
    await page.keyboard.press('Tab')
    await page.waitForTimeout(120)
    out.push(await page.evaluate(() => {
      const a = document.activeElement
      if (!a || a === document.body) return 'BODY'
      const s = getComputedStyle(a)
      const ring = (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || (s.boxShadow && s.boxShadow !== 'none')
      const overlay = a.closest('.v-btn, .v-list-item, .v-tab, .v-field')?.querySelector('.v-btn__overlay, .v-list-item__overlay, .v-field__outline')
      const ovOp = overlay ? parseFloat(getComputedStyle(overlay).opacity) : 0
      const r = a.getBoundingClientRect()
      const name = (a.getAttribute('aria-label') || a.innerText || a.getAttribute('placeholder') || a.getAttribute('title') || '').trim().replace(/\s+/g, ' ').slice(0, 40)
      const zone = a.closest('.layout-vertical-nav') ? 'nav' : a.closest('.layout-navbar') ? 'navbar' : a.closest('.layout-page-content') ? 'main' : 'other'
      return `${zone} ${a.tagName.toLowerCase()}${a.getAttribute('role') ? '[' + a.getAttribute('role') + ']' : ''} "${name}" ring=${ring ? 'y' : 'n'} ov=${ovOp.toFixed(2)} @${Math.round(r.x)},${Math.round(r.y)}`
    }))
  }
  return out
}

test('keyboard focus order on 3 pages', async ({ page }) => {
  await page.clock.install({ time: NOW })
  await page.goto('/login'); await settle(page)
  facts.kbLogin = await focusWalk(page, 8)
  facts.skipLink = await page.evaluate(() => [...document.querySelectorAll('a')].some(a => /contenu|content|skip/i.test(a.innerText) && a.getAttribute('href')?.startsWith('#')))
  await loginCompany(page, 'owner@leezr.test'); await settle(page)
  await page.goto('/company/people'); await settle(page)
  await page.locator('body').click({ position: { x: 5, y: 5 } }).catch(() => {})
  facts.kbPeople = await focusWalk(page, 40)
  await shot(page, 'kb-people-after-tabs')
  await page.goto('/company/workforce/leave'); await settle(page)
  facts.kbLeave = await focusWalk(page, 40)
  await shot(page, 'kb-leave-after-tabs')
  facts.skipLinkApp = await page.evaluate(() => [...document.querySelectorAll('a')].some(a => /aller au contenu|skip/i.test(a.innerText)))
  fs.writeFileSync(`${OUT}/IX-keyboard.json`, JSON.stringify(facts, null, 1))
})

test('owner interactions: empty search, add-person validation, destructive confirmations, toast', async ({ page }) => {
  await page.clock.install({ time: NOW })
  const f = {}
  await loginCompany(page, 'owner@leezr.test'); await settle(page)

  // Empty state through search
  await page.goto('/company/people'); await settle(page)
  const search = page.locator('.layout-page-content input[type="text"], .layout-page-content input[type="search"]').first()
  await search.fill('zzqxw-introuvable').catch(e => { f.searchErr = String(e.message).slice(0, 80) })
  await settle(page, 1500)
  f.peopleEmpty = (await page.locator('.layout-page-content').innerText()).slice(0, 900)
  await shot(page, 'people-empty-search')

  // Add person: open, try to submit empty
  await page.goto('/company/people'); await settle(page)
  await page.getByRole('button', { name: /Ajouter une personne/i }).first().click({ timeout: 5000 }).catch(e => { f.addErr = String(e.message).slice(0, 80) })
  await page.waitForTimeout(800)
  await shot(page, 'people-add-menu')
  f.addMenu = await page.locator('.v-overlay--active').last().innerText().catch(() => '')
  const quick = page.getByText(/Ajout rapide/i).first()
  if (await quick.isVisible().catch(() => false)) { await quick.click(); await page.waitForTimeout(900) }
  // touch then blur each visible text field in the drawer to reveal validation
  const drawer = page.locator('.v-navigation-drawer--active, .v-overlay--active').last()
  const ins = drawer.locator('input[type="text"], input[type="email"]')
  const n = await ins.count().catch(() => 0)
  for (let i = 0; i < Math.min(n, 6); i++) { await ins.nth(i).focus().catch(() => {}); await page.keyboard.press('Tab').catch(() => {}) }
  await page.waitForTimeout(500)
  const submit = drawer.getByRole('button', { name: /Ajouter|Créer|Enregistrer|Valider/i }).last()
  f.addSubmitDisabled = await submit.isDisabled().catch(() => null)
  await submit.click({ timeout: 2000 }).catch(() => {})
  await page.waitForTimeout(700)
  f.addValidation = await page.locator('.v-messages__message').allInnerTexts().catch(() => [])
  f.addDrawer = await dialogText(page)
  await shot(page, 'people-add-validation')
  await page.keyboard.press('Escape')

  // Destructive: delete a company role (open, read, cancel)
  await page.goto('/company/roles'); await settle(page)
  await shot(page, 'roles-list')
  const trash = page.locator('.layout-page-content button:has(.tabler-trash), .layout-page-content button[aria-label*="upprimer"]').first()
  if (await trash.isVisible().catch(() => false)) {
    await trash.click(); await page.waitForTimeout(800)
    f.roleDelete = await dialogText(page)
    await shot(page, 'roles-delete-confirm')
    await page.getByRole('button', { name: /Annuler/i }).last().click().catch(() => page.keyboard.press('Escape'))
  }
  else {
    // row action menu
    const dots = page.locator('.layout-page-content button:has(.tabler-dots-vertical)').first()
    if (await dots.isVisible().catch(() => false)) {
      await dots.click(); await page.waitForTimeout(600)
      f.roleMenu = await page.locator('.v-overlay--active').last().innerText().catch(() => '')
      await shot(page, 'roles-row-menu')
      const del = page.locator('.v-overlay--active .v-list-item').filter({ hasText: /Supprimer/i }).first()
      if (await del.isVisible().catch(() => false)) {
        await del.click(); await page.waitForTimeout(800)
        f.roleDelete = await dialogText(page)
        await shot(page, 'roles-delete-confirm')
        await page.getByRole('button', { name: /Annuler/i }).last().click().catch(() => page.keyboard.press('Escape'))
      }
      else await page.keyboard.press('Escape')
    }
  }

  // Destructive in the person file: departure / deactivate (open, read, cancel)
  await page.goto('/company/people/employee-1875'); await settle(page)
  const actions = page.getByRole('button', { name: /Actions|Plus/i }).first()
  if (await actions.isVisible().catch(() => false)) {
    await actions.click(); await page.waitForTimeout(600)
    f.personActions = await page.locator('.v-overlay--active').last().innerText().catch(() => '')
    await shot(page, 'person-actions-menu')
    await page.keyboard.press('Escape')
  }
  f.personHeaderButtons = await page.locator('.layout-page-content button').allInnerTexts().then(a => a.map(t => t.trim()).filter(Boolean).slice(0, 40)).catch(() => [])

  // Toast: save workforce general settings with no change
  await page.goto('/company/workforce/settings/general'); await settle(page)
  const saveBtn = page.locator('.layout-page-content').getByRole('button', { name: /Enregistrer/i }).first()
  f.settingsSaveVisible = await saveBtn.isVisible().catch(() => false)
  f.settingsSaveDisabled = await saveBtn.isDisabled().catch(() => null)
  if (f.settingsSaveVisible && !f.settingsSaveDisabled) {
    await saveBtn.click(); await page.waitForTimeout(700)
    f.toast = await toastText(page)
    await shot(page, 'settings-save-toast')
  }

  // Leave: refuse dialog wording, if any request row exists
  await page.goto('/company/workforce/leave'); await settle(page)
  f.leaveButtons = await page.locator('.layout-page-content button').allInnerTexts().then(a => a.map(t => t.trim()).filter(Boolean).slice(0, 40)).catch(() => [])

  fs.writeFileSync(`${OUT}/IX-owner.json`, JSON.stringify(f, null, 1))
})

test('platform interactions: company 360 destructive actions, plan editor validation', async ({ page }) => {
  await page.clock.install({ time: NOW })
  const f = {}
  await loginPlatform(page, 'admin@leezr.com'); await settle(page)
  await page.goto('/platform/companies/11'); await settle(page)
  f.headerButtons = await page.locator('.layout-page-content button').allInnerTexts().then(a => a.map(t => t.trim()).filter(Boolean).slice(0, 40)).catch(() => [])
  const susp = page.getByRole('button', { name: /Suspendre/i }).first()
  const more = page.locator('.layout-page-content button:has(.tabler-dots-vertical)').first()
  if (await susp.isVisible().catch(() => false)) {
    await susp.click(); await page.waitForTimeout(800)
    f.suspendDialog = await dialogText(page)
    await shot(page, 'pl-company-suspend-confirm')
    await page.getByRole('button', { name: /Annuler/i }).last().click().catch(() => page.keyboard.press('Escape'))
  }
  else if (await more.isVisible().catch(() => false)) {
    await more.click(); await page.waitForTimeout(600)
    f.moreMenu = await page.locator('.v-overlay--active').last().innerText().catch(() => '')
    await shot(page, 'pl-company-more-menu')
    await page.keyboard.press('Escape')
  }
  await page.goto('/platform/companies'); await settle(page)
  const s = page.locator('.layout-page-content input').first()
  await s.fill('zzqxw-introuvable').catch(() => {})
  await settle(page, 1500)
  f.companiesEmpty = (await page.locator('.layout-page-content').innerText()).slice(0, 600)
  await shot(page, 'pl-companies-empty-search')
  fs.writeFileSync(`${OUT}/IX-platform.json`, JSON.stringify(f, null, 1))
})

test('confirm dialogs (opened, read, cancelled)', async ({ page, browser }) => {
  await page.clock.install({ time: NOW })
  const f = {}
  await loginCompany(page, 'owner@leezr.test'); await settle(page)
  for (const [label, n] of [[/Suspendre l'accès/i, 'suspend'], [/Préparer le départ/i, 'departure']]) {
    await page.goto('/company/people/employee-1875'); await settle(page)
    await page.getByRole('button', { name: /^Actions/i }).first().click().catch(() => {})
    await page.waitForTimeout(600)
    await page.locator('.v-overlay--active .v-list-item').filter({ hasText: label }).first().click({ timeout: 4000 }).catch(e => { f[`${n}Err`] = String(e.message).slice(0, 80) })
    await page.waitForTimeout(1000)
    f[n] = await dialogText(page)
    await shot(page, `person-${n}-confirm`)
    await page.keyboard.press('Escape')
  }
  await page.goto('/company/catalogs/documents'); await settle(page)
  const trash = page.locator('.layout-page-content button:has(.tabler-trash)').first()
  if (await trash.isVisible().catch(() => false)) {
    await trash.click(); await page.waitForTimeout(800)
    f.catalogDelete = await dialogText(page)
    await shot(page, 'catalog-delete-confirm')
    await page.getByRole('button', { name: /Annuler/i }).last().click().catch(() => {})
    await page.waitForTimeout(800)
    f.afterCancel = await dialogText(page)
    await shot(page, 'catalog-delete-after-cancel')
  }
  fs.writeFileSync(`${OUT}/IX-destructive-company.json`, JSON.stringify(f, null, 1))

  const ctx = await browser.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', baseURL: process.env.E2E_BASE_URL, viewport: { width: 1440, height: 900 } })
  const p = await ctx.newPage()
  await p.clock.install({ time: NOW })
  const g = {}
  await loginPlatform(p, 'admin@leezr.com'); await settle(p)
  await p.goto('/platform/companies/11'); await settle(p)
  await p.getByRole('button', { name: /^Actions/i }).first().click().catch(() => {})
  await p.waitForTimeout(700)
  g.actionsMenu = await p.locator('.v-overlay--active').last().innerText().catch(() => '')
  await shot(p, 'pl-company-actions-menu')
  const susp = p.locator('.v-overlay--active .v-list-item').filter({ hasText: /Suspendre/i }).first()
  if (await susp.isVisible().catch(() => false)) {
    await susp.click(); await p.waitForTimeout(900)
    g.suspend = await dialogText(p)
    await shot(p, 'pl-company-suspend-confirm')
    await p.getByRole('button', { name: /Annuler/i }).last().click().catch(() => p.keyboard.press('Escape'))
    await p.waitForTimeout(800)
    g.afterCancel = await dialogText(p)
  }
  else await p.keyboard.press('Escape')
  await p.goto('/platform/access/roles'); await settle(p)
  const t2 = p.locator('.layout-page-content button:has(.tabler-trash)').first()
  if (await t2.isVisible().catch(() => false)) {
    await t2.click(); await p.waitForTimeout(800)
    g.roleDelete = await dialogText(p)
    await shot(p, 'pl-role-delete-confirm')
    await p.getByRole('button', { name: /Annuler/i }).last().click().catch(() => {})
    await p.waitForTimeout(800)
    g.afterCancel2 = await dialogText(p)
    await shot(p, 'pl-role-delete-after-cancel')
  }
  fs.writeFileSync(`${OUT}/IX-destructive-platform.json`, JSON.stringify(g, null, 1))
  await ctx.close()
})
