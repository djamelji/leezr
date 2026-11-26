<script setup>
// ADR-893.1 (Lot 3.1) — Planning, templates : create / edit drawer, task presets library and picker, week templates (library, editor, preview & apply).
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { addCompositionActivity, addCompositionBreak, addWeekLine, applyAssignments, applyLoading, applyPreview, applyResult, applyTargetDate, armedTemplateItems, can, captureWeek, colorPresets, compositionActivities, compositionActivitiesSorted, compositionBreaks, compositionIssues, compositionWorkedMin, coverageCategoryItems, density, departmentItems, drawerWidth, duplicateWeekLine, editPreset, editWeek, employeeItems, employeesStore, emptyPreset, filteredPresets, formatMinutes, horizonItems, insertPreset, isTemplateDrawerOpen, isTemplateEditMode, locationItems, newWeek, openPresetPicker, openWeekApply, pending, presetForm, presetFormLoading, presetLibraryOpen, presetPickerOpen, presetSearch, removeCompositionActivity, removeCompositionBreak, removePreset, removeWeek, removeWeekLine, repeatAssignMap, repeatHorizon, repeatMode, repeatPreviewData, repeatResult, runRepeatApply, runRepeatPreview, runWeekApply, runWeekPreview, savePreset, saveWeek, shiftDurationMin, showComposition, store, submitTemplate, templateFormData, templateFormLoading, togglePreset, viewportWidth, weekApplyOpen, weekApplyTarget, weekCaptureName, weekDayItems, weekEditorOpen, weekForm, weekFormLoading, weekKindItems, weekLibraryOpen, weekStatusColor, weekStrategyItems } = usePlanningCtx()
</script>

