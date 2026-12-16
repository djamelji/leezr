// @ts-check
// Leezr 4.2 — AUDIT : non-destructive isolation probes (GET only, marked clone only — global-setup, ADR-831).
// A member of « Sec Recette » / the owner of « Pending Approval Co » tries to reach data of Leezr Logistics or Beta Services
// by manipulating ids or the company header ; a company session tries Platform APIs ; a driver tries management APIs.
// Expected : refusal (401/403/404). Ids by stable keys (recipe-refs.js, R0 reference environment).
import fs from 'node:fs'
import { test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'
import { REF } from './recipe-refs.js'

// audit campaign only : skipped by a normal E2E run
test.skip(!process.env.AUDIT_PASSWORD_FILE, 'Leezr 4.2 audit campaign only (AUDIT_PASSWORD_FILE)')
const PASSWORD = process.env.AUDIT_PASSWORD_FILE ? fs.readFileSync(process.env.AUDIT_PASSWORD_FILE, 'utf8').trim() : ''
const OUT = process.env.E2E_OUT ? `${process.env.E2E_OUT}/isolation.json` : 'docs/bmad/leezr-4-2-audit/data/isolation.json' // ADR-894.1 : recipes write under E2E_OUT, the tracked reference captures stay
const results = []

const probe = async (page, who, label, path, headers = {}) => {
  const r = await page.evaluate(async ({ p, h }) => {
    const get = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]
    const res = await fetch(p, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(get('XSRF-TOKEN') || ''), 'X-Company-Id': h.company ?? decodeURIComponent(get('currentCompanyId') || '') }, credentials: 'include' })
    let body = ''
    try { body = JSON.stringify(await res.json()).slice(0, 160) } catch { /* no body */ }

    return { status: res.status, body }
  }, { p: path, h: headers })
  const refused = [401, 403, 404, 422].includes(r.status)
  results.push({ who, label, path, header: headers.company ?? null, status: r.status, refused, body: refused ? '' : '[contenu masqué]' })
  fs.writeFileSync(OUT, JSON.stringify(results, null, 1))
}

test('isolation probes', async ({ page }) => {
  test.setTimeout(6 * 60 * 1000)
  const L = REF.company.logistics
  const B = REF.company.beta
  const employeeL = REF.employee['admin@leezr.test'] // an employee of Leezr Logistics
  const memberL = REF.membership['admin@leezr.test'] // a member of Leezr Logistics
  const employeeB = REF.employee['ownerb@leezr.test'] // the employee of Beta Services
  const shipmentL = REF.shipment['SHP-DEMO-0001']
  const invoiceL = REF.invoice['INV-RECETTE-OWNER']

  // limited member of Sec Recette → Leezr Logistics data
  await loginCompany(page, 'sec-member@test.test', PASSWORD)
  await probe(page, 'membre Sec Recette', `en-tête X-Company-Id = ${L} (non membre)`, '/api/company', { company: String(L) })
  await probe(page, 'membre Sec Recette', 'liste des personnes de Leezr Logistics', '/api/company/people', { company: String(L) })
  await probe(page, 'membre Sec Recette', `salarié ${employeeL} (Leezr Logistics) via sa propre société`, `/api/workforce/employees/${employeeL}/file`)
  await probe(page, 'membre Sec Recette', `membre ${memberL} (Leezr Logistics)`, `/api/company/members/${memberL}`)
  await probe(page, 'membre Sec Recette', `expédition ${shipmentL} (Leezr Logistics)`, `/api/shipments/${shipmentL}`)
  await probe(page, 'membre Sec Recette', `facture ${invoiceL} (Leezr Logistics)`, `/api/billing/invoices/${invoiceL}`)
  await probe(page, 'membre Sec Recette', 'ticket 1 (autre société)', '/api/support/tickets/1')
  await probe(page, 'membre Sec Recette', 'API Platform avec session Company', '/api/platform/companies')
  await probe(page, 'membre Sec Recette', 'gestion des rôles sans droit', '/api/company/roles')
  await page.context().clearCookies()

  // owner of Pending Approval Co → Leezr Logistics / Beta Services
  await loginCompany(page, 'pending@leezr.test', PASSWORD)
  await probe(page, 'propriétaire Pending Approval Co', `salarié ${employeeB} (Beta Services)`, `/api/workforce/employees/${employeeB}/file`)
  await probe(page, 'propriétaire Pending Approval Co', `membre ${memberL} (Leezr Logistics)`, `/api/company/members/${memberL}`)
  await probe(page, 'propriétaire Pending Approval Co', `documents du membre ${memberL} (Leezr Logistics)`, `/api/company/members/${memberL}/documents`)
  await probe(page, 'propriétaire Pending Approval Co', `en-tête X-Company-Id = ${B}`, '/api/company/people', { company: String(B) })
  await page.context().clearCookies()

  // driver of Leezr Logistics → management APIs of its own company
  await loginCompany(page, 'bob@leezr.test', PASSWORD)
  await probe(page, 'chauffeur Leezr Logistics', 'liste des membres', '/api/company/members')
  await probe(page, 'chauffeur Leezr Logistics', 'rôles', '/api/company/roles')
  await probe(page, 'chauffeur Leezr Logistics', 'facturation', '/api/billing/subscription')
  await probe(page, 'chauffeur Leezr Logistics', 'export salariés', '/api/workforce/employees/export')
  await probe(page, 'chauffeur Leezr Logistics', 'journal d\'audit', '/api/audit')
  await probe(page, 'chauffeur Leezr Logistics', 'paie', '/api/workforce/payroll')
})
