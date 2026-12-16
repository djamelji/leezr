<script setup>
// ADR-893 (Lot 3) — « Jour » as a team timeline : one line per person, the hours of the day across, each shift drawn at its
// WALL-CLOCK hours (as stored, never converted), absences on the line, a click on a block opens it, a click on the empty
// track plans that person at that hour. Same rows and shifts as the week (one engine) ; the agenda stays one tap away.
import { formatMinutes } from '@/utils/workUnits'
import { shiftMins, timeOfDay } from '@/modules/company/workforce/planningVisuals'
import { usePlanningCtx } from './planningContext'
import { useWeekBoard } from './useWeekBoard'

const ctx = usePlanningCtx()
const { anchorIso, absenceChipLabel, absencesFor, canEditShifts, formatShiftRange, isConfirmedAbsence, openActivityDay, openCreateShift, rowHasActiveContract, searchedGridRows, shiftHex, shiftPoste, toneOf, weekDates } = ctx
const { days } = useWeekBoard(ctx)
const { t } = useI18n()

const showAll = ref(false)
const dayIdx = computed(() => weekDates.value.indexOf(anchorIso.value))
const day = computed(() => days.value[dayIdx.value] || null)

const mins = hhmm => { const [h, m] = String(hhmm).split(':').map(Number) 

  return h * 60 + (m || 0) }

// rows of the day : people with a shift or an absence (or everyone with an active contract on demand)
const rows = computed(() => {
  const i = dayIdx.value
  if (i < 0) return []

  return (searchedGridRows.value || []).map(r => {
    const shifts = (r.shifts?.[i] || []).filter(s => s.status !== 'cancelled').map(s => {
      const a = mins(timeOfDay(s.start_at))
      let b = mins(timeOfDay(s.end_at))
      const night = b <= a
      if (night) b = 24 * 60

      return { s, a, b, night }
    })

    const absences = absencesFor(r.employee_id, i)

    return { row: r, shifts, absences, conflict: shifts.length && absences.some(isConfirmedAbsence) }
  }).filter(x => x.shifts.length || x.absences.length || (showAll.value && rowHasActiveContract(x.row)))
    .sort((x, y) => (x.shifts[0]?.a ?? 9999) - (y.shifts[0]?.a ?? 9999))
})

// axis : from the earliest start to the latest end of the day (whole hours, at least 8 h wide)
const range = computed(() => {
  const all = rows.value.flatMap(x => x.shifts)
  let lo = all.length ? Math.min(...all.map(x => x.a)) : 8 * 60
  let hi = all.length ? Math.max(...all.map(x => x.b)) : 18 * 60
  lo = Math.max(0, Math.floor(lo / 60) - 1) * 60
  hi = Math.min(24 * 60, Math.ceil(hi / 60) * 60 + 60)
  if (hi - lo < 8 * 60) hi = Math.min(24 * 60, lo + 8 * 60)

  return { lo, hi }
})

const hours = computed(() => {
  const out = []
  for (let m = range.value.lo; m <= range.value.hi; m += 60) out.push(m)

  return out
})

const pct = m => `${((m - range.value.lo) / (range.value.hi - range.value.lo)) * 100}%`
const width = (a, b) => `${((b - a) / (range.value.hi - range.value.lo)) * 100}%`

const nowPct = computed(() => {
  if (!day.value?.today) return null
  const n = new Date()
  const m = n.getHours() * 60 + n.getMinutes()

  return (m >= range.value.lo && m <= range.value.hi) ? pct(m) : null
})

function onTrack(x, e) {
  if (!canEditShifts.value || !rowHasActiveContract(x.row)) return
  const box = e.currentTarget.getBoundingClientRect()
  const m = range.value.lo + Math.round(((e.clientX - box.left) / box.width) * (range.value.hi - range.value.lo) / 60) * 60
  const h = String(Math.min(23, Math.floor(m / 60))).padStart(2, '0')

  openCreateShift(x.row.employee_id, anchorIso.value, `${h}:00`, `${String(Math.min(23, Number(h) + 4)).padStart(2, '0')}:00`)
}
const shiftMinutes = x => formatMinutes(shiftMins(x.s)) // ADR-893.1 real time
</script>