<template>
  <!-- Template Create/Edit Drawer -->
  <VNavigationDrawer
    v-model="isTemplateDrawerOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="drawerWidth"
  >
    <div class="d-flex align-center pa-4">
      <h5 class="text-h5 flex-grow-1">
        {{ isTemplateEditMode ? $t('planning.templates.editTemplate') : $t('planning.templates.newTemplate') }}
      </h5>
      <VBtn
        :aria-label="$t('common.close')"
        icon
        variant="text"
        size="small"
        @click="isTemplateDrawerOpen = false"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>

    <VDivider />

    <div class="pa-4">
      <VForm @submit.prevent="submitTemplate">
        <VRow>
          <VCol cols="12">
            <AppTextField
              v-model="templateFormData.name"
              :label="$t('planning.templates.fields.name')"
              data-test="template-name"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="templateFormData.code"
              :label="$t('planning.templates.fields.code')"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="templateFormData.activity_type"
              :label="$t('planning.templates.fields.activityType')"
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="templateFormData.coverage_category_id"
              :items="coverageCategoryItems"
              :label="$t('planning.coverage.fields.category')"
              :hint="$t('planning.templates.fields.categoryHint')"
              persistent-hint
              clearable
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="templateFormData.start_time"
              :label="$t('planning.templates.fields.startTime')"
              type="time"
              data-test="template-start"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="templateFormData.end_time"
              :label="$t('planning.templates.fields.endTime')"
              type="time"
              data-test="template-end"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model.number="templateFormData.break_duration_minutes"
              :label="$t('planning.templates.fields.breakDuration')"
              :hint="$t('planning.templates.fields.breakDurationHint')"
              persistent-hint
              type="number"
              min="0"
              step="5"
            />
          </VCol>

          <!-- M1.b (ADR-724) — Composition : activités & pauses positionnées (zone avancée facultative) -->
          <VCol cols="12">
            <VBtn
              variant="tonal"
              size="small"
              block
              :append-icon="showComposition ? 'tabler-chevron-up' : 'tabler-chevron-down'"
              data-test="template-toggle-composition"
              @click="showComposition = !showComposition"
            >
              {{ $t('planning.templates.composition.title') }}
              <VChip
                v-if="compositionActivities.length || compositionBreaks.length"
                size="x-small"
                class="ms-2"
              >
                {{ compositionActivities.length }}
              </VChip>
            </VBtn>
          </VCol>
          <template v-if="showComposition">
            <VCol cols="12">
              <div class="text-caption text-medium-emphasis mb-1">
                {{ $t('planning.templates.composition.activities') }}
              </div>
              <div
                v-for="(a, i) in compositionActivities"
                :key="'act' + i"
                class="d-flex gap-1 mb-2 align-center flex-wrap"
                data-test="template-activity-row"
              >
                <AppTextField
                  v-model="a.label"
                  :placeholder="$t('planning.activities.fields.label')"
                  density="compact"
                  hide-details
                  style="min-inline-size: 110px; flex: 1 1 110px;"
                />
                <AppTextField
                  v-model="a.start"
                  type="time"
                  density="compact"
                  hide-details
                  data-test="template-activity-start"
                  style="inline-size: 120px;"
                />
                <AppTextField
                  v-model="a.end"
                  type="time"
                  density="compact"
                  hide-details
                  data-test="template-activity-end"
                  style="inline-size: 120px;"
                />
                <VBtn
                  :aria-label="$t('common.delete')"
                  :title="$t('common.delete')"
                  icon
                  variant="text"
                  size="x-small"
                  data-test="template-activity-remove"
                  @click="removeCompositionActivity(i)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="16"
                  />
                </VBtn>
              </div>
              <div class="d-flex flex-wrap gap-1">
                <VBtn
                  variant="text"
                  size="small"
                  prepend-icon="tabler-plus"
                  data-test="template-add-activity"
                  @click="addCompositionActivity"
                >
                  {{ $t('planning.templates.composition.addActivity') }}
                </VBtn>
                <VBtn
                  variant="text"
                  size="small"
                  color="primary"
                  prepend-icon="tabler-bookmarks"
                  data-test="template-use-preset"
                  @click="openPresetPicker"
                >
                  {{ $t('planning.presets.use') }}
                </VBtn>
              </div>
            </VCol>
            <VCol cols="12">
              <div class="text-caption text-medium-emphasis mb-1">
                {{ $t('planning.templates.composition.breaks') }}
              </div>
              <div
                v-for="(b, i) in compositionBreaks"
                :key="'brk' + i"
                class="d-flex gap-1 mb-2 align-center flex-wrap"
                data-test="template-break-row"
              >
                <AppTextField
                  v-model="b.start"
                  type="time"
                  density="compact"
                  hide-details
                  data-test="template-break-start"
                  style="inline-size: 120px;"
                />
                <AppTextField
                  v-model="b.end"
                  type="time"
                  density="compact"
                  hide-details
                  data-test="template-break-end"
                  style="inline-size: 120px;"
                />
                <VBtn
                  :aria-label="$t('common.delete')"
                  :title="$t('common.delete')"
                  icon
                  variant="text"
                  size="x-small"
                  data-test="template-break-remove"
                  @click="removeCompositionBreak(i)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="16"
                  />
                </VBtn>
              </div>
              <VBtn
                variant="text"
                size="small"
                prepend-icon="tabler-plus"
                data-test="template-add-break"
                @click="addCompositionBreak"
              >
                {{ $t('planning.templates.composition.addBreak') }}
              </VBtn>
            </VCol>
            <VCol
              v-if="compositionIssues.length"
              cols="12"
            >
              <VAlert
                v-for="(issue, i) in compositionIssues"
                :key="'iss' + i"
                type="warning"
                density="compact"
                variant="tonal"
                class="mb-1 text-caption"
                data-test="template-composition-issue"
              >
                {{ issue }}
              </VAlert>
            </VCol>
            <VCol cols="12">
              <div
                class="rounded border pa-3"
                data-test="template-composition-preview"
              >
                <div class="text-caption font-weight-medium mb-1">
                  {{ $t('planning.templates.composition.preview') }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ (templateFormData.start_time || '').slice(0, 5) }}–{{ (templateFormData.end_time || '').slice(0, 5) }}
                  · {{ $t('planning.templates.composition.total') }}
                  {{ Math.floor(shiftDurationMin / 60) }}h{{ String(shiftDurationMin % 60).padStart(2, '0') }}
                  · {{ $t('planning.templates.composition.worked') }}
                  {{ Math.floor(compositionWorkedMin / 60) }}h{{ String(compositionWorkedMin % 60).padStart(2, '0') }}
                </div>
                <div
                  v-if="!compositionActivitiesSorted.length"
                  class="text-caption text-disabled mt-1"
                >
                  {{ $t('planning.templates.composition.horairesOnly') }}
                </div>
                <ul
                  v-else
                  class="text-caption mt-1"
                  style="padding-inline-start: 16px;"
                >
                  <li
                    v-for="(a, i) in compositionActivitiesSorted"
                    :key="'pv' + i"
                  >
                    {{ a.start }}–{{ a.end }} — {{ a.label || $t('planning.activities.fields.label') }}
                  </li>
                </ul>
              </div>
            </VCol>
          </template>

          <VCol cols="12">
            <div class="mb-2 text-body-2 font-weight-medium">
              {{ $t('planning.templates.fields.color') }}
            </div>
            <div class="d-flex flex-wrap gap-2">
              <VAvatar
                v-for="c in colorPresets"
                :key="c"
                :color="c"
                size="32"
                rounded
                class="cursor-pointer"
                :class="{ 'border-lg border-primary': templateFormData.color === c }"
                @click="templateFormData.color = c"
              >
                <VIcon
                  v-if="templateFormData.color === c"
                  icon="tabler-check"
                  size="16"
                  color="white"
                />
              </VAvatar>
            </div>
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="templateFormData.work_location_id"
              :items="locationItems"
              :label="$t('planning.templates.fields.location')"
              clearable
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="templateFormData.department_id"
              :items="departmentItems"
              :label="$t('planning.templates.fields.department')"
              :hint="$t('planning.templates.fields.departmentHint')"
              persistent-hint
              clearable
            />
          </VCol>
          <VCol cols="12">
            <div class="d-flex gap-3 justify-end">
              <VBtn
                variant="outlined"
                data-test="template-cancel"
                @click="isTemplateDrawerOpen = false"
              >
                {{ $t('common.cancel') }}
              </VBtn>
              <VBtn
                type="submit"
                color="primary"
                data-test="template-submit"
                :loading="templateFormLoading"
              >
                {{ isTemplateEditMode ? $t('common.save') : $t('common.create') }}
              </VBtn>
            </div>
          </VCol>
        </VRow>
      </VForm>
    </div>
  </VNavigationDrawer>

  <!-- M2 (ADR-725) — Bibliothèque de tâches types (ActivityPreset) -->
  <VNavigationDrawer
    v-model="presetLibraryOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="Math.min(420, viewportWidth || 420)"
  >
    <div class="d-flex align-center pa-4">
      <h5 class="text-h5 flex-grow-1">
        {{ $t('planning.presets.title') }}
      </h5>
      <VBtn
        :aria-label="$t('common.close')"
        icon
        variant="text"
        size="small"
        @click="presetLibraryOpen = false"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>
    <VDivider />
    <div class="pa-4">
      <div v-can="'workforce.planning_manage'">
        <div class="text-body-2 font-weight-medium mb-2">
          {{ presetForm.id ? $t('planning.presets.edit') : $t('planning.presets.new') }}
        </div>
        <AppTextField
          v-model="presetForm.name"
          :label="$t('planning.presets.fields.name')"
          data-test="preset-name"
          class="mb-2"
        />
        <div class="d-flex gap-2 mb-2">
          <AppTextField
            v-model="presetForm.activity_type"
            :label="$t('planning.presets.fields.type')"
            data-test="preset-type"
          />
          <AppTextField
            v-model.number="presetForm.default_duration_minutes"
            :label="$t('planning.presets.fields.duration')"
            type="number"
            min="1"
            data-test="preset-duration"
            style="max-inline-size: 130px;"
          />
        </div>
        <AppSelect
          v-model="presetForm.coverage_category_id"
          :items="coverageCategoryItems"
          :label="$t('planning.coverage.fields.category')"
          clearable
          class="mb-2"
        />
        <div class="d-flex align-center gap-3 mb-3">
          <input
            v-model="presetForm.color"
            type="color"
            class="plan-cov-color-input"
            :aria-label="$t('planning.templates.fields.color')"
            :title="$t('planning.templates.fields.color')"
          >
          <VSwitch
            v-model="presetForm.enabled"
            :label="$t('planning.presets.enabled')"
            density="compact"
            hide-details
            inset
          />
          <VSpacer />
          <VBtn
            v-if="presetForm.id"
            variant="text"
            size="small"
            @click="presetForm = emptyPreset()"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            size="small"
            :loading="presetFormLoading"
            data-test="preset-save"
            @click="savePreset"
          >
            {{ presetForm.id ? $t('common.save') : $t('common.add') }}
          </VBtn>
        </div>
        <VDivider class="mb-3" />
      </div>
      <div class="text-body-2 font-weight-medium mb-2">
        {{ $t('planning.presets.list') }}
      </div>
      <div
        v-for="p in store.activityPresets"
        :key="p.id"
        class="d-flex align-center gap-2 py-2 border-b"
        data-test="preset-row"
        :style="{ opacity: p.enabled === false ? 0.5 : 1 }"
      >
        <span
          class="plan-legend-dot"
          :style="{ background: p.color || '#8691a8' }"
        />
        <div class="flex-grow-1">
          <div class="text-body-2">
            {{ p.name }}
          </div>
          <div class="text-caption text-disabled">
            {{ p.activity_type || '—' }}<span v-if="p.default_duration_minutes"> · {{ formatMinutes(p.default_duration_minutes) }}</span>
          </div>
        </div>
        <VSwitch
          :model-value="p.enabled !== false"
          density="compact"
          hide-details
          inset
          :data-test="`preset-enabled-${p.id}`"
          @update:model-value="togglePreset(p)"
        />
        <VBtn
          v-can="'workforce.planning_manage'"
          :aria-label="$t('common.edit')"
          icon
          variant="text"
          size="x-small"
          color="primary"
          :data-test="`preset-edit-${p.id}`"
          @click="editPreset(p)"
        >
          <VIcon
            icon="tabler-edit"
            size="18"
          />
        </VBtn>
        <VBtn
          v-can="'workforce.planning_manage'"
          :aria-label="$t('common.delete')"
          :title="$t('common.delete')"
          icon
          variant="text"
          size="x-small"
          color="error"
          :data-test="`preset-delete-${p.id}`"
          @click="removePreset(p)"
        >
          <VIcon
            icon="tabler-trash"
            size="18"
          />
        </VBtn>
      </div>
      <div
        v-if="!store.activityPresets.length"
        class="text-caption text-disabled"
      >
        {{ $t('planning.presets.empty') }}
      </div>
    </div>
  </VNavigationDrawer>

  <!-- M2 — Sélecteur « Utiliser une tâche type » (chargé à la demande) -->
  <VDialog
    v-model="presetPickerOpen"
    max-width="440"
  >
    <VCard>
      <VCardTitle class="d-flex align-center">
        {{ $t('planning.presets.use') }}
        <VSpacer />
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="presetPickerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </VCardTitle>
      <VCardText>
        <AppTextField
          v-model="presetSearch"
          :placeholder="$t('planning.presets.search')"
          prepend-inner-icon="tabler-search"
          density="compact"
          data-test="preset-search"
          class="mb-3"
        />
        <div style="max-block-size: 320px; overflow: auto;">
          <div
            v-for="p in filteredPresets"
            :key="p.id"
            class="d-flex align-center gap-2 py-2 border-b cursor-pointer"
            :data-test="`preset-option-${p.id}`"
            @click="insertPreset(p)"
          >
            <span
              class="plan-legend-dot"
              :style="{ background: p.color || '#8691a8' }"
            />
            <div class="flex-grow-1">
              <div class="text-body-2">
                {{ p.name }}
              </div>
              <div class="text-caption text-disabled">
                {{ p.activity_type || '—' }}<span v-if="p.default_duration_minutes"> · {{ formatMinutes(p.default_duration_minutes) }}</span>
              </div>
            </div>
            <VIcon
              icon="tabler-plus"
              size="16"
            />
          </div>
          <div
            v-if="!filteredPresets.length"
            class="text-caption text-disabled py-4 text-center"
          >
            {{ $t('planning.presets.empty') }}
          </div>
        </div>
      </VCardText>
    </VCard>
  </VDialog>

  <!-- M3 (ADR-726) — Bibliothèque de semaines types -->
  <VNavigationDrawer
    v-model="weekLibraryOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    width="460"
  >
    <div class="d-flex align-center pa-4">
      <h5 class="text-h5 flex-grow-1">
        {{ $t('planning.week.title') }}
      </h5>
      <VBtn
        :aria-label="$t('common.close')"
        icon
        variant="text"
        size="small"
        @click="weekLibraryOpen = false"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>
    <VDivider />
    <div class="pa-4">
      <div
        v-can="'workforce.planning_manage'"
        class="d-flex gap-2 mb-3"
      >
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          data-test="week-new"
          @click="newWeek"
        >
          {{ $t('planning.week.new') }}
        </VBtn>
      </div>
      <div
        v-can="'workforce.planning_manage'"
        class="d-flex gap-2 mb-4"
      >
        <AppTextField
          v-model="weekCaptureName"
          :placeholder="$t('planning.week.captureName')"
          density="compact"
          hide-details
          data-test="week-capture-name"
        />
        <VBtn
          variant="tonal"
          size="small"
          data-test="week-capture-btn"
          @click="captureWeek"
        >
          {{ $t('planning.week.capture') }}
        </VBtn>
      </div>
      <VDivider class="mb-3" />
      <div
        v-for="w in store.weekTemplates"
        :key="w.id"
        class="d-flex align-center gap-2 py-2 border-b"
        data-test="week-row"
      >
        <div class="flex-grow-1">
          <div class="text-body-2 font-weight-medium">
            {{ w.name }}
          </div>
          <div class="text-caption text-disabled">
            {{ $t('planning.week.strat' + (w.strategy === 'needs' ? 'Needs' : w.strategy === 'mixed' ? 'Mixed' : 'Nominative')) }} · {{ (w.lines || []).length }} {{ $t('planning.week.lines') }}
          </div>
        </div>
        <VBtn
          size="small"
          color="primary"
          variant="tonal"
          :data-test="`week-apply-${w.id}`"
          @click="openWeekApply(w)"
        >
          {{ $t('planning.week.apply') }}
        </VBtn>
        <VBtn
          v-can="'workforce.planning_manage'"
          :aria-label="$t('common.edit')"
          icon
          variant="text"
          size="x-small"
          color="primary"
          :data-test="`week-edit-${w.id}`"
          @click="editWeek(w)"
        >
          <VIcon
            icon="tabler-edit"
            size="18"
          />
        </VBtn>
        <VBtn
          v-can="'workforce.planning_manage'"
          :aria-label="$t('common.delete')"
          :title="$t('common.delete')"
          icon
          variant="text"
          size="x-small"
          color="error"
          :data-test="`week-delete-${w.id}`"
          @click="removeWeek(w)"
        >
          <VIcon
            icon="tabler-trash"
            size="18"
          />
        </VBtn>
      </div>
      <div
        v-if="!store.weekTemplates.length"
        class="text-caption text-disabled"
      >
        {{ $t('planning.week.empty') }}
      </div>
    </div>
  </VNavigationDrawer>

  <!-- M3 — Éditeur de semaine type -->
  <VDialog
    v-model="weekEditorOpen"
    max-width="920"
    scrollable
  >
    <VCard>
      <VCardTitle class="d-flex align-center">
        {{ weekForm.id ? $t('planning.week.edit') : $t('planning.week.new') }}
        <VSpacer />
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="weekEditorOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </VCardTitle>
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="weekForm.name"
              :label="$t('planning.week.fields.name')"
              data-test="week-name"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="weekForm.strategy"
              :items="weekStrategyItems"
              :label="$t('planning.week.fields.strategy')"
              data-test="week-strategy"
            />
          </VCol>
        </VRow>
        <p class="text-caption text-disabled mb-2">
          {{ $t('planning.week.relativeHint') }}
        </p>
        <div
          v-for="(l, i) in weekForm.lines"
          :key="'wl' + i"
          class="d-flex gap-2 align-center mb-2 flex-wrap"
          data-test="week-line-row"
        >
          <AppSelect
            v-model="l.day_index"
            :items="weekDayItems"
            :label="$t('planning.week.fields.day')"
            density="compact"
            hide-details
            data-test="week-line-day"
            style="min-inline-size: 110px;"
          />
          <AppSelect
            v-model="l.schedule_template_id"
            :items="armedTemplateItems"
            :label="$t('planning.week.fields.template')"
            density="compact"
            hide-details
            data-test="week-line-template"
            style="min-inline-size: 150px;"
          />
          <AppSelect
            v-model="l.kind"
            :items="weekKindItems"
            :label="$t('planning.week.fields.kind')"
            density="compact"
            hide-details
            data-test="week-line-kind"
            style="min-inline-size: 130px;"
          />
          <AppSelect
            v-if="l.kind === 'nominative'"
            v-model="l.employee_id"
            :items="employeeItems"
            :label="$t('planning.week.fields.employee')"
            density="compact"
            hide-details
            data-test="week-line-employee"
            style="min-inline-size: 150px;"
          />
          <AppTextField
            v-else
            v-model.number="l.headcount"
            :label="$t('planning.week.fields.headcount')"
            type="number"
            min="1"
            density="compact"
            hide-details
            data-test="week-line-headcount"
            style="inline-size: 100px;"
          />
          <VBtn
            :aria-label="$t('common.copy')"
            icon
            variant="text"
            size="x-small"
            data-test="week-line-duplicate"
            @click="duplicateWeekLine(i)"
          >
            <VIcon
              icon="tabler-copy"
              size="16"
            />
          </VBtn>
          <VBtn
            :aria-label="$t('common.delete')"
            :title="$t('common.delete')"
            icon
            variant="text"
            size="x-small"
            color="error"
            data-test="week-line-remove"
            @click="removeWeekLine(i)"
          >
            <VIcon
              icon="tabler-trash"
              size="16"
            />
          </VBtn>
        </div>
        <VBtn
          variant="text"
          size="small"
          prepend-icon="tabler-plus"
          data-test="week-add-line"
          @click="addWeekLine(0)"
        >
          {{ $t('planning.week.addLine') }}
        </VBtn>
      </VCardText>
      <VCardActions class="px-6 pb-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="weekEditorOpen = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="weekFormLoading"
          data-test="week-save"
          @click="saveWeek"
        >
          {{ weekForm.id ? $t('common.save') : $t('common.create') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- M3 — Prévisualisation & application d'une semaine type -->
  <VDialog
    v-model="weekApplyOpen"
    max-width="880"
    scrollable
  >
    <VCard v-if="weekApplyTarget">
      <VCardTitle class="d-flex align-center">
        {{ $t('planning.week.apply') }} — {{ weekApplyTarget.name }}
        <VSpacer />
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="weekApplyOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </VCardTitle>
      <VCardText>
        <div class="d-flex gap-2 align-end flex-wrap mb-2">
          <AppTextField
            v-model="applyTargetDate"
            :label="$t('planning.week.targetWeek')"
            type="date"
            density="compact"
            hide-details
            data-test="week-target-date"
            style="max-inline-size: 190px;"
          />
          <AppSelect
            v-if="repeatMode"
            v-model="repeatHorizon"
            :items="horizonItems"
            :label="$t('planning.week.horizon')"
            density="compact"
            hide-details
            data-test="week-repeat-horizon"
            style="max-inline-size: 190px;"
          />
          <VBtn
            v-if="!repeatMode"
            color="primary"
            :loading="applyLoading"
            data-test="week-preview-btn"
            @click="runWeekPreview"
          >
            {{ $t('planning.week.preview') }}
          </VBtn>
          <VBtn
            v-else
            color="primary"
            :loading="applyLoading"
            data-test="week-repeat-preview-btn"
            @click="runRepeatPreview"
          >
            {{ $t('planning.week.preview') }}
          </VBtn>
        </div>
        <VBtn
          :variant="repeatMode ? 'flat' : 'outlined'"
          :color="repeatMode ? 'primary' : undefined"
          size="small"
          prepend-icon="tabler-calendar-repeat"
          class="mb-3"
          data-test="week-repeat-toggle"
          @click="repeatMode = !repeatMode"
        >
          {{ $t('planning.week.repeat') }}
        </VBtn>
        <p
          v-if="repeatMode"
          class="text-caption text-disabled mb-3"
        >
          {{ $t('planning.week.eomHint') }}
        </p>

        <!-- M4 — Répétition multi-semaines -->
        <template v-if="repeatMode && repeatPreviewData">
          <div
            class="d-flex gap-2 flex-wrap mb-3"
            data-test="week-repeat-summary"
          >
            <VChip
              size="small"
              color="primary"
              variant="tonal"
            >
              {{ repeatPreviewData.global.weeks }} {{ $t('planning.week.weeksN') }}
            </VChip>
            <VChip
              size="small"
              color="success"
              variant="tonal"
            >
              {{ repeatPreviewData.global.applicable }} {{ $t('planning.week.st.applicable') }}
            </VChip>
            <VChip
              v-if="repeatPreviewData.global.to_confirm"
              size="small"
              color="warning"
              variant="tonal"
            >
              {{ repeatPreviewData.global.to_confirm }} {{ $t('planning.week.st.toConfirm') }}
            </VChip>
            <VChip
              v-if="repeatPreviewData.global.blocked"
              size="small"
              color="error"
              variant="tonal"
            >
              {{ repeatPreviewData.global.blocked }} {{ $t('planning.week.st.blocked') }}
            </VChip>
          </div>
          <VExpansionPanels
            variant="accordion"
            class="mb-3"
          >
            <VExpansionPanel
              v-for="(wk, wi) in repeatPreviewData.weeks"
              :key="'rw' + wi"
              data-test="week-repeat-week"
            >
              <VExpansionPanelTitle>
                {{ $t('planning.week.weekN', { n: wi + 1 }) }} · {{ wk.week_start }}
                <VSpacer />
                <VChip
                  size="x-small"
                  color="success"
                  variant="tonal"
                  class="me-1"
                >
                  {{ wk.summary.applicable }}
                </VChip>
                <VChip
                  v-if="wk.summary.blocked"
                  size="x-small"
                  color="error"
                  variant="tonal"
                >
                  {{ wk.summary.blocked }}
                </VChip>
              </VExpansionPanelTitle>
              <VExpansionPanelText>
                <div
                  v-for="(n, ni) in wk.nominative"
                  :key="'rn' + ni"
                  class="d-flex align-center gap-2 py-1 text-caption border-b"
                >
                  <span style="min-inline-size: 90px;">{{ n.date }}</span>
                  <span class="flex-grow-1">{{ (employeesStore.employees.find(e => e.id === n.employee_id) || {}).first_name || '—' }} · {{ n.template_name }}</span>
                  <VChip
                    size="x-small"
                    :color="weekStatusColor(n.status)"
                    variant="tonal"
                  >
                    {{ n.status === 'applicable' ? (n.warning === 'pending_leave' ? $t('planning.week.pending') : $t('planning.week.st.applicable')) : $t('planning.week.reason.' + (n.reason || 'blocked')) }}
                  </VChip>
                </div>
                <div
                  v-for="(nd, ndi) in wk.needs"
                  :key="'rnd' + ndi"
                  class="py-2 border-b"
                >
                  <div class="text-caption mb-1">
                    {{ nd.date }} · {{ nd.template_name }} · {{ $t('planning.week.toFill', { n: nd.headcount }) }}
                  </div>
                  <AppSelect
                    v-model="repeatAssignMap[wi + ':' + nd.line_id]"
                    :items="nd.candidates.map(c => ({ title: c.name, value: c.employee_id }))"
                    :label="$t('planning.week.assign')"
                    :placeholder="nd.candidates.length ? '' : $t('planning.week.noCandidate')"
                    multiple
                    chips
                    density="compact"
                    hide-details
                    :data-test="`week-repeat-assign-${wi}-${nd.line_id}`"
                  />
                </div>
              </VExpansionPanelText>
            </VExpansionPanel>
          </VExpansionPanels>
          <div class="d-flex justify-end">
            <VBtn
              color="primary"
              :loading="applyLoading"
              data-test="week-repeat-apply-btn"
              @click="runRepeatApply"
            >
              {{ $t('planning.week.applyDrafts') }}
            </VBtn>
          </div>
          <VAlert
            v-if="repeatResult"
            type="success"
            variant="tonal"
            class="mt-4"
            data-test="week-repeat-result"
          >
            {{ $t('planning.week.result', { created: repeatResult.created_count, unfilled: repeatResult.unfilled, blocked: (repeatResult.blocked || []).length }) }}
          </VAlert>
        </template>

        <template v-if="!repeatMode && applyPreview">
          <div
            class="d-flex gap-2 flex-wrap mb-3"
            data-test="week-preview-summary"
          >
            <VChip
              size="small"
              color="success"
              variant="tonal"
            >
              {{ applyPreview.summary.applicable }} {{ $t('planning.week.st.applicable') }}
            </VChip>
            <VChip
              v-if="applyPreview.summary.to_confirm"
              size="small"
              color="warning"
              variant="tonal"
            >
              {{ applyPreview.summary.to_confirm }} {{ $t('planning.week.st.toConfirm') }}
            </VChip>
            <VChip
              v-if="applyPreview.summary.blocked"
              size="small"
              color="error"
              variant="tonal"
            >
              {{ applyPreview.summary.blocked }} {{ $t('planning.week.st.blocked') }}
            </VChip>
            <VChip
              v-if="applyPreview.overstaffing && applyPreview.overstaffing.overstaffed"
              size="small"
              color="warning"
              variant="tonal"
            >
              {{ $t('planning.week.overstaffing') }}
            </VChip>
          </div>

          <div
            v-if="applyPreview.nominative.length"
            class="text-body-2 font-weight-medium mb-1"
          >
            {{ $t('planning.week.nominative') }}
          </div>
          <div
            v-for="(n, i) in applyPreview.nominative"
            :key="'nom' + i"
            class="d-flex align-center gap-2 py-1 border-b text-caption"
            data-test="week-nominative-row"
          >
            <span style="min-inline-size: 90px;">{{ n.date }}</span>
            <span class="flex-grow-1">{{ n.employee_name || '—' }} · {{ n.template_name }}</span>
            <VChip
              size="x-small"
              :color="weekStatusColor(n.status)"
              variant="tonal"
            >
              {{ n.status === 'applicable' ? (n.warning === 'pending_leave' ? $t('planning.week.pending') : $t('planning.week.st.applicable')) : $t('planning.week.reason.' + (n.reason || 'blocked')) }}
            </VChip>
          </div>

          <div
            v-if="applyPreview.needs.length"
            class="text-body-2 font-weight-medium mt-3 mb-1"
          >
            {{ $t('planning.week.needs') }}
          </div>
          <div
            v-for="(nd, i) in applyPreview.needs"
            :key="'nd' + i"
            class="py-2 border-b"
            data-test="week-needs-row"
          >
            <div class="text-caption mb-1">
              {{ nd.date }} · {{ nd.template_name }} · {{ $t('planning.week.toFill', { n: nd.headcount }) }}
            </div>
            <AppSelect
              v-model="applyAssignments[nd.line_id]"
              :items="nd.candidates.map(c => ({ title: c.name + (c.reason === 'pending_leave' ? ' ⚠' : ''), value: c.employee_id }))"
              :label="$t('planning.week.assign')"
              :placeholder="nd.candidates.length ? '' : $t('planning.week.noCandidate')"
              multiple
              chips
              density="compact"
              hide-details
              :data-test="`week-needs-assign-${nd.line_id}`"
            />
          </div>

          <div class="d-flex justify-end mt-4">
            <VBtn
              color="primary"
              :loading="applyLoading"
              data-test="week-apply-btn"
              @click="runWeekApply"
            >
              {{ $t('planning.week.applyDrafts') }}
            </VBtn>
          </div>
        </template>

        <VAlert
          v-if="applyResult"
          type="success"
          variant="tonal"
          class="mt-4"
          data-test="week-apply-result"
        >
          {{ $t('planning.week.result', { created: applyResult.created_count, unfilled: applyResult.unfilled, blocked: (applyResult.blocked || []).length }) }}
        </VAlert>
      </VCardText>
    </VCard>
  </VDialog>
</template>
