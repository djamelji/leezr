<script setup>
import { useConfigStore } from '@core/stores/config'
import { AppContentLayoutNav } from '@layouts/enums'
import { switchToVerticalNavOnLtOverlayNavBreakpoint } from '@layouts/utils'
import { useSessionGovernance } from '@/composables/useSessionGovernance'
import { useSessionExpired } from '@/composables/useSessionExpired'
import { usePublicTheme } from '@/composables/usePublicTheme'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { useRuntimeStore, bootMachine } from '@/core/runtime/runtime'
import AppShellGate from './components/AppShellGate.vue'
import SessionTimeoutWarning from './components/SessionTimeoutWarning.vue'
import SessionExpiredDialog from './components/SessionExpiredDialog.vue'

const PlatformLayoutWithVerticalNav = defineAsyncComponent(() => import('./components/PlatformLayoutWithVerticalNav.vue'))
const PlatformLayoutWithHorizontalNav = defineAsyncComponent(() => import('./components/PlatformLayoutWithHorizontalNav.vue'))

const configStore = useConfigStore()
const route = useRoute()

switchToVerticalNavOnLtOverlayNavBreakpoint()

// Ensure typography (Poppins) is applied on authenticated pages too
usePublicTheme()

const { layoutAttrs, injectSkinClasses } = useSkins()

injectSkinClasses()

// SECTION: Session Governance
const platformAuth = usePlatformAuthStore()
const runtime = useRuntimeStore()
const session = useSessionGovernance()
const { isSessionExpired, loginUrl } = useSessionExpired()

watch(() => [bootMachine.isReady.value, platformAuth.sessionConfig], ([ready, config]) => {
  if (ready && config) {
    session.start({
      scope: 'platform',
      config,
      async onLogout() {
        await platformAuth.logout()
        window.location.href = '/platform/login'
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
    :is="configStore.appContentLayoutNav === AppContentLayoutNav.Vertical ? PlatformLayoutWithVerticalNav : PlatformLayoutWithHorizontalNav"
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
        <RouterView v-slot="{ Component: page }">
          <Suspense
            :timeout="0"
            @fallback="isFallbackStateActive = true"
            @resolve="isFallbackStateActive = false"
          >
            <Component :is="page" />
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
@use "@layouts/styles/default-layout";
</style>
