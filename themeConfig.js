import { defineThemeConfig } from '@core'
import { Skins } from '@core/enums'
import { breakpointsVuetifyV3 } from '@vueuse/core'
import { VIcon } from 'vuetify/components/VIcon'

import BrandLogo from '@/components/BrandLogo.vue'
import { AppContentLayoutNav, ContentWidth, FooterType, NavbarType } from '@layouts/enums'

export const { themeConfig, layoutConfig } = defineThemeConfig({
  app: {
    title: '',
    logo: h(BrandLogo, { size: 'md' }),
    contentWidth: ContentWidth.Fluid, // R2.1 : default only — the Platform setting (ThemePayload) always wins
    contentLayoutNav: AppContentLayoutNav.Vertical,

    // R2.2 LEEZR ONE (maquette accueil-light-1024) : the full rail from 960 px ; the drawer below (and the phone bar < 600)
    overlayNavFromBreakpoint: breakpointsVuetifyV3.md - 1, // 1 for matching with vuetify breakpoint. Docs: https://next.vuetifyjs.com/en/features/display-and-platform/
    i18n: {
      enable: true,
      defaultLocale: 'fr',
      langConfig: [
        // ADR-912 U0 (UX-20) — each language is named in its own language. Arabic is translated at ~4 %: it is no
        // longer offered as a NEW choice (`selectable: false`) but stays configured so an account that already
        // chose it keeps its preference and its right-to-left layout.
        {
          label: 'Français',
          i18nLang: 'fr',
          isRTL: false,
        },
        {
          label: 'English',
          i18nLang: 'en',
          isRTL: false,
        },
        {
          label: 'العربية',
          i18nLang: 'ar',
          isRTL: true,
          selectable: false,
        },
      ],
    },
    theme: 'system',
    skin: Skins.Default,
    iconRenderer: VIcon,
  },
  navbar: {
    type: NavbarType.Sticky,
    navbarBlur: false, // R2.1 : default only — the Platform setting (ThemePayload) always wins
  },
  footer: { type: FooterType.Static },
  verticalNav: {
    isVerticalNavCollapsed: false,
    defaultNavItemIconProps: { icon: 'tabler-circle' },
    isVerticalNavSemiDark: false,
  },
  horizontalNav: {
    type: 'sticky',
    transition: 'slide-y-reverse-transition',
    popoverOffset: 6,
  },

  /*
    // ℹ️  In below Icons section, you can specify icon for each component. Also you can use other props of v-icon component like `color` and `size` for each icon.
    // Such as: chevronDown: { icon: 'tabler-chevron-down', color:'primary', size: '24' },
    */
  icons: {
    chevronDown: { icon: 'tabler-chevron-down' },
    chevronRight: { icon: 'tabler-chevron-right', size: 20 },
    close: { icon: 'tabler-x', size: 20 },
    verticalNavPinned: { icon: 'tabler-circle-dot', size: 20 },
    verticalNavUnPinned: { icon: 'tabler-circle', size: 20 },
    sectionTitlePlaceholder: { icon: 'tabler-minus' },
  },
})
