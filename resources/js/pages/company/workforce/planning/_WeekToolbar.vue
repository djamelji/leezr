<script setup>
// ADR-893 (Lot 3) — week toolbar : the period (previous / next / today), how rows are grouped (team, site, post, none),
// undo / redo, secondary actions ; then the figures of the week as ONE AppStatStrip that filters the rows (all, scheduled,
// without shift, absent, alerts) ; then search and filters ; then the drafts waiting for publication.
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import { formatMinutes } from '@/utils/workUnits'
import { usePlanningCtx } from './planningContext'
import { useWeekBoard } from './useWeekBoard'

const ctx = usePlanningCtx()

const {
  activityTypeItems, allDraftShiftIds, armedTemplateId, armedTemplateItems, calStatusOptions, canEditShifts, canManageCoverage,
  canRedo, canUndo, clearClipboard, coverageSummary, clearGridFilters, clipboard, copyPreviousWeek, density, departmentItems, doRedo, doUndo,
  goToToday, gridActivity, gridDepartment, gridFilterCount, gridFiltersOpen, gridFiltersVisible, gridLocation, gridStatus,
  groupBy, hasGridFilters, lastUndoLabel, locationItems, nextWeek, openCopyWeek, openCoverageManager, prevWeek, publishSelected,
  publishWeek, rowSearch, rowsMode, selectedDraftIds, toggleSelectAll, undoBusy, weekLabel, boardOpen, boardSummary,
} = ctx

const { stats } = useWeekBoard(ctx)
const { t } = useI18n()

const GROUPS = [
  { value: 'team', icon: 'tabler-users-group', test: 'group-team' },
  { value: 'site', icon: 'tabler-map-pin', test: 'group-site' },
  { value: 'post', icon: 'tabler-briefcase', test: 'group-post' },
  { value: 'none', icon: 'tabler-list', test: 'group-none' },
]

const groupLabel = computed(() => t(`planning.board.group.${groupBy.value}`))

const figures = computed(() => {
  const s = stats.value

  return [
    { key: 'all', icon: 'tabler-users', tone: 'primary', toneValue: false, label: t('planning.board.fig.people'), value: s.people, sub: s.noContract ? t('planning.board.fig.noContract', { n: s.noContract }) : '' },
    { key: 'scheduled', icon: 'tabler-calendar-check', tone: 'success', toneValue: false, label: t('planning.board.fig.scheduled'), value: s.scheduled, sub: formatMinutes(s.mins) },
    { key: 'unscheduled', icon: 'tabler-calendar-plus', tone: s.unscheduled ? 'warning' : 'muted', toneValue: false, label: t('planning.board.fig.unscheduled'), value: s.unscheduled },
    { key: 'absent', icon: 'tabler-beach', tone: 'info', toneValue: false, label: t('planning.board.fig.absent'), value: s.absent },
    { key: 'alerts', icon: 'tabler-alert-triangle', tone: (s.conflicts || s.over) ? 'error' : 'muted', label: t('planning.board.fig.alerts'), value: s.conflicts + s.over, sub: coverageSummary.value?.under ? t('planning.board.fig.gaps', { n: coverageSummary.value.under }) : '' },
  ].map(f => ({ ...f, active: rowsMode.value === f.key, dataTest: `plan-fig-${f.key}` }))
})

const onFigure = key => { rowsMode.value = (rowsMode.value === key && key !== 'all') ? 'all' : key }
</script>

