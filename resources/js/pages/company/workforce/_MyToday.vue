<script setup>
import { timeOfDay, wallDate } from '@/modules/company/workforce/planningVisuals'

// ADR-877 — « Mon aujourd'hui » : ce qui compte pour le salarié en arrivant (mobile d'abord) — le créneau du jour, l'état
// de son pointage (ou de sa journée selon sa politique), et des raccourcis vers chaque rubrique de son espace. Données
// réelles (planning publié, pointage du jour), aucun bouton sans action.
import { useWorkforceClockStore } from '@/core/stores/workforce-clock'
import { displayLocale, instantHm, localIsoDate, wallOf } from '@/utils/datetime'
import WorkDayDrawer from '@/components/workforce/WorkDayDrawer.vue'

const props = defineProps({
  shifts: { type: Array, default: () => [] },
  sections: { type: Array, default: () => [] }, // [{ id, icon, label, to? }] — `to` : another section of « Mon espace » (ADR-947)
})

const { t, locale } = useI18n()
const router = useRouter()
const clock = useWorkforceClockStore()

const todayIso = localIsoDate() // ADR-893 local day, not UTC
const todayShifts = computed(() => props.shifts.filter(s => String(s.date).slice(0, 10) === todayIso))

// P0 présence : « now » as wall clock of the workplace, compared with wall-clock shift times (any browser zone)
const nextShift = computed(() => { const nowWall = wallOf(new Date().toISOString()) 

  return props.shifts.find(s => String(s.start_at).slice(0, 19) > nowWall) })

// ADR-893 — shift times are wall-clock : shown as stored
const hm = d => timeOfDay(d)

// ADR-896 — a punch is a UTC instant (ADR-893) : shown in local time, never its UTC digits (timeOfDay is for wall-clock shifts)
// P0 présence : shown in the WORKPLACE zone (company market), not the browser's
const punchTime = iso => (iso ? instantHm(iso) : '')
const dayLabel = d => (typeof d === 'string' ? wallDate(d) : new Date(d)).toLocaleDateString(displayLocale(locale.value), { weekday: 'long', day: 'numeric', month: 'long' })

const status = computed(() => {
  if (clock.timePolicy?.mode === 'C') return { color: 'secondary', icon: 'tabler-calendar-check', text: t('myToday.noClock') }
  if (clock.timePolicy?.mode === 'D') return { color: 'warning', icon: 'tabler-receipt', text: t('acts.myTodayActs') } // Lot 1 : acts only (independent)
  if (clock.timePolicy?.mode === 'B') return { color: 'info', icon: 'tabler-sun', text: t('myToday.confirmDay') }
  if (clock.isOnBreak) return { color: 'warning', icon: 'tabler-coffee', text: t('myToday.onBreak') }
  if (clock.isWorking) return { color: 'success', icon: 'tabler-player-play', text: t('myToday.working', { at: punchTime(clock.todayClock?.clock_in) }) }
  if (clock.isCompleted) return { color: 'secondary', icon: 'tabler-check', text: clock.periods.length > 1 ? t('myToday.periodsDone', { n: clock.periods.length }) : t('myToday.periodDone') } // ADR-896

  return { color: 'primary', icon: 'tabler-clock', text: t('myToday.notStarted') }
})

const go = s => (s.to ? router.push(s.to) : document.getElementById(s.id)?.scrollIntoView({ behavior: 'smooth', block: 'start' }))

// C3 (ADR-907) — « Ma journée » : my canonical day (planned, worked, breaks, absences, missing time and the decision)
const dayOpen = ref(false)
const dayDate = ref(todayIso)
</script>

<template>
  <VCard
    class="my-today mb-6"
    data-test="my-today"
  >
    <VCardText>
      <div class="text-overline text-medium-emphasis">
        {{ dayLabel(new Date()) }}
      </div>
      <div class="d-flex align-center gap-3 mt-1 flex-wrap">
        <VAvatar
          :color="status.color"
          variant="tonal"
          rounded="lg"
          size="44"
        >
          <VIcon :icon="status.icon" />
        </VAvatar>
        <div class="flex-grow-1">
          <div
            class="text-h6"
            data-test="my-today-status"
          >
            {{ status.text }}
          </div>
          <div
            class="text-body-2 text-medium-emphasis"
            data-test="my-today-shift"
          >
            <template v-if="todayShifts.length">
              {{ t('myToday.shiftToday', { list: todayShifts.map(s => `${hm(s.start_at)}–${hm(s.end_at)}`).join(', ') }) }}
            </template>
            <template v-else-if="nextShift">
              {{ t('myToday.next', { day: dayLabel(nextShift.start_at), from: hm(nextShift.start_at), to: hm(nextShift.end_at) }) }}
            </template>
            <template v-else>
              {{ t('myToday.noShift') }}
            </template>
          </div>
        </div>
      </div>
      <div class="d-flex align-center gap-2 mt-3 flex-wrap">
        <VBtn
          variant="tonal"
          prepend-icon="tabler-calendar-user"
          data-test="my-workday-open"
          @click="dayOpen = true"
        >
          {{ t('myToday.myDay') }}
        </VBtn>
        <AppTextField
          v-model="dayDate"
          type="date"
          density="compact"
          :max="todayIso"
          style="max-inline-size: 170px;"
          :aria-label="t('myToday.myDayDate')"
          data-test="my-workday-date"
          hide-details
        />
      </div>
      <WorkDayDrawer
        v-model="dayOpen"
        :date="dayDate"
        self
      />
      <div
        class="my-today-links mt-4"
        role="navigation"
        :aria-label="t('myToday.shortcuts')"
      >
        <button
          v-for="s in sections"
          :key="s.id"
          type="button"
          class="my-today-link"
          @click="go(s)"
        >
          <VIcon
            :icon="s.icon"
            size="20"
          />
          <span>{{ s.label }}</span>
        </button>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped>
.my-today-links { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 8px; }
.my-today-link { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 10px 6px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 10px; background: transparent; color: inherit; font-size: 12px; cursor: pointer; }
.my-today-link:hover, .my-today-link:focus-visible { border-color: rgb(var(--v-theme-primary)); outline: none; color: rgb(var(--v-theme-primary)); }
</style>
