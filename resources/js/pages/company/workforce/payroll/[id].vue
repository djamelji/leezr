<script setup>
import { $api } from '@/utils/api'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { needsHoursDecision, unresolvedRunAnomalies } from '@/modules/company/workforce/payrollReadiness'
import { useWorkforceDocumentsStore } from '@/modules/company/workforce/workforce-documents.store'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import StatusChip from '@/core/components/StatusChip.vue'
import { usePayrollStore } from '@/modules/company/workforce/payroll.store'
import { useI18n } from 'vue-i18n'
import PayrollDisclaimer from './_PayrollDisclaimer.vue'
import EmployeePreparationPanel from './_EmployeePreparationPanel.vue'
import PayrollDecisions from './_PayrollDecisions.vue'
import PayrollPopulation from './_PayrollPopulation.vue'

definePage({ path: '/company/workforce/payroll/:id(\\d+)', meta: { module: 'workforce_payroll', moduleHistory: true, permission: 'workforce.payroll_prepare' } }) // ADR-820

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can, canWrite } = useCan()
const route = useRoute()
const router = useRouter()
const store = usePayrollStore()
const documents = useWorkforceDocumentsStore()
const populationPanel = ref(null)

// RBAC: amounts only for compensation_read holders (UI masking — see C1 ADR).
const canReadComp = computed(() => can('workforce.compensation_read'))

// ── Reactive state ───────────────────────────────────────────────
const showValidateDialog = ref(false)
const showDeleteDialog = ref(false)
const showLineDetailDialog = ref(false)
const validationNote = ref('')
const lineDetailLoading = ref(false)

// ── Computed ─────────────────────────────────────────────────────
const run = computed(() => store.currentRun)
const population = ref(null)
const populationVersion = ref(0)
const calculationTotals = computed(() => store.currentRunTotals)
const stale = computed(() => !!(store.currentRunSummary?.staleness?.stale || population.value?.staleness?.stale))
const hasCalculations = computed(() => !stale.value && run.value?.employee_count > 0 && store.currentRunCalculations?.length === run.value.employee_count)
// ADR-824 : la liste des lignes ne porte pas les montants calculés — lus dans les calculs déjà chargés (aucun recalcul)
const calcByLine = computed(() => Object.fromEntries((store.currentRunCalculations || []).map(c => [c.payroll_line_id, c])))
const lineDetail = computed(() => store.currentLineDetail)
const runDocuments = computed(() => store.currentRunDocuments)

const workflowSteps = computed(() => {
  const statusOrder = ['draft', 'computed', 'validated', 'exported']
  const idx = statusOrder.indexOf(run.value?.status)
  return [
    { key: 'draft', label: t('payroll.workflow.draft'), icon: 'tabler-edit', color: 'secondary' },
    { key: 'computed', label: t('payroll.workflow.computed'), icon: 'tabler-calculator', color: 'info' },
    { key: 'validated', label: t('payroll.workflow.validated'), icon: 'tabler-check', color: 'success' },
    { key: 'exported', label: t('payroll.workflow.exported'), icon: 'tabler-download', color: 'primary' },
  ].map((s, i) => ({ ...s, reached: i <= idx, active: i === idx }))
})

