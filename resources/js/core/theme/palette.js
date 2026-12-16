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
// R2.1 LEEZR ONE : the light canvas is #F3F2F7 (panel / canvas 1.07 → 1.11 : the panels read without a heavy shadow).
// A platform that chose its own `background` keeps it (an override always wins).
const BASE = {
  light: {
    background: '#F3F2F7', surface: '#FFFFFF', text: '#2F2B3D',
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

/** The opacity of the tonal variants (Vuexy chips, alerts, avatars) : the status colour over the panel. */
export const TONAL_OPACITY = 0.16

/** The minimum a status colour reaches : it is read as text (badges, alerts, links, figures). WCAG AA. */
export const STATUS_MIN = 4.5

/** The contrast a status colour really gets : the worst of where it sits — the panel, the page canvas, its own tonal
 * tint — and of the content on its filled form (buttons, badges ; white or the palette's ink). */
export function statusContrast(color, surface, background = surface) {
  const grounds = [surface, background, mix(color, surface, 1 - TONAL_OPACITY)]
  const onFill = Math.max(contrast('#FFFFFF', color), contrast('#1B1830', color))

  return Math.min(...grounds.map(g => contrast(color, g)), onFill)
}

/** The contrast the primary really gets : as text / link / focus ring on the panel and the canvas, and for the
 * content of a filled primary button (white or the ink). */
export function primaryContrast(color, surface, background = surface) {
  const onFill = Math.max(contrast('#FFFFFF', color), contrast('#1B1830', color))

  return Math.min(contrast(color, surface), contrast(color, background), onFill)
}

/**
 * The primary of a mode (RELEASE-FIX-01 B, ChatGPT 2026-12-16 : customisation never makes the main button, the focus
 * or the links unreadable). The brand as chosen when it reads (Leezr's does : 5.59 : 1) ; otherwise moved only as far
 * as needed — light deepens, dark lightens.
 */
export function readablePrimary(color, surface, background = surface) {
  const chosen = color.toUpperCase()
  if (primaryContrast(chosen, surface, background) >= STATUS_MIN)
    return chosen
  const towards = luminance(surface) < 0.5 ? '#FFFFFF' : '#000000'
  for (let t = 0.02; t <= 1; t += 0.02) {
    const c = mix(color, towards, t)
    if (primaryContrast(c, surface, background) >= STATUS_MIN)
      return c
  }

  return towards
}

/**
 * The status colour of a mode (RELEASE-FIX-01 B, ChatGPT reception 2026-12-16 : the accessible palette for everyone,
 * no legacy switch). The shipped hue moved only as far as needed to read on the panel, the canvas AND its own tonal
 * tint (4.5 : 1) : light deepens, dark lightens ; a hue already compliant is untouched.
 */
export function statusColor(color, surface, background = surface) {
  const shipped = color.toUpperCase()
  if (statusContrast(shipped, surface, background) >= STATUS_MIN)
    return shipped
  const towards = luminance(surface) < 0.5 ? '#FFFFFF' : '#000000'
  for (let t = 0.02; t <= 1; t += 0.02) {
    const c = mix(color, towards, t)
    if (statusContrast(c, surface, background) >= STATUS_MIN)
      return c
  }

  return towards
}

export function buildPalette(mode, brand, overrides = {}) {
  const b = isHex(brand) ? brand.toUpperCase() : LEEZR_BRAND
  const o = Object.fromEntries(Object.entries(overrides || {}).filter(([k, v]) => PALETTE_TOKENS.includes(k) && isHex(v)).map(([k, v]) => [k, v.toUpperCase()]))
  const base = BASE[mode] || BASE.light
  const background = o.background ?? base.background
  const surface = o.surface ?? base.surface
  const text = o.text ?? base.text

  // the brand as chosen when it reads as a button, a link and a focus ring ; else its nearest readable nuance
  const primary = o.primary ?? readablePrimary(b, surface, background)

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
    ...Object.fromEntries(STATUS_KEYS.map(k => [k, o[k] ?? statusColor(base[k], surface, background)])),

    // the content on a filled status (buttons, badges) : the more readable of white and the ink
    ...Object.fromEntries(STATUS_KEYS.map(k => [`on-${k}`, onColor(o[k] ?? statusColor(base[k], surface, background))])),

    // R2.1 : the hover of a filled status (Vuexy uses `<status>-darken-1`) moves AWAY from its content colour, so the
    // label keeps its contrast (the shipped static #24B364… were lighter than the accessible statuses : 2.7 : 1)
    ...Object.fromEntries(STATUS_KEYS.map(k => {
      const c = o[k] ?? statusColor(base[k], surface, background)

      return [`${k}-darken-1`, mix(c, onColor(c) === '#FFFFFF' ? '#000000' : '#FFFFFF', 0.14)]
    })),
    border: o.border ?? text,
    ...derivedTokens(mode, { background, surface, text, primary }),
  }
}

/** The tokens LEEZR ONE adds (R2.1, DESIGN-SYSTEM.md §1) — derived, never stored : they follow the brand, the canvas,
 * the panel and the text of the mode (overrides included), with the formulas of the validated design generator. */
export const DERIVED_TOKENS = ['inset', 'line', 'muted', 'brand-tint', 'primary-on-tint']

function derivedTokens(mode, { background, surface, text, primary }) {
  const dark = mode === 'dark'

  // the third surface level (search, tabs, tiles, side column of a record) : below the canvas
  const inset = dark ? mix(background, '#000000', 0.14) : mix(background, text, 0.045)

  // a hairline that can be measured and does not change with what it crosses (replaces rgba(border, .12) + shadow)
  const line = mix(surface, text, dark ? 0.14 : 0.12)

  // secondary text : an opaque colour, never an opacity — at least 4.5 : 1 on the lowest surface it sits on
  const muted = ensureContrast(mix(text, surface, dark ? 0.28 : 0.3), dark ? surface : inset, 4.5)

  // the rare brand tint (the offer, the selection, the selected row) and the brand as text on it
  const brandTint = mix(surface, primary, dark ? 0.16 : 0.07)

  return { inset, line, muted, 'brand-tint': brandTint, 'primary-on-tint': ensureContrast(primary, brandTint, 4.5) }
}

/** The WCAG checks shown in the settings (and enforced on save, ThemePalettePolicy) : AA 4.5. */
export function paletteChecks(p) {
  const rows = [
    { key: 'text-background', fg: p['on-background'], bg: p.background, min: 4.5 },
    { key: 'text-surface', fg: p['on-surface'], bg: p.surface, min: 4.5 },
    { key: 'primary-surface', fg: p.primary, bg: p.surface, min: 4.5 },
    { key: 'on-primary', fg: p['on-primary'], bg: p.primary, min: 4.5 },
    { key: 'on-contrast', fg: p['on-contrast'], bg: p.contrast, min: 4.5 },

    // R2.1 : the secondary text reads on the three surfaces, the text on the inset, the brand on its tint
    ...(p.muted ? [
      { key: 'muted-surface', fg: p.muted, bg: p.surface, min: 4.5 },
      { key: 'muted-background', fg: p.muted, bg: p.background, min: 4.5 },
      { key: 'muted-inset', fg: p.muted, bg: p.inset, min: 4.5 },
      { key: 'text-inset', fg: p['on-surface'], bg: p.inset, min: 4.5 },
      { key: 'primary-tint', fg: p['primary-on-tint'], bg: p['brand-tint'], min: 4.5 },
    ] : []),
  ].map(r => ({ ...r, ratio: contrast(r.fg, r.bg) }))


  // a status colour is read as text : the worst of the panel, the canvas, its tonal tint and its filled content
  const status = STATUS_KEYS.map(k => ({ key: `${k}-surface`, fg: p[k], bg: p.surface, min: STATUS_MIN, ratio: statusContrast(p[k], p.surface, p.background) }))

  return [...rows, ...status].map(r => ({ ...r, pass: r.ratio >= r.min }))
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
