// ADR-967.5 (DM-3) — the display shell under several tabs (ChatGPT DM-3 review, point 4). One refresh token per
// browser (one cookie), single use : only the LEADER tab may present it. Run with a short access life so that many
// rotations happen during the recipe (served with DEVICES_ACCESS_TTL=60 : a rotation every ~30 s) :
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/adr9675-device-multitab.spec.js
// Scenarios : 2 then 3 tabs through several rotations · the lock holder closes · network cut across a rotation ·
// rotation response lost after the server rotated · a browser WITHOUT Web Locks (lease fallback).
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { OUT, approve, deviceIdNamed, fixtures, launch, login, newContext, stateOf, tokenState, waitState } from './dm3-devices.js'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(900_000)
test.describe.configure({ mode: 'serial' })

const NAME = 'Écran multi-onglets (recette)'
const NAME_NOLOCKS = 'Écran sans Web Locks (recette)'
const FIX = fixtures([NAME, NAME_NOLOCKS])

let opBrowser, devBrowser, op, ctx, tabs = [], deviceId

const states = () => Promise.all(tabs.map(stateOf))
const count = (list, s) => list.filter(x => x === s).length

test.beforeAll(async () => {
  expect(FIX.a.super).toBe(false)
  opBrowser = await launch()
  devBrowser = await launch()
  op = await (await newContext(opBrowser, { viewport: { width: 1440, height: 900 } })).newPage()
  await login(op, FIX, 'a')
  ctx = await newContext(devBrowser)
})

test.afterAll(async () => {
  await opBrowser?.close()
  await devBrowser?.close()
})

test('M1. two then three tabs : one leader, the others on standby, many rotations, never a replay', async () => {
  tabs.push(await ctx.newPage())
  await tabs[0].goto('/display', { waitUntil: 'networkidle' })
  await waitState(tabs[0], 'pairing', 30_000)
  await approve(op, tabs[0], FIX, NAME)
  await waitState(tabs[0], 'connected', 30_000)
  deviceId = deviceIdNamed(NAME)
  const start = tokenState(deviceId)

  for (let i = 1; i < 3; i++) {
    tabs.push(await ctx.newPage())
    await tabs[i].goto('/display', { waitUntil: 'networkidle' })
    await waitState(tabs[i], 'standby', 15_000)
  }
  await tabs[1].screenshot({ path: `${OUT}/m1-standby-tab.png` })

  await tabs[0].waitForTimeout(200_000) // a rotation at the first heartbeat after the access token is 30 s from expiry : ~ every 60 s
  const s = await states()
  expect(count(s, 'connected')).toBe(1)
  expect(count(s, 'standby')).toBe(2)
  const end = tokenState(deviceId)
  expect(end.status).toBe('active')
  expect(end.reuse_alerts).toBe(0)
  expect(end.live).toBe(1)
  expect(end.refresh - start.refresh).toBeGreaterThanOrEqual(3)
  console.log(`[M1] rotations during 200 s : ${end.refresh - start.refresh}`)
})

test('M2. the lock holder closes : another tab takes over, nothing is replayed', async () => {
  const before = tokenState(deviceId)
  await tabs[0].close()
  tabs = tabs.slice(1)
  await expect.poll(async () => count(await states(), 'connected'), { timeout: 30_000, intervals: [1000] }).toBe(1)
  expect(count(await states(), 'standby')).toBe(1)
  await tabs[0].waitForTimeout(70_000) // the new leader rotates too
  const after = tokenState(deviceId)
  expect(after).toMatchObject({ status: 'active', reuse_alerts: 0, live: 1 })
  expect(after.refresh).toBeGreaterThan(before.refresh)
})

test('M3. network cut across a rotation : the leader waits, refreshes when back, no replay', async () => {
  await ctx.setOffline(true)
  await ctx.pages()[0].waitForTimeout(75_000) // the access token expires while offline
  const s = await states()
  expect(count(s, 'interrupted')).toBe(1)
  await ctx.setOffline(false)
  await expect.poll(async () => count(await states(), 'connected'), { timeout: 90_000, intervals: [1000] }).toBe(1)
  expect(tokenState(deviceId)).toMatchObject({ status: 'active', reuse_alerts: 0, live: 1 })
})

