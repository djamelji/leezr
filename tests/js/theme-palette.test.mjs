import test from 'node:test'
import assert from 'node:assert/strict'
import { buildPalette, cleanPalettes, contrast, ensureContrast, paletteChecks } from '../../resources/js/core/theme/palette.js'

test('contrast follows WCAG (black on white 21, same colour 1)', () => {
  assert.equal(contrast('#000000', '#FFFFFF'), 21)
  assert.equal(contrast('#5D50E6', '#5D50E6'), 1)
})

test('the brand is kept as chosen when it reads ; otherwise its nearest readable nuance (button, link, focus — RELEASE-FIX-01 B)', async () => {
  const { primaryContrast } = await import('../../resources/js/core/theme/palette.js')

  // Leezr's brand reads (5.59 : 1) : untouched in light
  assert.equal(buildPalette('light', '#5D50E6').primary, '#5D50E6')

  // a brand too light for a link or a button label (yellow 1.63 : 1, cyan 2.35, Vuexy violet 4.26, grey) moves minimally
  for (const brand of ['#FFC107', '#00BAD1', '#7367F0', '#808080']) {
    for (const mode of ['light', 'dark']) {
      const p = buildPalette(mode, brand)

      assert.ok(contrast(p.primary, p.surface) >= 4.5, `${mode} ${brand} link / focus on the panel`)
      assert.ok(contrast(p.primary, p.background) >= 4.5, `${mode} ${brand} on the canvas`)
      assert.ok(contrast(p['on-primary'], p.primary) >= 4.5, `${mode} ${brand} main button label`)
      assert.ok(primaryContrast(p.primary, p.surface, p.background) < 5.2 || primaryContrast(brand, p.surface, p.background) >= 4.5, `${mode} ${brand} minimal move`)
    }
  }
  assert.notEqual(buildPalette('dark', '#7367F0').primary, '#7367F0')
})

test('the contrasted panel follows the mode : deeper than the background in dark, its text readable in both', () => {
  for (const mode of ['light', 'dark']) {
    const p = buildPalette(mode, '#5D50E6')

    assert.ok(contrast(p['on-contrast'], p.contrast) >= 4.5, mode)
  }
  const dark = buildPalette('dark', '#5D50E6')

  assert.ok(contrast(dark.contrast, '#000000') < contrast(dark.background, '#000000'), 'dark panel deeper than the background')
})

test('overrides win per mode and only valid ones are kept', () => {
  const p = buildPalette('dark', '#5D50E6', { primary: '#C8C2FF', surface: 'nope', foo: '#000000' })

  assert.equal(p.primary, '#C8C2FF')
  assert.equal(p.surface, '#2F3349')
  assert.deepEqual(cleanPalettes({ light: { primary: '#abcdef', bad: '#000000' }, dark: { surface: 'x' } }), { light: { primary: '#ABCDEF' } })
})

test('the default Leezr palettes pass every text check in both modes', () => {
  for (const mode of ['light', 'dark']) {
    const failing = paletteChecks(buildPalette(mode, '#5D50E6')).filter(c => c.min === 4.5 && !c.pass)

    assert.deepEqual(failing.map(c => c.key), [], mode)
  }
})

test('ensureContrast moves only as far as needed', () => {
  const c = ensureContrast('#7367F0', '#2F3349', 4.5)

  assert.ok(contrast(c, '#2F3349') >= 4.5)
  assert.ok(contrast(c, '#2F3349') < 7)
})

test('status colours (RELEASE-FIX-01 B) : accessible for everyone — 4.5 on the panel, the canvas, the tonal tint and filled ; minimal moves ; a failing custom colour is flagged', async () => {
  const { STATUS_KEYS, mix, statusContrast } = await import('../../resources/js/core/theme/palette.js')

  const expected = {
    light: { success: '#177340', info: '#00707D', warning: '#8F5926', error: '#B8373A' },
    dark: { success: '#42CE80', info: '#33C8DA', warning: '#FF9F43', error: '#FF9B9E' },
  }

  for (const mode of ['light', 'dark']) {
    const p = buildPalette(mode, '#5D50E6')
    for (const k of STATUS_KEYS) {
      assert.equal(p[k], expected[mode][k], `${mode} ${k}`)
      assert.ok(contrast(p[k], p.surface) >= 4.5, `${mode} ${k} on the panel`)
      assert.ok(contrast(p[k], p.background) >= 4.5, `${mode} ${k} on the canvas`)
      assert.ok(contrast(p[k], mix(p[k], p.surface, 0.84)) >= 4.5, `${mode} ${k} on its tonal tint`)
      assert.ok(contrast(p[`on-${k}`], p[k]) >= 4.5, `${mode} on-${k}`)
      assert.ok(statusContrast(p[k], p.surface, p.background) >= 4.5)
    }
    assert.deepEqual(paletteChecks(p).filter(c => !c.pass).map(c => c.key), [], mode)
  }

  // a platform choice still wins, but a non-readable one is flagged (and refused on save : ThemePalettePolicy)
  const custom = buildPalette('light', '#5D50E6', { success: '#00FF00' })

  assert.equal(custom.success, '#00FF00')
  assert.deepEqual(paletteChecks(custom).filter(c => !c.pass).map(c => c.key), ['success-surface'])
})