<template>
  <div data-test="day-timeline">
    <div class="d-flex align-center flex-wrap gap-3 px-4 pt-4">
      <div
        v-if="day"
        class="text-body-2 text-medium-emphasis"
        data-test="day-figures"
      >
        {{ t('planning.board.peopleShort', { n: day.people }) }} · {{ day.mins ? formatMinutes(day.mins) : '—' }}
        <span
          v-if="day.coverage"
          :class="`text-${day.coverage.tone}`"
        > · {{ t('planning.board.coverageHint', { a: day.coverage.assigned, n: day.coverage.need }) }}<template v-if="day.coverage.published !== day.coverage.assigned"> · <span data-test="coverage-published">{{ t('planning.board.coveragePublished', { p: day.coverage.published }) }}</span></template><template v-if="day.coverage.observed !== null && day.coverage.observed !== undefined"> · <span data-test="coverage-observed">{{ t('planning.board.coverageObserved', { o: day.coverage.observed }) }}</span></template></span>
      </div>
      <VSpacer />
      <VSwitch
        v-model="showAll"
        density="compact"
        hide-details
        color="primary"
        :label="t('planning.day.showEveryone')"
        data-test="day-show-all"
      />
    </div>

    <div
      v-if="!rows.length"
      class="pa-6"
    >
      <AppEmptyState
        compact
        icon="tabler-calendar-off"
        :title="t('planning.mobile.noShift')"
        :text="t('planning.day.emptyHint')"
      />
    </div>
    <div
      v-else
      class="dt pa-4"
    >
      <!-- axe horaire -->
      <div class="dt__line dt__line--axis">
        <div class="dt__who" />
        <div class="dt__track dt__track--axis">
          <span
            v-for="h in hours"
            :key="h"
            class="dt__tick"
            :style="{ insetInlineStart: pct(h) }"
          >{{ String(h / 60).padStart(2, '0') }}h</span>
        </div>
      </div>
      <div
        v-for="x in rows"
        :key="x.row.employee_id"
        class="dt__line"
        :data-test="`day-row-${x.row.employee_id}`"
      >
        <div class="dt__who">
          <VAvatar
            size="28"
            :color="toneOf(x.row.employee?.department_id)"
            variant="tonal"
          >
            <span class="text-xs font-weight-bold">{{ (x.row.employee?.first_name?.[0] || '') + (x.row.employee?.last_name?.[0] || '') }}</span>
          </VAvatar>
          <div class="min-w-0">
            <div class="text-body-2 font-weight-medium text-truncate">
              {{ x.row.employee?.first_name }} {{ x.row.employee?.last_name }}
            </div>
            <div
              v-if="x.absences.length"
              class="text-caption text-info text-truncate"
            >
              <VIcon
                icon="tabler-beach"
                size="12"
              /> {{ absenceChipLabel(x.absences[0]) }}
            </div>
            <div
              v-else-if="x.row.employee?.job_role?.title"
              class="text-caption text-medium-emphasis text-truncate"
            >
              {{ x.row.employee.job_role.title }}
            </div>
          </div>
        </div>
        <div
          class="dt__track"
          :class="{ 'dt__track--clickable': canEditShifts && rowHasActiveContract(x.row), 'dt__track--absent': x.absences.some(isConfirmedAbsence) }"
          :title="canEditShifts ? t('planning.day.clickToPlan') : undefined"
          @click="onTrack(x, $event)"
        >
          <span
            v-for="h in hours"
            :key="`g-${h}`"
            class="dt__grid"
            :style="{ insetInlineStart: pct(h) }"
          />
          <button
            v-for="b in x.shifts"
            :key="b.s.id"
            type="button"
            class="dt__shift"
            :class="[`dt__shift--${b.s.status}`, { 'dt__shift--conflict': x.conflict }]"
            :style="{ insetInlineStart: pct(b.a), inlineSize: width(b.a, b.b), '--sc': shiftHex(b.s) }"
            :title="[formatShiftRange(b.s), shiftPoste(b.s), x.conflict ? t('planning.board.onLeave') : ''].filter(Boolean).join(' · ')"
            :data-test="`day-shift-${b.s.id}`"
            @click.stop="openActivityDay(b.s, x.row)"
          >
            <span class="dt__shift-time">{{ formatShiftRange(b.s) }}<VIcon
              v-if="b.night"
              icon="tabler-moon"
              size="11"
              class="ms-1"
            /></span>
            <span class="dt__shift-meta">{{ [shiftMinutes(b), shiftPoste(b.s)].filter((v, i, a) => v && a.indexOf(v) === i).join(' · ') }}</span>
          </button>
          <span
            v-if="nowPct"
            class="dt__now"
            :style="{ insetInlineStart: nowPct }"
          />
        </div>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.dt { overflow-x: auto; }
.dt__line { display: grid; grid-template-columns: 210px minmax(560px, 1fr); align-items: center; gap: 12px; min-block-size: 52px; border-block-end: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.6)); }
.dt__line--axis { min-block-size: 24px; border-block-end: 0; }
.dt__who { display: flex; align-items: center; gap: 10px; min-inline-size: 0; }
.dt__track { position: relative; block-size: 40px; border-radius: 8px; }
.dt__track--axis { block-size: 20px; }
.dt__track--clickable { cursor: copy; }
.dt__track--clickable:hover { background: rgba(var(--v-theme-on-surface), 0.03); }
.dt__track--absent { background: repeating-linear-gradient(135deg, rgba(var(--v-theme-info), 0.08) 0 6px, transparent 6px 12px); }
.dt__tick { position: absolute; transform: translateX(-50%); font-size: var(--lz-type-caption-size); /* R2.1 caption step */ color: rgb(var(--v-theme-muted)); font-variant-numeric: tabular-nums; }
.dt__tick:first-child { transform: none; }
.dt__tick:last-child { transform: translateX(-100%); }
.dt__grid { position: absolute; inset-block: 0; inline-size: 1px; background: rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.5)); }
.dt__shift {
  position: absolute;
  inset-block: 3px;
  display: flex;
  flex-direction: column;
  justify-content: center;
  min-inline-size: 40px;
  padding-inline: 8px;
  overflow: hidden;
  border-radius: 8px;
  background: color-mix(in srgb, var(--sc) 20%, rgb(var(--v-theme-surface)));
  box-shadow: inset 3px 0 0 var(--sc);
  color: rgb(var(--v-theme-on-surface));
  text-align: start;
  white-space: nowrap;
  &:hover { background: color-mix(in srgb, var(--sc) 30%, rgb(var(--v-theme-surface))); }
  &--draft { background: color-mix(in srgb, var(--sc) 8%, rgb(var(--v-theme-surface))); box-shadow: none; border: 1.5px dashed var(--sc); }
  &--conflict { outline: 2px solid rgb(var(--v-theme-error)); outline-offset: -1px; }
}
.dt__shift-time { font-size: 0.76rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.dt__shift-meta { font-size: var(--lz-type-caption-size); font-weight: 500; /* R2.1 : solid ink, was opacity .75 */ overflow: hidden; text-overflow: ellipsis; }
.dt__now { position: absolute; inset-block: -2px; inline-size: 2px; background: rgb(var(--v-theme-error)); }
</style>
