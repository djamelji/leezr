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

const tone = s => ({ available: 'success', not_configured: 'info', partner_access_required: 'warning', not_delivered: 'secondary' })[s] || 'secondary'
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

      <!-- ADR-897 — Platform services needing credentials, with their real state -->
      <VCard
        v-if="data.services"
        variant="outlined"
        class="mt-4"
        data-test="integrations-services"
      >
        <VCardItem>
          <VCardTitle>{{ t('platformIntegrations.services') }}</VCardTitle>
          <VCardSubtitle>{{ t('platformIntegrations.servicesHint') }}</VCardSubtitle>
        </VCardItem>
        <VList lines="two">
          <VListItem
            v-for="sv in data.services"
            :key="sv.key"
            :title="t(`platformIntegrations.service.${sv.key}`)"
            :subtitle="sv.key === 'external_signature' && sv.status === 'available' ? t('platformIntegrations.signatureLevels', { levels: (sv.levels || []).join(', '), certified: sv.certified ? t('common.yes') : t('common.no') }) : t(`platformIntegrations.serviceHint.${sv.status}`)"
          >
            <template #append>
              <AppStatusChip
                :tone="tone(sv.status)"
                :label="t(`platformIntegrations.status.${sv.status}`)"
              />
            </template>
          </VListItem>
        </VList>
      </VCard>

      <!-- ADR-897 — quotas actually enforced by the code, per plan -->
      <VCard
        v-if="data.quotas"
        variant="outlined"
        class="mt-4"
        data-test="integrations-quotas"
      >
        <VCardItem>
          <VCardTitle>{{ t('platformIntegrations.quotas') }}</VCardTitle>
          <VCardSubtitle>{{ t('platformIntegrations.quotasHint') }}</VCardSubtitle>
        </VCardItem>
        <VTable density="compact">
          <thead>
            <tr>
              <th>{{ t('platformIntegrations.plan') }}</th>
              <th>{{ t('platformIntegrations.ratePerMinute') }}</th>
              <th>{{ t('platformIntegrations.serviceAccounts') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(rate, plan) in data.quotas.api_requests_per_minute"
              :key="plan"
            >
              <td>{{ plan }}</td>
              <td>{{ rate }}</td>
              <td>{{ data.quotas.service_accounts[plan] ?? '—' }}</td>
            </tr>
          </tbody>
        </VTable>
      </VCard>
    </template>
  </div>
</template>
