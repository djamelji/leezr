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
