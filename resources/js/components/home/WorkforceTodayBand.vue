<script setup>
// ADR-892 (Lot 2) — Company home : ONE entry band to the team's day when Workforce is available (not a second cockpit).
// Five figures from the same source as the « Vue RH » (`GET /workforce/cockpit`, reader's perimeter), each opening the
// Vue RH filtered on it, and the primary way in. It supersedes the home widgets that showed the same live figures
// (headcount, present today, clock anomalies) — they stay available in « Personnaliser ».
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import { $api } from '@/utils/api'

const { t } = useI18n()
const router = useRouter()
const data = ref(null)
const failed = ref(false)

async function load() {
  try { data.value = await $api('/workforce/cockpit'); failed.value = false }
  catch { failed.value = true }
}
onMounted(load)
useLiveRefresh(['time.', 'leave', 'shift', 'employee.'], load, { delay: 600 })

const items = computed(() => {
  const d = data.value
  if (!d) return [{ key: 'expected', label: t('hrCockpitV2.kpi.expected'), value: '—' }]
  const late = (d.late || []).length
  const anomalies = (d.anomalies || []).length

  return [
    { key: 'expected', icon: 'tabler-calendar-user', tone: 'primary', toneValue: false, label: t('hrCockpitV2.kpi.expected'), value: d.expected ?? 0, sub: t('hrCockpitV2.kpi.of', { n: d.headcount }) },
    { key: 'present', icon: 'tabler-player-play', tone: 'success', toneValue: false, label: t('hrCockpitV2.kpi.present'), value: (d.present || []).length },
    { key: 'late', icon: 'tabler-clock-exclamation', tone: late ? 'warning' : 'muted', label: t('hrCockpitV2.kpi.late'), value: late },
    { key: 'absent', icon: 'tabler-beach', tone: 'info', toneValue: false, label: t('hrCockpitV2.kpi.absent'), value: (d.absent || []).length, sub: (d.partial_absent || []).length ? t('hrCockpitV2.kpi.partial', { n: d.partial_absent.length }, d.partial_absent.length) : undefined },
    { key: 'anomalies', icon: 'tabler-alert-triangle', tone: anomalies ? 'error' : 'muted', label: t('hrCockpitV2.kpi.anomalies'), value: anomalies },
  ].map(k => ({ ...k, dataTest: `home-team-${k.key}` }))
})

const open = key => router.push({ name: 'company-workforce-cockpit', query: key ? { focus: key } : {} })
</script>

<template>
  <section
    v-if="!failed"
    class="mb-6"
    data-test="home-team-today"
  >
    <div class="d-flex align-center flex-wrap gap-2 mb-3">
      <h5 class="text-h5">
        {{ t('homeTeam.title') }}
      </h5>
      <LiveIndicator />
      <VSpacer />
      <VBtn
        variant="tonal"
        size="small"
        append-icon="tabler-arrow-right"
        data-test="home-team-open"
        @click="open(null)"
      >
        {{ t('homeTeam.open') }}
      </VBtn>
    </div>
    <AppStatStrip
      selectable
      :loading="!data"
      :items="items"
      :aria-label="t('homeTeam.title')"
      @select="open"
    />
  </section>
</template>
