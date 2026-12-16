<script setup>
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { usePlatformNav } from '@/composables/usePlatformNav'
import { useNavStore } from '@/core/stores/nav'

// Components
import Footer from '@/layouts/components/Footer.vue'
import NavSearchBar from '@/layouts/components/NavSearchBar.vue'
import NavbarGlobalWidgets from '@/layouts/components/NavbarGlobalWidgets.vue'
import PlatformUserProfile from '@/layouts/components/PlatformUserProfile.vue'
import ShellBottomBar from '@/layouts/components/ShellBottomBar.vue' // R2.2 LEEZR ONE
import ShellContextCard from '@/layouts/components/ShellContextCard.vue'
import ShellNavHeader from '@/layouts/components/ShellNavHeader.vue'
import ShellTrail from '@/layouts/components/ShellTrail.vue'

// @layouts plugin
import { VerticalNavLayout } from '@layouts'

const { navItems } = usePlatformNav()
const navStore = useNavStore()

// ADR-153: Gate sidebar items until nav is hydrated (defense-in-depth)
const effectiveNavItems = computed(() => navStore.platformLoaded ? navItems.value : [])

// ADR-842 (M5, UXP-12) — the floating theme customizer is a template tool : reserved to manage_theme_settings
// ADR-860 (L7, 05 §4) — the floating customizer gear overlapped titles and tabs on every Platform page : it now lives
// where theme settings are edited (Réglages › Thème), for the same permission. Nothing else changes.
const { t } = useI18n()
const customizerRoute = useRoute()
const canCustomizeTheme = computed(() => usePlatformAuthStore().hasPermission('manage_theme_settings')
  && customizerRoute.name === 'platform-settings-tab' && ['theme', 'typography'].includes(String(customizerRoute.params.tab)))
</script>

<template>
  <VerticalNavLayout :nav-items="effectiveNavItems">
    <!-- R2.2 LEEZR ONE : the same shell as Company, the operator space as context -->
    <template #vertical-nav-header>
      <ShellNavHeader home="/platform" />
    </template>
    <template #before-vertical-nav-items>
      <ShellContextCard space="platform" />
    </template>

    <!-- 👉 navbar -->
    <template #navbar="{ toggleVerticalOverlayNavActive }">
      <div class="lz-topbar">
        <IconBtn
          id="vertical-nav-toggle-btn"
          class="lz-topbar__menu"
          :aria-label="$t('common.menu')"
          @click="toggleVerticalOverlayNavActive(true)"
        >
          <VIcon
            size="24"
            icon="tabler-menu-2"
          />
        </IconBtn>
        <RouterLink
          to="/platform"
          class="lz-topbar__brand"
          :aria-label="t('appShell.home')"
        >
          <BrandLogo size="md" />
        </RouterLink>

        <ShellTrail
          class="lz-topbar__trail"
          :items="effectiveNavItems"
          :context="t('appShell.platformName')"
        />

        <VSpacer />

        <NavSearchBar class="lz-topbar__search" />

        <NavbarGlobalWidgets />
        <PlatformUserProfile />
      </div>
    </template>

    <ShellBottomBar
      :items="effectiveNavItems"
      space="platform"
    />

    <!-- 👉 Pages -->
    <slot />

    <!-- 👉 Footer -->
    <template #footer>
      <Footer />
    </template>

    <!-- 👉 Customizer -->
    <!-- ADR-842 (M5, UXP-12) : the template's theme customizer only for operators who manage the theme -->
    <TheCustomizer v-if="canCustomizeTheme" />
  </VerticalNavLayout>
</template>
