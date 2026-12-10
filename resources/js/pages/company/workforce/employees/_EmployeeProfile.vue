<script setup>
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { useCan } from '@/composables/useCan'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  employee: { type: Object, required: true },
  // W-HR-UX-7 (P3) — compteur-signal : chaque incrément (depuis « Modifier » de l'en-tête) ouvre
  // directement le formulaire d'édition, sans exiger un 2ᵉ clic « Modifier » dans l'onglet.
  editSignal: { type: Number, default: 0 },
  // ADR-818 (chantier B) : dans la fiche personne, l'identité a son propre formulaire (section Identité) ;
  // ne pas la redemander ici (un sujet = un formulaire). Hors fiche, comportement inchangé.
  withIdentity: { type: Boolean, default: true },
  // ADR-962.14 (C-024 P1) — in the person file the server capability `edit_hr` (right AND perimeter) decides ;
  // null = legacy page, the right alone as before
  canEdit: { type: Boolean, default: null },
  // ADR-962.67 — correcting a wrong position under an active contract (contracts right, reason required)
  canCorrectPosition: { type: Boolean, default: false },
})

// Load departments/roles/employees for edit dropdowns
onMounted(() => {
  store.fetchDepartments()
  store.fetchJobRoles()
  store.fetchEmployees({ perPage: 200 })
})

const { can } = useCan()
const { toast } = useAppToast()
const canManage = computed(() => props.canEdit ?? can('workforce.manage'))

const emit = defineEmits(['updated', 'change-position'])

// ADR-962.67 — under an active principal contract a promotion is a dated amendment ; the direct edit only corrects
// a wrong entry (reason, audited ; the signed contract is not changed — said after saving)
const underContract = computed(() => (props.employee.contracts || []).some(c => c.is_current && c.status === 'active'))
const correcting = ref(false)
const correctionReason = ref('')
const positionErrors = ref([])
const positionLocked = computed(() => underContract.value && !correcting.value)

const { t, locale } = useI18n()
const store = useEmployeesStore()

const isEditing = ref(false)
const formLoading = ref(false)
const formData = ref({})

const departmentItems = computed(() =>
  store.departments.map(d => ({ title: d.name, value: d.id })),
)

const jobRoleItems = computed(() =>
  store.jobRoles.map(r => ({ title: r.title, value: r.id })),
)

// ADR-817 (D17) : responsables = salariés actifs (ni sortis, ni en cours d'embauche) ; le responsable actuel reste listé.
const managerItems = computed(() =>
  store.employees
    .filter(e => e.id !== props.employee.id)
    .filter(e => e.id === props.employee.manager_id || (e.status !== 'terminated' && e.employment_status !== 'preparatory' && !e.preparatory_at))
    .map(e => ({ title: `${e.first_name} ${e.last_name}`, value: e.id })),
)

const startEdit = () => {
  formData.value = {
    first_name: props.employee.first_name,
    last_name: props.employee.last_name,
    email: props.employee.email || '',
    phone: props.employee.phone || '',
    employee_number: props.employee.employee_number || '',
    department_id: props.employee.department_id || null,
    job_role_id: props.employee.job_role_id || null,
    manager_id: props.employee.manager_id || null,
  }
  correcting.value = false
  correctionReason.value = ''
  positionErrors.value = []
  isEditing.value = true
}

const cancelEdit = () => {
  isEditing.value = false
}

// Ouverture directe du formulaire quand l'en-tête déclenche « Modifier » (si autorisé).
// immediate: le VWindowItem est rendu paresseusement → le composant monte APRÈS l'incrément du
// signal (déclenché avant le changement d'onglet) ; immediate rejoue la valeur courante au montage.
watch(() => props.editSignal, v => { if (v && canManage.value) startEdit() }, { immediate: true })

const saveProfile = async () => {
  formLoading.value = true
  try {
    const body = { ...formData.value }
    const positionChanged = (body.job_role_id || null) !== (props.employee.job_role_id || null)
    if (underContract.value && !positionChanged) delete body.job_role_id
    if (underContract.value && positionChanged) body.correction_reason = correctionReason.value
    positionErrors.value = []

    const saved = await store.updateEmployee(props.employee.id, body)

    isEditing.value = false
    emit('updated')
    if (saved?.position_correction?.contract_document_to_review) toast(t('positionChange.correctedContractNote'), 'warning')
  }
  catch (e) {
    positionErrors.value = e?.data?.errors?.correction_reason || (e?.data?.code === 'position_change_needs_amendment' ? [e.data.message] : [])
    if (!positionErrors.value.length) toast(e?.data?.message || t('common.error'), 'error')
  }
  finally {
    formLoading.value = false
  }
}

const formatDate = d => d ? new Date(d).toLocaleDateString(locale.value) : '—'
</script>

