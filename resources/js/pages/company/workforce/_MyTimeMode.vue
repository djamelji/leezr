<script setup>
// ADR-870 (Workforce 6.0 phase 4) — « Mon temps » selon la politique EFFECTIVE (résolue par le serveur) :
//  - mode B : confirmer sa journée (travaillée, demi-journée si autorisée, repos, absence) + derniers jours ;
//  - mode C : aucun bouton de pointage, explication du mécanisme ;
//  - mode A : rappel discret des règles (géolocalisation, canaux) — les boutons restent dans l'en-tête.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const { t, locale } = useI18n()
const { toast } = useAppToast()

const policy = ref(null)
const days = ref([])
const busy = ref(null)

async function load() {
  try {
    const r = await $api('/workforce/me/time-policy')
    policy.value = r.policy
    days.value = r.declarations || []
  }
  catch { policy.value = null }
}
onMounted(load)
const off = live.on('time.', () => load())
onBeforeUnmount(off)

const today = () => new Date().toISOString().slice(0, 10)
const todayDecl = computed(() => days.value.find(d => d.date === today()))
const kinds = computed(() => ['worked', ...(policy.value?.half_day_allowed ? ['half_am', 'half_pm'] : []), 'rest', 'absence'])
const fmt = d => new Date(d).toLocaleDateString(displayLocale(locale.value), { weekday: 'short', day: 'numeric', month: 'short' })
const tone = s => ({ declared: 'warning', approved: 'success', rejected: 'error' })[s] || 'secondary'

async function declare(kind, date = today()) {
  busy.value = kind
  try {
    await $api('/workforce/me/day-declarations', { method: 'POST', body: { date, kind } })
    toast(t('myTime.declared'), 'success')
    await load()
  }
  catch (e) { toast(e?.data?.message || e?.response?._data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error'), 'error') }
  finally { busy.value = null }
}

defineExpose({ policy })
</script>

<template>
  <div v-if="policy">
    <!-- Mode C -->
    <VAlert
      v-if="policy.mode === 'C'"
      type="info"
      variant="tonal"
      class="mb-4"
      data-test="my-time-mode-c"
    >
      <div class="font-weight-medium">
        {{ t('myTime.modeC.title') }}
      </div>
      <div class="text-body-2">
        {{ t('myTime.modeC.text', { how: t(`timePolicy.substitutes.${policy.substitution}`) }) }}
      </div>
    </VAlert>

    <!-- Mode B -->
    <VCard
      v-else-if="policy.mode === 'B'"
      variant="outlined"
      class="me-block mb-4"
      data-test="my-time-mode-b"
    >
      <VCardItem>
        <VCardTitle>{{ t('myTime.modeB.title') }}</VCardTitle>
      </VCardItem>
      <p class="text-body-2 text-medium-emphasis px-6 mb-0">
        {{ policy.counting === 'days' ? t('myTime.modeB.days') : t('myTime.modeB.hours') }}
      </p>
      <VCardText>
        <div
          v-if="todayDecl"
          class="d-flex align-center gap-2 mb-3"
        >
          <span class="text-body-1">{{ t(`myTime.kinds.${todayDecl.kind}`) }}</span>
          <AppStatusChip
            :tone="tone(todayDecl.status)"
            :label="t(`myTime.status.${todayDecl.status}`)"
          />
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VBtn
            v-for="k in kinds"
            :key="k"
            :color="k === 'worked' ? 'success' : undefined"
            :variant="k === 'worked' ? 'flat' : 'tonal'"
            :size="k === 'worked' ? 'large' : 'default'"
            :loading="busy === k"
            :data-test="`my-day-${k}`"
            @click="declare(k)"
          >
            {{ t(`myTime.kinds.${k}`) }}
          </VBtn>
        </div>
        <VList
          v-if="days.filter(d => d.date !== today()).length"
          density="compact"
          class="mt-3"
        >
          <VListItem
            v-for="d in days.filter(x => x.date !== today())"
            :key="d.id"
            :title="fmt(d.date)"
            :subtitle="t(`myTime.kinds.${d.kind}`)"
          >
            <template #append>
              <AppStatusChip
                :tone="tone(d.status)"
                :label="t(`myTime.status.${d.status}`)"
              />
            </template>
          </VListItem>
        </VList>
      </VCardText>
    </VCard>

    <!-- Mode A: proportionate geolocation is always explained -->
    <p
      v-else-if="policy.geolocation !== 'off'"
      class="text-caption text-medium-emphasis mb-4"
      data-test="my-time-geo-notice"
    >
      <VIcon
        icon="tabler-map-pin"
        size="14"
      />
      {{ policy.geolocation === 'required' ? t('myTime.geoRequired', { why: policy.geo_justification }) : t('myTime.geoConditional') }}
      {{ t('myTime.geoRetention', { days: policy.geo_retention_days }) }}
    </p>
  </div>
</template>
