<script setup>
import DynamicFormRenderer from '@/core/components/DynamicFormRenderer.vue'

const props = defineProps({
  // ADR-867 : champs projetés depuis la source canonique (lecture seule, gérés ailleurs)
  readonlyCodes: {
    type: Array,
    default: () => [],
  },
  member: {
    type: Object,
    default: null,
  },
  baseFields: {
    type: Object,
    default: () => ({}),
  },
  dynamicFields: {
    type: Array,
    default: () => [],
  },
  profileCompleteness: {
    type: Object,
    default: () => ({ filled: 0, total: 0, complete: true }),
  },
  editable: {
    type: Boolean,
    default: false,
  },
  loading: {
    type: Boolean,
    default: false,
  },
  // ADR-894.1 — the person file manages the ACCESS role in its « Accès & autorisations » section : no second editor here
  showRole: { type: Boolean, default: true },
  companyRoles: {
    type: Array,
    default: () => [],
  },

  // ADR-768 : identité GLOBALE partagée avec une autre entreprise → nom non modifiable d'ici
  // (GlobalIdentityPolicy côté serveur) ; les champs propres à l'entreprise restent éditables.
  lockName: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['save', 'role-change'])

const { t } = useI18n()

const form = ref({
  first_name: '',
  last_name: '',
  company_role_id: null,
})

const dynamicForm = ref({})
const isSaving = ref(false)

const roleOptions = computed(() =>
  props.companyRoles.map(r => ({ title: r.name, value: r.id })),
)

// ADR-168: group dynamic fields by category
const fieldsByCategory = computed(() => {
  const groups = { base: [], hr: [], domain: [] }

  for (const field of props.dynamicFields) {
    const cat = field.category || 'base'
    if (groups[cat])
      groups[cat].push(field)
    else
      groups.base.push(field)
  }

  return groups
})

watch(
  () => [props.baseFields, props.member],
  () => {
    form.value.first_name = props.baseFields?.first_name || ''
    form.value.last_name = props.baseFields?.last_name || ''
    form.value.company_role_id = props.member?.company_role?.id || null
  },
  { immediate: true },
)

// Snapshot the loaded dynamic values so an update can submit ONLY what the user changed
// (ANO-012: sending every field re-triggered required-validation of untouched empty fields,
// making a simple role change impossible for members with an incomplete profile).
const initialDynamic = ref({})

watch(
  () => props.dynamicFields,
  fields => {
    const df = {}
    for (const field of fields || []) {
      df[field.code] = field.value ?? null
    }
    dynamicForm.value = df
    initialDynamic.value = { ...df }
  },
  { immediate: true },
)

// ADR-164: Emit role-change when user picks a different role
const initialRoleSet = ref(false)

watch(() => form.value.company_role_id, (newId, oldId) => {
  if (!initialRoleSet.value) {
    initialRoleSet.value = true

    return
  }
  if (newId !== oldId) {
    emit('role-change', newId)
  }
})

const handleSave = () => {
  const payload = {
    first_name: form.value.first_name,
    last_name: form.value.last_name,
  }

  // Send company_role_id if it changed
  const currentRoleId = props.member?.company_role?.id || null
  if (form.value.company_role_id !== currentRoleId) {
    payload.company_role_id = form.value.company_role_id
  }

  // Only submit dynamic fields the user actually changed — a partial update must not
  // re-validate (and thus require) untouched fields that happen to be empty (ANO-012).
  if (props.dynamicFields.length > 0) {
    const changed = {}
    for (const [code, value] of Object.entries(dynamicForm.value)) {
      if (props.readonlyCodes.includes(code)) continue
      if (value !== (initialDynamic.value[code] ?? null)) changed[code] = value
    }
    if (Object.keys(changed).length > 0) payload.dynamic_fields = changed
  }

  emit('save', payload)
}
</script>

<template>
  <VForm @submit.prevent="handleSave">
    <VRow>
      <!-- ADR-168b: profile completeness indicator -->
      <VCol
        v-if="!profileCompleteness.complete"
        cols="12"
      >
        <VAlert
          type="warning"
          variant="tonal"
        >
          {{ t('fields.profileIncomplete', { filled: profileCompleteness.filled, total: profileCompleteness.total }) }}
        </VAlert>
      </VCol>
      <VCol
        v-else-if="profileCompleteness.total > 0"
        cols="12"
      >
        <VChip
          color="success"
          variant="tonal"
          size="small"
        >
          {{ t('fields.profileComplete') }}
        </VChip>
      </VCol>

      <!-- Base fields -->
      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          v-model="form.first_name"
          :label="t('members.firstName')"
          :placeholder="t('members.firstName')"
          :disabled="!editable || lockName"
        />
      </VCol>
      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          v-model="form.last_name"
          :label="t('members.lastName')"
          :placeholder="t('members.lastName')"
          :disabled="!editable || lockName"
        />
      </VCol>

      <!-- Email (always readonly) -->
      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="baseFields?.email || ''"
          :label="t('common.email')"
          disabled
        />
      </VCol>

      <!-- Role -->
      <VCol
        v-if="showRole"
        cols="12"
        md="6"
      >
        <AppSelect
          v-if="editable && !member?._isProtected"
          v-model="form.company_role_id"
          data-test="member-profile-role"
          :label="t('members.role')"
          :items="roleOptions"
          clearable
          :placeholder="t('members.noRole')"
        />
        <AppTextField
          v-else
          :model-value="member?.company_role?.name || member?.role || ''"
          :label="t('members.role')"
          disabled
          class="text-capitalize"
        />
      </VCol>

      <!-- Dynamic fields grouped by category (ADR-168) -->
      <template v-if="dynamicFields.length && !loading">
        <template
          v-for="cat in ['base', 'hr', 'domain']"
          :key="cat"
        >
          <template v-if="fieldsByCategory[cat]?.length">
            <VCol cols="12">
              <VDivider />
            </VCol>
            <VCol cols="12">
              <h6 class="text-h6">
                {{ t(`fields.category.${cat}`) }}
              </h6>
            </VCol>
            <DynamicFormRenderer
              v-model="dynamicForm"
              :fields="fieldsByCategory[cat]"
              :disabled="!editable"
              :readonly-codes="readonlyCodes"
              :readonly-hint="t('fields.managedCanonical')"
            />
          </template>
        </template>
      </template>

      <VCol
        v-if="loading"
        cols="12"
      >
        <VProgressLinear indeterminate />
      </VCol>

      <!-- Save button -->
      <VCol
        v-if="editable"
        cols="12"
      >
        <VBtn
          type="submit"
          data-test="member-profile-save"
          :loading="isSaving"
        >
          {{ t('common.saveChanges') }}
        </VBtn>
      </VCol>
    </VRow>
  </VForm>
</template>
