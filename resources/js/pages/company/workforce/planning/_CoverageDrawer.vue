<script setup>
// ADR-893.1 (Lot 3.1) — Planning, day detail (activities) and the coverage needs drawer.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { ActivityDay, activityDayEmployee, activityDayOpen, activityDayShift, addCategory, coverageCategoryItems, coverageForm, coverageFormLoading, coverageMode, coverageTitle, coverageWhen, density, departmentItems, editCoverage, editingCoverage, fetchWeekData, isCoverageDrawerOpen, newCategory, priorityItems, removeCategory, removeCoverage, resetCoverageForm, smAndDown, store, submitCoverage, weekdayItems } = usePlanningCtx()
</script>

<template>
  <!-- Day detail — multi-activités (Smart Planning SP1b) -->
  <ActivityDay
    v-model:is-dialog-visible="activityDayOpen"
    :shift="activityDayShift"
    :employee-name="activityDayEmployee"
    @changed="fetchWeekData"
  />

  <!-- Coverage Management Drawer (besoins de personnel) — Smart Planning SP1a -->
  <VNavigationDrawer
    v-model="isCoverageDrawerOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="smAndDown ? 340 : 440"
  >
    <div class="d-flex align-center pa-4">
      <h5 class="text-h5 flex-grow-1">
        {{ $t('planning.coverage.manage') }}
      </h5>
      <VBtn
        :aria-label="$t('common.close')"
        icon
        variant="text"
        size="small"
        @click="isCoverageDrawerOpen = false"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>
    <VDivider />
    <div class="pa-4">
      <p class="text-body-2 text-medium-emphasis mb-4">
        {{ $t('planning.coverage.hint') }}
      </p>

      <!-- Catalogue de catégories de couverture (Lot A) -->
      <div class="text-body-2 font-weight-medium mb-2">
        {{ $t('planning.coverage.categories') }}
      </div>
      <div class="d-flex flex-wrap gap-2 mb-2">
        <VChip
          v-for="c in store.coverageCategories"
          :key="c.id"
          size="small"
          closable
          variant="tonal"
          @click:close="removeCategory(c)"
        >
          <span
            class="plan-legend-dot me-2"
            :style="{ background: c.color || '#8691a8' }"
          />
          {{ c.name }} <span class="text-disabled ms-1">({{ c.code }})</span>
        </VChip>
        <span
          v-if="!store.coverageCategories.length"
          class="text-caption text-disabled"
        >{{ $t('planning.coverage.noCategory') }}</span>
      </div>
      <div class="d-flex gap-2 mb-4">
        <AppTextField
          v-model="newCategory.name"
          :placeholder="$t('planning.coverage.fields.catName')"
          density="compact"
          hide-details
        />
        <AppTextField
          v-model="newCategory.code"
          :placeholder="$t('planning.coverage.fields.catCode')"
          density="compact"
          hide-details
          style="max-inline-size: 110px;"
        />
        <input
          v-model="newCategory.color"
          type="color"
          class="plan-cov-color-input"
          :title="$t('planning.templates.fields.color')"
          :aria-label="$t('planning.templates.fields.color')"
        >
        <VBtn
          color="primary"
          variant="tonal"
          size="small"
          data-test="cat-add"
          @click="addCategory"
        >
          {{ $t('common.add') }}
        </VBtn>
      </div>
      <VDivider class="mb-4" />

      <!-- Existing requirements -->
      <VList
        v-if="store.coverage.length"
        class="mb-4"
        density="compact"
      >
        <VListItem
          v-for="c in store.coverage"
          :key="c.id"
          :title="coverageTitle(c)"
          :subtitle="coverageWhen(c)"
          data-test="cov-req-item"
        >
          <template #append>
            <VChip
              size="x-small"
              variant="tonal"
              class="me-2"
            >
              {{ $t(`planning.coverage.priorities.${c.priority}`) }}
            </VChip>
            <VBtn
              :aria-label="$t('common.edit')"
              icon
              variant="text"
              size="x-small"
              @click="editCoverage(c)"
            >
              <VIcon
                icon="tabler-edit"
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
              @click="removeCoverage(c)"
            >
              <VIcon
                icon="tabler-trash"
                size="16"
              />
            </VBtn>
          </template>
        </VListItem>
      </VList>

      <VDivider class="mb-4" />

      <!-- Create / edit form -->
      <VForm @submit.prevent="submitCoverage">
        <VRow>
          <VCol cols="12">
            <VBtnToggle
              v-model="coverageMode"
              mandatory
              density="compact"
              variant="outlined"
              divided
              class="mb-1"
            >
              <VBtn
                value="recurrent"
                size="small"
                data-test="cov-mode-recurrent"
              >
                {{ $t('planning.coverage.modeRecurrent') }}
              </VBtn>
              <VBtn
                value="ponctuel"
                size="small"
                data-test="cov-mode-ponctuel"
              >
                {{ $t('planning.coverage.modePonctuel') }}
              </VBtn>
            </VBtnToggle>
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="coverageForm.label"
              :label="$t('planning.coverage.fields.label')"
            />
          </VCol>
          <VCol cols="6">
            <AppSelect
              v-if="coverageMode === 'recurrent'"
              v-model="coverageForm.day_of_week"
              :items="weekdayItems"
              :label="$t('planning.coverage.fields.weekday')"
              data-test="cov-weekday"
            />
            <AppTextField
              v-else
              v-model="coverageForm.date"
              :label="$t('planning.coverage.fields.date')"
              type="date"
              data-test="cov-date"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="coverageForm.headcount"
              :label="$t('planning.coverage.fields.headcount')"
              type="number"
              min="1"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="coverageForm.start_time"
              :label="$t('planning.coverage.fields.startTime')"
              type="time"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="coverageForm.end_time"
              :label="$t('planning.coverage.fields.endTime')"
              type="time"
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="coverageForm.coverage_category_id"
              :items="coverageCategoryItems"
              :label="$t('planning.coverage.fields.category')"
              :hint="$t('planning.coverage.fields.categoryHint')"
              persistent-hint
              clearable
            />
          </VCol>
          <VCol cols="6">
            <AppSelect
              v-model="coverageForm.department_id"
              :items="departmentItems"
              :label="$t('planning.coverage.fields.department')"
              clearable
            />
          </VCol>
          <VCol cols="6">
            <AppSelect
              v-model="coverageForm.priority"
              :items="priorityItems"
              :label="$t('planning.coverage.fields.priority')"
            />
          </VCol>
          <VCol cols="12">
            <div class="d-flex gap-3 justify-end">
              <VBtn
                v-if="editingCoverage"
                variant="outlined"
                @click="resetCoverageForm"
              >
                {{ $t('common.cancel') }}
              </VBtn>
              <VBtn
                type="submit"
                color="primary"
                data-test="coverage-submit"
                :loading="coverageFormLoading"
              >
                {{ editingCoverage ? $t('common.save') : $t('common.add') }}
              </VBtn>
            </div>
          </VCol>
        </VRow>
      </VForm>
    </div>
  </VNavigationDrawer>
</template>
