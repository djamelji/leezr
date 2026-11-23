<script setup>
// ADR-871 — Platform › Opérations › Intégrations : catalogue des fournisseurs avec leur état RÉEL (aucun fournisseur
// présenté comme connecté sans accès partenaire) et compteurs de supervision — jamais de donnée RH ni de secret.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $platformApi } from '@/utils/platformApi'

const { t } = useI18n()
const data = ref(null)
const failed = ref(false)

onMounted(async () => {
  try { data.value = await $platformApi('/integrations') }
  catch { failed.value = true }
})

const tone = s => ({ available: 'success', partner_access_required: 'warning', not_delivered: 'secondary' })[s] || 'secondary'
</script>

<template>
  <div data-test="platform-integrations">
    <VAlert
      v-if="failed"
      type="error"
      variant="tonal"
    >
      {{ t('common.error') }}
    </VAlert>
    <VSkeletonLoader
      v-else-if="!data"
      type="article"
    />
    <template v-else>
      <VRow class="card-grid card-grid-sm mb-4">
        <VCol
          v-for="(v, k) in data.counters"
          :key="k"
          cols="6"
          md="3"
        >
          <VCard variant="outlined">
            <VCardText>
              <div class="text-caption text-medium-emphasis">
                {{ t(`platformIntegrations.counters.${k}`) }}
              </div>
              <div class="text-h5">
                {{ v }}
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
      <VCard variant="outlined">
        <VCardItem>
          <VCardTitle>{{ t('platformIntegrations.providers') }}</VCardTitle>
          <VCardSubtitle>{{ t('platformIntegrations.providersHint') }}</VCardSubtitle>
        </VCardItem>
        <VList lines="two">
          <VListItem
            v-for="p in data.providers"
            :key="p.key"
            :title="p.name"
            :subtitle="p.note || t('platformIntegrations.connections', { n: p.connections })"
          >
            <template #append>
              <AppStatusChip
                :tone="tone(p.status)"
                :label="t(`platformIntegrations.status.${p.status}`)"
              />
            </template>
          </VListItem>
        </VList>
      </VCard>
    </template>
  </div>
</template>
