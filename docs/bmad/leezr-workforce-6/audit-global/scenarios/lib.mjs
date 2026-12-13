// Global Workforce audit (2026-11-26) — shared harness. MARKED recipe clone only (leezr_audit_ga1, served on :8885).
// Real browser (Chrome via Playwright), real clicks ; every /api/ response and JS error is recorded. Never leezr.test.
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execFileSync } from 'node:child_process'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')

export const { BASE = 'http://127.0.0.1:8885', OUT, DB = 'leezr_audit_ga1' } = process.env
if (!/^leezr_audit_/.test(DB) || !/127\.0\.0\.1|localhost/.test(BASE)) throw new Error('clone only')
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
export const R = {}, errors = [], net = []
export const note = (k, v) => { R[k] = v; console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
export const art = (...a) => execFileSync('php', ['artisan', ...a], { cwd: (process.env.LEEZR_ROOT || process.cwd()), env: { ...process.env, DB_DATABASE: DB, CACHE_STORE: 'array', QUEUE_CONNECTION: 'sync' } }).toString()
export const sql = q => execFileSync('mysql', [`--defaults-extra-file=${process.env.MYCNF}`, '-N', '-B', DB, '-e', q]).toString().trim()
export const browser = await chromium.launch({ channel: 'chrome', headless: true })

export async function login(email, { mobile = false, dark = false, platform = false } = {}) {
  const ctx = await browser.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile, acceptDownloads: true })
  const p = await ctx.newPage()
  p._who = email
  p.on('pageerror', e => errors.push({ who: email, url: p.url(), js: e.message.slice(0, 200) }))
  p.on('response', r => { const u = r.url(); if (u.includes('/api/')) net.push({ who: email, page: new URL(p.url()).pathname, m: r.request().method(), s: r.status(), api: new URL(u).pathname }) })
  await p.goto(BASE + (platform ? '/platform/login' : '/login'), { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 25000 }); await p.waitForTimeout(800)
  if (dark) { await p.evaluate(() => { document.cookie = 'Vuexy-theme=dark; path=/' }); await p.reload({ waitUntil: 'networkidle' }) }
  return p
}
export const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 50 }).catch(() => {})
export const api = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => {
  const g = n => decodeURIComponent((document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1] || '')
  const cid = g('currentCompanyId').replace(/^"|"$/g, '')
  const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': g('XSRF-TOKEN'), ...(cid ? { 'X-Company-Id': cid } : {}) }, body: body ? JSON.stringify(body) : undefined })
  let j = null; try { j = await r.json() } catch {}
  return { s: r.status, j }
}, { m, path, body })
// page metrics : overflow, unnamed buttons, truncated text, visible alerts / empty states, headings, main actions
export const metrics = p => p.evaluate(() => {
  const vis = e => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden' }
  const btns = [...document.querySelectorAll('button, a.v-btn, [role="button"]')].filter(vis)
  const unnamed = btns.filter(b => !(b.innerText || '').trim() && !b.getAttribute('aria-label') && !b.getAttribute('title')).length
  const trunc = [...document.querySelectorAll('.text-truncate, .v-list-item-title, .v-chip__content, th, .v-tab, .v-btn__content, .v-card-title')].filter(vis).filter(e => e.scrollWidth > e.clientWidth + 1).map(e => (e.innerText || '').trim().slice(0, 40)).filter(Boolean)
  return {
    h: [...document.querySelectorAll('h1,h2,h3,h4,h5,.v-card-title,.text-h4,.text-h5')].filter(vis).map(e => e.innerText.trim()).filter(Boolean).slice(0, 6),
    overflowX: document.documentElement.scrollWidth > window.innerWidth + 2,
    unnamed, trunc: [...new Set(trunc)].slice(0, 8),
    alerts: [...document.querySelectorAll('.v-alert, [role="alert"]')].filter(vis).map(e => e.innerText.trim().replace(/\s+/g, ' ').slice(0, 160)).slice(0, 5),
    actions: btns.map(b => (b.innerText || b.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ')).filter(t => t && t.length < 40).slice(0, 25),
    tabs: [...document.querySelectorAll('.v-tab')].filter(vis).map(e => e.innerText.trim()).filter(Boolean),
    empty: /Aucun|aucune|Rien à|No data|Pas de/.test(document.querySelector('main, .layout-page-content')?.innerText || ''),
    raw: (document.querySelector('main, .layout-page-content')?.innerText.match(/\b[a-z]+(_[a-z]+)+\b|\b[a-zA-Z]+\.[a-z][a-zA-Z]+\.[a-zA-Z.]+\b/g) || []).slice(0, 8),
  }
})
export const save = name => { fs.writeFileSync(`${process.env.TRACES}/${name}.json`, JSON.stringify({ R, errors, net: net.filter(n => n.s >= 400) }, null, 1)) }
export const pick = async (p, sel, ...labels) => { await p.locator(sel).first().locator('.v-field').first().click(); await p.waitForTimeout(400); for (const l of labels) { await p.locator('.v-overlay--active .v-list-item', { hasText: l }).first().click({ timeout: 5000 }); await p.waitForTimeout(250) }
  if (await p.locator('.v-menu > .v-overlay__content .v-list').first().isVisible().catch(() => false)) { await p.locator(sel).first().locator('.v-field').first().click({ position: { x: 5, y: 5 } }).catch(() => {}); await p.waitForTimeout(250) } }
export const setDate = (p, scope, v) => p.locator(scope).first().evaluate((root, v) => { const el = [...root.querySelectorAll('input')].find(i => i._flatpickr); el._flatpickr.setDate(v, true) }, v)
export const txt = async (p, sel) => ((await p.locator(sel).first().innerText({ timeout: 3000 }).catch(() => '')) || '').replace(/\s+/g, ' ').trim()
