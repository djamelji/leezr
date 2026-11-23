<script setup>
// ADR-893.1 (Lot 3.1) — Planning, « Jour » : team timeline (default) or the hour agenda, filters, conflicts, detail and move confirmation.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { DayTimeline, EmployeePicker, PlanningCalendar, anchorIso, availColor, calConflicts, calDepartment, calDepartmentOptions, calDetailOpen, calEmployee, calFilters, calRef, calSelected, calStatus, calStatusOptions, canEditShifts, cancelMove, confirmMove, confirmReassign, conflict, dayStyle, density, editFromCalendar, fmtDateTime, fmtTime, formatMinutes, moveDialog, moveLoading, onCalendarRange, onSelectEvent, onShiftMove, openReassign, pendingMove, reassignCandidates, reassignLoading, reassignOpen, reassignTarget, weekStartDay } = usePlanningCtx()
</script>

<template>
  <!-- ADR-893 — Jour : la frise de l'équipe (personnes × heures) par défaut ; l'agenda reste à un clic -->
  <div class="d-flex justify-end mb-3">
    <VBtnToggle
      v-model="dayStyle"
      mandatory
      density="compact"
      variant="outlined"
      divided
      data-test="day-style"
    >
      <VBtn value="timeline">
        {{ $t('planning.day.timeline') }}
      </VBtn>
      <VBtn value="agenda">
        {{ $t('planning.day.agenda') }}
      </VBtn>
    </VBtnToggle>
  </div>
  <VCard v-if="dayStyle === 'timeline'">
    <DayTimeline />
  </VCard>
  <VCard v-else>
    <VCardText>
      <VRow>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <AppSelect
            v-model="calDepartment"
            :items="calDepartmentOptions"
            :placeholder="$t('employees.filters.department')"
            clearable
            density="compact"
          />
        </VCol>
        <VCol
          cols="12"
          sm="6"
          md="4"
        >
          <EmployeePicker
            v-model="calEmployee"
            :label="$t('leaves.columns.employee')"
            clearable
            density="compact"
          />
        </VCol>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <AppSelect
            v-model="calStatus"
            :items="calStatusOptions"
            :placeholder="$t('planning.fields.status')"
            clearable
            density="compact"
          />
        </VCol>
      </VRow>
      <!-- Légende -->
      <div class="d-flex gap-4 flex-wrap mt-1 text-caption align-center">
        <span class="d-flex align-center gap-1"><span class="plan-legend-dot plan-legend-dot--published" />{{ $t('workforce.statuses.shift.published', 'Publié') }}</span>
        <span class="d-flex align-center gap-1"><span class="plan-legend-dot plan-legend-dot--draft" />{{ $t('workforce.statuses.shift.draft', 'Brouillon') }}</span>
        <span class="d-flex align-center gap-1"><span class="plan-legend-dot plan-legend-dot--absence" />🌴 {{ $t('planning.calendar.absence') }}</span>
        <span class="d-flex align-center gap-1"><span class="plan-legend-dot plan-legend-dot--conflict" />{{ $t('planning.calendar.conflict') }}</span>
      </div>
    </VCardText>

    <VAlert
      v-if="calConflicts.length"
      type="warning"
      variant="tonal"
      density="compact"
      class="mx-4 mb-2"
    >
      {{ $t('planning.calendar.conflictsBanner', { count: calConflicts.length }) }}
    </VAlert>

    <VDivider />
    <VCardText>
      <!-- M6.D — mode Jour : timeline horaire (timeGridDay) ancrée sur la date partagée. -->
      <PlanningCalendar
        ref="calRef"
        :filters="calFilters"
        :first-day="weekStartDay"
        :editable="canEditShifts"
        view="timeGridDay"
        :anchor-date="anchorIso"
        @select="onSelectEvent"
        @range="onCalendarRange"
        @conflicts="calConflicts = $event"
        @move="onShiftMove"
      />
    </VCardText>
  </VCard>

  <!-- Détail shift / absence (lecture seule) -->
  <VDialog
    v-model="calDetailOpen"
    max-width="440"
  >
    <VCard v-if="calSelected">
      <VCardItem>
        <VCardTitle>{{ calSelected.employee_name }}</VCardTitle>
        <VCardSubtitle>
          {{ calSelected.kind === 'shift' ? $t('planning.calendar.shift') : calSelected.leave_type }}
        </VCardSubtitle>
        <template #append>
          <VChip
            size="small"
            variant="tonal"
            :color="calSelected.has_conflict ? 'error' : (calSelected.is_published === false ? 'secondary' : 'primary')"
          >
            {{ calSelected.kind === 'shift' ? $t('workforce.statuses.shift.' + calSelected.status, calSelected.status) : $t('workforce.statuses.leave.' + calSelected.status, calSelected.status) }}
          </VChip>
        </template>
      </VCardItem>
      <VCardText>
        <template v-if="calSelected.kind === 'shift'">
          <div class="d-flex justify-space-between mb-1">
            <span class="text-medium-emphasis">{{ $t('planning.fields.start') }}</span><span>{{ fmtDateTime(calSelected.start) }}</span>
          </div>
          <div class="d-flex justify-space-between mb-1">
            <span class="text-medium-emphasis">{{ $t('planning.fields.end') }}</span><span>{{ fmtDateTime(calSelected.end) }}</span>
          </div>
          <div
            v-if="calSelected.location"
            class="d-flex justify-space-between mb-1"
          >
            <span class="text-medium-emphasis">{{ $t('planning.fields.location') }}</span><span>{{ calSelected.location }}</span>
          </div>
          <div class="d-flex justify-space-between">
            <span class="text-medium-emphasis">{{ $t('planning.calendar.plannedMinutes') }}</span><span>{{ formatMinutes(calSelected.planned_minutes) }}</span>
          </div>
          <VAlert
            v-if="calSelected.has_conflict"
            type="error"
            variant="tonal"
            density="compact"
            class="mt-3"
          >
            {{ $t('planning.calendar.conflictDetail') }}
          </VAlert>
        </template>
        <template v-else>
          <div class="d-flex justify-space-between mb-1">
            <span class="text-medium-emphasis">{{ $t('leaves.calendar.period') }}</span><span>{{ fmtTime(calSelected.start) ? calSelected.start : '' }} {{ calSelected.start }} → {{ calSelected.end }}</span>
          </div>
        </template>
      </VCardText>
      <VCardText class="d-flex justify-end gap-3 pt-0">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="calDetailOpen = false"
        >
          {{ $t('common.close') }}
        </VBtn>
        <VBtn
          v-if="calSelected.kind === 'shift' && calSelected.status === 'draft' && canEditShifts"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-edit"
          data-test="cal-shift-edit"
          @click="editFromCalendar"
        >
          {{ $t('common.edit') }}
        </VBtn>
        <!-- Résolution/réaffectation : brouillons uniquement (publié figé) -->
        <VBtn
          v-if="calSelected.kind === 'shift' && calSelected.status === 'draft' && canEditShifts"
          color="primary"
          prepend-icon="tabler-user-check"
          @click="openReassign"
        >
          {{ calSelected.has_conflict ? $t('planning.ops.resolve') : $t('planning.ops.reassign') }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>

  <!-- Réaffectation guidée (suggestions de disponibilité) -->
  <VDialog
    v-model="reassignOpen"
    max-width="520"
  >
    <VCard>
      <VCardItem>
        <VCardTitle>{{ $t('planning.ops.reassignTitle') }}</VCardTitle>
        <VCardSubtitle>{{ $t('planning.ops.reassignHint') }}</VCardSubtitle>
      </VCardItem>
      <VCardText>
        <VRadioGroup v-model="reassignTarget">
          <VList
            density="compact"
            max-height="300"
          >
            <VListItem
              v-for="c in reassignCandidates"
              :key="c.employee_id"
              :disabled="c.availability === 'unavailable' || c.availability === 'busy'"
              @click="(c.availability === 'available' || c.availability === 'to_verify') && (reassignTarget = c.employee_id)"
            >
              <template #prepend>
                <VRadio
                  :value="c.employee_id"
                  :disabled="c.availability === 'unavailable' || c.availability === 'busy'"
                />
              </template>
              <VListItemTitle>
                {{ c.employee_name }}<span
                  v-if="c.job_role"
                  class="text-caption text-medium-emphasis"
                > · {{ c.job_role }}</span>
              </VListItemTitle>
              <template #append>
                <VChip
                  :color="availColor(c.availability)"
                  size="x-small"
                  variant="tonal"
                >
                  {{ $t('planning.availability.' + c.availability) }}
                </VChip>
              </template>
            </VListItem>
          </VList>
        </VRadioGroup>
      </VCardText>
      <VCardText class="d-flex justify-end gap-3 pt-0">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="reassignOpen = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="reassignLoading"
          :disabled="!reassignTarget"
          @click="confirmReassign"
        >
          {{ $t('planning.ops.confirmReassign') }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>

  <!-- Confirmation de déplacement (drag-and-drop) -->
  <VDialog
    v-model="moveDialog"
    max-width="420"
    persistent
  >
    <VCard v-if="pendingMove">
      <VCardItem>
        <VCardTitle>{{ $t('planning.ops.moveTitle') }}</VCardTitle>
      </VCardItem>
      <VCardText>
        <p class="mb-2">
          {{ pendingMove.shift.employee_name }}
        </p>
        <div class="d-flex justify-space-between">
          <span class="text-medium-emphasis">{{ $t('planning.fields.start') }}</span><span>{{ fmtDateTime(pendingMove.start) }}</span>
        </div>
        <div class="d-flex justify-space-between">
          <span class="text-medium-emphasis">{{ $t('planning.fields.end') }}</span><span>{{ fmtDateTime(pendingMove.end) }}</span>
        </div>
      </VCardText>
      <VCardText class="d-flex justify-end gap-3 pt-0">
        <VBtn
          variant="outlined"
          color="secondary"
          :disabled="moveLoading"
          @click="cancelMove"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="moveLoading"
          @click="confirmMove"
        >
          {{ $t('planning.ops.confirmMove') }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>
</template>
