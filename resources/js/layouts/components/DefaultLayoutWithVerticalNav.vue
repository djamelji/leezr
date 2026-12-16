<script setup>
import { useCompanyNav } from '@/composables/useCompanyNav'
import { useNavStore } from '@/core/stores/nav'
// Components
import Footer from '@/layouts/components/Footer.vue'
import NavbarGlobalWidgets from '@/layouts/components/NavbarGlobalWidgets.vue'
import UserProfile from '@/layouts/components/UserProfile.vue'
import CompanySearchBar from '@/layouts/components/CompanySearchBar.vue' // ADR-935
import ShellBottomBar from '@/layouts/components/ShellBottomBar.vue' // R2.2 LEEZR ONE
import ShellContextCard from '@/layouts/components/ShellContextCard.vue'
import ShellNavHeader from '@/layouts/components/ShellNavHeader.vue'
import ShellTrail from '@/layouts/components/ShellTrail.vue'
import { useAuthStore } from '@/core/stores/auth'

// @layouts plugin
import { VerticalNavLayout } from '@layouts'

const { navItems } = useCompanyNav()
const navStore = useNavStore()
const authStore = useAuthStore()

// ADR-153: Gate sidebar items until nav is hydrated (defense-in-depth)
const effectiveNavItems = computed(() => navStore.companyLoaded ? navItems.value : [])

// ─── Overlay stuck failsafe ─────────────────────────────
// If .layout-overlay stays visible for >10s without user interaction,
// auto-dismiss it by simulating a click (resets Vue reactive refs).
// This catches edge cases where normal cleanup (afterEach, route watcher) fails.
let overlayStuckTimer = null

function startOverlayWatch() {
  clearInterval(overlayStuckTimer)
  let stuckSince = 0

  overlayStuckTimer = setInterval(() => {
    const overlay = document.querySelector('.layout-overlay.visible')
    if (overlay) {
      if (!stuckSince) {
        stuckSince = Date.now()
      }
      else if (Date.now() - stuckSince > 10_000) {
        overlay.click()
        stuckSince = 0
      }
    }
    else {
      stuckSince = 0
    }
  }, 2000)
}

onMounted(startOverlayWatch)
onUnmounted(() => clearInterval(overlayStuckTimer))

// ─── E3-R / R2 : accessibilité clavier du drawer mobile (couche Leezr) ─────────
// Le drawer Vuexy custom n'a pas de focus-trap natif. Dans la limite de cette couche :
// Escape ferme, le focus entre dans le drawer à l'ouverture et revient au hamburger à la fermeture.
let lastFocused = null

const openDrawerA11y = toggle => {
  lastFocused = document.activeElement
  toggle(true)
  nextTick(() => {
    setTimeout(() => {
      document.querySelector('.layout-vertical-nav .nav-items a, .layout-vertical-nav a')?.focus()
    }, 120)
  })
}

const onKeydown = e => {
  if (e.key !== 'Escape') return
  const overlay = document.querySelector('.layout-overlay.visible')
  if (overlay) {
    overlay.click() // ferme le drawer (même mécanisme que le scrim)
    ;(lastFocused || document.getElementById('vertical-nav-toggle-btn'))?.focus?.()
    lastFocused = null
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onUnmounted(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <VerticalNavLayout :nav-items="effectiveNavItems">
    <!-- R2.2 LEEZR ONE : wordmark on the menu's text column + collapse toggle, then the context (company, role, switch) -->
    <template #vertical-nav-header>
      <ShellNavHeader />
    </template>
    <template #before-vertical-nav-items>
      <ShellContextCard
        v-if="navStore.companyLoaded"
        space="company"
      />
    </template>

    <!-- navbar : context trail · search · tools · notifications · account (one 64 px row, opaque, hairline) -->
    <template #navbar="{ toggleVerticalOverlayNavActive }">
      <div class="lz-topbar">
        <IconBtn
          id="vertical-nav-toggle-btn"
          class="lz-topbar__menu"
          :aria-label="$t('appShell.openNav')"
          @click="openDrawerA11y(toggleVerticalOverlayNavActive)"
        >
          <VIcon
            size="24"
            icon="tabler-menu-2"
          />
        </IconBtn>
        <RouterLink
          to="/"
          class="lz-topbar__brand"
          :aria-label="$t('appShell.home')"
        >
          <BrandLogo size="md" />
        </RouterLink>

        <ShellTrail
          class="lz-topbar__trail"
          :items="effectiveNavItems"
          :context="authStore.currentCompany?.name || ''"
        />

        <VSpacer />

        <!-- ADR-935 : global search (rights read by the server ; not while the company is suspended) -->
        <CompanySearchBar
          v-if="navStore.companyLoaded && !authStore.isCompanySuspended"
          class="lz-topbar__search"
        />

        <NavbarGlobalWidgets />
        <UserProfile />
      </div>
    </template>

    <!-- Pages -->
    <slot />

    <!-- R2.2 : phone navigation (bottom bar + « Plus » sheet), same entries as the menu -->
    <ShellBottomBar
      :items="effectiveNavItems"
      space="company"
    />

    <!-- Footer -->
    <template #footer>
      <Footer />
    </template>

  </VerticalNavLayout>
</template>
