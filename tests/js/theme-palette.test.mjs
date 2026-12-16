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