test('M4. rotation response lost after the server rotated : strict policy, one explicit outcome, no loop', async () => {
  const leader = (await Promise.all(tabs.map(async p => [p, await stateOf(p)]))).find(([, s]) => s === 'connected')[0]
  let attempts = 0
  await ctx.route('**/api/device/token/refresh', async route => {
    attempts++
    if (attempts === 1) {
      const old = (await ctx.cookies()).find(c => c.name === 'lzd_rt')
      await route.fetch() // the server receives the request and rotates…
      await ctx.addCookies([old]) // …the new cookie never reaches the browser (worst case : lost with the headers)
      await route.abort('connectionreset')
    }
    else {
      await route.continue()
    }
  })
  // the leader refreshes only when its access token is close to expiry (up to a full access life after M3) : wait for
  // that first attempt, THEN for the retry — one 60 s window for both raced the heartbeat cadence
  await expect.poll(() => attempts, { timeout: 90_000, intervals: [1000] }).toBeGreaterThan(0)
  await expect.poll(() => attempts, { timeout: 60_000, intervals: [1000] }).toBeGreaterThan(1) // the retry presents the old token
  await expect.poll(() => stateOf(leader), { timeout: 30_000, intervals: [1000] }).toBe('repair')
  const outcome = tokenState(deviceId)
  console.log(`[M4] outcome after a lost rotation response : ${JSON.stringify(outcome)}`)
  expect(outcome.status).toBe('suspended') // replay detected (RFC 9700) : strict policy kept
  expect(outcome.reuse_alerts).toBe(1)
  const seen = attempts
  await leader.waitForTimeout(40_000)
  expect(attempts).toBe(seen) // no refresh loop once re-pairing is needed
  expect(count(await states(), 'repair')).toBe(1)
  await leader.screenshot({ path: `${OUT}/m4-lost-rotation-repair.png` })
  await ctx.unroute('**/api/device/token/refresh')
})

test('M5. a browser without Web Locks : lease fallback, one leader, takeover, no replay', async () => {
  const noLocks = await newContext(devBrowser)
  await noLocks.addInitScript(() => Object.defineProperty(Navigator.prototype, 'locks', { get: () => undefined, configurable: true }))
  const a = await noLocks.newPage()
  await a.goto('/display', { waitUntil: 'networkidle' })
  expect(await a.evaluate(() => navigator.locks)).toBeUndefined()
  await waitState(a, 'pairing', 30_000)
  await approve(op, a, FIX, NAME_NOLOCKS)
  await waitState(a, 'connected', 30_000)
  const id = deviceIdNamed(NAME_NOLOCKS)
  const b = await noLocks.newPage()
  await b.goto('/display', { waitUntil: 'networkidle' })
  await waitState(b, 'standby', 15_000)
  await b.waitForTimeout(100_000)
  expect(await stateOf(a)).toBe('connected')
  expect(await stateOf(b)).toBe('standby')
  expect(tokenState(id)).toMatchObject({ status: 'active', reuse_alerts: 0, live: 1 })

  // simultaneous acquisitions (localStorage has no compare-and-set) : both tabs reload at the same instant, 5 times ;
  // the BroadcastChannel announcement + settle period must always leave ONE leader and never a replay
  for (let round = 1; round <= 5; round++) {
    await Promise.all([a.reload(), b.reload()])
    await expect.poll(async () => [await stateOf(a), await stateOf(b)].sort().join(','), { timeout: 60_000, intervals: [1000] }).toBe('connected,standby')
    await a.waitForTimeout(5_000)
    expect([await stateOf(a), await stateOf(b)].sort().join(',')).toBe('connected,standby')
  }
  expect(tokenState(id)).toMatchObject({ status: 'active', reuse_alerts: 0, live: 1 })
  const leaderTab = (await stateOf(a)) === 'connected' ? a : b
  const other = leaderTab === a ? b : a

  await leaderTab.close() // pagehide releases the lease ; the other takes over
  await waitState(other, 'connected', 40_000)
  await other.waitForTimeout(70_000)
  expect(tokenState(id)).toMatchObject({ status: 'active', reuse_alerts: 0, live: 1 })
  await noLocks.close()
})