<template>
  <VCardText class="pb-3">
    <!-- Ligne 1 : période · regroupement · annuler / rétablir · plus -->
    <div class="plan-toolbar d-flex align-center flex-wrap gap-2">
      <div class="d-flex align-center">
        <VBtn
          icon
          variant="text"
          size="small"
          :aria-label="t('common.previous', 'Précédent')"
          data-test="week-prev"
          @click="prevWeek"
        >
          <VIcon icon="tabler-chevron-left" />
        </VBtn>
        <h5
          class="plan-week-label text-h6 text-capitalize mb-0 mx-1"
          data-test="plan-week-summary"
        >
          {{ weekLabel }}
        </h5>
        <VBtn
          icon
          variant="text"
          size="small"
          :aria-label="t('common.next', 'Suivant')"
          data-test="week-next"
          @click="nextWeek"
        >
          <VIcon icon="tabler-chevron-right" />
        </VBtn>
        <VBtn
          variant="tonal"
          size="small"
          class="ms-2"
          @click="goToToday"
        >
          {{ t('planning.today') }}
        </VBtn>
      </div>

      <VSpacer />

      <VBtn
        variant="text"
        size="small"
        class="text-none"
        prepend-icon="tabler-stack-2"
        append-icon="tabler-chevron-down"
        data-test="plan-group-by"
      >
        {{ t('planning.board.groupBy', { g: groupLabel }) }}
        <VMenu
          activator="parent"
          location="bottom end"
        >
          <VList density="compact">
            <VListItem
              v-for="g in GROUPS"
              :key="g.value"
              :prepend-icon="g.icon"
              :active="groupBy === g.value"
              :title="t(`planning.board.group.${g.value}`)"
              :data-test="g.test"
              @click="groupBy = g.value"
            />
          </VList>
        </VMenu>
      </VBtn>

      <VBtn
        v-can="'workforce.planning_manage'"
        icon
        variant="text"
        size="small"
        :disabled="!canUndo || undoBusy"
        :title="canUndo ? t('planning.undo.undoLabel', { op: lastUndoLabel }) : t('planning.undo.nothing')"
        :aria-label="t('planning.undo.nothing')"
        data-test="undo-btn"
        @click="doUndo"
      >
        <VIcon icon="tabler-arrow-back-up" />
      </VBtn>
      <VBtn
        v-can="'workforce.planning_manage'"
        icon
        variant="text"
        size="small"
        :disabled="!canRedo || undoBusy"
        :title="t('planning.undo.redoLabel')"
        :aria-label="t('planning.undo.redoLabel')"
        data-test="redo-btn"
        @click="doRedo"
      >
        <VIcon icon="tabler-arrow-forward-up" />
      </VBtn>

      <VBtn
        icon
        variant="tonal"
        size="small"
        color="secondary"
        :aria-label="t('timeSpace.more')"
        data-test="grid-more"
      >
        <VIcon icon="tabler-dots-vertical" />
        <VMenu
          activator="parent"
          location="bottom end"
        >
          <VList
            min-width="280"
            density="compact"
          >
            <VListSubheader>{{ t('planning.grid.display') }}</VListSubheader>
            <VListItem
              :prepend-icon="density === 'compact' ? 'tabler-baseline-density-medium' : 'tabler-baseline-density-small'"
              :title="density === 'compact' ? t('planning.grid.comfortable') : t('planning.grid.compact')"
              data-test="density-toggle"
              @click="density = density === 'compact' ? 'comfortable' : 'compact'"
            />
            <template v-if="canEditShifts || canManageCoverage">
              <VDivider class="my-1" />
              <VListSubheader>{{ t('planning.grid.actions') }}</VListSubheader>
              <VListItem
                v-if="canEditShifts"
                prepend-icon="tabler-copy"
                :title="t('planning.copyWeek.button')"
                data-test="copy-prev-week"
                @click="copyPreviousWeek"
              />
              <VListItem
                v-if="canEditShifts"
                prepend-icon="tabler-calendar-share"
                :title="t('planning.copy.copyWeek')"
                data-test="copy-week"
                @click="openCopyWeek"
              />
              <VListItem
                v-if="canManageCoverage"
                prepend-icon="tabler-target-arrow"
                :title="t('planning.coverage.manage')"
                data-test="coverage-manage"
                @click="openCoverageManager"
              />
            </template>
          </VList>
        </VMenu>
      </VBtn>
    </div>

    <!-- Ligne 2 : les chiffres de la semaine, qui filtrent les lignes -->
    <AppStatStrip
      class="mt-3"
      selectable
      :items="figures"
      :aria-label="t('planning.board.figuresLabel')"
      data-test="plan-figures"
      @select="onFigure"
    />

    <!-- Ligne 3 : recherche et filtres -->
    <div class="d-flex flex-wrap align-center gap-2 mt-3">
      <AppTextField
        v-model="rowSearch"
        :placeholder="t('planning.grid.searchEmployee')"
        density="compact"
        hide-details
        prepend-inner-icon="tabler-search"
        clearable
        class="plan-toolbar__search"
        data-test="grid-search"
      />
      <VBtnToggle
        :model-value="rowsMode === 'scheduled' ? 'scheduled' : 'all'"
        mandatory
        density="compact"
        variant="outlined"
        divided
        data-test="plan-only-scheduled"
        @update:model-value="v => (rowsMode = v)"
      >
        <VBtn value="all">
          {{ t('planning.grid.everyone') }}
        </VBtn>
        <VBtn value="scheduled">
          {{ t('planning.grid.scheduledOnly') }}
        </VBtn>
      </VBtnToggle>
      <VBtn
        variant="tonal"
        :color="gridFilterCount ? 'primary' : 'secondary'"
        prepend-icon="tabler-filter"
        data-test="plan-filters-toggle"
        :aria-expanded="gridFiltersVisible"
        @click="gridFiltersOpen = !gridFiltersVisible"
      >
        {{ t('timeSpace.filters') }}
        <VChip
          v-if="gridFilterCount"
          size="x-small"
          color="primary"
          class="ms-2"
        >
          {{ gridFilterCount }}
        </VChip>
      </VBtn>
    </div>

    <div
      v-if="gridFiltersVisible"
      class="d-flex flex-wrap align-center gap-3 mt-3"
      data-test="plan-filters"
    >
      <AppSelect
        v-model="gridDepartment"
        :items="departmentItems"
        :label="t('planning.filters.department')"
        density="compact"
        clearable
        hide-details
        class="plan-filter"
      />
      <AppSelect
        v-model="gridLocation"
        :items="locationItems"
        :label="t('planning.filters.location')"
        density="compact"
        clearable
        hide-details
        class="plan-filter"
      />
      <AppSelect
        v-model="gridActivity"
        :items="activityTypeItems"
        :label="t('planning.filters.activity')"
        density="compact"
        clearable
        hide-details
        class="plan-filter"
      />
      <AppSelect
        v-model="gridStatus"
        :items="calStatusOptions"
        :label="t('planning.filters.status')"
        density="compact"
        clearable
        hide-details
        class="plan-filter"
      />
      <VBtn
        v-if="hasGridFilters"
        variant="text"
        size="small"
        prepend-icon="tabler-filter-off"
        @click="clearGridFilters"
      >
        {{ t('planning.filters.clear') }}
      </VBtn>
      <VSpacer />
      <AppSelect
        v-model="armedTemplateId"
        :items="armedTemplateItems"
        :label="t('planning.quickAssign.arm')"
        :hint="t('planning.quickAssign.hint')"
        persistent-hint
        density="compact"
        clearable
        prepend-inner-icon="tabler-click"
        class="plan-filter plan-filter--wide"
      />
    </div>

    <!-- Brouillons et presse-papiers : seulement quand il y a quelque chose à faire -->
    <VAlert
      v-if="clipboard || allDraftShiftIds.length > 0"
      type="warning"
      variant="tonal"
      density="compact"
      class="mt-3"
      icon="tabler-pencil"
      data-test="plan-publish-bar"
    >
      <div class="d-flex flex-wrap align-center gap-2">
        <VChip
          v-if="clipboard"
          color="primary"
          size="small"
          closable
          data-test="clipboard-chip"
          @click:close="clearClipboard"
        >
          <VIcon
            icon="tabler-clipboard"
            size="14"
            start
          />
          {{ t('planning.copy.clipboard', { n: clipboard.shiftIds.length }) }}
        </VChip>
        <template v-if="allDraftShiftIds.length > 0">
          <span class="text-body-2">{{ t('planning.drafts.pending', { n: allDraftShiftIds.length }) }}</span>
          <VSpacer />
          <VBtn
            v-can="'workforce.planning_manage'"
            variant="text"
            size="small"
            :prepend-icon="selectedDraftIds.length === allDraftShiftIds.length ? 'tabler-square-check' : 'tabler-square'"
            @click="toggleSelectAll"
          >
            {{ t('planning.selectAll') }}
          </VBtn>
          <VBtn
            v-if="selectedDraftIds.length > 0"
            v-can="['workforce.planning_publish', 'workforce.planning_publish_team']"
            color="success"
            variant="tonal"
            size="small"
            prepend-icon="tabler-send"
            data-test="publish-selection"
            @click="publishSelected"
          >
            {{ t('planning.publishSelection', { n: selectedDraftIds.length }) }}
          </VBtn>
          <VBtn
            v-can="['workforce.planning_publish', 'workforce.planning_publish_team']"
            variant="flat"
            color="success"
            size="small"
            prepend-icon="tabler-send"
            data-test="publish-week"
            @click="publishWeek"
          >
            {{ t('planning.publishWeek') }}
          </VBtn>
        </template>
      </div>
    </VAlert>

    <!-- C2.2 (ADR-907) — conformité prévisionnelle de la semaine : jamais « conforme » sans règle validée -->
    <VAlert
      v-if="boardSummary.status !== 'empty'"
      :type="boardSummary.blocking ? 'error' : boardSummary.approval || boardSummary.warning ? 'warning' : 'info'"
      variant="tonal"
      density="compact"
      class="mt-3"
      :icon="boardSummary.blocking ? 'tabler-shield-x' : 'tabler-shield-check'"
      data-test="plan-compliance-bar"
    >
      <div class="d-flex flex-wrap align-center gap-2">
        <span class="text-body-2">
          <template v-if="boardSummary.blocking || boardSummary.approval || boardSummary.warning">
            {{ t('planning.compliance.bar', { n: boardSummary.blocking + boardSummary.approval + boardSummary.warning, people: boardSummary.concerned }) }}
          </template>
          <template v-else-if="boardSummary.status === 'compliant'">{{ t('planning.compliance.compliant') }}</template>
          <template v-else>{{ t('planning.compliance.unverified') }}</template>
        </span>
        <VSpacer />
        <VBtn
          variant="text"
          size="small"
          data-test="plan-compliance-open"
          @click="boardOpen = true"
        >
          {{ t('planning.compliance.details') }}
        </VBtn>
      </div>
    </VAlert>
  </VCardText>
</template>


<style lang="scss" scoped>
.plan-filter { min-inline-size: 160px; max-inline-size: 220px; }
.plan-filter--wide { min-inline-size: 220px; max-inline-size: 280px; }
</style>
