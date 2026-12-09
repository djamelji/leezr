<script setup>
import { useGenerateImageVariant } from '@core/composable/useGenerateImageVariant'
import miscUnderMaintenance from '@images/pages/misc-under-maintenance.png'
import miscMaskDark from '@images/pages/misc-mask-dark.png'
import miscMaskLight from '@images/pages/misc-mask-light.png'

definePage({
  meta: {
    layout: 'blank',
    public: true,
  },
})

const { t } = useI18n()
const authThemeMask = useGenerateImageVariant(miscMaskLight, miscMaskDark)
const route = useRoute()

// ADR-962.4 (B4) — opening the link no longer unsubscribes (mail scanners and link previews open links) : the person
// confirms with an explicit click. One-click unsubscribe from the mail client (List-Unsubscribe-Post) stays server-side.
const loading = ref(false)
const result = ref(route.query.token ? null : { status: 'invalid' })

const unsubscribe = async () => {
  const token = route.query.token

  loading.value = true
  try {
    const res = await fetch('/api/audience/unsubscribe', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
      },
      body: JSON.stringify({ token }),
    })

    result.value = await res.json()
  }
  catch {
    result.value = { status: 'invalid' }
  }
  finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="misc-wrapper">
    <div class="text-center mb-15">
      <template v-if="loading">
        <h4 class="text-h4 font-weight-medium mb-2">
          {{ t('audience.processingRequest') }}
        </h4>
        <VProgressCircular
          indeterminate
          class="mt-4"
        />
      </template>

      <template v-else-if="!result">
        <h4 class="text-h4 font-weight-medium mb-2">
          {{ t('audience.confirmUnsubscribeTitle') }}
        </h4>
        <p class="text-body-1 mb-6">
          {{ t('audience.confirmUnsubscribeText') }}
        </p>
        <VBtn
          data-test="confirm-unsubscribe"
          @click="unsubscribe"
        >
          {{ t('audience.confirmUnsubscribe') }}
        </VBtn>
      </template>

      <template v-else-if="result?.status === 'unsubscribed'">
        <h4 class="text-h4 font-weight-medium mb-2">
          {{ t('audience.unsubscribed') }}
        </h4>
        <p class="text-body-1 mb-6">
          {{ t('audience.emailRemovedFrom', { email: result.email, list: result.list_name }) }}
        </p>
        <VBtn to="/">
          {{ t('audience.backToHome') }}
        </VBtn>
      </template>

      <template v-else>
        <h4 class="text-h4 font-weight-medium mb-2">
          {{ t('audience.invalidOrExpired') }}
        </h4>
        <p class="text-body-1 mb-6">
          {{ t('audience.unsubscribeInvalidDesc') }}
        </p>
        <VBtn to="/">
          {{ t('audience.backToHome') }}
        </VBtn>
      </template>
    </div>

    <!-- Image -->
    <div class="misc-avatar w-100 text-center">
      <VImg
        :src="miscUnderMaintenance"
        alt="Unsubscribe"
        :max-width="550"
        :min-height="300"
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

<style lang="scss" scoped>
@use "@core-scss/template/pages/misc.scss";
</style>
