<script setup>
// ADR-893 (Lot 3) — the week board : people in rows, the seven days in columns (they always fit from 1280 px), a total
// per person and per day, the coverage of each day, absences drawn in the cell, conflicts (a shift on a confirmed
// absence) shown on the block. Interactions are the page's own (same engine) : click an empty cell to plan, click a block
// to open it, drag a draft, select cells, paste, shift menu.
import { formatMinutes } from '@/utils/workUnits'
import { shiftCrossesClockChange, shiftMins } from '@/modules/company/workforce/planningVisuals'
import { usePlanningCtx } from './planningContext'
import { useWeekBoard } from './useWeekBoard'

const ctx = usePlanningCtx()

const {
  absenceChipLabel, absencesFor, beginShiftDrag, can, clipboard, copyBusy, covCellColor, coverageCollapsed, coverageLines,
  coverageSummary, dayNames, density, departmentNameById, drag, dragValid, formatShiftRange, gridLoading, gridRows, groupBy,
  groupHours, groupedRows, hasCoverage, isCellSelected, isConfirmedAbsence, isDragTargetCell, isGroupCollapsed, locationName,
  onCellClick, onEmptyCell, openActivityDay, openCovEdit, openCreateShift, openShiftMenu, pasteOnCell, replicateCovLine,
  rowIndexByEmp, rowSummary, selectedDraftIds, shiftActivityCount, shiftCrossesMidnight, shiftHex, shiftPoste, toggleGroup,
  toggleShiftSelection, toneOf, visibleRowsOf, weekDates,
} = ctx

const { days, rowInfo, stats } = useWeekBoard(ctx)

// C2.3 — how each person's time is tracked (from the week's compliance report) : the planning is the same for all, the
// row says who punches, who declares hours, who is counted in days
const trackingOf = row => (ctx.boardReport?.value?.employees || []).find(e => e.employee_id === row.employee_id)?.tracking || null

const { t } = useI18n()
const shiftDuration = s => formatMinutes(shiftMins(s)) // ADR-893.1 : real time, break deducted (= server work_minutes)
// C3 (ADR-907) — only a WHOLE-day confirmed absence conflicts with a shift ; a partial one (from–to) shares the day
// with the worked time and is shown as its chip (with its window), never as a red conflict on the shift
const confirmedAbsence = (empId, i) => absencesFor(empId, i).some(a => isConfirmedAbsence(a) && !a.start_time && !a.end_time)

const rowMeta = row => {
  const parts = []
  if (groupBy.value !== 'team' && row.employee?.department_id) parts.push(departmentNameById(row.employee.department_id))
  if (groupBy.value !== 'post' && row.employee?.job_role?.title) parts.push(row.employee.job_role.title)

  return parts.join(' · ')
}

const weekMins = computed(() => days.value.reduce((m, d) => m + d.mins, 0))
</script>

