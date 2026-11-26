<script setup>
// ADR-893.1 (Lot 3.1) — Planning, shift create / edit drawer and the bulk-create drawer.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'
import { $api } from '@/utils/api'

const { bulkFormData, bulkFormLoading, drawerWidth, duplicateFromEdit, employeeItems, isBulkDrawerOpen, isShiftDrawerOpen, isShiftEditMode, locationItems, shiftDurationLabel, shiftFormData, shiftFormLoading, shiftMoreOpen, submitBulk, submitShift, templateItems } = usePlanningCtx()

// Lot 2 — the function exercised during the shift : the main position or a complementary function held THAT day
// (shown only when the person holds more than one ; the server re-checks)
const { t } = useI18n()
const held = ref([])
watch(() => [shiftFormData.value.employee_id, shiftFormData.value.date], async ([emp, date]) => {
  held.value = emp && date ? (await $api(`/workforce/planning/employees/${emp}/functions-held`, { query: { date } }).catch(() => null))?.functions || [] : []
}, { immediate: true })
const functionItems = computed(() => held.value.map(f => ({ value: f.job_role_id, title: f.main ? `${f.title} ${t('functions.mainSuffix')}` : f.title })))
</script>

<template>
  <!-- Shift Create/Edit Drawer -->
  <AppDrawer
    v-model="isShiftDrawerOpen"
    :title="isShiftEditMode ? $t('planning.editShift') : $t('planning.newShift')"
  >
    <VForm @submit.prevent="submitShift">
      <VRow>
        <VCol cols="12">
          <AppAutocomplete
            v-model="shiftFormData.employee_id"
            data-test="shift-employee"
            :items="employeeItems"
            :label="$t('planning.fields.employee')"
            :rules="[v => !!v || $t('validation.required')]"
            :disabled="isShiftEditMode"
          />
        </VCol>
        <VCol cols="12">
          <AppDateField
            v-model="shiftFormData.date"
            data-test="shift-date"
            :label="$t('planning.fields.date')"
            :rules="[v => !!v || $t('validation.required')]"
          />
        </VCol>
        <VCol cols="6">
          <AppTextField
            v-model="shiftFormData.start_at"
            data-test="shift-start"
            :label="$t('planning.fields.startAt')"
            type="time"
            :rules="[v => !!v || $t('validation.required')]"
          />
        </VCol>
        <VCol cols="6">
          <AppTextField
            v-model="shiftFormData.end_at"
            data-test="shift-end"
            :label="$t('planning.fields.endAt')"
            type="time"
            :rules="[v => !!v || $t('validation.required')]"
          />
        </VCol>
        <VCol
          v-if="shiftDurationLabel"
          cols="12"
          class="pt-0"
        >
          <span
            class="text-body-2 text-medium-emphasis"
            data-test="shift-duration"
          ><VIcon
            icon="tabler-clock"
            size="16"
            class="me-1"
          />{{ shiftDurationLabel }}</span>
        </VCol>
        <VCol
          v-if="locationItems.length"
          cols="12"
        >
          <AppSelect
            v-model="shiftFormData.work_location_id"
            data-test="shift-location"
            :items="locationItems"
            :label="$t('planning.fields.location')"
            clearable
          />
        </VCol>
        <VCol
          v-if="functionItems.length > 1"
          cols="12"
        >
          <AppSelect
            v-model="shiftFormData.job_role_id"
            data-test="shift-function"
            :items="functionItems"
            :label="$t('functions.exercised')"
            :hint="$t('functions.exercisedHint')"
            persistent-hint
            clearable
          />
        </VCol>
        <!-- Options : modèle (préremplit heures et lieu) et note — repliées, jamais perdues. -->
        <VCol
          cols="12"
          class="py-0"
        >
          <VBtn
            variant="text"
            size="small"
            class="px-0"
            data-test="shift-more"
            :prepend-icon="shiftMoreOpen || shiftFormData.schedule_template_id || shiftFormData.notes ? 'tabler-chevron-up' : 'tabler-chevron-down'"
            @click="shiftMoreOpen = !shiftMoreOpen"
          >
            {{ $t('timeSpace.moreOptions') }}
          </VBtn>
        </VCol>
        <template v-if="shiftMoreOpen || shiftFormData.schedule_template_id || shiftFormData.notes">
          <VCol cols="12">
            <AppSelect
              v-model="shiftFormData.schedule_template_id"
              :items="templateItems"
              :label="$t('planning.fields.template')"
              clearable
              :hint="$t('planning.fields.templateHint')"
              persistent-hint
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="shiftFormData.notes"
              :label="$t('planning.fields.notes')"
              type="textarea"
              rows="2"
            />
          </VCol>
        </template>
        <VCol cols="12">
          <div class="app-drawer-actions">
            <VBtn
              variant="outlined"
              @click="isShiftDrawerOpen = false"
            >
              {{ $t('common.cancel') }}
            </VBtn>
            <VBtn
              v-if="isShiftEditMode"
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-copy"
              data-test="shift-duplicate"
              @click="duplicateFromEdit"
            >
              {{ $t('timeSpace.duplicate') }}
            </VBtn>
            <VBtn
              type="submit"
              color="primary"
              data-test="shift-submit"
              :loading="shiftFormLoading"
            >
              {{ isShiftEditMode ? $t('common.save') : $t('common.create') }}
            </VBtn>
          </div>
        </VCol>
      </VRow>
    </VForm>
  </AppDrawer>

  <!-- Bulk Create Drawer -->
  <VNavigationDrawer
    v-model="isBulkDrawerOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="drawerWidth"
  >
    <div class="d-flex align-center pa-4">
      <h5 class="text-h5 flex-grow-1">
        {{ $t('planning.bulkCreate') }}
      </h5>
      <VBtn
        :aria-label="$t('common.close')"
        icon
        variant="text"
        size="small"
        @click="isBulkDrawerOpen = false"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>

    <VDivider />

    <div class="pa-4">
      <VAlert
        type="info"
        variant="tonal"
        class="mb-4"
      >
        {{ $t('planning.bulkHint') }}
      </VAlert>
      <VForm @submit.prevent="submitBulk">
        <VRow>
          <VCol cols="12">
            <AppSelect
              v-model="bulkFormData.schedule_template_id"
              :items="templateItems"
              :label="$t('planning.fields.template')"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="12">
            <AppAutocomplete
              v-model="bulkFormData.employee_ids"
              :items="employeeItems"
              :label="$t('planning.fields.employees')"
              :rules="[v => (v && v.length > 0) || $t('validation.required')]"
              multiple
              chips
              closable-chips
            />
          </VCol>
          <VCol cols="6">
            <AppDateField
              v-model="bulkFormData.date_from"
              :label="$t('planning.fields.dateFrom')"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="6">
            <AppDateField
              v-model="bulkFormData.date_to"
              :min="bulkFormData.date_from || null"
              :label="$t('planning.fields.dateTo')"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="bulkFormData.work_location_id"
              :items="locationItems"
              :label="$t('planning.fields.location')"
              clearable
            />
          </VCol>
          <VCol cols="12">
            <div class="d-flex gap-3 justify-end">
              <VBtn
                variant="outlined"
                @click="isBulkDrawerOpen = false"
              >
                {{ $t('common.cancel') }}
              </VBtn>
              <VBtn
                type="submit"
                color="primary"
                :loading="bulkFormLoading"
              >
                {{ $t('common.create') }}
              </VBtn>
            </div>
          </VCol>
        </VRow>
      </VForm>
    </div>
  </VNavigationDrawer>
</template>
