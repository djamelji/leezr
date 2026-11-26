<script setup>
import { formatDate } from '@/utils/datetime'
// ADR-870 (Workforce 6.0 phase 4) — « Mon temps » selon la politique EFFECTIVE (résolue par le serveur) :
//  - mode B : confirmer sa journée (travaillée, demi-journée si autorisée, repos, absence) + derniers jours ;
//  - mode C : aucun bouton de pointage, explication du mécanisme ;
//  - mode A : rappel discret des règles (géolocalisation, canaux) — les boutons restent dans l'en-tête.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { live } from '@/core/live/liveClient'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { displayLocale, localIsoDate } from '@/utils/datetime'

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

const today = () => localIsoDate()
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

// C2.3 — declared hours (hourly contract) : the whole week at once ; days (contract counted in days) : my counter
const hoursMode = computed(() => policy.value?.tracking === 'hours')
const counter = ref(null)
const leaveDays = ref({})
const week = ref([])
const weekBusy = ref(false)
const isoOf = d => localIsoDate(d)
function buildWeek() {
  const now = new Date()
  const monday = new Date(now)
  monday.setDate(now.getDate() - ((now.getDay() + 6) % 7))
  week.value = Array.from({ length: 7 }, (_, k) => {
    const d = new Date(monday)
    d.setDate(monday.getDate() + k)
    const iso = isoOf(d)
    const ex = days.value.find(x => x.date === iso)

    const leave = leaveDays.value?.[iso]

    // C2.3.1 — a day confirmed in the former mode (no hours) : kept, shown as such, never prefilled with invented hours
    const legacy = !!ex && ex.worked_minutes == null && ['worked', 'half_am', 'half_pm'].includes(ex.kind)

    return { date: iso, future: iso > today(), leave: leave !== undefined ? (leave || t('tracking.week.leave')) : null, legacy,
      kind: legacy ? 'worked' : (ex?.kind || (leave !== undefined ? 'absence' : k < 5 ? 'worked' : 'rest')),
      start_time: legacy ? '' : (ex?.start_time || '08:00'), end_time: legacy ? '' : (ex?.end_time || '16:00'), break_minutes: ex?.break_minutes ?? (legacy ? 0 : 30), status: ex?.status || null,
      include: (!ex || legacy) && leave === undefined && iso <= today() }
  })
}
const minutesOf = r => {
  if (r.kind !== 'worked' || !/^\d\d:\d\d$/.test(r.start_time) || !/^\d\d:\d\d$/.test(r.end_time)) return 0
  const [sh, sm] = r.start_time.split(':').map(Number)
  const [eh, em] = r.end_time.split(':').map(Number)
  let span = eh * 60 + em - (sh * 60 + sm)
  if (span <= 0) span += 1440

  return Math.max(0, span - Number(r.break_minutes || 0))
}
const weekTotal = computed(() => week.value.filter(r => r.include).reduce((a, r) => a + minutesOf(r), 0))
const hm = m => `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')}`
async function sendWeek() {
  const rows = week.value.filter(r => r.include && !r.future)
  if (!rows.length) return
  weekBusy.value = true
  try {
    await $api('/workforce/me/day-declarations/week', { method: 'POST', body: { days: rows.map(r => ({ date: r.date, kind: r.kind,
      ...(r.kind === 'worked' ? { start_time: r.start_time, end_time: r.end_time, break_minutes: Number(r.break_minutes || 0) } : {}) })) } })
    toast(t('tracking.week.sent'), 'success')
    await load()
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error'), 'error') }
  finally { weekBusy.value = false }
}
watch([policy, days], () => { if (hoursMode.value) buildWeek() })
watch(policy, async p => {
  const tr = p ? await $api('/workforce/me/tracking').catch(() => null) : null
  leaveDays.value = tr?.leave_days || {}
  counter.value = ['days', 'unknown'].includes(p?.counting) ? (tr?.counter || null) : null
  if (hoursMode.value) buildWeek()
})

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
        <VCardTitle>{{ hoursMode ? t('tracking.week.title') : t('myTime.modeB.title') }}</VCardTitle>
      </VCardItem>
      <p class="text-body-2 text-medium-emphasis px-6 mb-0">
        {{ policy.counting === 'days' ? t('myTime.modeB.days') : policy.counting === 'unknown' ? t('tracking.eligibilityUnverifiable') : t('tracking.week.modeHint') }}
      </p>
      <!-- C2.3 — declared hours : my week, day by day (never a future day) -->
      <VCardText
        v-if="hoursMode"
        data-test="my-week-hours"
      >
        <div class="text-body-2 text-medium-emphasis mb-2">
          {{ t('tracking.week.hint') }}
        </div>
        <div
          v-for="r in week"
          :key="r.date"
          class="d-flex flex-wrap align-center gap-2 mb-2"
          :data-test="`my-week-${r.date}`"
        >
          <VCheckbox
            v-model="r.include"
            :disabled="r.future"
            density="compact"
            hide-details
            class="flex-grow-0"
          />
          <span class="text-body-2 font-weight-medium my-week-day">{{ fmt(r.date) }}</span>
          <VChip
            v-if="r.leave"
            size="small"
            label
            color="info"
            :data-test="`my-week-leave-${r.date}`"
          >
            {{ r.leave }}
          </VChip>
          <AppSelect
            v-else
            v-model="r.kind"
            :items="['worked', 'rest', 'absence'].map(k => ({ title: t(`tracking.kind.${k}`), value: k }))"
            :disabled="r.future || !r.include"
            density="compact"
            class="my-week-kind"
          />
          <template v-if="r.kind === 'worked' && !r.leave">
            <AppTextField
              v-model="r.start_time"
              :disabled="r.future || !r.include"
              density="compact"
              class="my-week-time"
              :aria-label="t('tracking.start')"
            />
            <AppTextField
              v-model="r.end_time"
              :disabled="r.future || !r.include"
              density="compact"
              class="my-week-time"
              :aria-label="t('tracking.end')"
            />
            <AppTextField
              v-model="r.break_minutes"
              type="number"
              :disabled="r.future || !r.include"
              density="compact"
              class="my-week-time"
              :aria-label="t('tracking.breakMin')"
            />
          </template>
          <AppStatusChip
            v-if="r.status"
            :tone="tone(r.status)"
            :label="t(`myTime.status.${r.status}`)"
          />
          <div
            v-if="r.legacy"
            class="text-caption text-warning w-100"
            :data-test="`my-week-legacy-${r.date}`"
          >
            <VIcon
              icon="tabler-alert-triangle"
              size="14"
              class="me-1"
            />{{ t('tracking.legacyNoHours') }}
          </div>
        </div>
        <div class="d-flex align-center gap-3 mt-2">
          <span class="text-body-2">{{ t('tracking.week.total') }} : <strong data-test="my-week-total">{{ hm(weekTotal) }}</strong></span>
          <VSpacer />
          <VBtn
            color="success"
            :loading="weekBusy"
            data-test="my-week-send"
            @click="sendWeek"
          >
            {{ t('tracking.week.send') }}
          </VBtn>
        </div>
      </VCardText>
      <VCardText v-else>
        <!-- C2.3 — my forfait counter (contract counted in days) -->
        <div
          v-if="counter"
          class="text-body-2 mb-3"
          data-test="my-forfait-counter"
        >
          {{ t('tracking.worked') }} : <strong>{{ Number(counter.worked_days).toLocaleString(locale) }}</strong><template v-if="counter.cap !== null">
            · {{ t('tracking.cap') }} : {{ counter.cap }}
          </template>
          <template v-if="counter.remaining_days !== null && counter.remaining_days !== undefined">
            · {{ t('tracking.remaining') }} : <strong data-test="my-forfait-remaining">{{ Number(counter.remaining_days).toLocaleString(locale) }}</strong>
          </template>
          <div class="text-caption text-medium-emphasis">
            {{ counter.reference === 'contract' ? t('tracking.referenceContract', { from: formatDate(counter.cap_period.from), to: formatDate(counter.cap_period.to) }) : t('tracking.referenceNote') }}
          </div>
        </div>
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

<style scoped>
.my-week-day { min-inline-size: 96px; }
.my-week-kind { max-inline-size: 190px; min-inline-size: 150px; }
.my-week-time { flex: 1 1 76px; max-inline-size: 92px; min-inline-size: 76px; }
</style>
