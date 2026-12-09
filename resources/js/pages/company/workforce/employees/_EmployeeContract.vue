<script setup>
import AppDrawer from '@/components/app/AppDrawer.vue'
import { $api } from '@/utils/api'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import StatusChip from '@/core/components/StatusChip.vue'
import { useCan } from '@/composables/useCan'
import AppMoneyField from '@/components/AppMoneyField.vue'
import RegulatoryContextCard from './_RegulatoryContextCard.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useAuthStore } from '@/core/stores/auth'

const props = defineProps({
  employee: { type: Object, required: true },
  // ADR-962.17 — in the person file the server capability `manage_contracts` (right AND perimeter) ; null = the right alone
  canManage: { type: Boolean, default: null },
})

const emit = defineEmits(['updated'])

// ADR-950.1 (B) — opened from outside (integration step, refused shift `?do=add-contract`) ; after activation, back to
// the page that asked for it (`?return=`, an internal path only)
const addOpen = defineModel('addOpen', { type: Boolean, default: false })
const route = useRoute()
const router = useRouter()

const { t, locale } = useI18n()
const { can } = useCan()
const canContracts = computed(() => props.canManage ?? can('workforce.contracts'))
const store = useEmployeesStore()
const { toast } = useAppToast()

const contracts = computed(() => props.employee.contracts || [])
const currentContract = computed(() => contracts.value.find(c => c.is_current))
const otherContracts = computed(() => contracts.value.filter(c => c !== currentContract.value))

// ── Create contract drawer ─────────────
const isDrawerOpen = ref(false)
const formLoading = ref(false)
const formData = ref({
  contract_type: 'cdi',
  work_model_key: 'horaire',
  weekly_hours: 35,
  start_date: '',
  convention_collective_id: null,
  compensation_type: 'monthly',
  base_salary_cents: null,
  hourly_rate_cents: null,
  daily_rate_cents: null,
  // C2 (ADR-907) — regime, classification, establishment : entered once, here ; changed later by amendment
  time_basis: 'full_time',
  forfait_days: null,
  forfait_reference_start: '', forfait_hours_volume: null, forfait_hours_period: null, // Lot 4
  professional_category: '',
  classification_coefficient: '',
  classification: '',
  establishment_id: null,
  category_ref_id: null, // C2.1 — normalized category (what conventional populations target)
  convention_exception_reason: '',
  part_time_derogation: '', // ADR-928
  end_date: '', cdd_reason: '', // ADR-934
})

// C2 — what the form offers : establishments (primary preselected), the company's confirmed convention (default :
// the contract follows it, nothing copied), the categories already in use (no re-typing)
const options = ref({ establishments: [], company_convention: null, categories_in_use: [] })
async function loadOptions() {
  try {
    options.value = (await $api(`/workforce/employees/${props.employee.id}/regulatory-context`)).options
    if (!formData.value.establishment_id)
      formData.value.establishment_id = options.value.establishments.find(e => e.is_primary)?.id ?? options.value.establishments[0]?.id ?? null
    // ADR-959 — never re-ask what the position already says : its category (and coefficient) are proposed, the person keeps the choice
    const prof = options.value.position_profile || {}
    const catRef = prof.category ? (options.value.category_refs || []).find(c => c.key === prof.category) : null
    if (catRef && !formData.value.category_ref_id) {
      formData.value.category_ref_id = catRef.id
      if (!formData.value.professional_category)
        formData.value.professional_category = catRef.label
    }
    if (prof.coefficient && !formData.value.classification_coefficient)
      formData.value.classification_coefficient = String(prof.coefficient)
  }
  catch { /* the form still works without proposals */ }
}
const establishmentItems = computed(() => options.value.establishments.map(e => ({ value: e.id, title: e.is_primary ? `${e.name} · ${t('c2.primary')}` : e.name })))
const conventionItems = computed(() => {
  const cc = options.value.company_convention
  const own = { value: null, title: cc?.id ? t('c2.conventionOfCompany', { name: `${cc.name} (IDCC ${cc.idcc})` }) : (cc?.confirmed ? t('c2.conventionCompanyNone') : t('c2.conventionNoneConfirmed')) }

  return [own, ...store.conventions.filter(c => c.id !== cc?.id).map(c => ({ value: c.id, title: t('c2.conventionOther', { name: `${c.short_name} (IDCC ${c.idcc})` }) }))]
})
const categoryRefItems = computed(() => (options.value.category_refs || []).map(c => ({ value: c.id, title: c.label })))
// C2.1 — the free text may match a published category : proposed, the person keeps the choice
watch(() => formData.value.professional_category, v => {
  if (formData.value.category_ref_id || !v)
    return
  const m = (options.value.category_refs || []).find(c => c.label.toLowerCase() === String(v).trim().toLowerCase())
  if (m)
    formData.value.category_ref_id = m.id
})
const timeBasisItems = computed(() => ['full_time', 'part_time'].map(v => ({ value: v, title: t(`c2.timeBasis.${v}`) })))

