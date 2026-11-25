<script setup>
// ADR-893.1 (Lot 3.1) — Planning, the ONE contextual menu of a shift (positioned on click) : detail, edit, duplicate, copy, publish, replacement, delete.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { shiftNeedsReplacement, clipboard, copyDayToClipboard, copyShiftToClipboard, density, duplicateShiftAction, openActivityDay, openWorkDay, openCancelShift, openDeleteShift, openEditShift, openPublish, openReplacement, shiftMenuCtx, shiftMenuOpen, shiftMenuTarget } = usePlanningCtx()
</script>

<template>
  <!--
    M6.E perf — MENU CONTEXTUEL DE SHIFT PARTAGÉ (1 instance) : positionné au clic, piloté par shiftMenuCtx.
    Remplace un VMenu par shift (allège massivement la grille à fort effectif). Actions/data-test inchangés. 
  -->
  <VMenu
    v-model="shiftMenuOpen"
    :target="shiftMenuTarget"
    location="bottom end"
  >
    <VList
      v-if="shiftMenuCtx.shift"
      density="compact"
    >
      <VListItem
        prepend-icon="tabler-timeline"
        :title="$t('planning.activities.dayDetail')"
        data-test="open-day-detail"
        @click="openActivityDay(shiftMenuCtx.shift, shiftMenuCtx.row)"
      />
      <!-- C3 (ADR-907) — the person's day : planned, worked, absences, missing time, replacement -->
      <VListItem
        prepend-icon="tabler-calendar-user"
        :title="$t('workday.open')"
        data-test="open-workday"
        @click="openWorkDay(shiftMenuCtx.shift, shiftMenuCtx.row)"
      />
      <VListItem
        prepend-icon="tabler-edit"
        :title="$t('common.edit')"
        @click="openEditShift(shiftMenuCtx.shift)"
      />
      <VListItem
        prepend-icon="tabler-copy"
        :title="$t('planning.duplicateShift.menu')"
        @click="duplicateShiftAction(shiftMenuCtx.shift)"
      />
      <VListItem
        prepend-icon="tabler-clipboard-plus"
        :title="$t('planning.copy.copyShift')"
        data-test="copy-shift"
        @click="copyShiftToClipboard(shiftMenuCtx.shift)"
      />
      <VListItem
        v-if="shiftMenuCtx.row?.shifts?.[shiftMenuCtx.dayIdx]?.length > 1"
        prepend-icon="tabler-clipboard-list"
        :title="$t('planning.copy.copyDay')"
        @click="copyDayToClipboard(shiftMenuCtx.row, shiftMenuCtx.dayIdx)"
      />
      <VListItem
        v-if="shiftMenuCtx.shift.status === 'draft'"
        prepend-icon="tabler-send"
        :title="$t('planning.publish')"
        @click="openPublish([shiftMenuCtx.shift.id])"
      />
      <VListItem
        v-if="shiftNeedsReplacement(shiftMenuCtx.shift, shiftMenuCtx.row.employee_id, shiftMenuCtx.dayIdx)"
        prepend-icon="tabler-user-plus"
        :title="$t('planning.replacement.action')"
        data-test="find-replacement"
        class="text-warning"
        @click="openReplacement(shiftMenuCtx.shift)"
      />
      <VListItem
        v-if="shiftMenuCtx.shift.status === 'published'"
        prepend-icon="tabler-ban"
        :title="$t('common.cancel')"
        @click="openCancelShift(shiftMenuCtx.shift)"
      />
      <VListItem
        v-if="shiftMenuCtx.shift.status === 'draft'"
        prepend-icon="tabler-trash"
        :title="$t('common.delete')"
        class="text-error"
        @click="openDeleteShift(shiftMenuCtx.shift)"
      />
    </VList>
  </VMenu>
</template>
