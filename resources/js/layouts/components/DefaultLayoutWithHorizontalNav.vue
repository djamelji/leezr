<script setup>
import CompanySearchBar from '@/layouts/components/CompanySearchBar.vue' // ADR-935
import { useAuthStore as useAuthStoreForSearch } from '@/core/stores/auth'
import { useCompanyNav } from '@/composables/useCompanyNav'
import { useNavStore } from '@/core/stores/nav'

// Components
import Footer from '@/layouts/components/Footer.vue'
import NavbarGlobalWidgets from '@/layouts/components/NavbarGlobalWidgets.vue'
import UserProfile from '@/layouts/components/UserProfile.vue'
import { HorizontalNavLayout } from '@layouts'
import ShellContextCard from '@/layouts/components/ShellContextCard.vue' // R2.2 LEEZR ONE
import ShellTrail from '@/layouts/components/ShellTrail.vue'

const { navItems } = useCompanyNav()
const navStore = useNavStore()

// ADR-153: Gate nav items until hydrated (defense-in-depth)
const effectiveNavItems = computed(() => navStore.companyLoaded ? navItems.value : [])

const authStore = useAuthStoreForSearch() // ADR-935
</script>

<template>
  <HorizontalNavLayout :nav-items="effectiveNavItems">
    <!-- 👉 navbar -->
    <template #navbar>
      <div class="lz-topbar lz-topbar--horizontal">
        <RouterLink
          to="/"
          class="app-logo lz-topbar__logo"
          :aria-label="$t('appShell.home')"
        >
          <BrandLogo size="md" />
        </RouterLink>
        <!-- R2.2 LEEZR ONE : the context pill (switch when several companies) and the trail beside the wordmark -->
        <ShellContextCard
          v-if="navStore.companyLoaded"
          space="company"
          compact
        />
        <ShellTrail
          class="lz-topbar__trail"
          :items="effectiveNavItems"
          :context="authStore.currentCompany?.name || ''"
        />
        <VSpacer />
        <CompanySearchBar
          v-if="!authStore.isCompanySuspended"
          class="lz-topbar__search"
        />

        <NavbarGlobalWidgets />
        <UserProfile />
      </div>
    </template>

    <!-- 👉 Pages -->
    <slot />

    <!-- 👉 Footer -->
    <template #footer>
      <Footer />
    </template>

  </HorizontalNavLayout>
</template>