<template>
  <div class="planning-grid-wrap planning-scroll">
    <VTable
      density="compact"
      :loading="gridLoading"
      class="planning-grid wk-grid"
      :class="`planning-grid--${density}`"
    >
      <colgroup>
        <col class="wk-col-person">
        <col
          v-for="d in days"
          :key="`c-${d.date}`"
        >
        <col class="wk-col-total">
      </colgroup>
      <thead>
        <tr class="day-header">
          <th class="text-start">
            {{ t('planning.board.people', { n: stats.people }) }}
          </th>
          <th
            v-for="d in days"
            :key="d.date"
            class="text-center planning-day-head"
            :class="{ 'planning-day-head--today': d.today, 'planning-day-head--weekend': d.weekend }"
            :data-test="`day-head-${d.date}`"
          >
            <div class="planning-day-head__name text-capitalize">
              {{ dayNames[d.idx] }}
            </div>
            <div class="planning-day-head__date">
              {{ d.dayNum }}
            </div>
            <div
              class="planning-day-head__total"
              :title="t('planning.grid.dayTotalHint')"
            >
              {{ d.mins ? formatMinutes(d.mins) : '—' }} · {{ t('planning.board.peopleShort', { n: d.people }) }}
            </div>
            <div
              v-if="d.coverage"
              class="wk-cov"
              :title="t('planning.board.coverageHint', { a: d.coverage.assigned, n: d.coverage.need }) + (d.coverage.published !== d.coverage.assigned ? ` · ${t('planning.board.coveragePublished', { p: d.coverage.published })}` : '') + (d.coverage.observed !== null && d.coverage.observed !== undefined ? ` · ${t('planning.board.coverageObserved', { o: d.coverage.observed })}` : '')"
              :data-test="`day-cov-${d.date}`"
            >
              <VProgressLinear
                :model-value="d.coverage.pct"
                :color="d.coverage.tone"
                height="4"
                rounded
              />
              <span :class="`text-${d.coverage.tone}`">{{ d.coverage.assigned }}/{{ d.coverage.need }}</span>
            </div>
            <!-- C2.2.1 — coverage already PUBLISHED (what the employees were told), when drafts change the forecast above -->
            <div
              v-if="d.coverage && d.coverage.published !== d.coverage.assigned"
              class="wk-cov-observed text-medium-emphasis"
              :data-test="`day-cov-published-${d.date}`"
            >
              {{ t('planning.board.coveragePublishedShort', { p: d.coverage.published, n: d.coverage.need }) }}
            </div>
            <!-- P1-7 — REAL coverage (today and past days), distinct from the planned one above : people really there -->
            <div
              v-if="d.coverage && d.coverage.observed !== null && d.coverage.observed !== undefined"
              class="wk-cov-observed"
              :class="d.coverage.observed < d.coverage.assigned ? 'text-error' : 'text-medium-emphasis'"
              :data-test="`day-cov-observed-${d.date}`"
            >
              {{ t('planning.board.coverageObservedShort', { o: d.coverage.observed }) }}
            </div>
          </th>
          <th class="text-end wk-total-head">
            {{ t('planning.board.total') }}
          </th>
        </tr>
        <!-- Couverture qualifiée : bascule + une ligne par catégorie (affecté / requis, édition sur place) -->
        <tr
          v-if="hasCoverage"
          class="coverage-row coverage-toggle"
        >
          <th
            :colspan="9"
            class="text-start"
          >
            <div class="d-flex align-center gap-2">
              <VBtn
                icon
                variant="text"
                size="x-small"
                data-test="cov-collapse"
                :aria-label="t('planning.coverage.toggle', 'Replier/déplier la couverture')"
                :aria-expanded="!coverageCollapsed"
                @click="coverageCollapsed = !coverageCollapsed"
              >
                <VIcon
                  :icon="coverageCollapsed ? 'tabler-chevron-right' : 'tabler-chevron-down'"
                  size="16"
                />
              </VBtn>
              <span class="text-caption font-weight-medium">{{ t('planning.coverage.title') }}</span>
              <AppStatusChip
                v-if="coverageSummary.under"
                tone="error"
                :label="t('planning.coverage.summaryUnder', { n: coverageSummary.under })"
              />
              <AppStatusChip
                v-if="coverageSummary.over"
                tone="warning"
                :label="t('planning.coverage.summaryOver', { n: coverageSummary.over })"
              />
              <AppStatusChip
                v-if="!coverageSummary.under && !coverageSummary.over"
                tone="success"
                :label="t('planning.coverage.summaryOk')"
              />
            </div>
          </th>
        </tr>
        <tr
          v-for="line in coverageLines"
          v-show="!coverageCollapsed"
          :key="`cov-${line.key}`"
          class="coverage-row"
        >
          <th class="text-start">
            <div class="d-flex align-center gap-2 min-w-0">
              <span
                v-if="line.color"
                class="plan-legend-dot"
                :style="{ background: line.color }"
              />
              <span
                class="text-caption font-weight-medium text-truncate"
                :title="line.label"
              >{{ line.label }}</span>
              <span
                v-if="line.window"
                class="text-caption text-disabled"
              >{{ line.window }}</span>
              <VBtn
                v-can="'workforce.coverage_manage'"
                icon
                variant="text"
                size="x-small"
                :title="t('planning.coverage.replicateWeekdays')"
                :aria-label="t('planning.coverage.replicateWeekdays')"
                @click="replicateCovLine(line)"
              >
                <VIcon
                  icon="tabler-repeat"
                  size="13"
                />
              </VBtn>
            </div>
          </th>
          <th
            v-for="date in weekDates"
            :key="`cov-${line.key}-${date}`"
            class="text-center"
          >
            <VChip
              v-if="line.byDate[date]"
              :color="covCellColor(line.byDate[date])"
              size="x-small"
              variant="tonal"
              class="cursor-pointer"
              :title="t('planning.coverage.editHint')"
              @click="openCovEdit(line.byDate[date], line, date)"
            >
              {{ line.byDate[date].assigned }}/{{ line.byDate[date].headcount }}
            </VChip>
            <VBtn
              v-else-if="can('workforce.coverage_manage')"
              icon
              variant="text"
              size="x-small"
              class="cov-add-btn"
              :title="t('planning.coverage.addHere')"
              :aria-label="t('planning.coverage.addHere')"
              @click="openCovEdit(null, line, date)"
            >
              <VIcon
                icon="tabler-plus"
                size="13"
              />
            </VBtn>
            <span
              v-else
              class="text-disabled text-caption"
            >—</span>
          </th>
          <th />
        </tr>
      </thead>

      <tbody>
        <tr v-if="gridLoading && gridRows.length === 0">
          <td
            :colspan="9"
            class="text-center pa-8"
          >
            <VProgressCircular
              indeterminate
              color="primary"
            />
          </td>
        </tr>
        <tr v-else-if="gridRows.length === 0 && !gridLoading">
          <td :colspan="9">
            <AppEmptyState
              icon="tabler-calendar-event"
              :title="t('planning.emptyGrid.title')"
              :text="t('planning.emptyGrid.description')"
              :action="can('workforce.planning_manage') ? t('planning.newShift') : ''"
              @action="openCreateShift"
            />
          </td>
        </tr>
        <template
          v-for="group in groupedRows"
          :key="group.key"
        >
          <!-- En-tête de groupe (équipe / site / poste) repliable -->
          <tr
            v-if="group.label"
            class="plan-group-row"
            data-test="group-header"
            :aria-expanded="!isGroupCollapsed(group.key)"
            @click="toggleGroup(group.key)"
          >
            <th
              class="plan-group-cell"
              :colspan="9"
            >
              <div class="d-flex align-center gap-2">
                <VIcon
                  :icon="isGroupCollapsed(group.key) ? 'tabler-chevron-right' : 'tabler-chevron-down'"
                  size="16"
                />
                <span class="font-weight-medium text-truncate">{{ group.label }}</span>
                <span class="text-caption text-medium-emphasis">{{ t('planning.board.groupSummary', { n: group.count, h: groupHours(group.rows) }) }}</span>
              </div>
            </th>
          </tr>
          <tr
            v-for="row in visibleRowsOf(group)"
            :key="row.employee_id"
            class="plan-emp-row"
            :class="{ 'wk-row--inactive': rowInfo(row).noContract }"
          >
            <!-- Personne -->
            <td class="plan-emp-cell">
              <div class="d-flex align-center gap-3">
                <VAvatar
                  size="32"
                  :color="toneOf(row.employee?.department_id)"
                  variant="tonal"
                >
                  <span class="text-xs font-weight-bold">
                    {{ (row.employee?.first_name?.[0] || '') + (row.employee?.last_name?.[0] || '') }}
                  </span>
                </VAvatar>
                <div class="d-flex flex-column min-w-0">
                  <span class="font-weight-medium text-truncate plan-emp-name">
                    {{ row.employee?.first_name }} {{ row.employee?.last_name }}
                  </span>
                  <span
                    v-if="rowInfo(row).noContract"
                    class="text-caption text-warning"
                    data-test="plan-no-contract"
                    :title="t('planning.grid.noContractHint')"
                  >{{ t('planning.grid.noContract') }}</span>
                  <span
                    v-else-if="rowMeta(row)"
                    class="text-caption text-medium-emphasis text-truncate"
                  >{{ rowMeta(row) }}</span>
                  <span
                    v-if="trackingOf(row) && trackingOf(row) !== 'clock'"
                    class="text-caption text-info"
                    :data-test="`plan-tracking-${row.employee_id}`"
                  >{{ t(`tracking.mode.${trackingOf(row)}`) }}</span>
                </div>
              </div>
            </td>

            <!-- Jours -->
            <td
              v-for="d in days"
              :key="d.date"
              class="planning-cell"
              :class="{
                'wk-cell--today': d.today,
                'planning-cell--weekend': d.weekend,
                'plan-cell--drop-ok': isDragTargetCell(row.employee_id, d.idx) && dragValid,
                'plan-cell--drop-no': isDragTargetCell(row.employee_id, d.idx) && !dragValid,
                'plan-cell--selected': isCellSelected(row.employee_id, d.date),
              }"
              data-droppable="1"
              :data-emp="row.employee_id"
              :data-date="d.date"
              :data-dayidx="d.idx"
              :data-test="isCellSelected(row.employee_id, d.date) ? 'cell-selected' : 'cell'"
              @click="onCellClick(row.employee_id, d.date, d.idx, rowIndexByEmp.get(row.employee_id), $event)"
            >
              <!-- Absence : bandeau dans la cellule (type seul, jamais le motif) ; en attente = pointillés -->
              <div
                v-for="abs in absencesFor(row.employee_id, d.idx)"
                :key="abs.id"
                class="wk-absence"
                :class="{ 'wk-absence--pending': !isConfirmedAbsence(abs) }"
                :title="absenceChipLabel(abs) + (isConfirmedAbsence(abs) ? '' : ` · ${t('planning.board.pending')}`)"
                data-test="cell-absence"
              >
                <VIcon
                  icon="tabler-beach"
                  size="12"
                />
                <span class="text-truncate">{{ absenceChipLabel(abs) }}</span>
              </div>
              <template v-if="row.shifts[d.idx]?.length">
                <div
                  v-for="shift in row.shifts[d.idx]"
                  :key="shift.id"
                  class="plan-shift"
                  :class="[`plan-shift--${shift.status}`, {
                    'plan-shift--dragging': drag?.shift?.id === shift.id,
                    'plan-shift--draggable': shift.status === 'draft',
                    'wk-shift--conflict': confirmedAbsence(row.employee_id, d.idx),
                  }]"
                >
                  <VCheckbox
                    v-if="shift.status === 'draft'"
                    :model-value="selectedDraftIds.includes(shift.id)"
                    density="compact"
                    hide-details
                    class="plan-shift__check"
                    :aria-label="t('planning.selectDraft', 'Sélectionner le brouillon')"
                    @update:model-value="toggleShiftSelection(shift.id)"
                    @click.stop
                  />
                  <button
                    type="button"
                    class="plan-shift__body plan-shift__body--block"
                    :style="{ '--sc': shiftHex(shift) }"
                    :title="[shift.status === 'draft' ? t('planning.dnd.dragShiftHint') : t('planning.dnd.publishedLocked'), shiftPoste(shift), formatShiftRange(shift), confirmedAbsence(row.employee_id, d.idx) ? t('planning.board.onLeave') : ''].filter(Boolean).join(' · ')"
                    :data-test="shift.status === 'draft' ? 'draggable-shift' : 'locked-shift'"
                    @mousedown="shift.status === 'draft' ? beginShiftDrag(shift, row, $event) : null"
                    @click.stop="openActivityDay(shift, row)"
                  >
                    <span class="plan-shift__time">
                      <VIcon
                        v-if="confirmedAbsence(row.employee_id, d.idx)"
                        icon="tabler-alert-triangle"
                        size="11"
                        class="text-error"
                      />
                      {{ formatShiftRange(shift) }}
                      <VIcon
                        v-if="shiftCrossesMidnight(shift)"
                        icon="tabler-moon"
                        size="10"
                        class="plan-shift__night"
                        :title="t('planning.night')"
                      />
                      <VIcon
                        v-if="shiftCrossesClockChange(shift)"
                        icon="tabler-clock-exclamation"
                        size="10"
                        :title="t('planning.board.clockChange', { real: shiftDuration(shift) })"
                        data-test="shift-clock-change"
                      />
                    </span>
                    <span class="plan-shift__poste">
                      <span class="text-truncate">{{ shiftDuration(shift) }}<template v-if="shift.work_location_id"> · {{ locationName(shift.work_location_id) }}</template></span>
                      <span
                        v-if="shiftActivityCount(shift)"
                        class="plan-shift__badge"
                        :title="t('planning.activities.count', { n: shiftActivityCount(shift) })"
                      >+{{ shiftActivityCount(shift) }}</span>
                    </span>
                    <span
                      v-if="density !== 'compact' && shiftPoste(shift) !== shiftDuration(shift)"
                      class="wk-shift__post text-truncate"
                    >{{ shiftPoste(shift) }}</span>
                  </button>
                  <VBtn
                    icon
                    variant="text"
                    size="x-small"
                    class="plan-shift__menu"
                    data-test="shift-menu"
                    :aria-label="t('planning.shiftActions', 'Actions du créneau')"
                    @click.stop="openShiftMenu(shift, row, d.idx, $event)"
                  >
                    <VIcon
                      icon="tabler-dots-vertical"
                      size="14"
                    />
                  </VBtn>
                </div>
              </template>
              <template v-else-if="!rowInfo(row).noContract">
                <VBtn
                  v-if="clipboard"
                  v-can="'workforce.planning_manage'"
                  icon
                  variant="tonal"
                  size="x-small"
                  color="primary"
                  class="planning-add-btn"
                  :loading="copyBusy"
                  :title="t('planning.copy.pasteHere')"
                  :aria-label="t('planning.copy.pasteHere')"
                  data-test="paste-cell"
                  @click.stop="pasteOnCell(row.employee_id, d.date)"
                >
                  <VIcon
                    icon="tabler-clipboard-check"
                    size="16"
                  />
                </VBtn>
                <VBtn
                  v-else
                  v-can="'workforce.planning_manage'"
                  icon
                  variant="text"
                  size="x-small"
                  color="secondary"
                  class="planning-add-btn"
                  :aria-label="t('planning.addShiftHere', 'Ajouter un créneau')"
                  @click.stop="onEmptyCell(row.employee_id, d.date)"
                >
                  <VIcon
                    icon="tabler-plus"
                    size="16"
                  />
                </VBtn>
              </template>
            </td>

            <!-- Total de la personne : heures planifiées / contrat -->
            <td
              class="wk-total"
              :data-test="`row-total-${row.employee_id}`"
              :data-a11y-label="rowInfo(row).noContract ? undefined : t('planning.grid.loadHint', { planned: formatMinutes(rowInfo(row).load.mins), target: formatMinutes(rowInfo(row).load.target) })"
            >
              <template v-if="!rowInfo(row).noContract">
                <div
                  class="wk-total__value"
                  :class="{ 'text-warning': rowInfo(row).load.over }"
                >
                  {{ formatMinutes(rowInfo(row).load.mins) }}
                </div>
                <div
                  class="text-caption text-medium-emphasis text-no-wrap"
                  :title="t('planning.grid.loadHint', { planned: formatMinutes(rowInfo(row).load.mins), target: formatMinutes(rowInfo(row).load.target) })"
                >
                  <template v-if="rowSummary(row).days">
                    {{ t('planning.board.days', { n: rowSummary(row).days }) }}
                  </template><template v-if="rowSummary(row).days && rowInfo(row).load.target">
                    ·
                  </template><template v-if="rowInfo(row).load.target">
                    / {{ formatMinutes(rowInfo(row).load.target) }}
                  </template>
                </div>
                <VProgressLinear
                  v-if="rowInfo(row).load.target"
                  :model-value="rowInfo(row).load.pct"
                  :color="rowInfo(row).load.over ? 'warning' : 'success'"
                  height="3"
                  rounded
                  class="mt-1"
                />
              </template>
              <span
                v-else
                class="text-disabled"
              >—</span>
            </td>
          </tr>
        </template>
      </tbody>

      <!-- Totaux par jour -->
      <tfoot v-if="gridRows.length">
        <tr class="wk-foot">
          <th class="text-start">
            {{ t('planning.board.dayTotals') }}
          </th>
          <th
            v-for="d in days"
            :key="`f-${d.date}`"
            class="text-center"
          >
            {{ d.mins ? formatMinutes(d.mins) : '—' }}
          </th>
          <th class="text-end wk-total-head">
            {{ formatMinutes(weekMins) }}
          </th>
        </tr>
      </tfoot>
    </VTable>
  </div>
