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
      <RouterLink
        to="/"
        class="app-logo d-flex align-center gap-x-3 text-decoration-none"
      >
        <BrandLogo size="md" />
      </RouterLink>
      <CompanySearchBar
        v-if="!authStore.isCompanySuspended && !authStore.isDepartedPersonal"
        class="ms-4"
      />
      <VSpacer />

      <NavbarGlobalWidgets />
      <UserProfile />
    </template>

    <!-- 👉 Pages -->
    <slot />

    <!-- 👉 Footer -->
    <template #footer>
      <Footer />
    </template>

  </HorizontalNavLayout>
</template>
