import { deepMerge } from '@antfu/utils'
import { useI18n } from 'vue-i18n'
import { createVuetify } from 'vuetify'
import { VBtn } from 'vuetify/components/VBtn'
import { VVideo } from 'vuetify/labs/VVideo'
import { createVueI18nAdapter } from 'vuetify/locale/adapters/vue-i18n'
import defaults from './defaults'
import { icons } from './icons'
import { staticDarkPrimaryColor, staticDarkPrimaryDarkenColor, staticPrimaryColor, staticPrimaryDarkenColor, themes } from './theme'
import { themeConfig } from '@themeConfig'
import { getI18n } from '@/plugins/i18n/index'

// Styles
import { cookieRef, namespaceConfig } from '@/@layouts/stores/config'
import '@core-scss/template/libs/vuetify/index.scss'
import 'vuetify/styles'

export let vuetifyInstance = null

export default function (app) {
  const cookieThemeValues = {
    defaultTheme: resolveVuetifyTheme(themeConfig.app.theme),
    themes: {
      light: {
        colors: {
          'primary': cookieRef('lightThemePrimaryColor', staticPrimaryColor).value,
          'primary-darken-1': cookieRef('lightThemePrimaryDarkenColor', staticPrimaryDarkenColor).value,
        },
      },
      dark: {
        colors: {
          // ADR-743 : défaut dark = variante accessible éclaircie (pas la valeur light),
          // sinon le primary de marque (sombre) échoue au contraste sur fond foncé.
          'primary': cookieRef('darkThemePrimaryColor', staticDarkPrimaryColor).value,
          'primary-darken-1': cookieRef('darkThemePrimaryDarkenColor', staticDarkPrimaryDarkenColor).value,
        },
      },
    },
  }

  // MF-6 — the platform's last palettes (light / dark), saved by applyTheme : the first frame already wears them
  let saved = null
  try {
    saved = JSON.parse(localStorage.getItem(namespaceConfig('theme-palettes')) || 'null')
  }
  catch {
    saved = null
  }
  const savedThemes = {}
  for (const mode of ['light', 'dark']) {
    if (saved?.[mode]?.primary) {
      const { border, ...colors } = saved[mode]

      savedThemes[mode] = { colors, variables: border ? { 'border-color': border } : {} }
    }
  }

  const optionTheme = deepMerge({ themes }, cookieThemeValues, { themes: savedThemes })

  const vuetify = createVuetify({
    aliases: {
      IconBtn: VBtn,
    },
    components: {
      VVideo,
    },
    defaults,
    icons,
    theme: optionTheme,
    locale: {
      adapter: createVueI18nAdapter({ i18n: getI18n(), useI18n }),
    },
  })

  vuetifyInstance = vuetify
  app.use(vuetify)
}
