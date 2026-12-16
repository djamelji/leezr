import { DERIVED_TOKENS, buildPalette } from '@/core/theme/palette'

// ADR-332: Read platform primary color injected by Blade (application.blade.php)
// ADR-743: primary Leezr accessible WCAG AA. Un primary unique ne peut satisfaire AA
// en LIGHT (texte/bouton sur blanc → plus foncé) ET en DARK (texte sur fond foncé →
// plus clair) : contraintes opposées. On garde donc un défaut PAR THÈME, identité
// violette préservée (nuance ajustée, pas changée). Un override plateforme, s'il existe,
// prime sur les deux (responsabilité de la plateforme).
const pickDerived = p => Object.fromEntries(DERIVED_TOKENS.map(k => [k, p[k]]))

const platformPrimary = (typeof window !== 'undefined' && window.__PLATFORM_PRIMARY__) || null

// Éclaircit un hex (0..1) — sert à dériver une variante DARK accessible à partir d'une
// couleur de marque unique (le réglage plateforme ne stocke qu'un seul primary, qui ne
// peut être AA en light ET dark : en dark on l'éclaircit pour le texte sur fond foncé).
function lighten(hex, amt) {
  const m = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(hex || '')
  if (!m) return hex
  const ch = i => Math.round(parseInt(m[i], 16) + (255 - parseInt(m[i], 16)) * amt)
  
  return '#' + [ch(1), ch(2), ch(3)].map(c => c.toString(16).padStart(2, '0')).join('')
}

export const staticPrimaryColor = platformPrimary || '#5D50E6'   // défaut clair (AA sur blanc)
export const staticPrimaryDarkenColor = '#4C40D0'