// ── Preparation guidance (honest, derived from status + calculations) ────────
const blockingCount = computed(() => calculationTotals.value?.blocking_anomalies_count ?? 0)
// ADR-910 R0 (GA-01) — a note never waives an excluded person : the validation needs a COMPLETE period (server rule,
// PayrollPopulation) ; the note is an optional comment
const populationComplete = computed(() => population.value?.complete === true)
const incompleteRun = computed(() => run.value?.status === 'computed' && population.value?.complete === false)
const pendingDecisions = computed(() => population.value?.people?.filter(needsHoursDecision).length ?? 0)
const canGenerate = computed(() => canWrite('workforce_documents.generate') && canWrite('workforce.payroll_prepare'))
const openAnomalies = computed(() => stale.value ? [] : unresolvedRunAnomalies(run.value?.anomalies, population.value?.people))
const noteRequired = computed(() => false)
const canConfirmValidation = computed(() => populationComplete.value && hasCalculations.value && !blockingCount.value && canWrite('workforce.payroll_validate'))
const preparation = computed(() => {
  const status = run.value?.status
  if (status === 'draft')
    return { step: t('payroll.prep.draft'), hint: t('payroll.prep.draftHint'), color: 'info', icon: 'tabler-calculator' }
  if (status === 'computed' && stale.value)
    return { step: t('payroll.nextAction.recompute'), hint: t('payrollPopulation.refreshHint'), color: 'warning', icon: 'tabler-refresh' }
  if (status === 'computed' && (!population.value || !run.value.employee_count))
    return { step: t('payrollPopulation.prepIncomplete'), hint: t('payrollPopulation.incomplete'), color: 'warning', icon: 'tabler-users' }
  if (status === 'computed' && !hasCalculations.value)
    return { step: t('payroll.prep.computed'), hint: t('payroll.prep.computedHint'), color: 'info', icon: 'tabler-math-function' }
  // ADR-824 — trois cas, alignés sur la règle serveur (ValidatePayrollUseCase) :
  //  1. anomalies de CALCUL bloquantes → validation refusée (corriger puis recalculer) ;
  //  2. ADR-910 R0 : période incomplète (personnes manquantes ou bloquées) → validation refusée ; exclusion nominative
  //     avec motif depuis l'encart « Effectifs de la période », jamais une simple note ;
  //  3. sinon → prête à valider.
  if (status === 'computed' && blockingCount.value > 0)
    return { step: t('payroll.prep.blocked'), hint: t('payroll.prep.blockedCalcHint', { n: blockingCount.value }), color: 'error', icon: 'tabler-alert-circle' }
  if (status === 'computed')
    return population.value && !population.value.complete // ADR-910 R0 : never « validate with a note »
      ? { step: t('payrollPopulation.prepIncomplete'), hint: t('payrollPopulation.prepIncompleteHint', { missing: population.value.counts.missing, blocked: population.value.counts.blocked }), color: 'error', icon: 'tabler-alert-triangle' }
      : { step: t('payroll.prep.readyToValidate'), hint: t('payroll.prep.readyToValidateHint'), color: 'warning', icon: 'tabler-checks' }
  if (status === 'validated')
    return { step: t('payroll.prep.validated'), hint: t('payroll.prep.validatedHint'), color: 'success', icon: 'tabler-file-certificate' }
  if (status === 'exported')
    return { step: t('payroll.prep.exported'), hint: t('payroll.prep.exportedHint'), color: 'success', icon: 'tabler-lock-check' }
  return { step: '—', hint: '', color: 'secondary', icon: 'tabler-help' }
})

const runTotals = computed(() => [
  ...(canReadComp.value && !stale.value ? [
    { key: 'gross', icon: 'tabler-report-money', color: 'primary', label: 'payroll.totals.gross', value: formatCents(run.value?.total_gross_cents) },
    { key: 'net', icon: 'tabler-wallet', color: 'success', label: 'payroll.totals.netPayable', value: formatCents(calculationTotals.value?.net_payable_cents) },
    { key: 'cost', icon: 'tabler-building-bank', color: 'warning', label: 'payroll.totals.employerCost', value: formatCents(calculationTotals.value?.total_cost_employer_cents) },
  ] : []),
  { key: 'anomalies', icon: 'tabler-alert-triangle', color: openAnomalies.value.length ? 'error' : 'secondary', label: 'payrollPopulation.periodIssues', value: population.value && !stale.value ? openAnomalies.value.length : '—', textClass: openAnomalies.value.length ? 'text-error' : '' },
])
const anomalyGroups = computed(() => {
  const groups = {}
  for (const a of openAnomalies.value) {
    groups[a.type] ??= { type: a.type, severity: a.severity, names: [] }
    if (a.severity === 'error')
      groups[a.type].severity = 'error'
    if (a.employee_name) {
      // ADR-825 : régime de travail du contrat affiché pour les salariés exclus (diagnostic, lecture seule)
      const wm = store.currentRunSummary?.anomaly_work_models?.[a.employee_id]
      groups[a.type].names.push(wm && wm !== 'horaire' ? `${a.employee_name} (${t(`payroll.workModel.${wm}`, wm)})` : a.employee_name)
    }
  }

  return Object.values(groups)
})

// Per-employee preparation state (derived from line anomalies + run status).
function lineReadiness(line) {
  if (stale.value)
    return { label: t('payroll.nextAction.recompute'), color: 'warning', icon: 'tabler-refresh' }
  if (population.value?.people.some(person => person.line_id === line.id && person.state === 'blocked'))
    return { label: t('payrollPopulation.stateLabels.blocked'), color: 'error', icon: 'tabler-alert-circle' }
  const anomalies = line.anomalies ?? []
  if (anomalies.some(a => a.severity === 'error'))
    return { label: t('payroll.lineStatus.toFix'), color: 'error', icon: 'tabler-alert-circle' }
  if (anomalies.length)
    return { label: t('payroll.lineStatus.warning'), color: 'warning', icon: 'tabler-alert-triangle' }
  if (run.value?.status === 'draft' || (run.value?.status === 'computed' && !calcByLine.value[line.id]))
    return { label: t('payroll.lineStatus.toCompute'), color: 'info', icon: 'tabler-calculator' }
  return { label: t('payroll.lineStatus.ready'), color: 'success', icon: 'tabler-check' }
}

