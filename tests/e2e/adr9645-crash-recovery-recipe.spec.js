import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — reserve « recovery after an interruption between collection and activation ». Run with
// the Stripe webhook relay STOPPED (E2E_WEBHOOKS_OFF=1 : the webhook is lost). A real Stripe TEST card payment ; the
// process recording it is KILLED (SIGKILL) right after the payment is committed, before the activation ; then the REAL
// recovery task (billing:reconcile-spend-intents, every 5 min in production) finishes the job — never a second charge.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const env = { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }
const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], { env, encoding: 'utf8' }).trim().split('\n').pop())
const artisan = (...args) => execFileSync('php', ['artisan', ...args], { env, encoding: 'utf8' }).trim()

test.skip(!process.env.E2E_WEBHOOKS_OFF, 'needs the webhook relay stopped (the webhook is lost)')

test('Interruption réelle (SIGKILL) entre encaissement et activation, webhook perdu → la tâche de reprise active, un seul prélèvement', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded') // the money is taken at Stripe

  // the process handling the payment dies right after recording it
  let killed = null
  try {
    ctl('crash-sync', String(id))
  }
  catch (e) {
    killed = e.signal
  }
  expect(killed, 'the process was really killed').toBe('SIGKILL')

  let s = ctl('state', String(id), setup.marker)

  console.log(`[crash] after kill ${JSON.stringify({ intent: s.intent, invoice: s.invoice, payments: s.payments, active: s.active })}`)
  expect(s.intent.status).toBe('paid') // money recorded …
  expect(s.active).not.toContain('workforce_leave') // … but nothing activated
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)

  // the real recovery task, twice (a second run changes nothing)
  console.log(`[crash] reconcile ${artisan('billing:reconcile-spend-intents')}`)
  console.log(`[crash] reconcile ${artisan('billing:reconcile-spend-intents')}`)
  s = ctl('state', String(id), setup.marker)
  console.log(`[crash] recovered ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.active).toContain('workforce_leave')
  expect(s.module_invoices).toBe(1)
  expect(s.payments).toEqual([{ amount: s.invoice.amount, status: 'succeeded' }])
  expect(s.stripe.amount_received).toBe(s.invoice.amount) // one charge at Stripe, equal to the invoice
  expect(s.fulfilled_source).toEqual(['task'])
})

test('Interruption réelle (SIGKILL) PENDANT l\'enregistrement du paiement (transaction non validée), webhook perdu → la reprise relit Stripe, enregistre et active une fois', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded')
  let killed = null
  try {
    ctl('crash-sync', String(id), 'early')
  }
  catch (e) {
    killed = e.signal
  }
  expect(killed).toBe('SIGKILL')
  let s = ctl('state', String(id), setup.marker)

  console.log(`[crash-early] after kill ${JSON.stringify({ intent: s.intent, payments: s.payments, active: s.active })}`)
  expect(s.payments).toHaveLength(0) // rolled back : nothing half-written
  expect(s.intent.status).not.toBe('paid')

  console.log(`[crash-early] reconcile ${artisan('billing:reconcile-spend-intents')}`)
  console.log(`[crash-early] reconcile ${artisan('billing:reconcile-spend-intents')}`)
  s = ctl('state', String(id), setup.marker)
  console.log(`[crash-early] recovered ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.active).toContain('workforce_leave')
  expect(s.module_invoices).toBe(1)
  expect(s.payments).toEqual([{ amount: s.invoice.amount, status: 'succeeded' }])
  expect(s.stripe.amount_received).toBe(s.invoice.amount)
})
