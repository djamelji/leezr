<script setup>
import { displayLocale } from '@/utils/datetime'
// ADR-893 (Lot 3) — Planning, smartphone : the day of the week as a list (one line per person, tactile actions) — never a compressed grid.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { formatMinutes } from '@/utils/workUnits'
import { usePlanningCtx } from './planningContext'
import { useWeekBoard } from './useWeekBoard'

// ADR-893 — the seven days as one tap strip, the figures of the shown day, a search / team filter, and a shift that falls
// on a confirmed absence is flagged on the block itself (conflict).
const ctx = usePlanningCtx()
const { days } = useWeekBoard(ctx)
const { departmentItems, gridDepartment, rowSearch } = ctx
const dayInitial = d => new Date(`${d.date}T00:00:00`).toLocaleDateString(displayLocale(), { weekday: 'narrow' })
const shownDay = computed(() => days.value[mobileDayIdx.value] || null)
const filtersOpen = ref(false)

const visibleRows = computed(() => {
  const q = (rowSearch.value || '').trim().toLowerCase()

  return q ? mobileDayRows.value.filter(r => `${r.employee?.first_name || ''} ${r.employee?.last_name || ''}`.toLowerCase().includes(q)) : mobileDayRows.value
})

const { absenceChipColor, absenceChipLabel, can, canRedo, canUndo, clipboard, copyShiftToClipboard, density, doRedo, doUndo, duplicateShiftAction, formatShiftRange, isConfirmedAbsence, locationNameById, mobileCreate, mobileDayAbsences, mobileDayIdx, mobileDayLabel, mobileDayRows, mobileNextDay, mobilePrevDay, mobileUncovered, mobileUncoveredOpen, openActivityDay, openDeleteShift, openEditShift, openMobilePaste, openMoveTo, openPublish, openReplacement, shiftActivityCount, shiftHasConfirmedAbsence, shiftHex, shiftPoste, undoBusy } = ctx
</script>

