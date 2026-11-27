<script setup>
import { $api } from '@/utils/api'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import CountingPanel from './_CountingPanel.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import StatusChip from '@/core/components/StatusChip.vue'
import { usePayrollStore } from '@/modules/company/workforce/payroll.store'
import { useI18n } from 'vue-i18n'
import PayrollDisclaimer from './_PayrollDisclaimer.vue'
import EmployeePreparationPanel from './_EmployeePreparationPanel.vue'
import PayrollDecisions from './_PayrollDecisions.vue'
import PayrollPopulation from './_PayrollPopulation.vue'
import TimesheetBatchApprove from '../time/_TimesheetBatchApprove.vue' // ADR-912 (U4) — reused at step ②

definePage({ path: '/company/workforce/payroll/:id(\\d+)', meta: { module: 'workforce_payroll', permission: 'workforce.payroll_prepare' } }) // ADR-820

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const route = useRoute()
const router = useRouter()
const store = usePayrollStore()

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
const calculationTotals = computed(() => store.currentRunTotals)
const hasCalculations = computed(() => store.currentRunCalculations?.length > 0)
// ADR-824 : la liste des lignes ne porte pas les montants calculés — lus dans les calculs déjà chargés (aucun recalcul)
const calcByLine = computed(() => Object.fromEntries((store.currentRunCalculations || []).map(c => [c.payroll_line_id, c])))
const lineDetail = computed(() => store.currentLineDetail)
const runDocuments = computed(() => store.currentRunDocuments)

// ADR-912 (U5) — the guided preparation : ① Effectif ② Temps ③ Heures à décider ④ Contrôle ⑤ Export.
// `?step=<key>` opens a step (deep links, recipes) ; otherwise the step of the REAL state (what needs doing first).
const STEP_KEYS = ['people', 'time', 'hours', 'control', 'export']
const population = ref(null) // ADR-910 R0 — loaded by PayrollPopulation (step ①)
const canPrepare = computed(() => can('workforce.payroll_prepare'))
const staleness = computed(() => store.currentRunSummary?.staleness || null)
const staleText = computed(() => Object.entries(staleness.value?.reasons || {}).map(([k, n]) => t(`payrollSteps.staleReasons.${k}`, { n }, n)).join(', '))
const hoursToDecide = computed(() => (population.value?.people || []).filter(p => p.hours_not_valued && !p.hours_not_valued.decision).length)
const stepItems = computed(() => {
  const c = population.value?.counts || {}

  return [
    { title: t('payrollSteps.people.label'), subtitle: population.value ? t('payrollSteps.people.sub', { missing: (c.missing || 0) + (c.blocked || 0), expected: c.expected || 0 }) : '', icon: 'tabler-users' },
    { title: t('payrollSteps.time.label'), subtitle: t('payrollSteps.time.sub'), icon: 'tabler-clock-check' },
    { title: t('payrollSteps.hours.label'), subtitle: t('payrollSteps.hours.sub', { n: hoursToDecide.value }, hoursToDecide.value), icon: 'tabler-hourglass' },
    { title: t('payrollSteps.control.label'), subtitle: t('payrollSteps.control.sub', { n: run.value?.anomaly_count ?? 0 }, run.value?.anomaly_count ?? 0), icon: 'tabler-list-check' },
    { title: t('payrollSteps.export.label'), subtitle: t(`payroll.workflow.${run.value?.status || 'draft'}`), icon: 'tabler-file-export' },
  ]
})
const askedStep = STEP_KEYS.indexOf(String(route.query.step || ''))
const step = ref(askedStep >= 0 ? askedStep : 0)
let stepChosen = askedStep >= 0
const goStep = n => { stepChosen = true; step.value = n }
watch(step, n => { stepChosen = true; router.replace({ query: { ...route.query, step: STEP_KEYS[n] } }) })
// the first time the run and its population are known, open the step of the real state (once, never against the user)
watch([run, population], ([r, pop]) => {
  if (stepChosen || !r || !pop) return
  stepChosen = true
  const c = pop.counts || {}
  step.value = ['validated', 'exported'].includes(r.status) ? 4
    : r.status === 'draft' ? 1
      : (c.missing || c.blocked) ? 0
        : hoursToDecide.value ? 2
          : 3
})

