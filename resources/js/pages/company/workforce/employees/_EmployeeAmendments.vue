<script setup>
// ADR-867 (Workforce 6.0 phase 1) — amendments of the principal contract + situation at a date.
// Real API (no simulation): GET /workforce/employees/{id}/amendments, POST …/contracts/{cid}/amendments,
// POST …/amendments/{aid}/submit|sign|cancel with expected_version (409 = changed by someone else meanwhile).
import { live } from '@/core/live/liveClient'
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { useCan } from '@/composables/useCan'
import { useAppToast } from '@/composables/useAppToast'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { $api } from '@/utils/api'
import { fetchPdfBlob } from '@/utils/pdf'
import { displayLocale, localIsoDate } from '@/utils/datetime'

const props = defineProps({
  employee: { type: Object, required: true },
  positionSignal: { type: Number, default: 0 }, // ADR-962.67 : « Changer de poste » from the file opens a position amendment
})

const emit = defineEmits(['updated'])
const { t, locale } = useI18n()
const { can } = useCan()
const { toast } = useAppToast()
const employeesStore = useEmployeesStore()

const loading = ref(true)
const error = ref(false)
const date = ref(localIsoDate())
const data = ref({ situation: null, amendments: [] })
const busy = ref(null)

const canWrite = computed(() => can('workforce.contracts'))
// ADR-885 — existing engines: document generation (workforce_contract) and electronic signature (workforce_signature)
const canGenerate = computed(() => can('workforce_contract.generate'))
const canESign = computed(() => can('workforce_signature.request'))
async function openDocument(a) {
  busy.value = `open-${a.id}`
  try {
    const blob = await fetchPdfBlob(`/workforce/documents/${a.document_id}/download`)
    window.open(URL.createObjectURL(blob), '_blank', 'noopener')
  }
  catch (e) { toast(e?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}
const canComp = computed(() => can('workforce.compensation_manage'))
const canReadComp = computed(() => can('workforce.compensation_read'))
const currentContract = computed(() => (props.employee.contracts || []).find(c => c.is_current && ['active', 'suspended'].includes(c.status)))

// ADR-894 — a date-only value is a calendar day : read it as LOCAL midnight (a UTC parse showed the previous day west of UTC)
const fmtDate = d => (d ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(String(d)) ? `${d}T00:00:00` : d).toLocaleDateString(displayLocale(locale.value)) : '—')
const money = c => (c == null ? '—' : new Intl.NumberFormat(displayLocale(locale.value), { style: 'currency', currency: 'EUR' }).format(c / 100))

const statusTone = s => ({ draft: 'secondary', to_sign: 'warning', signed: 'info', effective: 'success', cancelled: 'secondary' })[s] || 'secondary'

const STEPS = ['draft', 'to_sign', 'signed', 'effective']
// ADR-894 — the next step in words (contract → amendment → document → signature → in force), so the order is obvious
const nextStep = a => {
  if (a.status === 'draft') return a.document_id ? t('amendments.next.sign') : (canGenerate.value ? t('amendments.next.document') : t('amendments.next.submit'))
  if (a.status === 'to_sign' && a.signature_request_id) {
    const waiting = (a.signature?.signers || []).find(x => x.status !== 'signed')

    return waiting ? t(`amendments.next.waitingRole.${waiting.role === 'employee' ? 'employee' : 'company'}`) : t('amendments.next.waitingSignature')
  }
  if (a.status === 'to_sign') return t('amendments.next.paper')
  if (a.status === 'signed') return t('amendments.next.scheduled', { date: fmtDate(a.effective_date) })

  return ''
}
const today = localIsoDate()
// newest first; the principal contract closes the timeline
const timeline = computed(() => [...data.value.amendments].sort((x, y) => (y.effective_date || '').localeCompare(x.effective_date || '') || y.id - x.id))

const meta = a => [a.reason, a.signed_at && t('amendments.signedOn', { date: fmtDate(a.signed_at) }), a.applied_at && t('amendments.appliedOn', { date: fmtDate(a.applied_at) }),
  a.signature_request_id && t('amendments.eSignature'), a.document_id && t('amendments.withDocument'), a.cancel_reason].filter(Boolean).join(' · ')

const fieldLabel = f => t(`amendments.fields.${f}`)

const formatValue = (field, v) => {
  if (v === null || v === undefined || v === '') return '—'
  if (['base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents'].includes(field)) return money(v)
  if (field === 'weekly_hours') return `${Number(v)} h`
  if (field === 'end_date') return fmtDate(v)
  if (field === 'job_role_id') return employeesStore.jobRoles.find(r => r.id === v)?.title || `#${v}`
  if (field === 'work_model_key') return t(`amendments.workModels.${v}`)
  if (field === 'time_basis') return t(`c2.timeBasis.${v}`)
  if (field === 'forfait_days') return t('c2.daysPerYear', { n: v })
  if (field === 'establishment_id') return establishments.value.find(e => e.id === Number(v))?.name || `#${v}`
  if (field === 'benefits') // M-D.2 : « Véhicule 150,00 € (en nature) »
    return Array.isArray(v) && v.length ? v.map(b => `${b.label} ${money(b.amount_cents)} (${t(b.is_cash ? 'amendments.benefits.cash' : 'amendments.benefits.inKind')})`).join(' ; ') : '—'

  return String(v)
}

async function load() {
  loading.value = true
  error.value = false
  try {
    data.value = await $api(`/workforce/employees/${props.employee.id}/amendments`, { query: { date: date.value } })
  }
  catch { error.value = true }
  finally { loading.value = false }
}

onMounted(() => {
  load()
  if (!employeesStore.jobRoles.length) employeesStore.fetchJobRoles().catch(() => {})
})
watch(date, load)

// ── create ──
const drawer = ref(false)

const EMPTY_FORM = () => ({ type: 'working_time', effective_date: '', weekly_hours: null, work_model_key: null, base_salary_cents: null, job_role_id: null, end_date: null, reason: '',
  time_basis: null, forfait_days: null, forfait_reference_start: null, forfait_hours_volume: null, forfait_hours_period: null, professional_category: null, classification_coefficient: null, establishment_id: null, benefits: null }) // C2 + Lot 4 ; M-D.2 : benefits null = unchanged
const form = ref(EMPTY_FORM())

// C2 (ADR-907) — establishments for the establishment change
const establishments = ref([])
async function loadEstablishments() {
  try { establishments.value = (await $api(`/workforce/employees/${props.employee.id}/regulatory-context`)).options.establishments }
  catch { establishments.value = [] }
}

const types = computed(() => ['working_time', 'compensation', 'position', 'classification', 'establishment', 'dates', 'mixed']
  .filter(k => k !== 'compensation' || canComp.value)
  .map(k => ({ value: k, title: t(`amendments.types.${k}`) })))

const showField = f => ({
  weekly_hours: ['working_time', 'mixed'],
  work_model_key: ['working_time', 'mixed'],
  base_salary_cents: ['compensation', 'mixed'],
  job_role_id: ['position', 'mixed'],
  end_date: ['dates', 'mixed'],
  time_basis: ['working_time', 'mixed'],
  forfait_days: ['working_time', 'mixed'],
  forfait_reference_start: ['working_time', 'mixed'], forfait_hours_volume: ['working_time', 'mixed'], forfait_hours_period: ['working_time', 'mixed'], // Lot 4
  professional_category: ['classification', 'mixed'],
  classification_coefficient: ['classification', 'mixed'],
  establishment_id: ['establishment', 'mixed'],
  benefits: ['compensation', 'mixed'],
})[f].includes(form.value.type) && (!['base_salary_cents', 'benefits'].includes(f) || canComp.value)

// M-D.2 — benefits : the company states each line (amount and the three facts) ; Leezr proposes no value, no default
const benefitFacts = ['is_cash', 'subject_to_contributions', 'taxable']
const yesNo = computed(() => [{ value: true, title: t('amendments.benefits.yes') }, { value: false, title: t('amendments.benefits.no') }])
const natureItems = computed(() => [{ value: false, title: t('amendments.benefits.inKind') }, { value: true, title: t('amendments.benefits.cash') }])
const benefitError = ref('')

watch(() => form.value.benefits, () => { benefitError.value = '' }, { deep: true })

const addBenefit = () => form.value.benefits.push({ label: '', amount: null, is_cash: null, subject_to_contributions: null, taxable: null })

const editBenefits = () => {
  form.value.benefits = (before.value?.values?.benefits ?? []).map(b => ({ ...b, amount: b.amount_cents / 100 }))
  if (!form.value.benefits.length)
    addBenefit()
}

const benefitsPayload = () => (form.value.benefits ?? []).map(b => ({ label: (b.label || '').trim(), amount_cents: Math.round(Number(b.amount) * 100),
  is_cash: b.is_cash, subject_to_contributions: b.subject_to_contributions, taxable: b.taxable }))

const benefitsIncomplete = () => benefitsPayload().some(b => !b.label || !(b.amount_cents > 0) || benefitFacts.some(f => typeof b[f] !== 'boolean'))

// ADR-894 — the manager picks the DISPOSITIONS that change (one or several → « mixed ») and sees before → after at the
// effective date (the server's situation at that date), never a blind form.
const dispositions = ref(['working_time'])
watch(dispositions, v => { form.value.type = v.length > 1 ? 'mixed' : (v[0] || 'working_time') }, { deep: true })
const dispositionItems = computed(() => types.value.filter(x => x.value !== 'mixed'))
const before = ref(null)
watch(() => [drawer.value, form.value.effective_date], async ([open, d]) => {
  if (!open) return
  try { before.value = (await $api(`/workforce/employees/${props.employee.id}/amendments`, { query: { date: d || today } })).situation }
  catch { before.value = null }
})
const newValueOf = f => {
  if (f === 'benefits')
    return form.value.benefits === null ? null : benefitsPayload()

  return f === 'base_salary_cents' && form.value.base_salary_cents !== null && form.value.base_salary_cents !== '' ? Math.round(Number(form.value.base_salary_cents) * 100) : form.value[f]
}
const diffRows = computed(() => ['weekly_hours', 'work_model_key', 'time_basis', 'forfait_days', 'forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period', 'professional_category', 'classification_coefficient', 'establishment_id', 'base_salary_cents', 'benefits', 'job_role_id', 'end_date']
  .filter(f => showField(f))
  .map(f => {
    const after = newValueOf(f)
    const changed = after !== null && after !== '' && after !== undefined

    return { key: f, label: fieldLabel(f), before: formatValue(f, before.value?.values?.[f]), after: changed ? formatValue(f, after) : t('amendments.diff.unchanged'), changed }
  }))
const openCreate = () => {
  dispositions.value = ['working_time']
  form.value = EMPTY_FORM()
  loadEstablishments()
  drawer.value = true
}

const formErrors = ref({})

watch(() => props.positionSignal, v => {
  if (!v || !canWrite.value) return
  openCreate()
  dispositions.value = ['position']
})

async function create() {
  formErrors.value = {}

  const changes = {}
  for (const f of ['weekly_hours', 'work_model_key', 'job_role_id', 'end_date', 'time_basis', 'forfait_days', 'forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period', 'professional_category', 'classification_coefficient', 'establishment_id'])
    if (showField(f) && form.value[f] !== null && form.value[f] !== '') changes[f] = form.value[f]
  if (showField('base_salary_cents') && form.value.base_salary_cents !== null && form.value.base_salary_cents !== '')
    changes.base_salary_cents = Math.round(Number(form.value.base_salary_cents) * 100)
  benefitError.value = ''
  if (showField('benefits') && form.value.benefits !== null) {
    if (benefitsIncomplete()) {
      benefitError.value = t('amendments.benefits.incomplete')

      return
    }
    changes.benefits = benefitsPayload()
  }
  busy.value = 'create'
  try {
    await $api(`/workforce/employees/${props.employee.id}/contracts/${currentContract.value.id}/amendments`, {
      method: 'POST',
      body: { type: form.value.type, effective_date: form.value.effective_date, changes, reason: form.value.reason || null },
    })
    drawer.value = false
    toast(t('amendments.created'), 'success')
    await load()
  }
  catch (e) {
    const body = e?.data || e?.response?._data || {}

    formErrors.value = body.errors || { amendment: [body.message || t('common.error')] }
  }
  finally { busy.value = null }
}

// ── transitions ──
async function act(a, action, body = {}) {
  busy.value = `${action}-${a.id}`
  try {
    await $api(`/workforce/employees/${props.employee.id}/amendments/${a.id}/${action}`, { method: 'POST', body: { expected_version: a.version, ...body } })
    toast(t(`amendments.done.${action}`), 'success')
    await load()
    emit('updated')
    live.resync() // DOC-SIGN-01 — the acting session gets its own events now (documents, signatures, counters), not at the next poll
  }
  catch (e) {
    const status = e?.statusCode || e?.response?.status
    if (status === 409) toast(t('amendments.conflict'), 'warning')
    else toast(e?.data?.message || e?.response?._data?.message || t('common.error'), 'error')
    await load()
  }
  finally { busy.value = null }
}

const cancelTarget = ref(null)
const cancelReason = ref('')

const situationRows = computed(() => {
  const s = data.value.situation
  if (!s) return []
  const keys = ['weekly_hours', 'work_model_key', 'time_basis', 'forfait_days', 'forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period', 'professional_category', 'classification_coefficient', 'establishment_id', 'job_role_id', 'end_date']
  if (canReadComp.value) keys.push('base_salary_cents', 'benefits')

  return keys.map(k => ({ key: k, value: formatValue(k, s.values[k]), origin: s.origins[k] }))
})

const originLabel = o => (o?.startsWith('amendment:') ? t('amendments.originAmendment', { id: o.split(':')[1] }) : t('amendments.originContract'))
</script>

<template>
  <div>
    <VCard
      class="lzr-card lzr-card--flat mt-4"
      data-test="amendments"
    >
      <VCardItem>
        <VCardTitle>{{ t('amendments.title') }}</VCardTitle>
        <VCardSubtitle>{{ t('amendments.subtitle') }}</VCardSubtitle>
        <template #append>
          <VBtn
            v-if="canWrite && currentContract"
            color="primary"
            variant="tonal"
            size="small"
            prepend-icon="tabler-file-plus"
            data-test="amendment-new"
            @click="openCreate"
          >
            {{ t('amendments.new') }}
          </VBtn>
        </template>
      </VCardItem>

      <VCardText v-if="loading">
        <VSkeletonLoader type="list-item-two-line@3" />
      </VCardText>
      <VCardText v-else-if="error">
        <VAlert
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ t('common.error') }}
          <template #append>
            <VBtn
              size="small"
              variant="text"
              @click="load"
            >
              {{ t('common.retry') }}
            </VBtn>
          </template>
        </VAlert>
      </VCardText>
      <template v-else>
        <!-- Situation at a date — ADR-894 : only when amendments exist (otherwise it repeated the contract card above) -->
        <VCardText
          v-if="data.amendments.length"
          data-test="amendments-situation"
        >
          <div class="d-flex flex-wrap align-center gap-3 mb-3">
            <span class="text-body-1 font-weight-medium">{{ t('amendments.situationAt') }}</span>
            <AppTextField
              v-model="date"
              type="date"
              density="compact"
              style="max-inline-size: 180px;"
              :aria-label="t('amendments.situationAt')"
              data-test="amendments-date"
            />
          </div>
          <div
            v-if="!data.situation"
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('amendments.noContractAtDate') }}
          </div>
          <!-- ADR-962.21 (C-024 P6-A) — label above its value on a phone ; origin kept -->
          <div
            v-else
            data-test="amendments-situation-list"
          >
            <div
              v-for="r in situationRows"
              :key="r.key"
              class="d-flex flex-wrap align-baseline column-gap-3 py-1 border-b"
            >
              <span class="text-medium-emphasis text-body-2">{{ fieldLabel(r.key) }}</span>
              <span class="font-weight-medium">{{ r.value }}</span>
              <span class="text-caption text-medium-emphasis ms-auto">{{ originLabel(r.origin) }}</span>
            </div>
          </div>
        </VCardText>

        <VDivider />

        <!-- ADR-883 — vie du contrat : contrat principal puis chaque avenant à sa date d'effet (étapes, signature, actions) -->
        <VCardText
          v-if="currentContract"
          class="pt-4"
          data-test="contract-life"
        >
          <div class="text-overline text-medium-emphasis mb-2">
            {{ t('amendments.life') }}
          </div>
          <VTimeline
            density="compact"
            side="end"
            align="start"
            truncate-line="both"
          >
            <VTimelineItem
              v-for="a in timeline"
              :key="a.id"
              :dot-color="statusTone(a.status) === 'secondary' ? 'grey' : statusTone(a.status)"
              size="x-small"
              :data-test="`amendment-${a.id}`"
            >
              <div class="amd-row">
                <div class="amd-row__main">
                  <div class="d-flex flex-wrap align-center gap-2">
                    <span class="font-weight-medium">{{ t(`amendments.types.${a.type}`) }}</span>
                    <AppStatusChip
                      :tone="statusTone(a.status)"
                      :label="t(`amendments.status.${a.status}`)"
                    />
                    <span
                      class="text-caption"
                      :class="a.effective_date > today ? 'text-info' : 'text-medium-emphasis'"
                    >{{ t(a.effective_date > today ? 'amendments.scheduledOn' : 'amendments.effective', { date: fmtDate(a.effective_date) }) }}</span>
                  </div>
                  <div class="d-flex flex-wrap gap-1 mt-1">
                    <VChip
                      v-for="(c, i) in a.changes"
                      :key="i"
                      size="x-small"
                      variant="tonal"
                      label
                    >
                      {{ fieldLabel(c.field) }} :&nbsp;<template v-if="c.masked">{{ t('amendments.masked') }}</template><template v-else><span class="text-decoration-line-through text-medium-emphasis">{{ formatValue(c.field, c.before) }}</span>&nbsp;→&nbsp;<strong>{{ formatValue(c.field, c.after) }}</strong></template>
                    </VChip>
                  </div>
                  <div
                    v-if="a.status !== 'cancelled'"
                    class="amd-steps mt-2"
                    :aria-label="t('amendments.lifecycle')"
                  >
                    <span
                      v-for="st in STEPS"
                      :key="st"
                      class="amd-steps__step"
                      :class="{ 'amd-steps__step--done': STEPS.indexOf(st) <= STEPS.indexOf(a.status) }"
                    >{{ t(`amendments.status.${st}`) }}</span>
                  </div>
                  <div
                    v-if="nextStep(a)"
                    class="text-caption text-primary mt-1 d-flex align-center gap-1"
                    :data-test="`amendment-next-${a.id}`"
                  >
                    <VIcon
                      icon="tabler-arrow-right"
                      size="13"
                    />{{ nextStep(a) }}
                  </div>
                  <div
                    v-if="meta(a)"
                    class="text-caption text-medium-emphasis mt-1"
                  >
                    {{ meta(a) }}
                  </div>
                </div>
                <div
                  v-if="canWrite"
                  class="amd-row__actions"
                >
                  <VBtn
                    v-if="a.document_id"
                    size="small"
                    variant="text"
                    prepend-icon="tabler-file-text"
                    :loading="busy === `open-${a.id}`"
                    :data-test="`amendment-open-doc-${a.id}`"
                    @click="openDocument(a)"
                  >
                    {{ t('amendments.actions.openDocument') }}
                  </VBtn>
                  <VBtn
                    v-if="canGenerate && ['draft', 'to_sign'].includes(a.status)"
                    size="small"
                    variant="tonal"
                    :color="a.status === 'draft' && !a.document_id ? 'primary' : undefined"
                    prepend-icon="tabler-file-plus"
                    :loading="busy === `document-${a.id}`"
                    :data-test="`amendment-document-${a.id}`"
                    @click="act(a, 'document')"
                  >
                    {{ a.document_id ? t('amendments.actions.regenerate') : t('amendments.actions.document') }}
                  </VBtn>
                  <VBtn
                    v-if="a.status === 'draft' && a.document_id && canESign"
                    size="small"
                    color="primary"
                    prepend-icon="tabler-signature"
                    :loading="busy === `request-signature-${a.id}`"
                    :data-test="`amendment-esign-${a.id}`"
                    @click="act(a, 'request-signature')"
                  >
                    {{ t('amendments.actions.esign') }}
                  </VBtn>
                  <VBtn
                    v-if="a.status === 'draft'"
                    size="small"
                    variant="tonal"
                    :loading="busy === `submit-${a.id}`"
                    :data-test="`amendment-submit-${a.id}`"
                    @click="act(a, 'submit')"
                  >
                    {{ t('amendments.actions.submitPaper') }}
                  </VBtn>
                  <VBtn
                    v-if="a.status === 'to_sign'"
                    size="small"
                    color="primary"
                    variant="tonal"
                    :loading="busy === `sign-${a.id}`"
                    :data-test="`amendment-sign-${a.id}`"
                    @click="act(a, 'sign')"
                  >
                    {{ t('amendments.actions.sign') }}
                  </VBtn>
                  <VBtn
                    v-if="['draft', 'to_sign', 'signed'].includes(a.status)"
                    size="small"
                    variant="text"
                    color="error"
                    :data-test="`amendment-cancel-${a.id}`"
                    @click="cancelTarget = a; cancelReason = ''"
                  >
                    {{ t('amendments.actions.cancel') }}
                  </VBtn>
                </div>
              </div>
            </VTimelineItem>
            <VTimelineItem
              dot-color="primary"
              size="x-small"
              data-test="contract-life-origin"
            >
              <div class="d-flex flex-wrap align-center gap-2">
                <span class="font-weight-medium">{{ t('amendments.initialContract') }}</span>
                <span class="text-caption text-medium-emphasis">{{ t('amendments.since', { date: fmtDate(currentContract.start_date) }) }}</span>
              </div>
              <div
                v-if="!data.amendments.length"
                class="text-caption text-medium-emphasis mt-1"
              >
                {{ t('amendments.empty') }}
              </div>
            </VTimelineItem>
          </VTimeline>
        </VCardText>

      </template>

    </VCard>

    <!-- ADR-890 — the drawer and the dialog live OUTSIDE the card: a temporary VNavigationDrawer inside a card was
    clipped by it and its scrim greyed only the bottom of the card (theme drawer not rendered as a page drawer) -->
      <!-- Create -->
      <AppDrawer
        v-model="drawer"
        :title="t('amendments.new')"
        :subtitle="t('amendments.newHint')"
      >
        <div class="d-flex flex-column gap-4">
          <div>
            <div class="text-body-2 font-weight-medium mb-2">
              {{ t('amendments.dispositions') }}
            </div>
            <VChipGroup
              v-model="dispositions"
              multiple
              mandatory
              column
              selected-class="text-primary"
              data-test="amendment-type"
            >
              <VChip
                v-for="d in dispositionItems"
                :key="d.value"
                :value="d.value"
                filter
                variant="tonal"
                :data-test="`amendment-disposition-${d.value}`"
              >
                {{ d.title }}
              </VChip>
            </VChipGroup>
          </div>
          <AppTextField
            v-model="form.effective_date"
            type="date"
            :min="today"
            :label="t('amendments.effectiveDate')"
            :error-messages="formErrors.effective_date"
            data-test="amendment-date"
          />
          <AppTextField
            v-if="showField('weekly_hours')"
            v-model.number="form.weekly_hours"
            type="number"
            min="0"
            max="99"
            :label="t('amendments.fields.weekly_hours')"
            data-test="amendment-hours"
          />
          <AppSelect
            v-if="showField('work_model_key')"
            v-model="form.work_model_key"
            :items="['horaire', 'forfait_jours', 'forfait_heures'].map(v => ({ value: v, title: t(`amendments.workModels.${v}`) }))"
            :label="t('amendments.fields.work_model_key')"
            clearable
          />
          <!-- C2 (ADR-907) — regime, classification, establishment -->
          <AppSelect
            v-if="showField('time_basis')"
            v-model="form.time_basis"
            :items="['full_time', 'part_time'].map(v => ({ value: v, title: t(`c2.timeBasis.${v}`) }))"
            :label="t('amendments.fields.time_basis')"
            clearable
            data-test="amendment-time-basis"
          />
          <AppTextField
            v-if="showField('forfait_days')"
            v-model.number="form.forfait_days"
            type="number"
            min="1"
            max="366"
            :label="t('amendments.fields.forfait_days')"
            data-test="amendment-forfait-days"
          />
          <AppTextField
            v-if="showField('forfait_reference_start')"
            v-model="form.forfait_reference_start"
            placeholder="01-01"
            :label="t('amendments.fields.forfait_reference_start')"
            data-test="amendment-forfait-reference"
          />
          <AppTextField
            v-if="showField('forfait_hours_volume')"
            v-model.number="form.forfait_hours_volume"
            type="number"
            :label="t('amendments.fields.forfait_hours_volume')"
          />
          <AppSelect
            v-if="showField('forfait_hours_period')"
            v-model="form.forfait_hours_period"
            :items="['week', 'month', 'year'].map(p => ({ value: p, title: t(`tracking.period.${p}`) }))"
            :label="t('amendments.fields.forfait_hours_period')"
            clearable
          />
          <AppTextField
            v-if="showField('professional_category')"
            v-model="form.professional_category"
            :label="t('amendments.fields.professional_category')"
            :hint="t('c2.hints.classification')"
            persistent-hint
            data-test="amendment-category"
          />
          <AppTextField
            v-if="showField('classification_coefficient')"
            v-model="form.classification_coefficient"
            :label="t('amendments.fields.classification_coefficient')"
            data-test="amendment-coefficient"
          />
          <AppSelect
            v-if="showField('establishment_id')"
            v-model="form.establishment_id"
            :items="establishments.map(e => ({ value: e.id, title: e.name }))"
            :label="t('amendments.fields.establishment_id')"
            clearable
            data-test="amendment-establishment"
          />
          <AppTextField
            v-if="showField('base_salary_cents')"
            v-model="form.base_salary_cents"
            type="number"
            min="0"
            :label="t('amendments.salaryEuros')"
            data-test="amendment-salary"
          />
          <!-- M-D.2 — benefits (in kind or cash) : every line stated by the company -->
          <div v-if="showField('benefits')" data-test="amendment-benefits">
            <VBtn v-if="form.benefits === null" variant="tonal" size="small" prepend-icon="tabler-gift" data-test="amendment-benefits-edit" @click="editBenefits">
              {{ t('amendments.benefits.edit') }}
            </VBtn>
            <template v-else>
              <div class="text-body-2 font-weight-medium mb-1">
                {{ t('amendments.fields.benefits') }}
              </div>
              <p class="text-caption text-medium-emphasis mb-3">
                {{ t('amendments.benefits.hint') }}
              </p>
              <VCard v-for="(b, i) in form.benefits" :key="i" variant="outlined" class="pa-3 mb-3" :data-test="`amendment-benefit-${i}`">
                <VRow dense>
                  <VCol cols="12">
                    <AppTextField v-model="b.label" :label="t('amendments.benefits.label')" data-test="benefit-label" />
                  </VCol>
                  <VCol cols="12">
                    <AppTextField v-model="b.amount" type="number" min="0" step="0.01" :label="t('amendments.benefits.amount')" data-test="benefit-amount" />
                  </VCol>
                  <VCol cols="12">
                    <AppSelect v-model="b.is_cash" :items="natureItems" :label="t('amendments.benefits.nature')" :placeholder="t('amendments.benefits.choose')" persistent-placeholder data-test="benefit-is-cash" />
                  </VCol>
                  <VCol cols="12">
                    <AppSelect v-model="b.subject_to_contributions" :items="yesNo" :label="t('amendments.benefits.subject')" :placeholder="t('amendments.benefits.choose')" persistent-placeholder data-test="benefit-subject" />
                  </VCol>
                  <VCol cols="12">
                    <AppSelect v-model="b.taxable" :items="yesNo" :label="t('amendments.benefits.taxable')" :placeholder="t('amendments.benefits.choose')" persistent-placeholder data-test="benefit-taxable" />
                  </VCol>
                </VRow>
                <div class="d-flex justify-end">
                  <VBtn variant="text" color="error" size="small" prepend-icon="tabler-trash" @click="form.benefits.splice(i, 1)">
                    {{ t('amendments.benefits.remove') }}
                  </VBtn>
                </div>
              </VCard>
              <VBtn variant="text" size="small" prepend-icon="tabler-plus" data-test="amendment-benefit-add" @click="addBenefit">
                {{ t('amendments.benefits.add') }}
              </VBtn>
              <VAlert v-if="benefitError" type="error" variant="tonal" density="compact" class="mt-2" data-test="amendment-benefits-error">
                {{ benefitError }}
              </VAlert>
            </template>
          </div>
          <AppSelect
            v-if="showField('job_role_id')"
            v-model="form.job_role_id"
            :items="employeesStore.jobRoles.map(r => ({ value: r.id, title: r.title }))"
            :label="t('amendments.fields.job_role_id')"
            clearable
          />
          <div
            v-if="showField('job_role_id')"
            class="text-caption text-medium-emphasis"
            data-test="amendment-position-no-access-change"
          >
            {{ t('positionChange.noAccessChange') }}
          </div>
          <AppTextField
            v-if="showField('end_date')"
            v-model="form.end_date"
            type="date"
            :label="t('amendments.fields.end_date')"
          />
          <!-- avant → après, à la date d'effet (situation du serveur) -->
          <VTable
            density="compact"
            class="amendment-diff"
            data-test="amendment-diff"
          >
            <thead>
              <tr>
                <th>{{ t('amendments.diff.field') }}</th>
                <th>{{ t('amendments.diff.before', { date: form.effective_date ? fmtDate(form.effective_date) : t('amendments.diff.today') }) }}</th>
                <th>{{ t('amendments.diff.after') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="r in diffRows"
                :key="r.key"
                :data-test="`amendment-diff-${r.key}`"
              >
                <td class="text-medium-emphasis">
                  {{ r.label }}
                </td>
                <td>{{ r.before }}</td>
                <td :class="r.changed ? 'text-primary font-weight-medium' : 'text-disabled'">
                  {{ r.after }}
                </td>
              </tr>
            </tbody>
          </VTable>
          <AppTextarea
            v-model="form.reason"
            rows="2"
            :label="t('amendments.reason')"
          />
          <VAlert
            v-if="formErrors.changes || formErrors.amendment || formErrors.contract"
            type="error"
            variant="tonal"
            density="compact"
          >
            {{ (formErrors.changes || formErrors.amendment || formErrors.contract)[0] }}
          </VAlert>
          <!-- ADR-890 — Leezr drawer convention: fixed footer « Annuler · action principale » -->
          <div class="app-drawer-actions">
            <VBtn
              variant="outlined"
              @click="drawer = false"
            >
              {{ t('common.cancel') }}
            </VBtn>
            <VBtn
              color="primary"
              :loading="busy === 'create'"
              :disabled="!form.effective_date"
              data-test="amendment-create"
              @click="create"
            >
              {{ t('amendments.create') }}
            </VBtn>
          </div>
        </div>
      </AppDrawer>

      <!-- Cancel (needs a reason) -->
      <VDialog
        :model-value="!!cancelTarget"
        max-width="460"
        @update:model-value="v => !v && (cancelTarget = null)"
      >
        <VCard :title="t('amendments.cancelTitle')">
          <VCardText>
            <AppTextarea
              v-model="cancelReason"
              rows="2"
              :label="t('amendments.reason')"
              data-test="amendment-cancel-reason"
            />
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn
              variant="text"
              @click="cancelTarget = null"
            >
              {{ t('common.cancel') }}
            </VBtn>
            <VBtn
              color="error"
              :disabled="cancelReason.trim().length < 3"
              data-test="amendment-cancel-confirm"
              @click="act(cancelTarget, 'cancel', { reason: cancelReason }); cancelTarget = null"
            >
              {{ t('amendments.actions.cancel') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>
  </div>
</template>

<style scoped>
.amd-row { display: flex; gap: 12px; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; }
.amd-row__main { min-inline-size: 0; flex: 1 1 320px; }
.amd-row__actions { display: flex; gap: 4px; flex-wrap: wrap; }
.amd-steps { display: flex; flex-wrap: wrap; gap: 4px; }
.amd-steps__step { font-size: 0.7rem; padding: 1px 8px; border-radius: 999px; background: rgba(var(--v-theme-on-surface), 0.06); color: rgba(var(--v-theme-on-surface), 0.55); }
.amd-steps__step--done { background: rgba(var(--v-theme-primary), 0.14); color: rgb(var(--v-theme-primary)); font-weight: 600; }
</style>
