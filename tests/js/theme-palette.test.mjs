import test from 'node:test'
import assert from 'node:assert/strict'
import { buildPalette, cleanPalettes, contrast, ensureContrast, paletteChecks } from '../../resources/js/core/theme/palette.js'

test('contrast follows WCAG (black on white 21, same colour 1)', () => {
  assert.equal(contrast('#000000', '#FFFFFF'), 21)
  assert.equal(contrast('#5D50E6', '#5D50E6'), 1)
})

test('light keeps the brand as chosen ; dark derives a nuance readable on the dark surface (ADR-743)', () => {
  const light = buildPalette('light', '#7367F0')
  const dark = buildPalette('dark', '#7367F0')
  assert.equal(light.primary, '#7367F0')
  assert.notEqual(dark.primary, '#7367F0')
  assert.ok(contrast(dark.primary, dark.surface) >= 4.5)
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

test('status colours : legacy kept by default ; the accessible proposal reaches 4.5 on the surface, the canvas and its own tonal tint in both modes, minimal moves', async () => {
  const { STATUS_KEYS, mix } = await import('../../resources/js/core/theme/palette.js')
  const legacy = buildPalette('light', '#5D50E6')
  assert.equal(legacy.success, '#28C76F')
  assert.equal(legacy['on-success'], '#FFFFFF', 'legacy keeps the shipped content colour')
  for (const mode of ['light', 'dark']) {
    const p = buildPalette(mode, '#5D50E6', {}, { status: 'accessible' })
    for (const k of STATUS_KEYS) {
      assert.ok(contrast(p[k], p.surface) >= 4.5, `${mode} ${k}`)
      assert.ok(contrast(p[k], p.background) >= 4.5, `${mode} ${k} on the canvas`)
      assert.ok(contrast(p[k], mix(p[k], p.surface, 0.84)) >= 4.5, `${mode} ${k} on its tonal tint`)
      assert.ok(contrast(p[`on-${k}`], p[k]) >= 4.5, `${mode} on-${k}`)
    }
    assert.deepEqual(paletteChecks(p).filter(c => !c.pass).map(c => c.key), [], mode)
  }
  assert.equal(buildPalette('dark', '#5D50E6', {}, { status: 'accessible' }).warning, '#FF9F43', 'already compliant : untouched')
  assert.equal(buildPalette('light', '#5D50E6', { success: '#00FF00' }, { status: 'accessible' }).success, '#00FF00', 'a platform choice wins')
})
