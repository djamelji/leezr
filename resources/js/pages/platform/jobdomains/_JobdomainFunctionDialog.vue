<script setup>
// MF-5 — the JOB FUNCTION of a professional role (title, department, classification, staff group, activities, the
// information and documents asked) : one dialog, opened from the role sheet. The main access is chosen on the role itself,
// never here (an access change never touches the function nor its contract).
const props = defineProps({
  function: { type: Object, default: null }, // the function being edited (a copy is edited)
  isNew: { type: Boolean, default: false },
  options: { type: Object, required: true }, // categories, activities, documents, fields
  departments: { type: Array, default: () => [] },
})
const emit = defineEmits(['apply', 'close'])
const { t, te } = useI18n()
const edit = ref(null)
watch(() => props.function, f => { edit.value = f ? { index: props.isNew ? null : 0, f: JSON.parse(JSON.stringify(f)) } : null }, { immediate: true })

const toggleReq = (kind, code) => {
  const r = edit.value.f.requirements
  const i = r.findIndex(x => x.kind === kind && x.code === code)
  i >= 0 ? r.splice(i, 1) : r.push({ kind, code, level: 'default' })
}
const hasReq = (kind, code) => edit.value.f.requirements.some(x => x.kind === kind && x.code === code)
const categoryLabel = c => (c ? (te(`jdFunctions.category.${c}`) ? t(`jdFunctions.category.${c}`) : ((props.options?.categories || []).find(x => x.key === c)?.label || c)) : '')
const categoryItems = computed(() => [...new Set(['ouvrier', 'employe', 'agent_maitrise', 'cadre', ...(props.options?.categories || []).map(c => c.key)])]
  .map(k => ({ value: k, title: categoryLabel(k) })))
</script>

<template>
  <!-- one function : its profile and requirements, in a dialog of the same page -->
  <VDialog
    :model-value="!!edit"
    max-width="760"
    scrollable
    @update:model-value="v => { if (!v) emit('close') }"
  >
    <VCard
      v-if="edit"
      :title="edit.index === null ? t('jdFunctions.add') : edit.f.title"
      data-test="jd-function-dialog"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="8"
          >
            <AppTextField
              v-model="edit.f.title"
              :label="t('jdFunctions.f.title')"
              data-test="jd-function-title"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="edit.f.department_key"
              :items="departments.map(d => ({ value: d.key, title: d.name }))"
              :label="t('jdFunctions.f.department')"
              clearable
              data-test="jd-function-department"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppCombobox
              v-model="edit.f.category"
              :items="categoryItems"
              :return-object="false"
              :label="t('jdFunctions.f.category')"
              data-test="jd-function-category"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="edit.f.coefficient"
              :label="t('jdFunctions.f.coefficient')"
              data-test="jd-function-coefficient"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="edit.f.staff_group"
              :items="[{ value: null, title: '—' }, { value: 'roulant', title: t('popc.values.roulant') }, { value: 'sedentaire', title: t('popc.values.sedentaire') }]"
              :label="t('popc.keys.staff_group')"
              data-test="jd-function-staff"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="edit.f.sub_sector"
              :label="t('jdFunctions.f.subSector')"
            />
          </VCol>
          <VCol cols="12">
            <div class="text-overline">
              {{ t('jdFunctions.f.activities') }}
            </div>
            <VChipGroup
              v-model="edit.f.activities"
              multiple
              column
            >
              <VChip
                v-for="a in options.activities"
                :key="a"
                :value="a"
                filter
                label
              >
                {{ te(`jdFunctions.activity.${a}`) ? t(`jdFunctions.activity.${a}`) : a }}
              </VChip>
            </VChipGroup>
          </VCol>
          <VCol cols="12">
            <div class="text-overline">
              {{ t('jdFunctions.f.documents') }}
            </div>
            <div class="d-flex flex-wrap gap-1 mb-3">
              <VChip
                v-for="d in options.documents"
                :key="d.code"
                size="small"
                label
                :variant="hasReq('document', d.code) ? 'flat' : 'outlined'"
                :color="hasReq('document', d.code) ? 'primary' : undefined"
                :data-test="`jd-function-doc-${d.code}`"
                @click="toggleReq('document', d.code)"
              >
                {{ te(`documents.type.${d.code}`) ? t(`documents.type.${d.code}`) : d.label }}
              </VChip>
            </div>
            <div class="text-overline">
              {{ t('jdFunctions.f.fields') }}
            </div>
            <AppAutocomplete
              :model-value="edit.f.requirements.filter(r => r.kind === 'field').map(r => r.code)"
              :items="options.fields.map(f => ({ value: f.code, title: f.label }))"
              multiple
              chips
              closable-chips
              :label="t('jdFunctions.f.fieldsHint')"
              @update:model-value="codes => { edit.f.requirements = [...edit.f.requirements.filter(r => r.kind !== 'field'), ...codes.map(c => ({ kind: 'field', code: c, level: 'default' }))] }"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="emit('close')"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!edit.f.title || edit.f.title.length < 2"
          data-test="jd-function-apply"
          @click="emit('apply', edit.f)"
        >
          {{ t('common.apply') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
