// MF-6 — Leezr theme palettes (light / dark), governed by Platform › Paramètres › Thème.
//
// One brand colour gives two complete palettes : the light one keeps the brand as chosen (the platform's identity),
// the dark one derives an accessible nuance of it (ADR-743 : a single primary cannot be AA as text on white AND on a
// dark surface). Every token can be overridden per mode (advanced) ; only overrides are stored, the rest is generated,
// so a Leezr update of the defaults reaches every platform that kept them. Pure functions : no Vue, no DOM.

const HEX = /^#([0-9a-f]{6})$/i

/** The tokens a platform may set per mode (advanced customisation). */
export const PALETTE_TOKENS = ['primary', 'background', 'surface', 'contrast', 'text', 'border', 'success', 'info', 'warning', 'error']

export const LEEZR_BRAND = '#5D50E6'

// Leezr neutrals and semantic colours per mode (the Vuexy-derived defaults the product has always shipped)
const BASE = {
  light: {
    background: '#F8F7FA', surface: '#FFFFFF', text: '#2F2B3D',
    success: '#28C76F', info: '#00BAD1', warning: '#FF9F43', error: '#FF4C51',
  },
  dark: {
    background: '#25293C', surface: '#2F3349', text: '#E1DEF5',
    success: '#28C76F', info: '#00BAD1', warning: '#FF9F43', error: '#FF4C51',
  },
}

export const isHex = v => typeof v === 'string' && HEX.test(v)

export function toRgb(hex) {
  const m = HEX.exec(hex || '')
  if (!m)
    return null
  const n = parseInt(m[1], 16)

  return [(n >> 16) & 255, (n >> 8) & 255, n & 255]
}

export function toHex([r, g, b]) {
  return `#${[r, g, b].map(c => Math.max(0, Math.min(255, Math.round(c))).toString(16).padStart(2, '0')).join('')}`.toUpperCase()
}

/** a × (1 − t) + b × t, in sRGB (enough for neutrals tinted by a brand colour) */
export function mix(a, b, t) {
  const x = toRgb(a), y = toRgb(b)

  return toHex(x.map((c, i) => c + (y[i] - c) * t))
}

function luminance(hex) {
  return toRgb(hex).map(c => {
    const s = c / 255

    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4
  }).reduce((acc, c, i) => acc + c * [0.2126, 0.7152, 0.0722][i], 0)
}

/** A background on which light content reads better than dark content */
export function isDarkColor(hex) {
  return isHex(hex) && contrast(hex, '#FFFFFF') > contrast(hex, '#000000')
}

/** WCAG 2.x contrast ratio, 1 … 21 */
export function contrast(a, b) {
  const [l1, l2] = [luminance(a), luminance(b)].sort((x, y) => y - x)

  return Math.round(((l1 + 0.05) / (l2 + 0.05)) * 100) / 100
}

/** The nuance of `color` closest to it that reaches `ratio` against `against` (towards white or black). */
export function ensureContrast(color, against, ratio = 4.5) {
  if (contrast(color, against) >= ratio)
    return color.toUpperCase()
  const towards = luminance(against) < 0.5 ? '#FFFFFF' : '#000000'
  for (let t = 0.04; t <= 1; t += 0.04) {
    const c = mix(color, towards, t)
    if (contrast(c, against) >= ratio)
      return c
  }

  return towards
}

/** The text colour that reads best on `bg` : white, or the deep ink of the palette */
export function onColor(bg, ink = '#1B1830') {
  return contrast('#FFFFFF', bg) >= contrast(ink, bg) ? '#FFFFFF' : ink
}

/**
 * The full palette of a mode.
 * @param {'light'|'dark'} mode
 * @param {string} brand  the platform's brand colour (`primary_color`)
 * @param {Record<string,string|null>} overrides  per-token choices of the platform (advanced)
 */
export const STATUS_KEYS = ['success', 'info', 'warning', 'error']

/**
 * The status colour of a mode. 'legacy' : the colours the product has always shipped (Vuexy). 'accessible' (MF-6
 * proposal, owner's validation) : each one moved only as far as needed to read as text and icons on the surface
 * (4.5 : 1) — which also makes the content on a filled status (buttons, badges) readable, and the muted backgrounds
 * (derived by opacity) follow. Light deepens, dark lightens ; a hue already compliant is untouched.
 */