// W-HR-UX-1 — anti-ressaisie : préremplir la date de début du contrat avec la date d'embauche déjà saisie.
watch(isDrawerOpen, v => {
  if (v && !formData.value.start_date && props.employee?.hire_date)
    formData.value.start_date = props.employee.hire_date
  if (v)
    loadOptions()
})
// ADR-950.1 (B) — declared AFTER the prefill watcher : opening from outside also prefills the start date and loads the options
watch(isDrawerOpen, v => { if (!v) addOpen.value = false })

// ADR-962.20 (C-024 P5) — an establishment is a company setting : created in its ONE form (Réglages › Organisation),
// never here. The contract being typed is kept for this tab only, and given back on return with the new establishment
// selected (`?establishment=`). Offered only to whoever may create one (`workforce.manage`, the server rule).
const canCreateEstablishment = computed(() => can('workforce.manage'))
// isolated per user, company and person : another account, company or file never gets this draft back
const auth = useAuthStore()
const draftKey = () => `leezr.contract-draft.${auth.user?.id}.${auth.currentCompanyId}.${props.employee.id}`
function createEstablishment() {
  sessionStorage.setItem(draftKey(), JSON.stringify({ at: Date.now(), form: formData.value }))
  const { establishment: _, ...query } = route.query
  const back = router.resolve({ path: route.path, query: { ...query, do: 'add-contract' } }).fullPath
  router.push({ path: '/company/workforce/organization/establishments', query: { create: '1', return: back } })
}
watch(isDrawerOpen, v => {
  if (!v) return
  let draft = null
  try { draft = JSON.parse(sessionStorage.getItem(draftKey()) || 'null') } catch { draft = null }
  sessionStorage.removeItem(draftKey())
  if (draft && Date.now() - draft.at < 3600_000) formData.value = { ...formData.value, ...draft.form }
  // the establishment just created (the address may have been rewritten while the file opened its section)
  const created = route.query.establishment || sessionStorage.getItem('leezr.created-establishment')
  sessionStorage.removeItem('leezr.created-establishment')
  if (created && draft) formData.value.establishment_id = Number(created)
  if (route.query.establishment) {
    const { establishment: _, ...query } = route.query
    router.replace({ query })
  }
})
// rights checked when the form opens (also on return from another page), not only when leaving : no right, no form
watch(addOpen, v => { if (v && canContracts.value) isDrawerOpen.value = true; else if (v) addOpen.value = false }, { immediate: true })

const allCompensationTypes = [
  { title: t('employees.compensationTypes.monthly'), value: 'monthly' },
  { title: t('employees.compensationTypes.hourly'), value: 'hourly' },
  { title: t('employees.compensationTypes.daily'), value: 'daily' },
  // Lot 1 — paid per act (no fixed base) ; mixed = fixed monthly base + acts (rates : Réglages › Temps › Prestations)
  { title: t('employees.compensationTypes.piece'), value: 'piece' },
  { title: t('employees.compensationTypes.mixed'), value: 'mixed' },
]

// ADR-826 : le formulaire suit le modèle de temps (même règle que le serveur) — un forfait jours ne se paie pas à
// l'heure et ne se décrit pas en heures hebdomadaires ; un forfait heures décrit son volume.
const isDaysPackage = computed(() => formData.value.work_model_key === 'forfait_jours')
const compensationTypes = computed(() => isDaysPackage.value ? allCompensationTypes.filter(c => c.value !== 'hourly') : allCompensationTypes)
const weeklyHoursLabel = computed(() => formData.value.work_model_key === 'forfait_heures' ? t('employees.contract.packageWeeklyHours') : t('employees.contract.weeklyHours'))
watch(() => formData.value.work_model_key, m => {
  if (m === 'forfait_jours' && formData.value.compensation_type === 'hourly')
    formData.value.compensation_type = 'monthly'
})

