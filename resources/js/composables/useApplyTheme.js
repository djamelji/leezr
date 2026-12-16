import { useStorage } from '@vueuse/core'
import { useConfigStore } from '@core/stores/config'
import { cookieRef, namespaceConfig, useLayoutConfigStore } from '@layouts/stores/config'
import { vuetifyInstance } from '@/plugins/vuetify'
import { buildPalette } from '@/core/theme/palette'
import { setBrandLogos } from '@/composables/useBrandLogos'

/**
 * Apply a platform-governed UI theme to the frontend.
 *
 * Writes to the same cookieRef-backed stores that Vuexy reads.
 * Theme/skin/layout changes propagate immediately via existing watchers
 * in initConfigStore() and _handleSkinChanges().
 *
 * Primary colors are written to cookies AND mutated directly on the
 * Vuetify instance for immediate runtime effect (no reload needed).
 *
 * Called from auth store login() and fetchMe() when `ui_theme` is present,
 * and from the platform theme page after save/reset.
 *
 * ADR-159: userThemePreference overrides payload.theme when provided.
 * This ensures the user's DB-persisted preference wins over the
 * platform-wide default — fixing the "light reverts to system on refresh" bug.
 */
export function applyTheme(payload, userThemePreference = null) {
  if (!payload) return

  const configStore = useConfigStore()
  const layoutStore = useLayoutConfigStore()

  // Theme mode — user preference overrides platform default (ADR-159)
  const themeMode = userThemePreference || payload.theme

  if (themeMode) {
    configStore.theme = themeMode
  }

  // Skin (default / bordered) — watcher in _handleSkinChanges() applies
  if (payload.skin) {
    configStore.skin = payload.skin
  }

  // Semi-dark vertical nav
  if (payload.semi_dark !== undefined) {
    configStore.isVerticalNavSemiDark = payload.semi_dark
  }

  // Layout (vertical / horizontal) — reactive via _layoutClasses computed
  if (payload.layout) {
    layoutStore.appContentLayoutNav = payload.layout
  }

  // Nav collapsed
  if (payload.nav_collapsed !== undefined) {
    layoutStore.isVerticalNavCollapsed = payload.nav_collapsed
  }

  // Navbar blur
  if (payload.navbar_blur !== undefined) {
    layoutStore.isNavbarBlurEnabled = payload.navbar_blur
  }

  // Content width (boxed / fluid)
  if (payload.content_width) {
    layoutStore.appContentWidth = payload.content_width
  }

  // MF-6 — the logos for light / dark backgrounds
  if (payload.logos)
    setBrandLogos(payload.logos)

  // MF-6 — light and dark palettes, each generated from the brand colour and the platform's per-mode overrides
  // (Platform › Paramètres › Thème). Before : the brand colour was written as-is into BOTH modes, so the dark primary
  // failed contrast on dark surfaces (ADR-743) and nothing else (surfaces, contrasted panels) followed the platform.
  if (payload.primary_color || payload.palettes) {
    const brand = payload.primary_color || vuetifyInstance?.theme.themes.value.light.colors.primary

    const palettes = {
      light: buildPalette('light', brand, payload.palettes?.light, { status: payload.status_colors }),
      dark: buildPalette('dark', brand, payload.palettes?.dark, { status: payload.status_colors }),
    }

    for (const mode of ['light', 'dark']) {
      const { border, ...colors } = palettes[mode]

      cookieRef(`${mode}ThemePrimaryColor`, colors.primary).value = colors.primary
      cookieRef(`${mode}ThemePrimaryDarkenColor`, colors['primary-darken-1']).value = colors['primary-darken-1']
      if (vuetifyInstance) {
        Object.assign(vuetifyInstance.theme.themes.value[mode].colors, colors)
        vuetifyInstance.theme.themes.value[mode].variables['border-color'] = border
      }
    }

    // the next boot starts with these palettes (no flash of the defaults before /me or /public/theme answers)
    useStorage(namespaceConfig('theme-palettes'), null, undefined, { serializer: { read: JSON.parse, write: JSON.stringify } }).value = palettes
    useStorage(namespaceConfig('initial-loader-color'), null).value = palettes.light.primary
  }
}