<template>
  <div>
    <div class="d-flex align-center justify-space-between mb-4">
      <h6 class="text-h6">
        {{ withIdentity ? $t('employees.profile.title') : $t('employees.profile.employmentInfo') }}
      </h6>
      <VBtn
        v-if="!isEditing && canManage"
        variant="text"
        prepend-icon="tabler-edit"
        size="small"
        data-test="employment-edit"
        @click="startEdit"
      >
        {{ $t('common.edit') }}
      </VBtn>
      <!-- ADR-962.19 — read-only reader : one discreet line, no disabled button, no alert -->
      <span
        v-else-if="!isEditing && canEdit === false"
        class="text-caption text-medium-emphasis"
        data-test="employment-read-only"
      >{{ $t('employees.profile.readOnlyNote') }}</span>
    </div>

    <!-- Display mode -->
    <VRow v-if="!isEditing">
      <VCol
        v-if="withIdentity"
        cols="12"
        md="6"
      >
        <VCard variant="outlined">
          <VCardTitle class="text-subtitle-1">
            {{ $t('employees.profile.personalInfo') }}
          </VCardTitle>
          <VCardText>
            <VList
              density="compact"
              class="pa-0"
            >
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-user"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.firstName') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.first_name }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-user"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.lastName') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.last_name }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-mail"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.email') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.email || '—' }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-phone"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.phone') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.phone || '—' }}
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        :md="withIdentity ? 6 : 12"
      >
        <VCard variant="outlined">
          <VCardTitle class="text-subtitle-1">
            {{ $t('employees.profile.employmentInfo') }}
          </VCardTitle>
          <VCardText>
            <VList
              density="compact"
              class="pa-0"
            >
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-id"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.employeeNumber') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.employee_number || '—' }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-calendar"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.hireDate') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ formatDate(employee.hire_date) }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem v-if="employee.termination_date">
                <template #prepend>
                  <VIcon
                    icon="tabler-calendar-off"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.terminationDate') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ formatDate(employee.termination_date) }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-building"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.department') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.department?.name || '—' }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-briefcase"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.jobRole') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  {{ employee.job_role?.title || '—' }}
                </VListItemSubtitle>
              </VListItem>
              <VListItem>
                <template #prepend>
                  <VIcon
                    icon="tabler-user-check"
                    size="20"
                    class="me-3"
                  />
                </template>
                <VListItemTitle class="text-body-2 text-medium-emphasis">
                  {{ $t('employees.fields.manager') }}
                </VListItemTitle>
                <VListItemSubtitle class="text-body-1">
                  <template v-if="employee.manager">
                    {{ employee.manager.first_name }} {{ employee.manager.last_name }}
                  </template>
                  <template v-else>
                    —
                  </template>
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Edit mode -->
    <VCard
      v-else
      variant="outlined"
    >
      <VCardText>
        <VForm @submit.prevent="saveProfile">
          <VRow>
            <VCol
              v-if="withIdentity"
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="formData.first_name"
                :label="$t('employees.fields.firstName')"
                :rules="[v => !!v || $t('validation.required')]"
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              v-if="withIdentity"
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="formData.last_name"
                :label="$t('employees.fields.lastName')"
                :rules="[v => !!v || $t('validation.required')]"
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              v-if="withIdentity"
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="formData.email"
                :label="$t('employees.fields.email')"
                type="email"
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              v-if="withIdentity"
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="formData.phone"
                :label="$t('employees.fields.phone')"
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="formData.employee_number"
                :label="$t('employees.fields.employeeNumber')"
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="formData.department_id"
                :items="departmentItems"
                :label="$t('employees.fields.department')"
                clearable
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="formData.job_role_id"
                data-test="employment-job-role"
                :items="jobRoleItems"
                :label="$t('employees.fields.jobRole')"
                clearable
                :disabled="!canManage || positionLocked"
                :hint="positionLocked ? t('positionChange.lockedHint') : ''"
                persistent-hint
                :error-messages="correcting ? [] : positionErrors"
              />
              <div
                v-if="underContract && canManage"
                class="d-flex flex-wrap gap-2 mt-2"
                data-test="employment-position-actions"
              >
                <VBtn
                  size="small"
                  variant="tonal"
                  prepend-icon="tabler-file-pencil"
                  data-test="employment-change-position"
                  @click="emit('change-position')"
                >
                  {{ t('positionChange.byAmendment') }}
                </VBtn>
                <VBtn
                  v-if="canCorrectPosition && !correcting"
                  size="small"
                  variant="text"
                  data-test="employment-correct-position"
                  @click="correcting = true"
                >
                  {{ t('positionChange.correct') }}
                </VBtn>
              </div>
              <AppTextField
                v-if="correcting"
                v-model="correctionReason"
                class="mt-3"
                :label="`${t('positionChange.reason')} *`"
                :hint="t('positionChange.reasonHint')"
                persistent-hint
                :error-messages="positionErrors"
                data-test="employment-correction-reason"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppAutocomplete
                v-model="formData.manager_id"
                :items="managerItems"
                :label="$t('employees.fields.manager')"
                clearable
                :disabled="!canManage"
              />
            </VCol>
            <VCol
              v-if="canManage"
              cols="12"
            >
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="cancelEdit"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  data-test="employment-save"
                  color="primary"
                  :loading="formLoading"
                >
                  {{ $t('common.save') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </VCardText>
    </VCard>
  </div>
</template>