// ── Preparation guidance (honest, derived from status + calculations) ────────
const errorAnomalies = computed(() => (run.value?.anomalies ?? []).filter(a => a.severity === 'error'))
const blockingCount = computed(() => calculationTotals.value?.blocking_anomalies_count ?? 0)
const excludedCount = computed(() => new Set(errorAnomalies.value.map(a => a.employee_id).filter(Boolean)).size)
// ADR-910 R0 (GA-01) — a note never waives an excluded person : the validation needs a COMPLETE period (server rule,
// PayrollPopulation) ; the note is an optional comment
const populationComplete = computed(() => population.value?.complete === true)
const noteRequired = computed(() => false)
const canConfirmValidation = computed(() => populationComplete.value)
const preparation = computed(() => {
  const status = run.value?.status
  if (status === 'draft')
    return { step: t('payroll.prep.draft'), hint: t('payroll.prep.draftHint'), color: 'info', icon: 'tabler-calculator' }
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
  ...(canReadComp.value ? [
    { key: 'gross', icon: 'tabler-report-money', color: 'primary', label: 'payroll.totals.gross', value: formatCents(run.value?.total_gross_cents) },
    { key: 'net', icon: 'tabler-wallet', color: 'success', label: 'payroll.totals.netPayable', value: formatCents(calculationTotals.value?.net_payable_cents) },
    { key: 'cost', icon: 'tabler-building-bank', color: 'warning', label: 'payroll.totals.employerCost', value: formatCents(calculationTotals.value?.total_cost_employer_cents) },
  ] : []),
  { key: 'anomalies', icon: 'tabler-alert-triangle', color: run.value?.anomaly_count > 0 ? 'error' : 'secondary', label: 'payroll.totals.anomalies', value: run.value?.anomaly_count ?? 0, textClass: run.value?.anomaly_count > 0 ? 'text-error' : '' },
])
const anomalyGroups = computed(() => {
  const groups = {}
  for (const a of run.value?.anomalies || []) {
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
  const anomalies = line.anomalies ?? []
  if (anomalies.some(a => a.severity === 'error'))
    return { label: t('payroll.lineStatus.toFix'), color: 'error', icon: 'tabler-alert-circle' }
  if (anomalies.length)
    return { label: t('payroll.lineStatus.warning'), color: 'warning', icon: 'tabler-alert-triangle' }
  if (run.value?.status === 'draft')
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
  if (cents == null) return '\u2014'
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
const handleRecompute = () => withToast(() => store.recomputeRun(run.value.id), 'payroll.recomputed')

async function handleValidate() {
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
const canRecompute = computed(() => run.value?.status === 'computed' && can('workforce.payroll_prepare'))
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
  await withToast(() => store.recomputeRun(run.value.id), 'payroll.recomputed')
  if (openLineId.value) await store.fetchLineDetail(route.params.id, openLineId.value)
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
        <StatusChip domain="payrollRun" :status="run.status" />
        <span class="text-body-2 text-medium-emphasis">{{ $t('payroll.employeeCount', { n: run.employee_count }, run.employee_count) }}</span>
      </template>
      <template #actions>
        <!-- ADR-912 (U5) — the workflow actions live in their step ; the header keeps the rare ones behind ⋯ -->
        <IconBtn
          v-if="canPrepare && (run.status === 'draft' || run.status === 'computed')"
          :aria-label="$t('payrollSteps.more')"
          data-test="pr-more"
        >
          <VIcon icon="tabler-dots-vertical" />
          <VMenu activator="parent">
            <VList density="compact">
              <VListItem
                v-if="run.status === 'computed'"
                prepend-icon="tabler-refresh"
                :title="$t('payroll.actions.recompute')"
                @click="handleRecompute"
              />
              <VListItem
                v-if="run.status === 'draft'"
                prepend-icon="tabler-trash"
                :title="$t('payroll.actions.delete')"
                base-color="error"
                @click="showDeleteDialog = true"
              />
            </VList>
          </VMenu>
        </IconBtn>
      </template>
    </AppPageHeader>

    <!-- Honest capability disclaimer -->
    <PayrollDisclaimer />

    <!-- ADR-912 (U5) — the guided preparation : five steps, each with ONLY its information and its actions (same
         rights, same server rules R1.1 / GA-01..04 : the screen orders them, it decides nothing). -->
    <AppStepper
      v-model:current-step="step"
      :items="stepItems"
      class="mb-4"
      data-test="pr-stepper"
    />
    <VAlert
      v-if="staleness?.stale"
      type="warning"
      variant="tonal"
      class="mb-4"
      data-test="pr-stale"
    >
      <div class="d-flex flex-wrap align-center gap-2">
        <span>{{ $t('payrollSteps.stale', { what: staleText }) }}</span>
        <VSpacer />
        <VBtn
          v-if="canPrepare"
          size="small"
          variant="tonal"
          color="warning"
          :loading="store.loading"
          data-test="pr-stale-recompute"
          @click="handleRecompute"
        >
          {{ $t('payroll.actions.recompute') }}
        </VBtn>
      </div>
    </VAlert>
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

    <VWindow
      v-model="step"
      :touch="false"
    >
      <!-- ① Effectif : who the period covers, why someone is missing, the correction of each cause -->
      <VWindowItem
        :value="0"
        eager
      >
      <PayrollPopulation
        :run="run"
        section="people"
        @goto="goStep"
        @loaded="population = $event"
        @changed="store.fetchRun(route.params.id)"
      />
      </VWindowItem>

      <!-- ② Temps : generate the missing timesheets, approve the ready ones (ADR-912 U4), lock ; the counting rules -->
      <VWindowItem :value="1">
        <VCard
          class="mb-4"
          :title="$t('payrollSteps.time.title')"
          :subtitle="$t('payrollSteps.time.subtitle')"
        >
          <VCardText class="d-flex flex-wrap gap-2">
            <TimesheetBatchApprove
              :period-start="String(run.period_start).slice(0, 10)"
              :period-end="String(run.period_end).slice(0, 10)"
              @done="store.fetchRun(route.params.id)"
            />
            <VBtn
              variant="text"
              prepend-icon="tabler-file-time"
              :to="{ name: 'company-workforce-time', params: { tab: 'timesheets' } }"
            >
              {{ $t('payrollSteps.time.open') }}
            </VBtn>
          </VCardText>
        </VCard>
      <PayrollPopulation
        :run="run"
        section="time"
        @loaded="population = $event"
        @changed="store.fetchRun(route.params.id)"
      />
      <!-- E. Anomaly banner — ADR-822 : regroupées par type (une ligne par personne noyait la page) -->
      <!-- Lot 5 (C4) — which counting applies, comparative simulation of the run's period, dated switch -->
      <CountingPanel
        v-if="run?.period_start"
        :from="String(run.period_start).slice(0, 10)"
        :to="String(run.period_end).slice(0, 10)"
      />
      </VWindowItem>

      <!-- ③ Heures à décider : the quantity, why it is not valued, the decision (R1.1 unchanged) -->
      <VWindowItem :value="2">
      <PayrollDecisions
        v-if="run"
        :run="run"
        @changed="store.fetchRun(route.params.id)"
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
      </VWindowItem>

      <!-- ④ Contrôle : compute, totals, anomalies, the lines -->
      <VWindowItem :value="3">
      <div class="d-flex flex-wrap gap-2 mb-4" data-test="pr-control-actions">
            <VBtn v-if="run.status === 'draft'" v-can="'workforce.payroll_prepare'" color="info" :loading="store.loading" data-test="pr-compute" @click="handleCompute">
            <VIcon start icon="tabler-calculator" />{{ $t('payroll.actions.compute') }}
          </VBtn>
            <VBtn v-if="run.status === 'computed' && !hasCalculations" v-can="'workforce.payroll_prepare'" color="info" variant="outlined" :loading="store.loading" data-test="pr-compute-calc" @click="handleComputeCalculations">
            <VIcon start icon="tabler-math-function" />{{ $t('payroll.actions.computeCalculations') }}
          </VBtn>
      </div>
      <!-- D. Totaux — ADR-823 : bande compacte (montants réservés à workforce.compensation_read, inchangé) -->
      <VCard
        class="mb-6"
        data-test="payroll-run-totals"
      >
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
      <VAlert
        v-if="run.anomaly_count > 0 && run.anomalies?.length"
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
          <VChip size="x-small" label class="ms-1" :color="g.severity === 'error' ? 'warning' : 'info'" variant="tonal">{{ g.severity === 'error' ? $t('payroll.anomalies.excluded') : $t('payroll.anomalies.warning') }}</VChip>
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
      </VWindowItem>

      <!-- ⑤ Export : validate (four eyes, complete period), documents, export with its consequences, partial export -->
      <VWindowItem :value="4">
      <div class="d-flex flex-wrap gap-2 mb-4" data-test="pr-export-actions">
            <VBtn v-if="run.status === 'computed' && hasCalculations" v-can="'workforce.payroll_validate'" color="success" :loading="store.loading" :disabled="blockingCount > 0 || !populationComplete" data-test="pr-validate-open" @click="showValidateDialog = true">
            <VIcon start icon="tabler-check" />{{ $t('payroll.actions.validate') }}
          </VBtn>
            <VBtn v-if="run.status === 'validated'" v-can="'workforce.payroll_prepare'" variant="outlined" :loading="store.loading" @click="handleGenerateDrafts">
            <VIcon start icon="tabler-file-text" />{{ $t('payroll.actions.generateDrafts') }}
          </VBtn>
            <VBtn v-if="run.status === 'validated'" v-can="'workforce.payroll_prepare'" color="success" :loading="store.loading" :title="$t('payroll.actions.generateOfficialHint')" @click="handleGenerateOfficial">
            <VIcon start icon="tabler-file-certificate" />{{ $t('payroll.actions.generateOfficial') }}
          </VBtn>
            <VBtn v-if="run.status === 'validated'" v-can="'workforce.payroll_export'" color="primary" :loading="store.loading" data-test="pr-export" :title="$t('payroll.actions.exportHint')" @click="handleExport">
            <VIcon start icon="tabler-download" />{{ $t('payroll.actions.export') }}
          </VBtn>
      </div>
      <PayrollPopulation
        :run="run"
        section="export"
        @loaded="population = $event"
        @changed="store.fetchRun(route.params.id)"
      />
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
          </div>
        </VCardText>
        <VList v-else lines="two">
          <VListItem v-for="doc in runDocuments" :key="doc.id">
            <template #prepend>
              <VAvatar color="primary" variant="tonal" size="40"><VIcon icon="tabler-file-text" size="20" /></VAvatar>
            </template>
            <VListItemTitle>{{ doc.name }}</VListItemTitle>
            <VListItemSubtitle>
              <span class="text-medium-emphasis">{{ formatDate(doc.generated_at) }}</span>
            </VListItemSubtitle>
            <template #append>
              <VChip v-if="doc.signature_status" size="small" :color="doc.signature_status === 'signed' ? 'success' : 'warning'" variant="tonal">
                {{ $t(`payroll.documents.signature.${doc.signature_status}`) }}
              </VChip>
            </template>
          </VListItem>
        </VList>
      </VCard>
      </VWindowItem>
    </VWindow>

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
