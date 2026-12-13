// ADR-967.13 (LC-5) — the service worker URL carries the build ; the worker itself caches no API and no HTML.
import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { buildVersion } from '../../resources/js/modules/platform-admin/devices/displayServiceWorker.js'

const doc = srcs => ({ querySelectorAll: () => srcs.map(s => ({ getAttribute: () => s })) })

test('the build version is the hash of the entry script', () => {
  assert.equal(buildVersion(doc(['/build/assets/main-D_eyPTWk.js'])), 'D_eyPTWk')
  assert.equal(buildVersion(doc(['https://x.test/other.js', 'https://leezr.test/build/assets/main-AbC123xy.js'])), 'AbC123xy')
  assert.equal(buildVersion(doc([])), 'dev') // vite dev server : no hashed entry
})

test('the worker only caches hashed build files and its static offline page', () => {
  const sw = fs.readFileSync(new URL('../../public/display-sw.js', import.meta.url), 'utf8')
  const code = sw.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '')
  assert.match(code, /pathname\.startsWith\('\/build\/assets\/'\)/)
  assert.doesNotMatch(code, /\/api\//) // the API is never named, so never cached
  assert.equal((code.match(/cache\.put\(/g) || []).length, 1) // one single write : the build file branch
  assert.match(code, /request\.mode === 'navigate'[\s\S]*fetch\(request\)\.catch/) // HTML : network only
  assert.match(code, /key\.startsWith\('leezr-display-'\) && key !== ASSETS && key !== SHELL/) // old builds dropped
})

test('the display manifest is scoped to /display', () => {
  const m = JSON.parse(fs.readFileSync(new URL('../../public/display.webmanifest', import.meta.url), 'utf8'))
  assert.equal(m.scope, '/display')
  assert.equal(m.start_url, '/display')
  assert.ok(m.icons.some(i => i.purpose === 'maskable'))
})
