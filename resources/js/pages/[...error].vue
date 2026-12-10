<script setup>
import { useGenerateImageVariant } from '@core/composable/useGenerateImageVariant'
import misc404 from '@images/pages/404.png'
import { useAuthStore } from '@/core/stores/auth'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import miscMaskDark from '@images/pages/misc-mask-dark.png'
import miscMaskLight from '@images/pages/misc-mask-light.png'

const authThemeMask = useGenerateImageVariant(miscMaskLight, miscMaskDark)

definePage({
  alias: '/pages/misc/not-found/:error(.*)',
  meta: {
    layout: 'blank',
    public: true,
  },
})

const { t } = useI18n()

// ADR-962.6 (X-007) — a signed-in person goes back to their own home, a visitor to the public page
// ADR-962.65 — a Platform operator (only the Company session was read) was sent to the public index : back to
// their Platform home ; a Company user (manager or employee) to their single home, which picks their space (ADR-818)
const auth = useAuthStore()
const platformAuth = usePlatformAuthStore()
const route = useRoute()
const home = computed(() => {
  if (platformAuth.isLoggedIn && (!auth.isLoggedIn || route.path.startsWith('/platform')))
    return { to: '/platform', label: t('platformForbidden.home'), testid: 'not-found-platform-home' }
  if (auth.isLoggedIn)
    return { to: '/home', label: t('forbidden.goToDashboard'), testid: 'not-found-company-home' }

  return { to: '/', label: t('errorPage.backToHome'), testid: 'not-found-public-home' }
})
</script>

<template>
  <div class="misc-wrapper">
    <ErrorHeader
      status-code="404"
      :title="t('errorPage.pageNotFound')"
      :description="t('errorPage.description')"
    />

    <VBtn
      :to="home.to"
      class="mb-11"
      :data-testid="home.testid"
    >
      {{ home.label }}
    </VBtn>

    <!-- 👉 Image -->
    <div class="misc-avatar w-100 text-center">
      <VImg
        :src="misc404"
        alt="error 404"
        :max-height="$vuetify.display.smAndDown ? 350 : 500"
        class="mx-auto"
      />
    </div>

    <img
      class="misc-footer-img d-none d-md-block"
      :src="authThemeMask"
      alt="misc-footer-img"
      height="320"
    >
  </div>
</template>

<style lang="scss">
@use "@core-scss/template/pages/misc.scss";
</style>
