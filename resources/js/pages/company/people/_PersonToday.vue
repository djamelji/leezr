<script setup>
// ADR-962.16 (C-024 P2) — « Aujourd'hui » : does this person work today, where, and what does the clock say.
// Read from the person's day (`workday`, the same read-model as Temps › journée) — nothing recomputed here.
// No false deduction : no clock-in is said as such, never as an absence ; an absence is only a recorded one.
import { usePersonStore } from '@/modules/company/people/person.store'
import { formatDate, localIsoDate } from '@/utils/datetime'
import { timeOfDay } from '@/modules/company/workforce/planningVisuals'
import { $api } from '@/utils/api'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'

const store = usePersonStore()
const { t } = useI18n()
const day = ref(null)

const load = async () => {
  day.value = null
  if (!store.employeeId || !store.can.view_day) return
  const url = store.can.day_self ? '/workforce/me/workday' : `/workforce/employees/${store.employeeId}/workday` // one's own day : one's own space
  try { day.value = await $api(url, { query: { date: localIsoDate() } }) }
  catch { day.value = null }
}

watch(() => [store.employeeId, store.can.view_day], load, { immediate: true })
useLiveRefresh(['time.', 'shift', 'leave', 'presence.'], load, {
  filter: evt => !evt?.payload?.employee_id || Number(evt.payload.employee_id) === Number(store.employeeId),
})

const rows = computed(() => {
  const d = day.value
  if (!d) return []
  const out = []

  for (const p of d.planned || []) {
    const replaced = (p.replaced_by || []).map(r => r.name).filter(Boolean).join(', ')

    out.push({ key: `shift-${p.shift_id}`, icon: 'tabler-calendar-event', color: 'primary', title: `${p.from} – ${p.to}`,
      subtitle: [p.work_location_name, replaced ? t('personToday.replacedBy', { name: replaced }) : null].filter(Boolean).join(' · ') || t('personToday.noPlace') })
  }
  for (const a of d.absences || []) {
    out.push({ key: `abs-${a.leave_request_id}`, icon: 'tabler-beach', color: 'warning', title: a.type_name || a.type,
      subtitle: [a.partial ? `${a.from} – ${a.to}` : t('personToday.allDay'), t(`personToday.absenceState.${a.state}`, a.state || '')].filter(Boolean).join(' · ') })
  }
  if (!out.length) {
    const next = store.employment?.planning

    out.push({ key: 'none', icon: 'tabler-calendar-off', color: 'secondary', title: t('personToday.noShift'),
      subtitle: next && next.date !== d.date ? t('personToday.next', { date: formatDate(next.date), from: timeOfDay(next.start_at), to: timeOfDay(next.end_at) }) : '' })
  }

  // presence : only where the person clocks (a declaration mode has no clock to read)
  if (d.tracking?.mode === 'clock') {
    const punches = d.punches || []
    const running = punches.find(p => p.running)
    const last = punches[punches.length - 1]
    if (running)
      out.push({ key: 'presence', icon: 'tabler-clock-play', color: 'success', test: 'person-today-presence',
        title: t(running.status === 'on_break' ? 'personToday.onBreak' : 'personToday.working'), subtitle: t('personToday.since', { time: timeOfDay(running.clock_in) }) })
    else if (last)
      out.push({ key: 'presence', icon: 'tabler-clock-check', color: 'info', test: 'person-today-presence',
        title: t('personToday.done'), subtitle: `${timeOfDay(punches[0].clock_in)} – ${timeOfDay(last.clock_out)}` })
    else if ((d.planned || []).length)
      out.push({ key: 'presence', icon: 'tabler-clock', color: 'secondary', test: 'person-today-presence', title: t('personToday.notClocked'), subtitle: '' })
  }

  return out
})
</script>

<template>
  <VCard
    v-if="rows.length"
    variant="outlined"
    class="mb-4"
    data-test="person-today"
  >
    <VCardItem>
      <VCardTitle>{{ t('personToday.title') }}</VCardTitle>
    </VCardItem>
    <VList
      density="compact"
      class="pt-0"
    >
      <VListItem
        v-for="r in rows"
        :key="r.key"
        :data-test="r.test || `person-today-${r.key}`"
      >
        <template #prepend>
          <VAvatar
            :color="r.color"
            variant="tonal"
            rounded
            size="36"
            class="me-1"
          >
            <VIcon
              :icon="r.icon"
              size="20"
            />
          </VAvatar>
        </template>
        <VListItemTitle>{{ r.title }}</VListItemTitle>
        <VListItemSubtitle v-if="r.subtitle">
          {{ r.subtitle }}
        </VListItemSubtitle>
      </VListItem>
    </VList>
  </VCard>
</template>
