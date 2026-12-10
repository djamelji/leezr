<script setup>
// ADR-962.62 (H5.3c) — the organisation presets that concern this market, read in context : origin (preset), activity
// (jobdomain), scope (this market or every market), version and state. Read only : editing stays in Catalogue. Shown
// only to the profiles already allowed to read presets (manage_jobdomains / view_jobdomains) — view_markets alone
// grants nothing on the catalogue. Sub-component — no definePage.
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const props = defineProps({ marketKey: { type: String, required: true } })

const { t } = useI18n()
const canRead = computed(() => ['manage_jobdomains', 'view_jobdomains'].some(p => usePlatformAuthStore().hasPermission(p)))
const presets = ref([])
const activityLabel = ref({}) // jobdomain key → its name (the referentials of the preset editor)
const loading = ref(false)

onMounted(async () => {
  if (!canRead.value)
    return
  loading.value = true
  try {
    const [page, meta] = await Promise.all([
      $platformApi('/organization-presets', { query: { per_page: 100 } }),
      $platformApi('/organization-presets/meta').catch(() => ({})),
    ])

    activityLabel.value = Object.fromEntries((meta.jobdomains || []).map(j => [j.key, j.label]))
    presets.value = (page.data || [])
      .filter(p => p.status !== 'archived' && (p.market_key === props.marketKey || p.market_key === null))
      .sort((a, b) => (b.market_key ? 1 : 0) - (a.market_key ? 1 : 0)) // this market's own presets first
  }
  catch {
    presets.value = []
  }
  finally {
    loading.value = false
  }
})

const STATUS_COLOR = { published: 'success', draft: 'secondary' }
</script>

<template>
  <VCard
    v-if="canRead"
    class="mt-6"
    data-test="market-presets"
  >
    <VCardItem>
      <VCardTitle>{{ t('markets.presets.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('markets.presets.hint') }}
      </VCardSubtitle>
    </VCardItem>
    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VCardText
      v-else-if="!presets.length"
      class="text-body-2 text-medium-emphasis"
    >
      {{ t('markets.presets.none') }}
    </VCardText>
    <VList
      v-else
      lines="two"
    >
      <VListItem
        v-for="p in presets"
        :key="p.id"
        :to="{ name: 'platform-organization-presets-id', params: { id: p.id } }"
        prepend-icon="tabler-template"
        data-test="market-preset"
      >
        <VListItemTitle>{{ p.label }}</VListItemTitle>
        <VListItemSubtitle>
          {{ t('markets.presets.line', { activity: activityLabel[p.jobdomain_key] || p.jobdomain_key || '—', scope: p.market_key ? t('markets.presets.scopeMarket', { market: p.market_key }) : t('markets.presets.scopeAll'), version: p.version }) }}
        </VListItemSubtitle>
        <template #append>
          <VChip
            size="small"
            :color="STATUS_COLOR[p.status] || 'secondary'"
            class="me-2"
          >
            {{ t(`markets.presets.status.${p.status}`, p.status) }}
          </VChip>
          <VIcon icon="tabler-chevron-right" />
        </template>
      </VListItem>
    </VList>
  </VCard>
</template>