const contractTypes = [
  { title: t('employees.contractTypes.cdi'), value: 'cdi' },
  { title: t('employees.contractTypes.cdd'), value: 'cdd' },
  { title: t('employees.contractTypes.stage'), value: 'stage' },
  { title: t('employees.contractTypes.alternance'), value: 'alternance' },
  { title: t('employees.contractTypes.freelance'), value: 'freelance' },
]

const workModelOptions = [
  { title: t('employees.workModels.horaire'), value: 'horaire' },
  { title: t('employees.workModels.forfait_jours'), value: 'forfait_jours' },
  { title: t('employees.workModels.forfait_heures'), value: 'forfait_heures' },
]

// Load conventions for the dropdown
onMounted(() => store.fetchConventions())

const contractForm = ref()
const submitContract = async (activate = true) => {
  const { valid } = await contractForm.value.validate() // C2.1 : nothing is sent while a required reason is missing
  if (!valid)
    return
  formLoading.value = true
  try {
    const created = await store.createContract(props.employee.id, formData.value)
      .catch(e => { toast(e?.data?.message || t('common.error'), 'error'); throw e })
    isDrawerOpen.value = false
    // ADR-950.1 (B) : « Créer et activer » — the server keeps every activation control ; a refused activation leaves a
    // DRAFT, said as such with its reason (never announced as a full success)
    if (activate && created?.id) {
      try {
        await store.activateContract(props.employee.id, created.id)
        toast(t('employees.contract.createdActive'), 'success')
        const back = typeof route.query.return === 'string' && route.query.return.startsWith('/') && !route.query.return.startsWith('//') ? route.query.return : null
        if (back) router.push(back)
      }
      catch (e) {
        toast(t('employees.contract.createdDraft', { reason: e?.data?.message || t('common.error') }), 'warning')
      }
    }
    // Reset form
    formData.value = { contract_type: 'cdi', work_model_key: 'horaire', weekly_hours: 35, start_date: '', convention_collective_id: null, compensation_type: 'monthly', base_salary_cents: null, hourly_rate_cents: null, daily_rate_cents: null, time_basis: 'full_time', forfait_days: null, forfait_reference_start: '', forfait_hours_volume: null, forfait_hours_period: null, professional_category: '', classification_coefficient: '', classification: '', establishment_id: null, category_ref_id: null, convention_exception_reason: '', part_time_derogation: '' }
    emit('updated')
  }
  catch { /* message affiché ci-dessus */ }
  finally {
    formLoading.value = false
  }
}

// ANO-010: a contract is created as `draft` and must be activated before the employee can
// be scheduled (shift rule I4) or paid. The backend endpoint + store action existed but no
// UI ever called them → draft contracts were a dead end. Expose an Activate action.
const activatingId = ref(null)
const activateContract = async contractId => {
  activatingId.value = contractId
  try {
    await store.activateContract(props.employee.id, contractId)
    emit('updated')
  }
  finally {
    activatingId.value = null
  }
}

// ADR-773 — un contrat en BROUILLON peut être abandonné (motif obligatoire, audité) : il n'a jamais
// pris effet, on ne l'active pas pour le clore. Un contrat en vigueur suit la fin de collaboration.
const cancelTarget = ref(null)
const cancelReason = ref('')
const cancelling = ref(false)
const cancelError = ref('')
const cancelContract = async () => {
  cancelling.value = true
  cancelError.value = ''
  try {
    await $api(`/workforce/employees/${props.employee.id}/contracts/${cancelTarget.value}/cancel`, { method: 'POST', body: { reason: cancelReason.value } })
    cancelTarget.value = null
    cancelReason.value = ''
    await store.fetchContracts(props.employee.id)
    emit('updated')
  }
  catch (e) { cancelError.value = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error') }
  finally { cancelling.value = false }
}

const formatDate = d => (d ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(String(d)) ? `${d}T00:00:00` : d).toLocaleDateString(locale.value) : '—') // ADR-894 local calendar day
const formatSalary = (cents, currency) => {
  if (!cents)
    return '—'

  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: currency || 'EUR' }).format(cents / 100)
}
</script>

