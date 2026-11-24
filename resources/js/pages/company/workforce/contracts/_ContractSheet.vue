<script setup>
// ADR-894 (Lot 4) — « Fiche contrat » opened from the contract registry, without leaving it : the SAME components as the
// person file (EmployeeContract : the principal contract, its states and actions ; EmployeeAmendments : conditions at a
// date, versions, amendments → document → signature). No second engine, no second editor ; the full file is one click away.
import AppDrawer from '@/components/app/AppDrawer.vue'
import EmployeeContract from '@/pages/company/workforce/employees/_EmployeeContract.vue'
import EmployeeAmendments from '@/pages/company/workforce/employees/_EmployeeAmendments.vue'
import { $api } from '@/utils/api'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  item: { type: Object, default: null }, // registry row : employee_id, person_ref, employee_name…
})

const emit = defineEmits(['update:modelValue', 'changed'])
const { t } = useI18n()

const employee = ref(null)
const failed = ref(false)
async function load() {
  if (!props.item?.employee_id) return
  failed.value = false
  try { employee.value = await $api(`/workforce/employees/${props.item.employee_id}`) }
  catch { failed.value = true }
}
watch(() => [props.modelValue, props.item?.employee_id], ([open]) => { if (open) { employee.value = null; load() } }, { immediate: true })

const updated = async () => { await load(); emit('changed') }
const name = computed(() => props.item?.employee_name || [employee.value?.first_name, employee.value?.last_name].filter(Boolean).join(' '))
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="t('contractSheet.title', { name })"
    :subtitle="t('contractSheet.subtitle')"
    :width="760"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <div data-test="contract-sheet">
      <div class="d-flex justify-end mb-3">
        <VBtn
          v-if="item?.person_ref"
          variant="text"
          size="small"
          append-icon="tabler-arrow-right"
          :to="{ name: 'company-people-person-ref', params: { personRef: item.person_ref, tab: 'contract' } }"
          data-test="contract-sheet-open-file"
        >
          {{ t('contractSheet.openFile') }}
        </VBtn>
      </div>
      <VAlert
        v-if="failed"
        type="error"
        variant="tonal"
      >
        {{ t('common.error') }}
      </VAlert>
      <template v-else-if="employee">
        <EmployeeContract
          :employee="employee"
          @updated="updated"
        />
        <EmployeeAmendments
          :employee="employee"
          class="mt-4"
          @updated="updated"
        />
      </template>
      <VSkeletonLoader
        v-else
        type="article, list-item-three-line"
      />
    </div>
  </AppDrawer>
</template>
