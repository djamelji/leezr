<script setup>
import { useModuleHistory } from '@/composables/useModuleHistory'

// P3-b — on an archived module's history : says it is a read-only consultation, and where to reactivate or extract.

const { readOnly } = useModuleHistory()
</script>

<template>
  <VAlert
    v-if="readOnly"
    type="info"
    variant="tonal"
    class="mb-6"
    data-test="module-history-banner"
    :title="$t('companyModules.history.bannerTitle')"
  >
    {{ $t('companyModules.history.bannerText') }}
    <template #append>
      <VBtn
        variant="text"
        size="small"
        :to="{ path: '/company/modules' }"
        data-test="module-history-manage"
      >
        {{ $t('companyModules.history.manage') }}
      </VBtn>
    </template>
  </VAlert>
</template>