// ── Table headers ────────────────────────────────────────────────
const lineHeaders = computed(() => [
  { title: t('payroll.lines.employee'), key: 'employee', sortable: false },
  { title: t('payroll.lines.worked'), key: 'worked_minutes', sortable: false, width: 100 },
  { title: t('payroll.lines.overtime'), key: 'total_overtime_minutes', sortable: false, width: 100 },
  ...(canReadComp.value ? [
    { title: t('payroll.lines.grossBasis'), key: 'gross_basis_cents', sortable: false, width: 130 },
    { title: t('payroll.lines.netPayable'), key: 'net_payable', sortable: false, width: 130 },
    { title: t('payroll.lines.employerCost'), key: 'employer_cost', sortable: false, width: 130 },
  ] : []),
  { title: t('payroll.lines.preparation'), key: 'preparation', sortable: false, width: 130 },
  { title: t('payroll.lines.anomalies'), key: 'anomalies', sortable: false, minWidth: 220 },
])

// ── Helpers ──────────────────────────────────────────────────────
function formatCents(cents) {
  if (stale.value || cents == null) return '\u2014'
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'EUR' }).format(cents / 100)
}
function formatHours(minutes) {
  if (minutes == null) return '\u2014'
  return `${Math.floor(minutes / 60)}h${(minutes % 60).toString().padStart(2, '0')}`
}
function formatPeriod(r) {
  if (!r) return ''
  const opts = { day: '2-digit', month: 'short', year: 'numeric' }
  return `${new Date(r.period_start).toLocaleDateString(locale.value, opts)} \u2014 ${new Date(r.period_end).toLocaleDateString(locale.value, opts)}`
}
function formatDate(d) {
  if (!d) return '\u2014'
  return new Date(d).toLocaleDateString(locale.value, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

// ── Data loading ─────────────────────────────────────────────────
// C3.1 (ADR-907) — corrections after validation attached to THIS period : distinct adjustments, never mixed into the
// computed lines (the locked period they correct stays as validated ; no amount computed here)
const adjustments = ref([])
async function loadAdjustments() {
  try { adjustments.value = (await $api(`/workforce/payroll/${route.params.id}/regularizations`)).adjustments || [] }
  catch { adjustments.value = [] }
}
async function reload() {
  loadAdjustments()
  await Promise.all([
    store.fetchRun(route.params.id),
    store.fetchLines(route.params.id),
    store.fetchCalculations(route.params.id),
    store.fetchRunDocuments(route.params.id),
  ])
}
function onLineOptionsUpdate(options) {
  store.fetchLines(route.params.id, { page: options.page, perPage: options.itemsPerPage })
}

// ── Action handlers ──────────────────────────────────────────────
async function withToast(fn, successKey) {
  try { await fn(); toast(t(successKey), 'success'); await reload() }
  catch (e) { toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error') }
}
const handleCompute = () => withToast(() => store.computeRun(run.value.id), 'payroll.computed')
const handleComputeCalculations = () => withToast(() => store.computeCalculations(run.value.id), 'payroll.calculationsComputed')
// ADR-910 R1.1 — the consequences (who is not covered, hours not valued) are confirmed before exporting
const showExportDialog = ref(false)
const exportConsequences = computed(() => population.value?.consequences || null)
const handleExport = () => {
  const c = exportConsequences.value
  if (c && (c.excluded > 0 || c.hours_not_valued_minutes > 0)) { showExportDialog.value = true; return }
  withToast(() => store.exportRun(run.value.id), 'payroll.exported')
}
const confirmExport = async () => {
  showExportDialog.value = false
  await withToast(() => store.exportRun(run.value.id, 'json', population.value?.counts?.excluded ?? null), 'payroll.exported')
}
const handleRecompute = () => withToast(async () => {
  await store.recomputeRun(run.value.id)
  population.value = null
  populationVersion.value++
}, 'payroll.recomputed')

async function handleValidate() {
  if (!canConfirmValidation.value) return
  try {
    await store.validateRun(run.value.id, validationNote.value || null)
    toast(t('payroll.validated'), 'success')
    showValidateDialog.value = false
    validationNote.value = ''
    await reload()
  }
  catch (e) { toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error') }
}
async function handleDelete() {
  try {
    await store.deleteRun(run.value.id)
    toast(t('payroll.deleted'), 'success')
    router.push({ name: 'company-workforce-payroll' })
  }
  catch (e) { toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error') }
}
async function downloadPayslip(doc) {
  if (!canReadComp.value || !can('workforce_documents.view')) return
  try {
    const blob = await documents.downloadDocument(doc.id)
    const href = URL.createObjectURL(blob)
    const link = Object.assign(document.createElement('a'), { href, download: `bulletin-${doc.id}.pdf` })

    link.click()
    setTimeout(() => URL.revokeObjectURL(href), 1000)
  }
  catch (error) { toast(error?.data?.message || t('common.error'), 'error') }
}

async function handleGenerateDrafts() {
  try {
    await store.generatePayslipDrafts(run.value.id)
    toast(t('payroll.payslips.draftsGenerated'), 'success')
    await store.fetchRunDocuments(route.params.id)
  }
  catch (e) { toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error') }
}
async function handleGenerateOfficial() {
  try {
    await store.generateOfficialPayslips(run.value.id)
    toast(t('payroll.payslips.officialGenerated'), 'success')
    await store.fetchRunDocuments(route.params.id)
  }
  catch (e) { toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error') }
}

// ── Employee preparation panel ───────────────────────────────────
const openLineId = ref(null)
const canRecompute = computed(() => run.value?.status === 'computed' && canWrite('workforce.payroll_prepare'))
const panelEmployeeId = computed(() => lineDetail.value?.employee?.id ?? null)

// ADR-826 (D-7) : ouvert DEPUIS LA LISTE, le panneau ajoute une entrée d'historique marquée (state natif de Vue
// Router) : « Précédent » revient à la liste et ferme le panneau, « Suivant » le rouvre. Changer de ligne
// panneau ouvert remplace l'entrée (pas d'empilement). Ouvert par l'adresse (lien direct, rechargement) : aucune
// entrée ajoutée — Précédent quitte la page comme avant, sans boucle.
async function openLineDetail(item, { fromAddress = false } = {}) {
  openLineId.value = item.id
  lineDetailLoading.value = true
  showLineDetailDialog.value = true
  if (!fromAddress && route.query.line !== String(item.id)) {
    const to = { query: { ...route.query, line: item.id } }
    if (route.query.line) router.replace({ ...to, state: { panelFromList: !!window.history.state?.panelFromList } })
    else router.push({ ...to, state: { panelFromList: true } })
  }
  try { await store.fetchLineDetail(route.params.id, item.id) }
  catch (e) { toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error'); showLineDetailDialog.value = false }
  finally { lineDetailLoading.value = false }
}
function resetLinePanel() {
  showLineDetailDialog.value = false
  openLineId.value = null
  store.clearLineDetail()
}
function closeLineDetail() {
  resetLinePanel()
  if (!route.query.line) return
  // Entrée ajoutée par une ouverture depuis la liste : on y revient (même effet que « Précédent »).
  if (window.history.state?.panelFromList) return router.back()
  const q = { ...route.query }; delete q.line
  router.replace({ query: q })
}
// Précédent / Suivant du navigateur : l'adresse fait foi pour le panneau.
watch(() => route.query.line, line => {
  if (!line) { if (showLineDetailDialog.value) resetLinePanel(); return }
  if (String(openLineId.value) === String(line)) return
  const item = store.currentRunLines.find(l => String(l.id) === String(line))
  if (item) openLineDetail(item, { fromAddress: true })
})

// Current period URL (with the selected collaborator) — used to return here.
const returnUrl = computed(() => `/company/workforce/payroll/${route.params.id}${openLineId.value ? `?line=${openLineId.value}` : ''}`)

// Contextual navigation to the SOURCE, carrying a return path to this period.
function goTimesheet() {
  if (!panelEmployeeId.value) return
  router.push({ name: 'company-workforce-time', params: { tab: 'timesheets' }, query: { employee_id: panelEmployeeId.value, return: returnUrl.value } })
}
function goContract() {
  if (!panelEmployeeId.value) return
  router.push({ path: `/company/people/employee-${panelEmployeeId.value}/contract` }) // ADR-820 : rubrique dans le chemin
}
function goFiche() {
  if (!panelEmployeeId.value) return
  router.push({ path: `/company/people/employee-${panelEmployeeId.value}` }) // ADR-824 : fiche unifiée directement
}
function goLeave() {
  if (!panelEmployeeId.value) return
  router.push({ name: 'company-workforce-leave', query: { employee_id: panelEmployeeId.value, return: returnUrl.value } })
}
async function handlePanelRecompute() {
  if (!run.value) return
  closeLineDetail()
  await handleRecompute()
}

// ── Lifecycle ────────────────────────────────────────────────────
onMounted(async () => {
  await reload()
  // Re-open the collaborator panel when returning via a deep-link (?line=).
  const lineParam = route.query.line
  if (lineParam) {
    const item = store.currentRunLines.find(l => String(l.id) === String(lineParam))
    if (item) openLineDetail(item, { fromAddress: true })
    else { const { line: _, ...q } = route.query; router.replace({ query: q }) } // ADR-825 : ligne inconnue → adresse nettoyée
  }
})
onBeforeUnmount(() => store.clearCurrentRun())
</script>

<template>
  <div v-if="run">
    <!-- ADR-861 (L7.10) : shared page header — way back, period as title, status and headcount as chips, the workflow
         actions as page actions (same rights) -->
    <AppPageHeader
      :back="{ to: { name: 'company-workforce-payroll' }, label: $t('payroll.backToList') }"
      :eyebrow="$t('l7.family.payroll')"
      :title="formatPeriod(run)"
      data-test="payroll-run-header"
    >
      <template #meta>
        <VChip v-if="stale" color="warning">{{ $t('payroll.nextAction.recompute') }}</VChip>
        <VChip v-else-if="incompleteRun" color="warning">{{ $t('payrollPopulation.prepIncomplete') }}</VChip>
        <StatusChip v-else domain="payrollRun" :status="run.status" />
        <span v-if="run.status === 'computed' && !stale" class="text-body-2 text-medium-emphasis">{{ $t('payrollPopulation.preparedLines', { n: run.employee_count }) }}</span>
        <span v-else-if="!stale" class="text-body-2 text-medium-emphasis">{{ $t('payroll.employeeCount', { n: run.employee_count }, run.employee_count) }}</span>
      </template>
      <template #actions>
        <VBtn v-if="run.status === 'draft'" v-can.write="'workforce.payroll_prepare'" color="info" :loading="store.loading" data-test="pr-compute" @click="handleCompute">
          <VIcon start icon="tabler-calculator" />{{ $t('payroll.actions.compute') }}
        </VBtn>
        <VBtn v-if="run.status === 'computed' && !stale && run.employee_count > 0 && !hasCalculations" v-can.write="'workforce.payroll_prepare'" color="info" variant="outlined" :loading="store.loading" data-test="pr-compute-calc" @click="handleComputeCalculations">
          <VIcon start icon="tabler-math-function" />{{ $t('payroll.actions.computeCalculations') }}
        </VBtn>
        <VBtn v-if="run.status === 'computed' && hasCalculations" v-can.write="'workforce.payroll_validate'" color="success" :loading="store.loading" :disabled="blockingCount > 0 || !populationComplete" data-test="pr-validate-open" @click="showValidateDialog = true">
          <VIcon start icon="tabler-check" />{{ $t('payroll.actions.validate') }}
        </VBtn>
        <VBtn v-if="run.status === 'validated' && canGenerate" variant="outlined" :loading="store.loading" @click="handleGenerateDrafts">
          <VIcon start icon="tabler-file-text" />{{ $t('payroll.actions.generateDrafts') }}
        </VBtn>
        <VBtn v-if="run.status === 'validated' && canGenerate" color="success" :loading="store.loading" :title="$t('payroll.actions.generateOfficialHint')" @click="handleGenerateOfficial">
          <VIcon start icon="tabler-file-certificate" />{{ $t('payroll.actions.generateOfficial') }}
        </VBtn>
        <VBtn v-if="run.status === 'validated'" v-can.write="'workforce.payroll_export'" color="primary" :loading="store.loading" data-test="pr-export" :title="$t('payroll.actions.exportHint')" @click="handleExport">
          <VIcon start icon="tabler-download" />{{ $t('payroll.actions.export') }}
        </VBtn>
        <VBtn v-if="run.status === 'computed'" v-can.write="'workforce.payroll_prepare'" color="warning" variant="outlined" :loading="store.loading" @click="handleRecompute">
          <VIcon start icon="tabler-refresh" />{{ $t('payroll.actions.recompute') }}
        </VBtn>
        <VBtn v-if="run.status === 'draft'" v-can.write="'workforce.payroll_prepare'" color="error" variant="outlined" :loading="store.loading" @click="showDeleteDialog = true">
          <VIcon start icon="tabler-trash" />{{ $t('payroll.actions.delete') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <!-- Honest capability disclaimer -->
    <PayrollDisclaimer dense />
    <!-- ADR-912 (U5, UX-21) — figures older than a change of their sources : recompute before validating -->
    <VAlert
      v-if="store.currentRunSummary?.staleness?.stale"
      type="warning"
      variant="tonal"
      class="mb-6"
      data-test="pr-stale"
    >
      {{ $t('payrollSteps.stale', { what: Object.entries(store.currentRunSummary.staleness.reasons || {}).map(([k, n]) => $t(`payrollSteps.staleReasons.${k}`, { n }, n)).join(', ') }) }}
    </VAlert>
    <PayrollPopulation
      ref="populationPanel"
      :key="populationVersion"
      :run="run"
      @loaded="population = $event"
      @changed="reload"
    />
    <PayrollDecisions
      v-if="run"
      :run="run"
      @changed="reload"
    />

    <VCard
      v-if="adjustments.length"
      class="mb-6"
      data-test="pr-regularization-adjustments"
      :title="$t('payrollReg.adjustmentsTitle', { n: adjustments.length })"
      :subtitle="$t('payrollReg.adjustmentsHint')"
    >
      <VList density="compact">
        <VListItem
          v-for="a in adjustments"
          :key="a.id"
          :title="`${a.employee} · ${new Date(a.date + 'T12:00:00').toLocaleDateString(locale)} · ${a.minutes > 0 ? '+' : '−'}${Math.floor(Math.abs(a.minutes) / 60)} h ${String(Math.abs(a.minutes) % 60).padStart(2, '0')}`"
          :subtitle="`« ${a.reason} »`"
        />
      </VList>
    </VCard>

    <!-- C. Workflow stepper -->
    <VCard v-if="!stale" class="mb-6">
      <VCardText>
        <div class="d-flex align-center justify-space-between">
          <template v-for="(step, i) in workflowSteps" :key="step.key">
            <div class="d-flex align-center gap-2">
              <VAvatar :color="step.reached ? step.color : 'grey-lighten-2'" :variant="step.active ? 'elevated' : 'tonal'" size="36">
                <VIcon :icon="step.icon" size="20" />
              </VAvatar>
              <span :class="step.reached ? 'font-weight-bold' : 'text-medium-emphasis'" class="text-body-2">{{ step.label }}</span>
            </div>
            <VDivider v-if="i < workflowSteps.length - 1" class="mx-2" />
          </template>
        </div>
      </VCardText>
    </VCard>

    <!-- C-bis. Preparation guidance (explicit next action) -->
    <VAlert :color="preparation.color" variant="tonal" class="mb-6" border="start">
      <div class="d-flex align-center gap-3">
        <VIcon :icon="preparation.icon" size="24" />
        <div>
          <div class="font-weight-bold">{{ $t('payroll.prep.label') }}: {{ preparation.step }}</div>
          <div class="text-body-2">{{ preparation.hint }}</div>
        </div>
      </div>
    </VAlert>

    <!-- D. Totaux — ADR-823 : bande compacte (montants réservés à workforce.compensation_read, inchangé) -->
    <VCard
      class="mb-6"
      data-test="payroll-run-totals"
    >
      <VAlert v-if="!stale && population?.counts.amount_incomplete" type="warning" variant="tonal">
        {{ $t('payrollPopulation.amountsIncomplete', { n: population.counts.amount_incomplete }) }}
      </VAlert>
      <div class="d-flex flex-wrap">
        <div
          v-for="(k, i) in runTotals"
          :key="k.key"
          class="d-flex align-center gap-3 pa-4 flex-grow-1"
          :class="{ 'border-e': i < runTotals.length - 1 }"
          style="min-inline-size: 180px;"
        >
          <VAvatar
            :color="k.color"
            variant="tonal"
            rounded
            size="38"
          >
            <VIcon
              :icon="k.icon"
              size="22"
            />
          </VAvatar>
          <div>
            <div
              class="text-h6 font-weight-medium"
              :class="k.textClass"
            >
              {{ k.value }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ $t(k.label) }}
            </div>
          </div>
        </div>
      </div>
    </VCard>

    <!-- E. Anomaly banner — ADR-822 : regroupées par type (une ligne par personne noyait la page) -->
    <VAlert
      v-if="openAnomalies.length"
      type="warning"
      variant="tonal"
      class="mb-6"
      data-test="payroll-anomalies"
    >
      <VAlertTitle class="mb-2">
        {{ $t('payroll.anomalies.title') }}
      </VAlertTitle>
      <div
        v-for="g in anomalyGroups"
        :key="g.type"
        class="mb-1"
      >
        <VIcon
          :icon="g.severity === 'error' ? 'tabler-alert-circle' : 'tabler-alert-triangle'"
          :color="g.severity === 'error' ? 'error' : 'warning'"
          size="16"
          class="me-1"
        />
        <strong>{{ $t(`payroll.anomalies.types.${g.type}`, g.type) }} ({{ g.names.length }})</strong>
        <VChip size="x-small" label class="ms-1" :color="g.severity === 'error' ? 'warning' : 'info'" variant="tonal">{{ g.severity === 'error' ? $t('payroll.lineStatus.toFix') : $t('payroll.anomalies.warning') }}</VChip>
        <span class="text-medium-emphasis"> — {{ g.names.slice(0, 5).join(', ') }}<span v-if="g.names.length > 5">{{ $t('payroll.anomalies.andMore', { n: g.names.length - 5 }) }}</span></span>
      </div>
    </VAlert>

    <!-- F. Employee lines table -->
    <VCard class="mb-6">
      <VCardTitle class="d-flex align-center justify-space-between">
        <span>{{ $t('payroll.lines.title') }}</span>
        <VChip size="small" color="primary" variant="tonal">{{ $t('payroll.employeeCount', { n: store.currentRunTotalLines }, store.currentRunTotalLines) }}</VChip>
      </VCardTitle>
      <VDataTableServer
        :headers="lineHeaders" :items="store.currentRunLines" :items-length="store.currentRunTotalLines"
        :loading="store.loading" :items-per-page="15"
        @update:options="onLineOptionsUpdate" @click:row="(_event, { item }) => openLineDetail(item)"
      >
        <template #item.employee="{ item }">
          <div>
            <div class="font-weight-medium">{{ item.employee ? `${item.employee.first_name} ${item.employee.last_name}` : (item.employee_name || '—') }}</div>
            <div v-if="item.employee?.employee_number || item.employee_number" class="text-body-2 text-medium-emphasis">{{ item.employee?.employee_number || item.employee_number }}</div>
          </div>
        </template>
        <template #item.worked_minutes="{ item }">{{ item.gross_breakdown?.counting === 'days' ? $t('tracking.daysValue', { n: Number(item.gross_breakdown?.worked_days ?? 0).toLocaleString($i18n.locale) }) : formatHours(item.worked_minutes) }}</template>
        <template #item.total_overtime_minutes="{ item }">
          <span :class="item.total_overtime_minutes > 0 ? 'text-warning font-weight-medium' : ''">{{ formatHours(item.total_overtime_minutes) }}</span>
        </template>
        <template #item.gross_basis_cents="{ item }">{{ formatCents(item.gross_basis_cents) }}</template>
        <template #item.net_payable="{ item }">{{ formatCents(item.net_payable_cents ?? calcByLine[item.id]?.net_payable_cents) }}</template>
        <template #item.employer_cost="{ item }">{{ formatCents(item.employer_cost_cents ?? calcByLine[item.id]?.total_cost_employer_cents) }}</template>
        <template #item.preparation="{ item }">
          <VChip size="small" :color="lineReadiness(item).color" variant="tonal">
            <VIcon :icon="lineReadiness(item).icon" size="14" class="me-1" />
            {{ lineReadiness(item).label }}
          </VChip>
        </template>
        <!-- C2 : the line's anomalies themselves (the former `has_anomalies` flag was never sent by the API) -->
        <template #item.anomalies="{ item }">
          <div
            v-if="item.anomalies?.length"
            class="d-flex flex-column gap-1 py-1"
            :data-test="`pr-line-anomalies-${item.employee_id}`"
          >
            <span
              v-for="(a, i) in item.anomalies"
              :key="i"
              class="d-inline-flex align-center gap-1 text-caption"
            >
              <VIcon
                :icon="a.severity === 'error' ? 'tabler-alert-circle' : a.severity === 'info' ? 'tabler-info-circle' : 'tabler-alert-triangle'"
                :color="a.severity === 'error' ? 'error' : a.severity === 'info' ? 'info' : 'warning'"
                size="16"
              />
              {{ $t(`payroll.anomalies.types.${a.type}`, a.type) }}
            </span>
          </div>
          <span v-else class="text-medium-emphasis">&mdash;</span>
        </template>
      </VDataTableServer>
    </VCard>

    <!-- G. Documents section -->
    <VCard class="mb-6">
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-file-certificate" size="22" />
        {{ $t('payroll.documents.title') }}
      </VCardTitle>
      <VCardText v-if="runDocuments.length === 0">
        <div class="text-center text-medium-emphasis py-6">
          <VIcon icon="tabler-file-off" size="48" class="mb-2" />
          <div class="text-body-1">{{ $t('payroll.documents.empty') }}</div>
          <template v-if="run.status === 'computed' && !stale">
            <p class="mt-2" data-test="pr-drafts-require-validation">{{ $t('payrollPopulation.draftGate') }}</p>
            <template v-if="pendingDecisions">
              <VBtn v-if="canWrite('workforce.payroll_validate')" variant="tonal" color="primary" data-test="pr-next-decision" @click="populationPanel?.decideNext()">
                {{ $t('payrollPopulation.nextDecision', { n: pendingDecisions }) }}
              </VBtn>
              <p v-else>{{ $t('payrollPopulation.hoursHandoff') }}</p>
            </template>
            <p v-if="incompleteRun" class="mt-2">{{ preparation.hint }}</p>
          </template>
          <template v-else-if="run.status === 'validated'">
            <VBtn v-if="canGenerate" class="mt-2" color="primary" :loading="store.loading" @click="handleGenerateDrafts">
              {{ $t('payroll.actions.generateDrafts') }}
            </VBtn>
            <p v-else>{{ $t('payrollPopulation.draftHandoff') }}</p>
          </template>
        </div>
      </VCardText>
      <VList v-else lines="two">
        <VListItem v-for="doc in runDocuments" :key="doc.id">
          <template #prepend>
            <VAvatar color="primary" variant="tonal" size="40"><VIcon icon="tabler-file-text" size="20" /></VAvatar>
          </template>
          <VListItemTitle>{{ doc.name || doc.template?.name || doc.template_code }}</VListItemTitle>
          <VListItemSubtitle>
            <span class="text-medium-emphasis">{{ formatDate(doc.generated_at) }}</span>
          </VListItemSubtitle>
          <template #append>
            <VBtn v-if="canReadComp && can('workforce_documents.view')" size="small" variant="text" :data-test="`pr-download-${doc.id}`" @click="downloadPayslip(doc)">
              {{ $t('common.download') }}
            </VBtn>
            <VChip v-if="doc.signature_status" size="small" :color="doc.signature_status === 'signed' ? 'success' : 'warning'" variant="tonal">
              {{ $t(`payroll.documents.signature.${doc.signature_status}`) }}
            </VChip>
          </template>
        </VListItem>
      </VList>
    </VCard>

    <!-- H. Employee preparation panel (C2) -->
    <EmployeePreparationPanel
      v-model="showLineDetailDialog"
      :detail="lineDetail"
      :run="run"
      :loading="lineDetailLoading"
      :can-read-comp="canReadComp"
      :can-recompute="canRecompute"
      @update:model-value="v => { if (!v) closeLineDetail() }"
      @go-timesheet="goTimesheet"
      @go-contract="goContract"
      @go-leave="goLeave"
      @go-fiche="goFiche"
      @recompute="handlePanelRecompute"
    />

    <!-- I. Validate dialog -->
    <VDialog v-model="showValidateDialog" max-width="500">
      <VCard>
        <VCardTitle>{{ $t('payroll.dialogs.validate.title') }}</VCardTitle>
        <VCardText>
          <p class="mb-4">{{ $t('payroll.dialogs.validate.message') }}</p>
          <VAlert v-if="population" type="info" variant="tonal" density="compact" class="mb-4" data-test="pr-validate-excluded">
            {{ $t('payrollPopulation.validateSummary', { calculated: population.counts.calculated, excluded: population.counts.excluded }) }}
          </VAlert>
          <AppTextField v-model="validationNote" data-test="pr-validate-note" type="textarea" :label="noteRequired ? $t('payroll.dialogs.validate.noteRequiredLabel') : $t('payroll.dialogs.validate.noteLabel')" :placeholder="$t('payroll.dialogs.validate.notePlaceholder')" rows="3" />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="showValidateDialog = false">{{ $t('payroll.dialogs.cancel') }}</VBtn>
          <VBtn data-test="pr-validate-confirm" color="success" :loading="store.loading" :disabled="!canConfirmValidation" @click="handleValidate">{{ $t('payroll.actions.validate') }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog v-model="showExportDialog" max-width="520">
      <VCard data-test="pr-export-consequences">
        <VCardTitle>{{ $t('payrollPopulation.exportConfirmTitle') }}</VCardTitle>
        <VCardText v-if="exportConsequences">
          <p>{{ $t('payrollPopulation.consequences', { lines: exportConsequences.lines, expected: exportConsequences.expected, excluded: exportConsequences.excluded }) }}</p>
          <ul v-if="population?.people" class="ms-4 mb-2">
            <li v-for="p in population.people.filter(x => x.state === 'excluded')" :key="p.employee_id">
              {{ p.name }} — {{ $t(`payrollPopulation.reasons.${p.exclusion.reason}`) }}<span v-if="p.exclusion.reference"> ({{ p.exclusion.reference }})</span>
            </li>
          </ul>
          <p v-if="exportConsequences.hours_not_valued_minutes">{{ $t('payrollPopulation.consequencesHours', { hours: `${Math.round(exportConsequences.hours_not_valued_minutes / 6) / 10} h` }) }}</p>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="showExportDialog = false">{{ $t('common.cancel') }}</VBtn>
          <VBtn color="primary" data-test="pr-export-confirm" @click="confirmExport">{{ $t('payrollPopulation.exportConfirm') }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- J. Delete confirmation dialog -->
    <VDialog v-model="showDeleteDialog" max-width="400">
      <VCard>
        <VCardTitle>{{ $t('payroll.dialogs.delete.title') }}</VCardTitle>
        <VCardText><p>{{ $t('payroll.dialogs.delete.message') }}</p></VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="showDeleteDialog = false">{{ $t('payroll.dialogs.cancel') }}</VBtn>
          <VBtn color="error" :loading="store.loading" @click="handleDelete">{{ $t('payroll.actions.delete') }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>

  <!-- Loading state -->
  <div v-else-if="store.loading" class="d-flex justify-center align-center py-16">
    <VProgressCircular indeterminate size="48" color="primary" />
  </div>
</template>
