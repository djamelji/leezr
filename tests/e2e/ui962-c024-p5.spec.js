// ADR-962.20 (C-024 P5) — company settings out of the person file :
//  1. first hire : no establishment → « Créer le premier établissement » → the ONE form (Réglages › Organisation) →
//     back to the contract, typed data kept, the new establishment selected ;
//  2. a reader without the setting right : no creation offered, the settings form does not open ;
//  3. access : « Gérer l'accès » leads to the ONE lifecycle place (Accès) ; the dialog only grants a first access.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const NO_ACCOUNT = process.env.UI962_TREAT || '7'
const WITH_ACCOUNT = process.env.UI962_ACCOUNT || '1237'

const forbiddenWatch = page => {
  const forbidden = []
  page.on('response', r => { if (r.status() === 403) forbidden.push(r.url().replace(/^https?:\/\/[^/]+/, '')) })

  return forbidden
}

for (const device of ['desktop', 'mobile']) {
  test(`first establishment from the contract, data kept — owner — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    const forbidden = forbiddenWatch(page)
    await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
    // « no establishment yet » : the company's list is shown empty to the contract form (first hire)
    let firstHire = true
    await page.route('**/regulatory-context**', async route => {
      if (!firstHire) return route.continue()
      const res = await route.fetch()
      const json = await res.json()
      json.options.establishments = []
      await route.fulfill({ response: res, json }).catch(() => {})
    })
    await page.goto(`/company/people/employee-${NO_ACCOUNT}?do=add-contract`, { waitUntil: 'load' })
    const create = page.locator('[data-test="contract-create-establishment"]')
    await expect(create).toBeVisible({ timeout: 30000 })
    const seen = { button: (await create.innerText()).trim() }
    seen.hint = await page.getByText('Créez votre premier établissement').count()
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p5/first-establishment-contract-${device}.png` })
    firstHire = false
    const coef = `P5-${device}-${Date.now() % 10000}`
    await page.locator('[data-test="contract-coefficient"] input').fill(coef)
    await create.click()
    await expect(page).toHaveURL(/organization\/establishments\?create=1/)
    await expect(page.locator('[data-test="org-est-name"] input:visible').last()).toBeVisible({ timeout: 20000 })
    await page.waitForTimeout(1500)
    const name = `P5 Atelier ${device} ${Date.now() % 10000}`
    await page.locator('[data-test="org-est-name"] input:visible').last().fill(name)
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p5/first-establishment-form-${device}.png` })
    await page.locator('[data-test="org-est-submit"]:visible').last().click()
    await expect(page).toHaveURL(new RegExp(`/company/people/employee-${NO_ACCOUNT}`), { timeout: 20000 })
    await expect(page.locator('[data-test="contract-coefficient"] input')).toHaveValue(coef, { timeout: 20000 })
    await expect(page.locator('[data-test="contract-establishment"]')).toContainText(name, { timeout: 20000 })
    seen.kept = coef
    seen.selected = name
    seen.url_clean = !page.url().includes('establishment=')
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p5/first-establishment-back-${device}.png` })
    seen.forbidden_calls = forbidden
    console.log(`[c024-p5 establishment ${device}]`, JSON.stringify(seen))
    expect(forbidden).toEqual([])
    expect(seen.url_clean).toBe(true)
  })

  test(`no settings right : nothing to create — manager — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    const forbidden = forbiddenWatch(page)
    await loginCompany(page, 'manager@leezr.test', FIXTURE_PASSWORD)
    await page.goto(`/company/people/employee-${NO_ACCOUNT}/contract`, { waitUntil: 'load' })
    await page.waitForTimeout(4000)
    const seen = {
      create_in_contract: await page.locator('[data-test="contract-create-establishment"]').count(),
      create_in_frame: await page.locator('[data-test="rc-create-establishment"]').count(),
      new_doc_type: await page.locator('[data-test="person-doc-new-type"]').count(),
    }
    await page.goto(`/company/workforce/organization/establishments?create=1&return=${encodeURIComponent(`/company/people/employee-${NO_ACCOUNT}`)}`, { waitUntil: 'load' })
    await page.waitForTimeout(3000)
    seen.settings_form_opened = await page.locator('[data-test="org-est-name"]:visible').count()
    seen.forbidden_calls = forbidden.filter(u => !u.includes('/company/people/'))
    console.log(`[c024-p5 manager ${device}]`, JSON.stringify(seen))
    expect(seen.create_in_contract + seen.create_in_frame + seen.settings_form_opened).toBe(0)
  })

  test(`access lifecycle in one place — owner — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    const forbidden = forbiddenWatch(page)
    await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
    const seen = {}
    // a person WITH an account : « Gérer l'accès » → the Access section (resend / suspend / restore / remove live there)
    await page.goto(`/company/people/employee-${WITH_ACCOUNT}`, { waitUntil: 'load' })
    await page.locator('[data-test="person-actions"]').waitFor({ timeout: 30000 })
    await page.waitForTimeout(2000)
    await page.locator('[data-test="person-actions-menu"]').click()
    await page.locator('[data-test="person-action-manage-access"]').click()
    await expect(page.locator('[data-test="person-access"]')).toBeVisible({ timeout: 20000 })
    seen.with_account = {
      landed: 'Accès',
      dialog_lifecycle: await page.locator('[data-test="emp-suspend"]:visible, [data-test="emp-revoke"]:visible').count(),
      section_actions: await page.locator('[data-test="person-suspend"], [data-test="person-restore"], [data-test="person-resend"]').count(),
      distinct: (await page.locator('[data-test="person-access-distinct"]').count()) ? (await page.locator('[data-test="person-access-distinct"]').innerText()).slice(0, 60) : null,
    }
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p5/access-${device}.png` })
    // a person WITHOUT an account : the dialog grants a first access (nothing is sent here)
    await page.goto(`/company/people/employee-${NO_ACCOUNT}`, { waitUntil: 'load' })
    await page.locator('[data-test="person-actions"]').waitFor({ timeout: 30000 })
    await page.waitForTimeout(2000)
    await page.locator('[data-test="person-actions-menu"]').click()
    const entry = page.locator('[data-test="person-action-manage-access"]')
    if (await entry.count()) {
      await entry.click()
      await page.waitForTimeout(1500)
      seen.no_account = { dialog: await page.locator('.v-dialog:visible').count(), lifecycle: await page.locator('[data-test="emp-suspend"]:visible, [data-test="emp-revoke"]:visible').count() }
    }
    seen.forbidden_calls = forbidden.filter(u => !u.includes('/company/people/'))
    console.log(`[c024-p5 access ${device}]`, JSON.stringify(seen))
    expect(seen.with_account.dialog_lifecycle).toBe(0)
    expect(seen.forbidden_calls).toEqual([])
  })
}