export function statusColor(color, surface, scheme = 'legacy', background = surface) {
  if (scheme !== 'accessible')
    return color.toUpperCase()

  // read where the colour really sits : the page canvas, the panel, and its own tonal tint (chips, alerts, avatars —
  // the status at ~16 % over the panel). The first nuance that passes on all three, from the shipped one.
  const grounds = c => [surface, background, mix(c, surface, 1 - TONAL_OPACITY)]
  const passes = c => grounds(c).every(g => contrast(c, g) >= 4.5)
  if (passes(color.toUpperCase()))
    return color.toUpperCase()
  const towards = luminance(surface) < 0.5 ? '#FFFFFF' : '#000000'
  for (let t = 0.02; t <= 1; t += 0.02) {
    const c = mix(color, towards, t)
    if (passes(c))
      return c
  }

  return towards
}

/** The opacity of the tonal variants (Vuexy chips, alerts, avatars) : the status colour over the panel */
const TONAL_OPACITY = 0.16

export function buildPalette(mode, brand, overrides = {}, { status = 'legacy' } = {}) {
  const b = isHex(brand) ? brand.toUpperCase() : LEEZR_BRAND
  const o = Object.fromEntries(Object.entries(overrides || {}).filter(([k, v]) => PALETTE_TOKENS.includes(k) && isHex(v)).map(([k, v]) => [k, v.toUpperCase()]))
  const base = BASE[mode] || BASE.light
  const background = o.background ?? base.background
  const surface = o.surface ?? base.surface
  const text = o.text ?? base.text

  // light : the brand as chosen ; dark : its nuance readable as text on the dark surface
  const primary = o.primary ?? (mode === 'dark' ? ensureContrast(b, surface, 4.5) : b)

  // the contrasted panel (auth desk, hero bands) : the brand's ink, deeper than everything else in both modes
  const contrastPanel = o.contrast ?? (mode === 'dark' ? mix(mix(b, '#07060C', 0.9), background, 0.15) : mix(b, '#0E0D17', 0.86))

  return {
    primary,
    'primary-darken-1': mode === 'dark' ? mix(primary, '#FFFFFF', 0.12) : mix(primary, '#000000', 0.14),
    'on-primary': onColor(primary),
    background,
    'on-background': text,
    surface,
    'on-surface': text,
    contrast: contrastPanel,
    'on-contrast': onColor(contrastPanel, text),
    ...Object.fromEntries(STATUS_KEYS.map(k => [k, o[k] ?? statusColor(base[k], surface, status, background)])),
    // the content on a filled status : the shipped white in legacy (always written back, so leaving the proposal
    // restores it), the readable one when the colours move
    ...Object.fromEntries(STATUS_KEYS.map(k => [`on-${k}`, status === 'accessible' ? onColor(o[k] ?? statusColor(base[k], surface, status, background)) : '#FFFFFF'])),
    border: o.border ?? text,
  }
}

/** The WCAG checks shown in the settings : text AA 4.5, large / graphic elements 3. */
export function paletteChecks(p) {
  const rows = [
    { key: 'text-background', fg: p['on-background'], bg: p.background, min: 4.5 },
    { key: 'text-surface', fg: p['on-surface'], bg: p.surface, min: 4.5 },
    { key: 'primary-surface', fg: p.primary, bg: p.surface, min: 4.5 },
    { key: 'on-primary', fg: p['on-primary'], bg: p.primary, min: 4.5 },
    { key: 'on-contrast', fg: p['on-contrast'], bg: p.contrast, min: 4.5 },
    ...['success', 'info', 'warning', 'error'].map(k => ({ key: `${k}-surface`, fg: p[k], bg: p.surface, min: 3 })),
  ]

  return rows.map(r => ({ ...r, ratio: contrast(r.fg, r.bg), pass: contrast(r.fg, r.bg) >= r.min }))
}

/** Keeps only valid overrides (what is stored) : { light: {...}, dark: {...} } */
export function cleanPalettes(palettes) {
  const out = {}
  for (const mode of ['light', 'dark']) {
    const kept = Object.fromEntries(Object.entries(palettes?.[mode] || {}).filter(([k, v]) => PALETTE_TOKENS.includes(k) && isHex(v)).map(([k, v]) => [k, v.toUpperCase()]))
    if (Object.keys(kept).length)
      out[mode] = kept
  }

  return out
}