</template>


<style lang="scss" scoped>
// ADR-893 — the seven days always fit : fixed layout, the person and total columns sized, days share the rest
.planning-grid-wrap { max-block-size: calc(100vh - 150px); } // the page scrolls to the board, the board keeps its sticky head
.v-table.wk-grid { // same weight as the shared `.v-table.planning-grid` rules it refines
  :deep(table) { table-layout: fixed; inline-size: 100%; min-inline-size: 936px; } // fits the 938 px page column at 1280
  .wk-col-person { inline-size: 220px; }
  .wk-col-total { inline-size: 112px; }
  .planning-cell, .planning-day-head { min-inline-size: 0; }
  // lighter grid : row separators only, the day columns read through spacing
  .planning-cell { border-inline-end: 0; }
  .plan-emp-row td { border-block-end: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.6)); }
}
.wk-cell--today { background-color: rgba(var(--v-theme-primary), 0.04); }
.wk-cov-observed {
  padding-inline: 10px;
  font-size: var(--lz-type-caption-size);
  font-weight: 600;
  text-transform: none;
  white-space: nowrap;
  letter-spacing: normal;
  font-variant-numeric: tabular-nums;
}

.wk-cov {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-block-start: 4px;
  padding-inline: 10px;
  font-size: var(--lz-type-caption-size);
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  .v-progress-linear { flex: 1 1 auto; }
}
.wk-total-head, .wk-total { padding-inline: 12px !important; text-align: end; } // VTable cell padding is a component rule
.wk-total { vertical-align: middle; font-variant-numeric: tabular-nums; }
.wk-total__value { font-weight: 600; }
.wk-row--inactive .plan-emp-name { color: rgb(var(--v-theme-muted)); }
.wk-row--inactive .planning-cell { cursor: default; background: rgba(var(--v-theme-on-surface), 0.02); }
.wk-absence {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-block-end: 3px;
  padding: 3px 7px;
  border-radius: 6px;
  background: rgba(var(--v-theme-info), 0.12);
  color: rgb(var(--v-theme-info));
  font-size: var(--lz-type-caption-size);
  font-weight: 600;
  &--pending { background: transparent; border: 1px dashed rgba(var(--v-theme-warning), 0.8); color: rgb(var(--v-theme-warning)); }
}
.wk-shift--conflict :deep(.plan-shift__body) { outline: 2px solid rgb(var(--v-theme-error)); outline-offset: -1px; }
.wk-shift__post { font-size: var(--lz-type-caption-size); font-weight: 500; } /* R2.1 : solid ink on the tinted shift block (no text opacity ; hierarchy by size/weight) */
.wk-foot th {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
  background: rgb(var(--v-theme-surface));
  box-shadow: inset 0 1px 0 rgba(var(--v-border-color), var(--v-border-opacity));
  font-size: 0.75rem;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
</style>
