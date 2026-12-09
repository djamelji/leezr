import laravel from 'laravel-vite-plugin'
import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import vueJsx from '@vitejs/plugin-vue-jsx'
import AutoImport from 'unplugin-auto-import/vite'
import Components from 'unplugin-vue-components/vite'
import { VueRouterAutoImports, getPascalCaseRouteName } from 'unplugin-vue-router'
import VueRouter from 'unplugin-vue-router/vite'
import { defineConfig } from 'vite'
import VueDevTools from 'vite-plugin-vue-devtools'
import MetaLayouts from 'vite-plugin-vue-meta-layouts'
import vuetify from 'vite-plugin-vuetify'
import svgLoader from 'vite-svg-loader'

// https://vitejs.dev/config/
// ADR-848 (M9, TEC-02) — design laboratories (dev only, `meta.devOnly`) are not compiled into the production build.
// ADR-962 (H1) — the 13 dev-only pages of the fate table (P-015→P-018, P-032, C-009→C-015, X-008) : both design-lab trees too.
const DEV_ONLY_PAGES = [
  '**/ui-lab.vue',
  '**/company/dev-lab.vue',
  '**/platform/presentation-lab.vue',
  '**/platform/design-lab/**',
  '**/company/design-lab/**',
]

export default defineConfig(({ command }) => ({
  plugins: [// Docs: https://github.com/posva/unplugin-vue-router
  // ℹ️ This plugin should be placed before vue plugin
    VueRouter({
      getRouteName: routeNode => {
      // Convert pascal case to kebab case
        return getPascalCaseRouteName(routeNode)
          .replace(/([a-z\d])([A-Z])/g, '$1-$2')
          .toLowerCase()
      },

      routesFolder: 'resources/js/pages',

      // ADR-801 (P0-1) — `_*.vue` are page-local sub-components (imported by relative path), never
      // standalone routes. Without this exclusion each one became an unguarded route (no definePage).
      exclude: ['**/_*.vue'].concat(command === 'build' ? DEV_ONLY_PAGES : []),
    }),
    vue({
      template: {
        compilerOptions: {
          isCustomElement: tag => tag === 'swiper-container' || tag === 'swiper-slide' || tag === 'lottie-player',
        },

        transformAssetUrls: {
          base: null,
          includeAbsolute: false,
        },
      },
    }),
    laravel({
      input: ['resources/js/main.js'],
      refresh: true,
      detectTls: true,
    }),
    vueJsx(), // Docs: https://github.com/vuetifyjs/vuetify-loader/tree/master/packages/vite-plugin
    vuetify({
      styles: {
        configFile: 'resources/styles/variables/_vuetify.scss',
      },
    }), // Docs: https://github.com/dishait/vite-plugin-vue-meta-layouts?tab=readme-ov-file
    MetaLayouts({
      target: './resources/js/layouts',
      defaultLayout: 'default',
    }), // Docs: https://github.com/antfu/unplugin-vue-components#unplugin-vue-components
    Components({
      dirs: ['resources/js/@core/components', 'resources/js/views/demos', 'resources/js/components'],
      dts: true,
      resolvers: [
        componentName => {
        // Auto import `VueApexCharts`
          if (componentName === 'VueApexCharts')
            return { name: 'default', from: 'vue3-apexcharts', as: 'VueApexCharts' }
        },
      ],
    }), // Docs: https://github.com/antfu/unplugin-auto-import#unplugin-auto-import
    AutoImport({
      imports: [
        'vue', VueRouterAutoImports, '@vueuse/core', '@vueuse/math', 'vue-i18n', 'pinia',
        // @core explicit imports — only non-conflicting exports (avoids duplicated import warnings)
        {
          '@core/utils/formatters': ['avatarText', 'kFormatter', 'formatDateToMonthShort', 'prefixWithPlus'],
          '@core/utils/vuetify': ['resolveVuetifyTheme'],
          '@core/utils/validators': [
            'requiredValidator', 'emailValidator', 'passwordValidator', 'confirmedValidator',
            'betweenValidator', 'integerValidator', 'regexValidator', 'alphaValidator',
            'urlValidator', 'lengthValidator', 'alphaDashValidator',
          ],
          '@core/composable/createUrl': ['createUrl'],
          '@core/composable/useSkins': ['useSkins'],
          '@core/composable/useResponsiveSidebar': ['useResponsiveLeftSidebar'],
        },
      ],
      dirs: [
        './resources/js/composables/',
        './resources/js/utils/',
        './resources/js/plugins/*/composables/*',
      ],
      vueTemplate: true,

      // ℹ️ Disabled to avoid confusion & accidental usage
      // useAsyncState: replaced by useAsyncAction (local), @vueuse/core still exports it
      ignore: ['useCookies', 'useStorage', 'useAsyncState'],
      eslintrc: {
        enabled: true,
        filepath: './.eslintrc-auto-import.json',
      },
    }),
    svgLoader(),
  ],
  define: { 'process.env': {} },
  resolve: {
    alias: {
      '@core-scss': fileURLToPath(new URL('./resources/styles/@core', import.meta.url)),
      '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
      '@themeConfig': fileURLToPath(new URL('./themeConfig.js', import.meta.url)),
      '@core': fileURLToPath(new URL('./resources/js/@core', import.meta.url)),
      '@layouts': fileURLToPath(new URL('./resources/js/@layouts', import.meta.url)),
      '@images': fileURLToPath(new URL('./resources/images/', import.meta.url)),
      '@styles': fileURLToPath(new URL('./resources/styles/', import.meta.url)),
      '@configured-variables': fileURLToPath(new URL('./resources/styles/variables/_template.scss', import.meta.url)),
    },
  },
  // ADR-342: Pre-transform main entry on server start so vite-plugin-vuetify
  // registers virtual SASS modules before the browser requests them.
  server: {
    warmup: {
      clientFiles: ['./resources/js/main.js'],
    },
  },
  build: {
    chunkSizeWarningLimit: 5000,
  },
  optimizeDeps: {
    exclude: ['vuetify'],
    entries: [
      './resources/js/**/*.vue',
    ],
  },
}))
