/* eslint-disable camelcase, import/extensions -- API payload keys are snake_case ; Node ESM needs the extension */
// R2.1 : the Google « Public Sans » loader plugin is gone (it loaded on every page). A platform that EXPLICITLY saved a
// Google family must still get it through the typography mechanism (useApplyTypography : <link> to Google Fonts +
// --lzr-font-family), and the bundled local default (Inter) must inject its @font-face without any Google request.
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { test } from 'node:test'

function fakeDom() {
  const head = []
  const props = {}
  const store = {}
  const el = tag => ({ tagName: tag, id: '', remove() { const i = head.indexOf(this); if (i >= 0) head.splice(i, 1) } })

  globalThis.document = {
    head: { appendChild: n => head.push(n) },
    createElement: el,
    getElementById: id => head.find(n => n.id === id) || null,
    documentElement: { style: { setProperty: (k, v) => { props[k] = v }, removeProperty: k => { delete props[k] } } },
  }
  globalThis.localStorage = { getItem: k => store[k] ?? null, setItem: (k, v) => { store[k] = String(v) }, removeItem: k => { delete store[k] } }

  return { head, props, store }
}

test('a saved Google family still loads through the typography mechanism', async () => {
  const dom = fakeDom()
  const { applyTypography } = await import('../../resources/js/composables/useApplyTypography.js')

  applyTypography({ active_source: 'google', active_family_name: 'Poppins', font_faces: [], google_weights: [400, 600] })

  const link = dom.head.find(n => n.id === 'lzr-typography-google')

  assert.ok(link, 'a Google Fonts <link> is injected')
  assert.equal(link.rel, 'stylesheet')
  assert.match(link.href, /^https:\/\/fonts\.googleapis\.com\/css2\?family=Poppins:wght@400;600&display=swap$/)
  assert.equal(dom.props['--lzr-font-family'], '"Poppins"')
  assert.equal(JSON.parse(dom.store['lzr-typography']).active_source, 'google')
})

test('the bundled local default injects its faces and never calls Google', async () => {
  const dom = fakeDom()
  const { applyTypography } = await import('../../resources/js/composables/useApplyTypography.js')

  applyTypography({ active_source: 'local', active_family_name: 'Inter', font_faces: [{ weight: '100 900', style: 'normal', url: '/build/assets/InterVariable-x.woff2', format: 'woff2', preload: true }] })

  const faces = dom.head.find(n => n.id === 'lzr-typography-faces')

  assert.match(faces.textContent, /font-family: "Inter";[\s\S]*font-weight: 100 900;[\s\S]*InterVariable-x\.woff2[\s\S]*font-display: swap;/)
  assert.equal(dom.head.some(n => /googleapis/.test(n.href || '')), false)
  assert.equal(dom.props['--lzr-font-family'], '"Inter"')
})

test('the first paint (Blade early init) still handles a saved Google family, and no plugin loads Google on its own', () => {
  const blade = fs.readFileSync(new URL('../../resources/views/application.blade.php', import.meta.url), 'utf8')

  assert.match(blade, /t\.active_source === 'google'[\s\S]*fonts\.googleapis\.com\/css2\?family=/)
  assert.equal(fs.existsSync(new URL('../../resources/js/plugins/webfontloader.js', import.meta.url)), false)

  const pkg = JSON.parse(fs.readFileSync(new URL('../../package.json', import.meta.url), 'utf8'))

  assert.equal(pkg.dependencies?.webfontloader, undefined)
})