<template>
  <div>
    <VCard>
      <VCardText class="d-flex align-center justify-space-between py-3">
        <VBtn
          icon
          variant="text"
          size="small"
          :aria-label="$t('common.previous')"
          data-test="mobile-day-prev"
          @click="mobilePrevDay"
        >
          <VIcon icon="tabler-chevron-left" />
        </VBtn>
        <div class="text-center">
          <div class="text-body-1 font-weight-medium text-capitalize">
            {{ mobileDayLabel }}
          </div>
          <div
            v-if="shownDay"
            class="text-caption text-medium-emphasis"
            data-test="mobile-day-figures"
          >
            {{ $t('planning.board.peopleShort', { n: shownDay.people }) }} · {{ shownDay.mins ? formatMinutes(shownDay.mins) : '—' }}
            <span
              v-if="shownDay.coverage"
              :class="`text-${shownDay.coverage.tone}`"
            > · {{ shownDay.coverage.assigned }}/{{ shownDay.coverage.need }}<template v-if="shownDay.coverage.published !== shownDay.coverage.assigned"> ({{ $t('planning.board.coveragePublishedShort', { p: shownDay.coverage.published, n: shownDay.coverage.need }) }})</template></span>
          </div>
        </div>
        <VBtn
          icon
          variant="text"
          size="small"
          :aria-label="$t('common.next')"
          data-test="mobile-day-next"
          @click="mobileNextDay"
        >
          <VIcon icon="tabler-chevron-right" />
        </VBtn>
      </VCardText>
      <!-- ADR-893 — the week as a tap strip : jump to any day in one touch -->
      <div
        class="mob-days px-3 pb-3"
        role="tablist"
        :aria-label="$t('planning.modes.week')"
      >
        <button
          v-for="d in days"
          :key="d.date"
          type="button"
          role="tab"
          class="mob-day"
          :class="{ 'mob-day--active': d.idx === mobileDayIdx, 'mob-day--today': d.today }"
          :aria-selected="d.idx === mobileDayIdx"
          :data-test="`mobile-day-${d.date}`"
          @click="mobileDayIdx = d.idx"
        >
          <span class="mob-day__name">{{ dayInitial(d) }}</span>
          <span class="mob-day__num">{{ d.dayNum }}</span>
          <span
            class="mob-day__dot"
            :class="d.people ? (d.coverage?.gaps ? 'bg-error' : 'bg-success') : ''"
          />
        </button>
      </div>
      <VDivider />
      <!-- LOT 4C.1 — barre d'actions tactile (cibles larges, pas de dépendance au survol) -->
      <VCardText class="d-flex flex-wrap gap-2 py-2">
        <VBtn
          v-can="'workforce.planning_manage'"
          color="primary"
          variant="tonal"
          size="small"
          prepend-icon="tabler-calendar-plus"
          data-test="mobile-new-shift"
          @click="mobileCreate"
        >
          {{ $t('planning.newShift') }}
        </VBtn>
        <VBtn
          v-if="clipboard"
          v-can="'workforce.planning_manage'"
          color="primary"
          variant="outlined"
          size="small"
          prepend-icon="tabler-clipboard-check"
          data-test="mobile-paste"
          @click="openMobilePaste"
        >
          {{ $t('planning.copy.clipboard', { n: clipboard.shiftIds.length }) }}
        </VBtn>
        <VSpacer />
        <VBtn
          icon
          variant="text"
          size="small"
          :color="(rowSearch || gridDepartment) ? 'primary' : undefined"
          :aria-label="$t('timeSpace.filters')"
          :aria-expanded="filtersOpen"
          data-test="mobile-filters"
          @click="filtersOpen = !filtersOpen"
        >
          <VIcon icon="tabler-filter" />
        </VBtn>
        <VBtn
          v-can="'workforce.planning_manage'"
          :aria-label="$t('l7.a11y.undo')"
          icon
          variant="text"
          size="small"
          :disabled="!canUndo || undoBusy"
          data-test="mobile-undo"
          @click="doUndo"
        >
          <VIcon icon="tabler-arrow-back-up" />
        </VBtn>
        <VBtn
          v-can="'workforce.planning_manage'"
          :aria-label="$t('l7.a11y.redo')"
          icon
          variant="text"
          size="small"
          :disabled="!canRedo || undoBusy"
          data-test="mobile-redo"
          @click="doRedo"
        >
          <VIcon icon="tabler-arrow-forward-up" />
        </VBtn>
      </VCardText>
      <VExpandTransition>
        <VCardText
          v-if="filtersOpen"
          class="d-flex flex-column gap-2 pt-0"
        >
          <AppTextField
            v-model="rowSearch"
            :placeholder="$t('planning.grid.searchEmployee')"
            density="compact"
            hide-details
            clearable
            prepend-inner-icon="tabler-search"
          />
          <AppSelect
            v-if="departmentItems.length"
            v-model="gridDepartment"
            :items="departmentItems"
            :placeholder="$t('planning.filters.department')"
            density="compact"
            hide-details
            clearable
          />
        </VCardText>
      </VExpandTransition>
      <VDivider />
      <!-- Besoins non couverts du jour -->
      <!-- ADR-779 (UX4) — résumé repliable : les besoins ne masquent plus les créneaux du jour. -->
      <VCardText
        v-if="mobileUncovered.length"
        class="py-2"
      >
        <button
          type="button"
          class="d-flex align-center gap-2 w-100 text-start text-error text-body-2"
          data-test="mobile-uncovered-toggle"
          :aria-expanded="mobileUncoveredOpen"
          @click="mobileUncoveredOpen = !mobileUncoveredOpen"
        >
          <VIcon
            icon="tabler-alert-triangle"
            size="18"
          />
          <span class="flex-grow-1">{{ $t('planning.mobile.uncoveredCount', { n: mobileUncovered.length }) }}</span>
          <VIcon
            :icon="mobileUncoveredOpen ? 'tabler-chevron-up' : 'tabler-chevron-down'"
            size="18"
          />
        </button>
        <VExpandTransition>
          <div
            v-if="mobileUncoveredOpen"
            class="mt-2"
          >
            <div
              v-for="(u, i) in mobileUncovered"
              :key="i"
              class="d-flex align-center gap-2 py-1 text-body-2"
            >
              <span class="text-truncate flex-grow-1">{{ u.label }}<span
                v-if="u.window"
                class="text-medium-emphasis"
              > · {{ u.window }}</span></span>
              <VChip
                color="error"
                variant="tonal"
                size="x-small"
                label
              >
                {{ u.assigned }}/{{ u.headcount }}
              </VChip>
            </div>
          </div>
        </VExpandTransition>
      </VCardText>
      <VDivider v-if="mobileUncovered.length" />
      <VCardText>
        <div
          v-if="!visibleRows.length && !mobileDayAbsences.length"
          class="text-center text-medium-emphasis py-6"
        >
          {{ $t('planning.mobile.noShift') }}
        </div>
        <!-- Indisponibilités du jour (projection RH) -->
        <div
          v-if="mobileDayAbsences.length"
          class="mb-3 d-flex flex-wrap gap-2"
        >
          <VChip
            v-for="abs in mobileDayAbsences"
            :key="abs.id"
            :color="absenceChipColor(abs)"
            size="small"
            label
            :variant="isConfirmedAbsence(abs) ? 'flat' : 'tonal'"
          >
            <VIcon
              icon="tabler-plane-departure"
              size="13"
              start
            />
            {{ abs.employee_name }} · {{ absenceChipLabel(abs) }}
          </VChip>
        </div>
        <div
          v-for="row in visibleRows"
          :key="row.employee_id"
          class="mb-3"
        >
          <div class="d-flex align-center gap-2 mb-1">
            <VAvatar
              color="primary"
              variant="tonal"
              size="28"
            >
              <span class="text-xs">{{ (row.employee?.first_name?.[0] || '') + (row.employee?.last_name?.[0] || '') }}</span>
            </VAvatar>
            <span class="font-weight-medium">{{ row.employee?.first_name }} {{ row.employee?.last_name }}</span>
            <span class="text-caption text-medium-emphasis text-truncate">{{ row.employee?.job_role?.title || '' }}</span>
          </div>
          <div
            v-for="shift in row.shifts"
            :key="shift.id"
            class="d-flex align-center gap-1 mb-1"
          >
            <button
              type="button"
              class="plan-shift__body plan-shift__body--block flex-grow-1"
              :class="{ 'mob-conflict': shiftHasConfirmedAbsence(row.employee_id, mobileDayIdx) }"
              :style="{ '--sc': shiftHex(shift) }"
              :data-test="shiftHasConfirmedAbsence(row.employee_id, mobileDayIdx) ? 'mobile-shift-conflict' : undefined"
              @click="openActivityDay(shift, row)"
            >
              <span
                v-if="shiftHasConfirmedAbsence(row.employee_id, mobileDayIdx)"
                class="text-caption text-error d-flex align-center gap-1"
              ><VIcon
                icon="tabler-alert-triangle"
                size="12"
              />{{ $t('planning.board.onLeave') }}</span>
              <span class="plan-shift__poste">
                {{ shiftPoste(shift) }}
                <span
                  v-if="shiftActivityCount(shift)"
                  class="plan-shift__badge"
                >+{{ shiftActivityCount(shift) }}</span>
              </span>
              <span class="plan-shift__time">{{ formatShiftRange(shift) }} · {{ shift.status === 'published' ? $t('workforce.statuses.shift.published', 'Publié') : $t('workforce.statuses.shift.draft', 'Brouillon') }}</span>
              <span
                v-if="locationNameById(shift.work_location_id)"
                class="plan-shift__time text-truncate"
              ><VIcon
                icon="tabler-map-pin"
                size="12"
              /> {{ locationNameById(shift.work_location_id) }}</span>
            </button>
            <!-- Action sheet tactile (tap) — cible ≥ 40px -->
            <VMenu location="bottom end">
              <template #activator="{ props: mp }">
                <VBtn
                  :aria-label="$t('common.actions')"
                  v-bind="mp"
                  icon
                  variant="tonal"
                  size="small"
                  class="plan-mobile-actions"
                  :data-test="`mobile-shift-menu-${shift.status}`"
                >
                  <VIcon
                    icon="tabler-dots-vertical"
                    size="18"
                  />
                </VBtn>
              </template>
              <VList
                density="comfortable"
                min-width="220"
              >
                <VListItem
                  prepend-icon="tabler-timeline"
                  :title="$t('planning.activities.dayDetail')"
                  @click="openActivityDay(shift, row)"
                />
                <VListItem
                  v-if="shift.status === 'draft'"
                  prepend-icon="tabler-edit"
                  :title="$t('common.edit')"
                  @click="openEditShift(shift)"
                />
                <VListItem
                  v-if="shift.status === 'draft'"
                  prepend-icon="tabler-arrows-move"
                  :title="$t('planning.mobile.moveTo')"
                  data-test="mobile-move-to"
                  @click="openMoveTo(shift)"
                />
                <VListItem
                  prepend-icon="tabler-copy"
                  :title="$t('planning.duplicateShift.menu')"
                  @click="duplicateShiftAction(shift)"
                />
                <VListItem
                  prepend-icon="tabler-clipboard-plus"
                  :title="$t('planning.copy.copyShift')"
                  @click="copyShiftToClipboard(shift)"
                />
                <VListItem
                  v-if="shift.status === 'published' && shiftHasConfirmedAbsence(row.employee_id, mobileDayIdx)"
                  prepend-icon="tabler-user-plus"
                  :title="$t('planning.replacement.action')"
                  class="text-warning"
                  @click="openReplacement(shift)"
                />
                <VListItem
                  v-if="shift.status === 'draft'"
                  prepend-icon="tabler-send"
                  :title="$t('planning.publish')"
                  @click="openPublish([shift.id])"
                />
                <VListItem
                  v-if="shift.status === 'draft'"
                  prepend-icon="tabler-trash"
                  :title="$t('common.delete')"
                  class="text-error"
                  @click="openDeleteShift(shift)"
                />
                <VListItem
                  v-if="shift.status !== 'draft'"
                  prepend-icon="tabler-lock"
                  :title="$t('planning.dnd.publishedLocked')"
                  disabled
                />
              </VList>
            </VMenu>
          </div>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>


<style lang="scss" scoped>
.mob-days { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 4px; }
.mob-day {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  min-block-size: 52px; // touch target
  padding-block: 6px;
  border-radius: 10px;
  color: rgb(var(--v-theme-muted));
  &__name { font-size: var(--lz-type-caption-size); text-transform: uppercase; }
  &__num { font-size: 1rem; font-weight: 600; color: rgb(var(--v-theme-on-surface)); }
  &__dot { inline-size: 6px; block-size: 6px; border-radius: 50%; }
  &--today &__num { color: rgb(var(--v-theme-primary)); }
  // R2.1 : the selected day on the brand tint, its number in primary-on-tint (>= 4.5 : 1 ; the primary was 3.8 in dark)
  &--active { background: rgb(var(--v-theme-brand-tint)); }
  &--active &__num, &--active &__name { color: rgb(var(--v-theme-primary-on-tint)); }
}
.mob-conflict { outline: 2px solid rgb(var(--v-theme-error)); outline-offset: -1px; }
</style>