// Variante DARK accessible, dérivée du primary de marque (éclaircie pour le contraste
// sur fond foncé). Exportée car le runtime (index.js) fait défaut le primary dark dessus.
export const staticDarkPrimaryColor = lighten(platformPrimary || '#5D50E6', 0.45)
export const staticDarkPrimaryDarkenColor = lighten(platformPrimary || '#5D50E6', 0.30)
const lightPrimary = platformPrimary || '#5D50E6'
const darkPrimary = staticDarkPrimaryColor
export const themes = {
  light: {
    dark: false,
    colors: {
      'primary': lightPrimary,
      'on-primary': '#fff',
      'primary-darken-1': '#4C40D0',
      'secondary': '#808390',
      'on-secondary': '#fff',
      'secondary-darken-1': '#737682',
      'success': '#28C76F',
      'on-success': '#fff',
      'success-darken-1': '#24B364',
      'info': '#00BAD1',
      'on-info': '#fff',
      'info-darken-1': '#00A7BC',
      'warning': '#FF9F43',
      'on-warning': '#fff',
      'warning-darken-1': '#E68F3C',
      'error': '#FF4C51',
      'on-error': '#fff',
      'error-darken-1': '#E64449',
      'background': '#F3F2F7', // R2.1 LEEZR ONE canvas (palette.js BASE)
      'on-background': '#2F2B3D',
      'surface': '#fff',
      'on-surface': '#2F2B3D',

      // MF-6 : the contrasted panel (auth desk, hero bands) — generated from the brand, set in Platform › Thème
      'contrast': '#191634',
      'on-contrast': '#FFFFFF',

      // R2.1 LEEZR ONE tokens (derived by palette.js buildPalette ; first frame before /me or /public/theme)
      ...pickDerived(buildPalette('light', lightPrimary)),
      'grey-50': '#FAFAFA',
      'grey-100': '#F5F5F5',
      'grey-200': '#EEEEEE',
      'grey-300': '#E0E0E0',
      'grey-400': '#BDBDBD',
      'grey-500': '#9E9E9E',
      'grey-600': '#757575',
      'grey-700': '#616161',
      'grey-800': '#424242',
      'grey-900': '#212121',
      'grey-light': '#FAFAFA',
      'perfect-scrollbar-thumb': '#DBDADE',
      'skin-bordered-background': '#fff',
      'skin-bordered-surface': '#fff',
      'expansion-panel-text-custom-bg': '#fafafa',
    },
    variables: {
      'code-color': '#d400ff',
      'overlay-scrim-background': '#2F2B3D',
      'tooltip-background': '#2F2B3D',
      'overlay-scrim-opacity': 0.5,
      'hover-opacity': 0.06,
      'focus-opacity': 0.1,
      'selected-opacity': 0.08,
      'activated-opacity': 0.16,
      'pressed-opacity': 0.14,
      'dragged-opacity': 0.1,
      'disabled-opacity': 0.4,
      'border-color': '#2F2B3D',
      'border-opacity': 0.12,
      'table-header-color': '#EAEAEC',
      'high-emphasis-opacity': 1, // R2.1 : titles in solid ink (secondary text = the opaque `muted` token)
      'medium-emphasis-opacity': 0.7,
      'switch-opacity': 0.2,
      'switch-disabled-track-opacity': 0.3,
      'switch-disabled-thumb-opacity': 0.4,
      'switch-checked-disabled-opacity': 0.3,
      'track-bg': '#F1F0F2',

      // Shadows
      'shadow-key-umbra-color': '#2F2B3D',
      'shadow-xs-opacity': 0.10,
      'shadow-sm-opacity': 0.12,
      'shadow-md-opacity': 0.14,
      'shadow-lg-opacity': 0.16,
      'shadow-xl-opacity': 0.18,
    },
  },
  dark: {
    dark: true,
    colors: {
      'primary': darkPrimary,
      'on-primary': '#221F3B',
      'primary-darken-1': '#7A6EF0',
      'secondary': '#808390',
      'on-secondary': '#fff',
      'secondary-darken-1': '#737682',
      'success': '#28C76F',
      'on-success': '#fff',
      'success-darken-1': '#24B364',
      'info': '#00BAD1',
      'on-info': '#fff',
      'info-darken-1': '#00A7BC',
      'warning': '#FF9F43',
      'on-warning': '#fff',
      'warning-darken-1': '#E68F3C',
      'error': '#FF4C51',
      'on-error': '#fff',
      'error-darken-1': '#E64449',
      'background': '#25293C',
      'on-background': '#E1DEF5',
      'surface': '#2F3349',
      'on-surface': '#E1DEF5',
      'contrast': '#131126',
      'on-contrast': '#FFFFFF', // R2.1 : = buildPalette (the more readable of white and the text on the panel)
      ...pickDerived(buildPalette('dark', platformPrimary || '#5D50E6')),
      'grey-50': '#26293A',
      'grey-100': '#2F3349',
      'grey-200': '#26293A',
      'grey-300': '#4A5072',
      'grey-400': '#5E6692',
      'grey-500': '#7983BB',
      'grey-600': '#AAB3DE',
      'grey-700': '#B6BEE3',
      'grey-800': '#CFD3EC',
      'grey-900': '#E7E9F6',
      'grey-light': '#353A52',
      'perfect-scrollbar-thumb': '#4A5072',
      'skin-bordered-background': '#2F3349',
      'skin-bordered-surface': '#2F3349',
    },
    variables: {
      'code-color': '#d400ff',
      'overlay-scrim-background': '#171925',
      'tooltip-background': '#F7F4FF',
      'overlay-scrim-opacity': 0.6,
      'hover-opacity': 0.06,
      'focus-opacity': 0.1,
      'selected-opacity': 0.08,
      'activated-opacity': 0.16,
      'pressed-opacity': 0.14,
      'dragged-opacity': 0.1,
      'disabled-opacity': 0.4,
      'border-color': '#E1DEF5',
      'border-opacity': 0.12,
      'table-header-color': '#535876',
      'high-emphasis-opacity': 1, // R2.1 : titles in solid ink (secondary text = the opaque `muted` token)
      'medium-emphasis-opacity': 0.7,
      'switch-opacity': 0.4,
      'switch-disabled-track-opacity': 0.4,
      'switch-disabled-thumb-opacity': 0.8,
      'switch-checked-disabled-opacity': 0.3,
      'track-bg': '#3A3F57',

      // Shadows
      'shadow-key-umbra-color': '#131120',
      'shadow-xs-opacity': 0.16,
      'shadow-sm-opacity': 0.18,
      'shadow-md-opacity': 0.2,
      'shadow-lg-opacity': 0.22,
      'shadow-xl-opacity': 0.24,
    },
  },
}
export default themes
