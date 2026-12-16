<script setup>
import { useConfigStore } from '@core/stores/config'
import { AppContentLayoutNav } from '@layouts/enums'
import { switchToVerticalNavOnLtOverlayNavBreakpoint } from '@layouts/utils'
import { useSessionGovernance } from '@/composables/useSessionGovernance'
import { useSessionExpired } from '@/composables/useSessionExpired'
import { usePublicTheme } from '@/composables/usePublicTheme'
import { useAuthStore } from '@/core/stores/auth'
import { useRuntimeStore, bootMachine } from '@/core/runtime/runtime'
import AppShellGate from './components/AppShellGate.vue'
import SessionTimeoutWarning from './components/SessionTimeoutWarning.vue'
import SessionExpiredDialog from './components/SessionExpiredDialog.vue'

// M7 LOT 2 — invitations à rejoindre une entreprise, en attente d'acceptation par l'utilisateur.
import PendingInvitationsCard from '@/components/PendingInvitationsCard.vue'
import ModuleHistoryBanner from '@/components/app/ModuleHistoryBanner.vue' // P3-b

const DefaultLayoutWithHorizontalNav = defineAsyncComponent(() => import('./components/DefaultLayoutWithHorizontalNav.vue'))
const DefaultLayoutWithVerticalNav = defineAsyncComponent(() => import('./components/DefaultLayoutWithVerticalNav.vue'))
const configStore = useConfigStore()
const route = useRoute()

// ℹ️ This will switch to vertical nav when define breakpoint is reached when in horizontal nav layout

// Remove below composable usage if you are not using horizontal nav layout in your app
switchToVerticalNavOnLtOverlayNavBreakpoint()

// Ensure typography (Poppins) is applied on authenticated pages too
usePublicTheme()

const { layoutAttrs, injectSkinClasses } = useSkins()

injectSkinClasses()

// SECTION: Session Governance
const auth = useAuthStore()
const runtime = useRuntimeStore()
const session = useSessionGovernance()
const { isSessionExpired, loginUrl } = useSessionExpired()

watch(() => [bootMachine.isReady.value, auth.sessionConfig], ([ready, config]) => {
  if (ready && config) {
    session.start({
      scope: 'company',
      config,
      async onLogout() {
        await auth.logout()
        window.location.href = '/login'
      },
    })
  }
}, { immediate: true })

onUnmounted(() => session.stop())
// !SECTION

// SECTION: Loading Indicator
const isFallbackStateActive = ref(false)
const refLoadingIndicator = ref(null)

watch([
  isFallbackStateActive,
  refLoadingIndicator,
], () => {
  if (isFallbackStateActive.value && refLoadingIndicator.value)
    refLoadingIndicator.value.fallbackHandle()
  if (!isFallbackStateActive.value && refLoadingIndicator.value)
    refLoadingIndicator.value.resolveHandle()
}, { immediate: true })
// !SECTION
</script>

<template>
  <!-- ADR-910 R7 (GA-30) — first stop of the keyboard : skip the menu, go to the page content -->
  <a
    class="app-skip-link"
    href="#main-content"
  >{{ $t('a11y.skipToContent') }}</a>
  <Component
    v-bind="layoutAttrs"
    :is="configStore.appContentLayoutNav === AppContentLayoutNav.Vertical ? DefaultLayoutWithVerticalNav : DefaultLayoutWithHorizontalNav"
  >
    <AppLoadingIndicator ref="refLoadingIndicator" />

    <AppShellGate>
      <!-- R2.2 LEEZR ONE : the page frame — reading width on very wide screens, full width for operational pages -->
      <div
        class="lz-page"
        :class="{ 'lz-page--full': route.meta.pageWidth === 'full' }"
      >
        <span
          id="main-content"
          tabindex="-1"
        />
        <PendingInvitationsCard />
        <ModuleHistoryBanner />
        <RouterView v-slot="{ Component }">
          <Suspense
            :timeout="0"
            @fallback="isFallbackStateActive = true"
            @resolve="isFallbackStateActive = false"
          >
            <Component :is="Component" />
          </Suspense>
        </RouterView>
      </div>
    </AppShellGate>
  </Component>

  <SessionTimeoutWarning
    :is-dialog-visible="session.isWarningVisible.value"
    :remaining-seconds="session.remainingSeconds.value"
    @extend="session.extendSession"
  />

  <SessionExpiredDialog
    :is-dialog-visible="isSessionExpired"
    :login-url="loginUrl"
  />
</template>

<style lang="scss">
// As we are using `layouts` plugin we need its styles to be imported
@use "@layouts/styles/default-layout";
</style>