<template>
  <div>
    <!-- ADR-885 — une seule entête : le titre de section de la fiche ; l'ajout est une action de la carte -->
    <div
      v-if="!currentContract"
      class="d-flex justify-end mb-2"
    >
      <VBtn
        v-if="canContracts"
        color="primary"
        data-test="contract-add"
        prepend-icon="tabler-file-plus"
        size="small"
        @click="isDrawerOpen = true"
      >
        {{ $t('employees.contract.addContract') }}
      </VBtn>
    </div>

    <!-- C2 (ADR-907) — the regulatory context at a date (regime, classification, establishment, convention) -->
    <RegulatoryContextCard
      v-if="currentContract"
      :employee="employee"
      @updated="emit('updated')"
    />

    <!-- Current Contract Card -->
    <VCard
      v-if="currentContract"
      class="mb-6"
      variant="outlined"
      color="primary"
    >
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon :icon="currentContract.status === 'draft' ? 'tabler-file-pencil' : 'tabler-file-check'" />
        <!-- ADR-894 — a draft is « in preparation », not « in force » ; it is activated or abandoned right here -->
        {{ currentContract.status === 'draft' ? $t('employees.contract.draftContract') : $t('employees.contract.currentContract') }}
        <VSpacer />
        <template v-if="currentContract.status === 'draft' && canContracts">
          <VBtn
            size="small"
            color="primary"
            variant="tonal"
            prepend-icon="tabler-player-play"
            data-test="contract-activate-current"
            @click="activateContract(currentContract.id)"
          >
            {{ $t('employees.contract.activate') }}
          </VBtn>
          <VBtn
            size="small"
            variant="text"
            color="error"
            data-test="contract-cancel-current"
            @click="cancelTarget = currentContract.id"
          >
            {{ $t('employees.contract.abandon') }}
          </VBtn>
        </template>
        <VBtn
          v-if="canContracts"
          variant="text"
          size="small"
          data-test="contract-add"
          prepend-icon="tabler-file-plus"
          @click="isDrawerOpen = true"
        >
          {{ $t('employees.contract.addContract') }}
        </VBtn>
        <StatusChip
          :status="currentContract.status"
          domain="contract"
        >
          {{ $t(`workforce.statuses.contract.${currentContract.status}`) }}
        </StatusChip>
      </VCardTitle>
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="4"
          >
            <div class="text-body-2 text-medium-emphasis">
              {{ $t('employees.contract.type') }}
            </div>
            <div class="text-body-1 font-weight-medium">
              {{ $t(`employees.contractTypes.${currentContract.contract_type}`) }}
            </div>
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <div class="text-body-2 text-medium-emphasis">
              {{ $t('employees.contract.workModel') }}
            </div>
            <div class="text-body-1">
              {{ $t(`employees.workModels.${currentContract.work_model_key}`) }} — {{ currentContract.weekly_hours }}h/{{ $t('employees.contract.week') }}
            </div>
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <div class="text-body-2 text-medium-emphasis">
              {{ $t('employees.contract.startDate') }}
            </div>
            <div class="text-body-1">
              {{ formatDate(currentContract.start_date) }}
            </div>
          </VCol>
        </VRow>

        <!-- Convention Collective -->
        <div
          v-if="currentContract.convention_collective"
          class="mt-4"
        >
          <VChip
            color="info"
            variant="tonal"
            prepend-icon="tabler-scale"
            size="small"
          >
            {{ currentContract.convention_collective.short_name }} (IDCC {{ currentContract.convention_collective.idcc }})
          </VChip>
        </div>

        <!-- Current Compensation -->
        <template v-if="currentContract.compensation_plans?.length && can('workforce.compensation_read')">
          <VDivider class="my-4" />
          <div class="text-body-2 text-medium-emphasis mb-2">
            {{ $t('employees.contract.compensation') }}
          </div>
          <div class="d-flex gap-6 flex-wrap">
            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ $t(`employees.compensationTypes.${currentContract.compensation_plans[0].compensation_type || 'monthly'}`) }}
              </div>
              <div class="text-h6">
                <template v-if="currentContract.compensation_plans[0].compensation_type === 'hourly'">
                  {{ formatSalary(currentContract.compensation_plans[0].hourly_rate_cents, currentContract.compensation_plans[0].currency) }}/h
                </template>
                <template v-else-if="currentContract.compensation_plans[0].compensation_type === 'daily'">
                  {{ formatSalary(currentContract.compensation_plans[0].daily_rate_cents, currentContract.compensation_plans[0].currency) }}/{{ $t('employees.contract.day') }}
                </template>
                <template v-else>
                  {{ formatSalary(currentContract.compensation_plans[0].base_salary_cents, currentContract.compensation_plans[0].currency) }}
                </template>
              </div>
              <div class="text-caption text-medium-emphasis">
                / {{ $t(`employees.payFrequency.${currentContract.compensation_plans[0].pay_frequency}`) }}
              </div>
            </div>
            <div v-if="currentContract.probation_end_date">
              <div class="text-body-2 text-medium-emphasis">
                {{ $t('employees.contract.probationEnd') }}
              </div>
              <div class="text-body-1">
                {{ formatDate(currentContract.probation_end_date) }}
              </div>
            </div>
          </div>
        </template>
      </VCardText>
    </VCard>

    <!-- No current contract -->
    <VAlert
      v-else
      type="warning"
      variant="tonal"
      class="mb-6"
    >
      {{ $t('employees.contract.noCurrentContract') }}
    </VAlert>

    <!-- ADR-885 — les AUTRES contrats seulement (brouillons, précédents) : le contrat en cours n'est plus répété -->
    <VCard
      v-if="otherContracts.length > 0"
      variant="outlined"
      class="mb-2"
    >
      <VCardTitle class="text-subtitle-1">
        {{ $t('employees.contract.otherContracts') }}
      </VCardTitle>
      <VCardText>
        <VTimeline
          density="compact"
          side="end"
          truncate-line="both"
        >
          <VTimelineItem
            v-for="contract in otherContracts"
            :key="contract.id"
            :dot-color="contract.is_current ? 'primary' : 'secondary'"
            size="small"
          >
            <div class="d-flex align-center gap-2 flex-wrap">
              <VChip
                :color="contract.is_current ? 'primary' : 'default'"
                size="small"
                variant="tonal"
              >
                {{ $t(`employees.contractTypes.${contract.contract_type}`) }}
              </VChip>
              <StatusChip
                :status="contract.status"
                domain="contract"
                size="x-small"
              >
                {{ $t(`workforce.statuses.contract.${contract.status}`) }}
              </StatusChip>
              <span class="text-body-2 text-medium-emphasis">
                {{ formatDate(contract.start_date) }}
                <template v-if="contract.end_date"> → {{ formatDate(contract.end_date) }}</template>
              </span>
              <VChip
                v-if="contract.convention_collective"
                size="x-small"
                color="info"
                variant="tonal"
              >
                IDCC {{ contract.convention_collective.idcc }}
              </VChip>
              <VSpacer />
              <VBtn
                v-if="contract.status === 'draft' && canContracts"
                data-test="contract-activate"
                color="success"
                size="x-small"
                variant="tonal"
                prepend-icon="tabler-circle-check"
                :loading="activatingId === contract.id"
                @click="activateContract(contract.id)"
              >
                {{ $t('employees.contract.activate') }}
              </VBtn>
              <VBtn
                v-if="contract.status === 'draft' && canContracts"
                data-test="contract-cancel"
                color="secondary"
                size="x-small"
                variant="text"
                class="ms-1"
                @click="cancelTarget = contract.id"
              >
                {{ $t('employees.contract.abandon') }}
              </VBtn>
            </div>
          </VTimelineItem>
        </VTimeline>
      </VCardText>
    </VCard>

    <!-- Create Contract Drawer — ADR-890 : rendered at the application root (scrim over the whole page) -->
    <Teleport to=".v-application">
    <!-- ADR-894 — the Leezr drawer (ADR-890 : rendered at the root, stackable over the contract sheet) -->
    <AppDrawer
      v-model="isDrawerOpen"
      :title="$t('employees.contract.addContract')"
    >
      <div>
        <VForm
          ref="contractForm"
          @submit.prevent="submitContract(true)"
        >
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="formData.contract_type"
                :items="contractTypes"
                :label="$t('employees.contract.type')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <!-- ADR-934 : a fixed-term contract states its end and its legal reason (asked here, never invented) -->
            <VCol
              v-if="['cdd', 'stage', 'alternance'].includes(formData.contract_type)"
              cols="12"
              md="6"
            >
              <AppDateTimePicker
                v-model="formData.end_date"
                :label="$t('smartContract.var.contract_end_date')"
                data-test="contract-end-date"
              />
            </VCol>
            <VCol
              v-if="formData.contract_type === 'cdd'"
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="formData.cdd_reason"
                :label="$t('smartContract.var.contract_cdd_reason')"
                :hint="$t('smartContract.cddReasonHint')"
                persistent-hint
                data-test="contract-cdd-reason"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="formData.work_model_key"
                :items="workModelOptions"
                :label="$t('employees.contract.workModel')"
                :hint="$t(`employees.contract.workModelHint.${formData.work_model_key}`)"
                persistent-hint
                data-test="contract-work-model"
              />
            </VCol>
            <VCol
              v-if="formData.work_model_key === 'horaire'"
              cols="12"
            >
              <AppSelect
                v-model="formData.time_basis"
                :items="timeBasisItems"
                :label="$t('c2.fields.timeBasis')"
                :hint="$t('c2.hints.timeBasis')"
                persistent-hint
                data-test="contract-time-basis"
              />
            </VCol>
            <!-- ADR-928 : a part time below the legal minimum needs the employee's written reason (or the derogation) -->
            <VCol
              v-if="formData.work_model_key === 'horaire' && formData.time_basis === 'part_time'"
              cols="12"
            >
              <AppTextField
                v-model="formData.part_time_derogation"
                :label="$t('popc.partTimeDerogation')"
                :hint="$t('popc.partTimeDerogationHint')"
                persistent-hint
                data-test="contract-part-time-derogation"
              />
            </VCol>
            <VCol
              v-if="!isDaysPackage"
              cols="12"
            >
              <AppTextField
                v-model="formData.weekly_hours"
                :label="weeklyHoursLabel"
                type="number"
                data-test="contract-weekly-hours"
              />
            </VCol>
            <VCol
              v-else
              cols="12"
            >
              <AppTextField
                v-model.number="formData.forfait_days"
                :label="$t('c2.fields.forfaitDays')"
                :hint="$t('c2.hints.noLegalCheck')"
                persistent-hint
                type="number"
                data-test="contract-forfait-days"
              />
              <!-- Lot 4 — the contractual reference period of the package (from the agreement, never a legal value) -->
              <AppTextField
                v-model="formData.forfait_reference_start"
                class="mt-3"
                :label="$t('c2.fields.forfaitReferenceStart')"
                :hint="$t('c2.hints.forfaitReferenceStart')"
                persistent-hint
                placeholder="01-01"
                data-test="contract-forfait-reference"
              />
            </VCol>
            <template v-if="formData.work_model_key === 'forfait_heures'">
              <VCol cols="6">
                <AppTextField
                  v-model.number="formData.forfait_hours_volume"
                  :label="$t('c2.fields.forfaitHoursVolume')"
                  type="number"
                  data-test="contract-forfait-hours-volume"
                />
              </VCol>
              <VCol cols="6">
                <AppSelect
                  v-model="formData.forfait_hours_period"
                  :items="['week', 'month', 'year'].map(p => ({ value: p, title: $t(`tracking.period.${p}`) }))"
                  :label="$t('c2.fields.forfaitHoursPeriod')"
                  data-test="contract-forfait-hours-period"
                />
              </VCol>
            </template>
            <VCol cols="12">
              <AppDateField
                v-model="formData.start_date"
                data-test="contract-start-date"
                :label="$t('employees.contract.startDate')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="formData.establishment_id"
                :items="establishmentItems"
                :label="$t('c2.fields.establishment')"
                :hint="options.establishments.length ? $t('c2.hints.establishment') : (canCreateEstablishment ? $t('c2.hints.firstEstablishment') : $t('c2.hints.noEstablishmentAsk'))"
                persistent-hint
                data-test="contract-establishment"
              />
              <VBtn
                v-if="canCreateEstablishment"
                variant="text"
                size="small"
                class="mt-1 px-0"
                prepend-icon="tabler-building-plus"
                data-test="contract-create-establishment"
                @click="createEstablishment"
              >
                {{ options.establishments.length ? $t('c2.actions.createEstablishment') : $t('c2.actions.createFirstEstablishment') }}
              </VBtn>
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="formData.convention_collective_id"
                :items="conventionItems"
                :label="$t('employees.contract.conventionCollective')"
                :hint="$t('c2.hints.convention')"
                persistent-hint
                data-test="contract-convention"
              />
            </VCol>
            <!-- C2.1 — a convention of the contract is an exception : its reason is required (audited) -->
            <VCol
              v-if="formData.convention_collective_id"
              cols="12"
            >
              <AppTextField
                v-model="formData.convention_exception_reason"
                :label="$t('c21.exceptionReason')"
                :hint="$t('c21.exceptionHint')"
                persistent-hint
                :rules="[v => (v || '').trim().length >= 5 || $t('c21.exceptionRequired')]"
                data-test="contract-convention-reason"
              />
            </VCol>
            <!-- C2 — classification : free entry, shown « unverified » (no validated grid, D01) -->
            <VCol cols="12">
              <VDivider class="mb-2" />
              <div class="text-subtitle-1 font-weight-medium">
                {{ $t('c2.classificationSection') }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ $t('c2.hints.classification') }}
              </div>
            </VCol>
            <VCol
              cols="12"
              sm="7"
            >
              <AppCombobox
                v-model="formData.professional_category"
                :items="options.categories_in_use"
                :label="$t('c2.fields.category')"
                data-test="contract-category"
              />
            </VCol>
            <VCol
              cols="12"
              sm="5"
            >
              <AppTextField
                v-model="formData.classification_coefficient"
                :label="$t('c2.fields.coefficient')"
                data-test="contract-coefficient"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="formData.classification"
                :label="$t('c2.fields.classificationLabel')"
                data-test="contract-classification"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="formData.category_ref_id"
                :items="categoryRefItems"
                :label="$t('c21.referenceField')"
                :hint="categoryRefItems.length ? $t('c21.referenceHint') : $t('c21.ref.nonePublished')"
                persistent-hint
                clearable
                :disabled="!categoryRefItems.length"
                data-test="contract-category-ref"
              />
            </VCol>

            <!-- Compensation Section -->
            <VCol cols="12">
              <VDivider class="mb-2" />
              <div class="text-subtitle-1 font-weight-medium mb-2">
                {{ $t('employees.contract.compensationSection') }}
              </div>
            </VCol>
            <!-- ADR-767 : fixer une rémunération exige workforce.compensation_manage (contrôlé serveur) -->
            <VCol
              v-if="can('workforce.compensation_manage')"
              cols="12"
            >
              <AppSelect
                v-model="formData.compensation_type"
                :items="compensationTypes"
                :label="$t('employees.contract.compensationType')"
              />
            </VCol>
            <VCol
              v-if="can('workforce.compensation_manage') && ['monthly', 'mixed'].includes(formData.compensation_type)"
              cols="12"
            >
              <AppMoneyField
                v-model="formData.base_salary_cents"
                :label="$t('employees.contract.baseSalary')"
              />
            </VCol>
            <VCol
              v-if="can('workforce.compensation_manage') && formData.compensation_type === 'hourly'"
              cols="12"
            >
              <AppMoneyField
                v-model="formData.hourly_rate_cents"
                :label="$t('employees.contract.hourlyRate')"
              />
            </VCol>
            <VCol
              v-if="can('workforce.compensation_manage') && formData.compensation_type === 'daily'"
              cols="12"
            >
              <AppMoneyField
                v-model="formData.daily_rate_cents"
                :label="$t('employees.contract.dailyRate')"
              />
            </VCol>

            <VCol cols="12">
              <div class="app-drawer-actions">
                <VBtn
                  variant="outlined"
                  @click="isDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  variant="tonal"
                  data-test="contract-submit-draft"
                  :disabled="formLoading"
                  @click="submitContract(false)"
                >
                  {{ $t('employees.contract.saveDraft') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  data-test="contract-submit"
                  :loading="formLoading"
                >
                  {{ $t('employees.contract.createAndActivate') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </AppDrawer>
    </Teleport>

    <VDialog
      :model-value="cancelTarget !== null"
      max-width="480"
      @update:model-value="v => { if (!v) cancelTarget = null }"
    >
      <VCard :title="$t('employees.contract.abandonTitle')">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis">
            {{ $t('employees.contract.abandonHint') }}
          </p>
          <AppTextField
            v-model="cancelReason"
            :label="$t('employees.contract.abandonReason') + ' *'"
            :error-messages="cancelError"
            data-test="contract-cancel-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="tonal"
            color="secondary"
            @click="cancelTarget = null"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            variant="elevated"
            :loading="cancelling"
            :disabled="!cancelReason"
            data-test="contract-cancel-confirm"
            @click="cancelContract"
          >
            {{ $t('employees.contract.abandon') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