// ─── R2.1 LEEZR ONE : canvas, derived tokens, solid secondary text ──────────────────────────────────────────────
test('R2.1 : the default light canvas is #F3F2F7 and a platform background override still wins', () => {
  assert.equal(buildPalette('light', '#5D50E6').background, '#F3F2F7')
  assert.equal(buildPalette('dark', '#5D50E6').background, '#25293C')
  assert.equal(buildPalette('light', '#5D50E6', { background: '#F8F7FA' }).background, '#F8F7FA')
})

test('R2.1 : the derived tokens are the validated ones (DESIGN-SYSTEM.md §1) in both modes', async () => {
  const { DERIVED_TOKENS } = await import('../../resources/js/core/theme/palette.js')

  assert.deepEqual(DERIVED_TOKENS, ['inset', 'line', 'muted', 'brand-tint', 'primary-on-tint'])

  const light = buildPalette('light', '#5D50E6')
  const dark = buildPalette('dark', '#5D50E6')

  assert.deepEqual([light.inset, light.line, light.muted, light['brand-tint'], light['primary-on-tint']], ['#EAE9EF', '#E6E6E8', '#696772', '#F4F3FD', '#5D50E6'])
  assert.deepEqual([dark.inset, dark.line, dark.muted, dark['brand-tint']], ['#202334', '#484B61', '#AFAEC5', '#404264'])
})

test('R2.1 : the secondary text reads (4.5 : 1) on the panel, the canvas and the inset, for any brand and mode', () => {
  for (const brand of ['#5D50E6', '#FFC107', '#00BAD1', '#7367F0', '#808080', '#0E7C66']) {
    for (const mode of ['light', 'dark']) {
      const p = buildPalette(mode, brand)

      for (const bg of [p.surface, p.background, p.inset])
        assert.ok(contrast(p.muted, bg) >= 4.5, `${mode} ${brand} muted on ${bg}`)
      assert.ok(contrast(p['on-surface'], p.inset) >= 4.5, `${mode} ${brand} text on the inset`)
      assert.ok(contrast(p['primary-on-tint'], p['brand-tint']) >= 4.5, `${mode} ${brand} brand on its tint`)
      assert.deepEqual(paletteChecks(p).filter(c => !c.pass).map(c => c.key), [], `${mode} ${brand}`)
    }
  }
})

test('R2.1 : the status colours and the readable primary are unchanged by the new canvas', () => {
  const before = buildPalette('light', '#5D50E6', { background: '#F8F7FA' })
  const after = buildPalette('light', '#5D50E6')

  for (const k of ['primary', 'on-primary', 'success', 'info', 'warning', 'error', 'on-success', 'on-info', 'on-warning', 'on-error'])
    assert.equal(after[k], before[k], k)
})

test('R2.1 : the derived tokens follow the platform overrides (never stored)', () => {
  const p = buildPalette('light', '#5D50E6', { surface: '#FAFAF7', text: '#222222' })

  assert.ok(contrast(p.muted, p.inset) >= 4.5)
  assert.deepEqual(cleanPalettes({ light: { muted: '#000000', inset: '#111111' } }), {})
})

test('R2.1 : the PHP policy BASE canvas mirrors palette.js', async () => {
  const fs = await import('node:fs')
  const php = fs.readFileSync(new URL('../../app/Core/Theme/ThemePalettePolicy.php', import.meta.url), 'utf8')

  assert.match(php, /'light' => \['background' => '#F3F2F7', 'surface' => '#FFFFFF', 'text' => '#2F2B3D'\]/)
  assert.match(php, /'dark' => \['background' => '#25293C', 'surface' => '#2F3349', 'text' => '#E1DEF5'\]/)
})

test('R2.1 : the derived tokens and checks match the shared fixture (PHP ThemePalettePolicy reads the same file)', async () => {
  const fs = await import('node:fs')
  const fixture = JSON.parse(fs.readFileSync(new URL('../Fixtures/theme-derived-tokens.json', import.meta.url), 'utf8'))

  assert.ok(fixture.cases.length >= 6)
  for (const c of fixture.cases) {
    const p = buildPalette(c.mode, c.brand, c.overrides)
    const checks = Object.fromEntries(paletteChecks(p).filter(r => r.key in c.checks).map(r => [r.key, r.ratio]))

    assert.deepEqual(Object.fromEntries(Object.keys(c.tokens).map(k => [k, p[k]])), c.tokens, `${c.case} ${c.mode}`)
    assert.deepEqual(checks, c.checks, `${c.case} ${c.mode}`)

    // the settings screen refuses exactly what the API refuses (only a mode with overrides)
    const refused = Object.keys(c.overrides).length ? paletteChecks(p).filter(r => r.key in c.checks && !r.pass).map(r => `${c.mode}.${r.key}`) : []

    assert.deepEqual(refused.sort(), [...c.refused].sort(), `${c.case} ${c.mode} refused`)
  }
  assert.ok(fixture.cases.some(c => c.refused.includes('dark.on-contrast')) && fixture.cases.some(c => c.refused.includes('light.text-inset')))
})

test('R2.1 : the hover of a filled status keeps its label readable (darken-1 moves away from the content colour)', () => {
  for (const brand of ['#5D50E6', '#FFC107'])
    for (const mode of ['light', 'dark']) {
      const p = buildPalette(mode, brand)

      for (const k of ['success', 'info', 'warning', 'error'])
        assert.ok(contrast(p[`on-${k}`], p[`${k}-darken-1`]) >= contrast(p[`on-${k}`], p[k]), `${mode} ${k}`)
    }
})
