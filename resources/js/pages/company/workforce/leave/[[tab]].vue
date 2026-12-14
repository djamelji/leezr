<script setup>
import PresenceDetectionAlert from '@/components/workforce/PresenceDetectionAlert.vue'
import AbsenceFilesQueue from './_AbsenceFilesQueue.vue' // ADR-910 R3 (GA-09)
import AbsenceFileDrawer from '@/components/workforce/AbsenceFileDrawer.vue'
import AbsencePolicyFields from './_AbsencePolicyFields.vue'
import PaidLeaveBasis from './_PaidLeaveBasis.vue'
import LeaveClosingPreview from './_LeaveClosingPreview.vue'
import LeaveAccrualRegularisations from './_LeaveAccrualRegularisations.vue'
import LeaveRightsTakeOver from './_LeaveRightsTakeOver.vue'
import LeaveReferenceReview from './_LeaveReferenceReview.vue'
import DeclareAbsenceDialog from '@/components/workforce/DeclareAbsenceDialog.vue'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import AppResponsiveDataView from '@/core/components/AppResponsiveDataView.vue'
import AppSectionNavigation from '@/core/components/AppSectionNavigation.vue'
import { useLeavesStore } from '@/modules/company/workforce/leaves.store'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { formatDays, formatMinutes, daysToHundredths, hundredthsToDays } from '@/utils/workUnits'
import TimeSpaceHeader from '@/components/workforce/TimeSpaceHeader.vue'
import { useDisplay } from 'vuetify'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import StatusChip from '@/core/components/StatusChip.vue'
import { $api } from '@/utils/api'
import EmployeePicker from '@/components/workforce/EmployeePicker.vue'
import LeaveCalendar from './_LeaveCalendar.vue'
import LeaveRequestDetailDialog from './_LeaveRequestDetailDialog.vue'

// ADR-820 — onglet dans le chemin (/leave/{calendar|config}), nom historique conservé, ancien `?tab=` réécrit.
definePage({ name: 'company-workforce-leave', meta: { module: 'workforce_leave', moduleHistory: true, historyEntry: true, anyPermission: ['workforce.leave_view_all', 'workforce.leave_approve', 'workforce.leave_manage'] } }) // ADR-914 A : the collective handling of absences, whatever the job title
const { t, locale } = useI18n()
const { width: viewportWidth } = useDisplay()
const { toast } = useAppToast()
const { can, canWrite } = useCan()
const store = useLeavesStore()
const employeesStore = useEmployeesStore()

// ── Tab navigation ───────────────────────────────────────────
const activeTab = ref('requests')

// ── Shared helpers ───────────────────────────────────────────
const formatDate = d => d ? new Date(d).toLocaleDateString(locale.value) : '\u2014'

// ADR-779 (UX4) — quantités de congés en jours lisibles (« 2,5 jours »), jamais en centièmes.
const formatDuration = hundredths => formatDays(hundredths, t, locale.value)

const getLeaveTypeColor = leaveType => {
  if (!leaveType) return 'primary'
  const colors = {
    conges_payes: 'success',
    rtt: 'info',
    maladie: 'error',
    sans_solde: 'warning',
    maternite: 'primary',
    paternite: 'primary',
    formation: 'secondary',
  }

  return colors[leaveType.key] || colors[leaveType.code] || 'primary'
}

const employeeItems = computed(() =>
  employeesStore.employees.map(e => ({
    title: `${e.first_name} ${e.last_name}`,
    value: e.id,
  })),
)

const leaveTypeItems = computed(() =>
  store.leaveTypes.map(lt => ({
    title: lt.name,
    value: lt.id,
  })),
)

// ══════════════════════════════════════════════════════════════
// TAB 1 — DEMANDES (Requests)
// ══════════════════════════════════════════════════════════════
const search = ref('')
const statusFilter = ref(null)
// ADR-962.14 (C-024 P1) — « Voir tout » from a person file keeps the person (?employee=), removable chip
const employeeFilter = ref(Number(useRoute().query.employee) || null)
const employeeFilterName = ref('')
watch(employeeFilter, async id => {
  employeeFilterName.value = ''
  if (!id) return
  // the person file read checks the perimeter ; the name never travels in the address
  try { employeeFilterName.value = (await $api(`/company/people/employee-${id}`))?.identity?.display_name || '' }
  catch { /* the chip keeps its neutral label */ }
}, { immediate: true })
const options = ref({ page: 1, itemsPerPage: 15, sortBy: [{ key: 'date_from', order: 'desc' }] })
const loading = ref(false)

const statusOptions = [
  { title: t('workforce.statuses.leave.pending'), value: 'pending' },
  { title: t('workforce.statuses.leave.approved'), value: 'approved' },
  { title: t('workforce.statuses.leave.rejected'), value: 'rejected' },
  { title: t('workforce.statuses.leave.consumed'), value: 'consumed' },
  { title: t('workforce.statuses.leave.cancelled'), value: 'cancelled' },
]

const headers = computed(() => [
  { title: t('leaves.columns.employee'), key: 'employee', sortable: false },
  { title: t('leaves.columns.type'), key: 'leave_type', sortable: false, width: 160, priority: 'important' },
  { title: t('leaves.columns.dates'), key: 'dates', sortable: true, width: 200, priority: 'essential' },
  { title: t('leaves.columns.duration'), key: 'days_count_hundredths', sortable: true, width: 100, priority: 'secondary' },
  { title: t('leaves.columns.status'), key: 'status', sortable: true, width: 120, priority: 'essential' },
  { title: '', key: 'actions', sortable: false, width: 120 },
])

const fetchData = async () => {
  loading.value = true
  try {
    await store.fetchLeaveRequests({
      status: statusFilter.value || undefined,
      employeeId: employeeFilter.value || undefined,
      perPage: options.value.itemsPerPage,
      page: options.value.page,
    })
  } finally {
    loading.value = false
  }
}

watch(employeeFilter, () => store.fetchStatistics({ employeeId: employeeFilter.value || undefined }))
watchDebounced([search, statusFilter, employeeFilter], () => {
  options.value.page = 1
  fetchData()
}, { debounce: 300 })

watch(options, fetchData, { deep: true })

// ── Stats ────────────────────────────────────────────────────
// Backend renvoie { [status]: { count, total_days_hundredths } } (LeaveRequestReadModel::statistics).
const pendingCount = computed(() => store.statistics?.pending?.count ?? 0)
const approvedCount = computed(() => store.statistics?.approved?.count ?? 0)
const rejectedCount = computed(() => store.statistics?.rejected?.count ?? 0)

// ── Drawer (create request) ─────────────────────────────────
const isDrawerOpen = ref(false)
const emptyForm = () => ({
  employee_id: null,
  leave_type_id: null,
  date_from: '',
  date_to: '',
  days_count_hundredths: null,
  reason: '',
  // ADR-717 — absence partielle (heures) sur une seule journée.
  partial: false,
  start_time: '',
  end_time: '',
})
const formData = ref(emptyForm())
const formLoading = ref(false)
const deductionHint = ref(null)

const resetForm = () => {
  formData.value = emptyForm()
  deductionHint.value = null
  formBalances.value = []
}

// ADR-779 (UX4) — la durée se lit et se saisit en JOURS (pas de 0,5) ; l'API garde les centièmes
// exacts. La valeur proposée vient du moteur (LeaveDeductionCalculator) ; elle reste modifiable et
// c'est la valeur transmise qui fait foi (règle ADR-717), le contrôle de solde restant serveur.
const durationDays = computed({
  get: () => hundredthsToDays(formData.value.days_count_hundredths),
  set: v => { formData.value.days_count_hundredths = daysToHundredths(v) },
})
const formBalances = ref([])
const loadFormBalances = async () => {
  formBalances.value = []
  if (!formData.value.employee_id) return
  try {
    const res = await store.fetchBalances(formData.value.employee_id)
    formBalances.value = res?.balances ?? res?.data ?? (Array.isArray(res) ? res : [])
  } catch { formBalances.value = [] }
}
const selectedBalance = computed(() => formBalances.value.find(b => b.leave_type_id === formData.value.leave_type_id) || null)
const balanceShort = computed(() => selectedBalance.value && formData.value.days_count_hundredths
  && (selectedBalance.value.usable ?? selectedBalance.value.available) < formData.value.days_count_hundredths) // as the server checks it
// Le moteur compte les jours calendaires : on signale une période qui contient un samedi ou un dimanche.
const rangeHasWeekend = computed(() => {
  const { date_from: a, date_to: b } = formData.value
  if (!a || !b || a === b) return false
  for (let d = new Date(`${a}T00:00:00`), end = new Date(`${b}T00:00:00`), i = 0; d <= end && i < 400; d.setDate(d.getDate() + 1), i++)
    if (d.getDay() === 0 || d.getDay() === 6) return true

  return false
})
const computedLabel = computed(() => deductionHint.value
  ? t('timeSpace.leave.computed', { days: formatDays(deductionHint.value.days_count_hundredths, t, locale.value), hours: formatMinutes(Math.round(deductionHint.value.hours_count_hundredths * 0.6)) })
  : '')

// Suggestion de décompte (jours/heures) selon le contrat — ne force rien, pré-remplit seulement.
let deductionSeq = 0 // ADR-779 : seule la dernière demande de calcul fait foi
const computeDeduction = async () => {
  if (!formData.value.employee_id || !formData.value.date_from || !formData.value.date_to) return
  if (formData.value.partial && (!formData.value.start_time || !formData.value.end_time)) return
  const seq = ++deductionSeq
  try {
    const res = await store.deductionPreview({
      employeeId: formData.value.employee_id,
      dateFrom: formData.value.date_from,
      dateTo: formData.value.date_to,
      startTime: formData.value.partial ? formData.value.start_time : null,
      endTime: formData.value.partial ? formData.value.end_time : null,
    })
    if (seq !== deductionSeq) return
    formData.value.days_count_hundredths = res.days_count_hundredths
    deductionHint.value = res
  } catch { /* suggestion indisponible → saisie manuelle */ }
}

const submitLeaveRequest = async () => {
  formLoading.value = true
  try {
    const created = await store.createLeaveRequest({
      employeeId: formData.value.employee_id,
      leaveTypeId: formData.value.leave_type_id,
      dateFrom: formData.value.date_from,
      dateTo: formData.value.date_to,
      daysCountHundredths: formData.value.days_count_hundredths,
      reason: formData.value.reason,
      startTime: formData.value.partial ? formData.value.start_time : null,
      endTime: formData.value.partial ? formData.value.end_time : null,
      hoursCountHundredths: formData.value.partial ? deductionHint.value?.hours_count_hundredths : null,
    })
    // ADR-962.68 — entered later than the company's notice : allowed for HR / a manager, said (and audited server-side)
    if (created?.notice_warning) toast(t('leaves.filedLate', { required: created.notice_warning.required_days, given: created.notice_warning.given_days }), 'warning')
    else toast(t('leaves.created'), 'success')
    isDrawerOpen.value = false
    resetForm()
    fetchData()
    store.fetchStatistics({ employeeId: employeeFilter.value || undefined })
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    formLoading.value = false
  }
}

// ── Approve / Reject / Cancel ────────────────────────────────
const confirmDialog = ref(false)
const confirmAction = ref(null)
const confirmTargetId = ref(null)
const confirmTitle = ref('')
const confirmText = ref('')
const confirmLoading = ref(false)

const impactedShifts = ref([])
const confirmItem = ref(null)
const openConfirm = async (action, item) => {
  confirmItem.value = item
  confirmAction.value = action
  confirmTargetId.value = item.id
  impactedShifts.value = []
  if (action === 'approve') {
    confirmTitle.value = t('leaves.confirm.approveTitle')
    confirmText.value = t('leaves.confirm.approveText', { name: item.employee?.first_name })
    // §7 — montrer au décideur les shifts publiés impactés AVANT d'approuver (aucun bannissement auto).
    try { impactedShifts.value = (await store.fetchImpactedShifts(item.id)).shifts ?? [] } catch { impactedShifts.value = [] }
  } else if (action === 'reject') {
    confirmTitle.value = t('leaves.confirm.rejectTitle')
    confirmText.value = t('leaves.confirm.rejectText', { name: item.employee?.first_name })
  } else if (action === 'cancel') {
    confirmTitle.value = t('leaves.confirm.cancelTitle')
    confirmText.value = t('leaves.confirm.cancelText')
  }
  confirmDialog.value = true
}

const executeConfirmAction = async () => {
  confirmLoading.value = true
  try {
    if (confirmAction.value === 'approve') {
      await store.approveLeaveRequest(confirmTargetId.value)
      toast(t('leaves.approved'), 'success')
    } else if (confirmAction.value === 'reject') {
      await store.rejectLeaveRequest(confirmTargetId.value)
      toast(t('leaves.rejected'), 'success')
    } else if (confirmAction.value === 'cancel') {
      await store.cancelLeaveRequest(confirmTargetId.value)
      toast(t('leaves.cancelled'), 'success')
    }
    confirmDialog.value = false
    fetchData()
    store.fetchStatistics({ employeeId: employeeFilter.value || undefined })
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
    confirmDialog.value = false
  } finally {
    confirmLoading.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// TAB 2 — CALENDRIER (W-G3 : vrai calendrier visuel, scope + filtres serveur)
// ══════════════════════════════════════════════════════════════
const calendarRef = ref()
const calDepartment = ref(null)
const calLeaveType = ref(null)
const calEmployee = ref(null)
const calStatuses = ref(['pending', 'approved', 'consumed'])

const calendarFilters = computed(() => ({
  departmentId: calDepartment.value || undefined,
  leaveTypeId: calLeaveType.value || undefined,
  employeeId: calEmployee.value || undefined,
  statuses: calStatuses.value?.length ? calStatuses.value : undefined,
}))

const calStatusOptions = [
  { title: t('workforce.statuses.leave.pending'), value: 'pending' },
  { title: t('workforce.statuses.leave.approved'), value: 'approved' },
  { title: t('workforce.statuses.leave.consumed'), value: 'consumed' },
  { title: t('workforce.statuses.leave.rejected'), value: 'rejected' },
  { title: t('workforce.statuses.leave.cancelled'), value: 'cancelled' },
]
const calDepartmentOptions = computed(() => employeesStore.departments.map(d => ({ title: d.name, value: d.id })))
const calLeaveTypeOptions = computed(() => store.leaveTypes.map(lt => ({ title: lt.name, value: lt.id })))

const selectedRequest = ref(null)
const detailOpen = ref(false)
const weekStartDay = ref(null) // W-G4B : préférence Company (premier jour de semaine)
const onSelectEvent = ev => { selectedRequest.value = ev; detailOpen.value = true }
const onCalendarUpdated = () => calendarRef.value?.refetch()
const resetCalFilters = () => { calDepartment.value = null; calLeaveType.value = null; calEmployee.value = null }

// ══════════════════════════════════════════════════════════════
// TAB 3 — SOLDES (Balances)
// ══════════════════════════════════════════════════════════════
const balancesEmployee = ref(null)
const balancesYear = ref(new Date().getFullYear())
const balancesLoading = ref(false)

const yearOptions = computed(() => {
  const currentYear = new Date().getFullYear()

  return [
    { title: String(currentYear - 1), value: currentYear - 1 },
    { title: String(currentYear), value: currentYear },
    { title: String(currentYear + 1), value: currentYear + 1 },
  ]
})

const balancesHeaders = computed(() => [
  { title: t('leaves.balances.leaveType'), key: 'leave_type', sortable: false },
  { title: t('leaves.balances.accrued'), key: 'accrued', sortable: false, width: 120 },
  { title: t('leaves.balances.consumed'), key: 'consumed', sortable: false, width: 120 },
  { title: t('leaves.balances.pending'), key: 'pending', sortable: false, width: 120 },
  { title: t('leaves.balances.adjusted'), key: 'adjusted', sortable: false, width: 120 },
  { title: t('leaves.balances.available'), key: 'available', sortable: false, width: 140 },
  ...(canWrite('workforce.leave_manage') ? [{ title: '', key: 'adjust', sortable: false, width: 110 }] : []),
])

// ADR-895 — HR adjustment of a balance : the SAME ledger (adjustment entry), a reason always, audited server side
const adjustTarget = ref(null)
const adjustDays = ref(null)
const adjustReason = ref('')
const adjustErrors = ref({})
const adjustBusy = ref(false)
const openAdjust = item => { adjustTarget.value = item; adjustDays.value = null; adjustReason.value = ''; adjustErrors.value = {} }
const submitAdjust = async () => {
  adjustBusy.value = true
  adjustErrors.value = {}
  try {
    await $api(`/workforce/employees/${balancesEmployee.value}/leave-adjustments`, { method: 'POST', body: {
      leave_type_id: adjustTarget.value.leave_type_id ?? adjustTarget.value.leave_type?.id ?? adjustTarget.value.id,
      amount_hundredths: Math.round(Number(adjustDays.value) * 100),
      reason: adjustReason.value,
    } })
    toast(t('leaves.adjust.done'), 'success')
    adjustTarget.value = null
    await fetchBalances()
  }
  catch (e) { adjustErrors.value = e?.data?.errors || { reason: [e?.data?.message || t('common.error')] } }
  finally { adjustBusy.value = false }
}

// ADR-823 — soldes de l'équipe (GET /workforce/leaves/balances, périmètre serveur)
const teamBalances = ref([])
const teamBalancesLoading = ref(false)
const fetchTeamBalances = async () => {
  teamBalancesLoading.value = true
  try { teamBalances.value = (await $api('/workforce/leaves/balances', { query: { year: balancesYear.value } })).data || [] }
  catch { teamBalances.value = [] }
  finally { teamBalancesLoading.value = false }
}
const teamBalanceTypes = computed(() => [...new Map(teamBalances.value.map(b => [b.leave_type_id, { id: b.leave_type_id, name: b.leave_type_name || b.leave_type_code }])).values()])
const teamBalanceRows = computed(() => {
  const rows = {}
  for (const b of teamBalances.value) {
    rows[b.employee_id] ??= { employee_id: b.employee_id, name: b.employee_name || '—', byType: {} }
    rows[b.employee_id].byType[b.leave_type_id] = b.available
  }

  return Object.values(rows).sort((a, b) => a.name.localeCompare(b.name))
})
watch([activeTab, balancesYear], () => { if (activeTab.value === 'balances' && !balancesEmployee.value) fetchTeamBalances() }, { immediate: true })

const fetchBalances = async () => {
  if (!balancesEmployee.value) return
  balancesLoading.value = true
  try {
    await store.fetchBalances(balancesEmployee.value, { year: balancesYear.value })
  } finally {
    balancesLoading.value = false
  }
}

watch([balancesEmployee, balancesYear], () => {
  if (balancesEmployee.value) fetchBalances()
})

// ══════════════════════════════════════════════════════════════
// TAB 4 — CONFIGURATION (Leave Types)
// ══════════════════════════════════════════════════════════════
const configLoading = ref(false)
const configOptions = ref({ page: 1, itemsPerPage: 15 })

const accrualModeOptions = [
  { title: t('leaves.config.accrualModes.monthly'), value: 'monthly' },
  { title: t('leaves.config.accrualModes.annual'), value: 'annual' },
  { title: t('leaves.config.accrualModes.none'), value: 'none' },
  { title: t('leaves.config.accrualModes.custom'), value: 'custom' },
]

const configHeaders = computed(() => [
  // ADR-824 : le libellé d'abord (le code technique passe en sous-titre)
  { title: t('leaves.config.columns.name'), key: 'name', sortable: false },
  { title: t('leaves.config.columns.accrualMode'), key: 'accrual_mode', sortable: false, width: 150 },
  { title: t('leaves.config.columns.annualDays'), key: 'annual_entitlement_hundredths', sortable: false, width: 130 },
  { title: t('leaves.config.columns.requiresApproval'), key: 'requires_approval', sortable: false, width: 130 },
  { title: t('leaves.config.columns.isPaid'), key: 'is_paid', sortable: false, width: 100 },
  // ADR-910 R3 (GA-10, GA-34) — the policy of the type and its state (absent / proposed / confirmed / imposed)
  { title: t('policyReview.column'), key: 'policy_review', sortable: false, width: 220 },
  { title: t('leaves.config.columns.active'), key: 'is_active', sortable: false, width: 100 },
  { title: '', key: 'actions', sortable: false, width: 100 },
])

const typesToReview = computed(() => (store.allLeaveTypes || []).filter(x => ['absent', 'proposed'].includes(x.policy_review?.state)).length) // ADR-910 R3

const fetchAllLeaveTypes = async () => {
  configLoading.value = true
  try {
    await store.fetchLeaveTypes({ all: true, force: true })
  } finally {
    configLoading.value = false
  }
}

// ── Leave Type Drawer (create/edit) ─────────────────────────
const isTypeDrawerOpen = ref(false)
const editingType = ref(null)
const typeFormLoading = ref(false)
const typeFormData = ref({
  code: '',
  name: '',
  description: '',
  accrual_mode: 'monthly',
  annual_entitlement_days: null,
  max_balance_hundredths: null,
  carry_over_hundredths: null,
  requires_approval: true,
  is_paid: true,
  sort_order: 0,
  // Finalisation 2 — the policy of the type
  policy: { category: null, durations: ['full', 'partial', 'multi'], counting_unit: null, justification_policy: 'none', justification_delay_hours: null, min_notice_days: 0, extendable: false, declarable_by: ['employee', 'manager', 'hr'], validated_by: ['manager', 'hr'], payroll_effect: null },
})

const isEditMode = computed(() => !!editingType.value)
// ADR-959.7 — a non-statutory type is configured with the month its right applies from (may precede the confirmation)
const acquisitionToConfigure = computed(() => editingType.value?.policy_review?.acquisition?.status === 'to_configure')
const acquisitionFrom = ref(new Date().toISOString().slice(0, 7))
const acquisitionMonths = computed(() => {
  const out = []
  const d = new Date()
  d.setDate(1)
  for (let i = 0; i < 24; i++) {
    out.push({ value: d.toISOString().slice(0, 7), title: d.toLocaleDateString(locale.value, { month: 'long', year: 'numeric' }) }) // the app's language, not the browser's
    d.setMonth(d.getMonth() - 1)
  }
  return out
})

const resetTypeForm = () => {
  editingType.value = null
  typeFormData.value = {
    code: '',
    name: '',
    description: '',
    accrual_mode: 'monthly',
    annual_entitlement_days: null,
    max_balance_hundredths: null,
    carry_over_hundredths: null,
    requires_approval: true,
    is_paid: true,
    sort_order: 0,
  // Finalisation 2 — the policy of the type
    policy: { category: null, durations: ['full', 'partial', 'multi'], counting_unit: null, justification_policy: 'none', justification_delay_hours: null, min_notice_days: 0, extendable: false, declarable_by: ['employee', 'manager', 'hr'], validated_by: ['manager', 'hr'], payroll_effect: null },
  }
}

const openCreateType = () => {
  resetTypeForm()
  isTypeDrawerOpen.value = true
}

const openEditType = leaveType => {
  editingType.value = leaveType
  typeFormData.value = {
    code: leaveType.code || '',
    name: leaveType.name || '',
    description: leaveType.description || '',
    accrual_mode: leaveType.accrual_mode || 'monthly',
    annual_entitlement_days: leaveType.policy_review?.entitlement?.status === 'to_decide' || leaveType.annual_entitlement_hundredths == null // M-D.1 : an agreement type (RTT…) still to decide opens EMPTY
      ? null
      : (leaveType.annual_entitlement_hundredths / 100),
    max_balance_hundredths: leaveType.max_balance_hundredths ?? null,
    carry_over_hundredths: leaveType.carry_over_hundredths ?? null,
    requires_approval: leaveType.requires_approval ?? true,
    is_paid: leaveType.is_paid ?? true,
    sort_order: leaveType.sort_order ?? 0,
    // ADR-910 R3 (GA-10) — a type without confirmed policy opens on its PROPOSAL ; the document stays to decide (never invented)
    policy: { category: leaveType.category ?? leaveType.policy_review?.proposal?.category ?? null, durations: leaveType.durations ?? leaveType.policy_review?.proposal?.durations ?? ['full', 'partial', 'multi'],
      counting_unit: leaveType.counting_unit ?? leaveType.policy_review?.proposal?.counting_unit ?? null,
      // ADR-962.68 (P2) — a paid leave type is proposed « no document » (the proposal carries it ; other natures stay to decide)
      justification_policy: leaveType.justification_policy ?? (['absent', 'proposed'].includes(leaveType.policy_review?.state) ? (leaveType.policy_review?.proposal?.justification_policy ?? null) : 'none'), justification_delay_hours: leaveType.justification_delay_hours ?? null, extendable: !!leaveType.extendable,
      min_notice_days: leaveType.min_notice_days ?? 0,
      declarable_by: leaveType.declarable_by ?? ['employee', 'manager', 'hr'], validated_by: leaveType.validated_by ?? ['manager', 'hr'], payroll_effect: leaveType.payroll_effect ?? null },
  }

  // M-D.2 — an agreement type's end of period : the Company's statement (nothing proposed while it is to decide)
  const pe = leaveType.policy_review?.period_end

  periodEnd.value = { stated: pe?.status === 'decided', carry_days: pe?.status === 'decided' ? pe.carry_over_hundredths / 100 : null, deadline_month: pe?.deadline_month ?? null }
  periodEndError.value = []
  isTypeDrawerOpen.value = true
}

// M-D.2 — end of the period of an agreement type (RTT…) : what is carried into the next year, until which month
const periodEnd = ref({ stated: false, carry_days: null, deadline_month: null })
const periodEndError = ref([])
const periodEndMonths = computed(() => Array.from({ length: 12 }, (_, i) => ({ value: i + 1, title: new Date(2026, i, 1).toLocaleDateString(locale.value, { month: 'long' }) })))

const periodEndPayload = () => {
  const pe = editingType.value?.policy_review?.period_end
  if (!pe || !periodEnd.value.stated)
    return null

  const next = { carry_over_hundredths: Math.round(Number(periodEnd.value.carry_days) * 100), carry_over_deadline_month: periodEnd.value.deadline_month || null }
  const same = pe.status === 'decided' && pe.carry_over_hundredths === next.carry_over_hundredths && (pe.deadline_month ?? null) === next.carry_over_deadline_month

  return same ? null : next
}

// M-D.1 — an agreement type (RTT…) : its figure is the Company's ; still to decide, it is asked before anything is sent
const entitlementError = ref([])

watch(() => typeFormData.value.annual_entitlement_days, () => { entitlementError.value = [] })

const submitLeaveType = async () => {
  // ADR-910 R3 (GA-10) — a policy is a DECISION : the category and the document rule are chosen, never left to a default
  if (!typeFormData.value.policy?.category || !typeFormData.value.policy?.justification_policy) {
    toast(t('policyReview.chooseFirst'), 'warning')

    return
  }
  if (periodEnd.value.stated && (periodEnd.value.carry_days === null || periodEnd.value.carry_days === '' || Number(periodEnd.value.carry_days) < 0)) {
    periodEndError.value = [t('policyReview.periodEnd.required')]
    document.querySelector('[data-test="period-end-carry"]')?.scrollIntoView({ block: 'center', behavior: 'smooth' })

    return
  }
  if (editingType.value?.policy_review?.entitlement?.status === 'to_decide' && (typeFormData.value.annual_entitlement_days === null || typeFormData.value.annual_entitlement_days === '')) {
    entitlementError.value = [t('policyReview.entitlementRequired')]
    document.querySelector('[data-test="leave-type-entitlement"]')?.scrollIntoView({ block: 'center', behavior: 'smooth' })

    return
  }
  typeFormLoading.value = true
  try {
    const payload = {
      code: typeFormData.value.code,
      name: typeFormData.value.name,
      description: typeFormData.value.description || null,
      accrual_mode: typeFormData.value.accrual_mode,
      annual_entitlement_hundredths: typeFormData.value.annual_entitlement_days != null
        ? Math.round(typeFormData.value.annual_entitlement_days * 100)
        : null,
      max_balance_hundredths: typeFormData.value.max_balance_hundredths,
      carry_over_hundredths: typeFormData.value.carry_over_hundredths,
      requires_approval: typeFormData.value.requires_approval,
      is_paid: typeFormData.value.is_paid,
      sort_order: typeFormData.value.sort_order,
      ...typeFormData.value.policy, // Finalisation 2 : the Company's policy of the type
      ...(acquisitionToConfigure.value ? { acquisition_from: acquisitionFrom.value } : {}), // ADR-959.7
      ...(periodEndPayload() ? { period_end: periodEndPayload() } : {}), // M-D.2
    }

    if (isEditMode.value) {
      await store.updateLeaveType(editingType.value.id, payload)
      toast(t('leaves.config.updated'), 'success')
    } else {
      await store.createLeaveType(payload)
      toast(t('leaves.config.created'), 'success')
    }
    isTypeDrawerOpen.value = false
    resetTypeForm()
    fetchAllLeaveTypes()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    typeFormLoading.value = false
  }
}

// ── Delete leave type ────────────────────────────────────────
const deleteTypeDialog = ref(false)
const deleteTypeTarget = ref(null)

const openDeleteType = leaveType => {
  deleteTypeTarget.value = leaveType
  deleteTypeDialog.value = true
}

const confirmDeleteType = async () => {
  try {
    await store.deleteLeaveType(deleteTypeTarget.value.id)
    toast(t('leaves.config.deleted'), 'success')
    deleteTypeDialog.value = false
    deleteTypeTarget.value = null
    fetchAllLeaveTypes()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
    deleteTypeDialog.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// INIT
// ══════════════════════════════════════════════════════════════
const route = useRoute()
const router = useRouter()

onMounted(async () => {
  // W-G3 : deep-link depuis la fiche collaborateur (?tab=calendar&employee=<id>).
  // ADR-824 : un onglet inconnu affichait une page vide → alias lisible (types → config), sinon repli sur Demandes.
  if (route.params.tab || route.query.tab) {
    const asked = String(route.params.tab || route.query.tab)
    const alias = { types: 'config', 'leave-types': 'config' }[asked] || asked
    activeTab.value = ['requests', 'files', 'calendar', 'balances', 'config'].includes(alias) ? alias : 'requests'
  }
  if (route.query.employee) calEmployee.value = Number(route.query.employee)
  if (route.query.employee && activeTab.value === 'balances') balancesEmployee.value = Number(route.query.employee) // MF-2 : from the person's file alert

  await Promise.all([
    fetchData(),
    store.fetchLeaveTypes(),
    store.fetchStatistics({ employeeId: employeeFilter.value || undefined }),
    employeesStore.fetchEmployees({ perPage: 200 }),
  ])
})

// Lazy-load tab data on first visit
const calendarLoaded = ref(false)
// ADR-779 (UX4) — plafond et report saisis en JOURS (l'API garde des centièmes exacts).
const typeMoreOpen = ref(false)
const maxBalanceDays = computed({
  get: () => hundredthsToDays(typeFormData.value.max_balance_hundredths),
  set: v => { typeFormData.value.max_balance_hundredths = daysToHundredths(v) },
})
const carryOverDays = computed({
  get: () => hundredthsToDays(typeFormData.value.carry_over_hundredths),
  set: v => { typeFormData.value.carry_over_hundredths = daysToHundredths(v) },
})
const configLoaded = ref(false)

watch(activeTab, tab => {
  const { tab: _, ...query } = route.query
  const param = tab === 'requests' ? undefined : tab
  if (route.params.tab !== param || route.query.tab !== undefined) router.replace({ name: 'company-workforce-leave', params: { tab: param }, query })
  if (tab === 'calendar' && !calendarLoaded.value) {
    calendarLoaded.value = true
    // Options de filtre (le calendrier se charge lui-même via datesSet, scope serveur).
    employeesStore.fetchDepartments()
    store.fetchLeaveTypes({ all: true })
    $api('/workforce/config/week-start').then(r => { weekStartDay.value = r.week_start_day }).catch(() => {})
  } else if (tab === 'config' && !configLoaded.value) {
    configLoaded.value = true
    fetchAllLeaveTypes()
  }
})

// ADR-861 (L7.8) — leave sections (same four, same order)
const leaveSections = computed(() => [
  { value: 'requests', label: t('leaves.tabs.requests'), icon: 'tabler-list' },
  // ADR-910 R3 (GA-09) — the absence files to handle (documents, deadlines, decisions), for who decides
  ...(can('workforce.leave_approve') || can('workforce.leave_manage') ? [{ value: 'files', label: t('absenceQueue.tab'), icon: 'tabler-file-certificate' }] : []),
  { value: 'calendar', label: t('leaves.tabs.calendar'), icon: 'tabler-calendar' },
  { value: 'balances', label: t('leaves.tabs.balances'), icon: 'tabler-chart-bar' },
  // ADR-962.27 (C-051) : absence types, acquisition and closing are CONFIGURED from Réglages › Organisation & RH ›
  // Types d'absence (that entry opens this tab) — not offered among the daily tabs ; shown only when opened from there
  ...(activeTab.value === 'config' ? [{ value: 'config', label: t('leaves.tabs.config'), icon: 'tabler-settings' }] : []),
])
// ADR-861 (L7.8) — the actions a row offers on a phone (same rules as the desktop buttons : approve/reject need the right)
const rowActions = item => [
  item.status === 'pending' && canWrite('workforce.leave_approve') && { key: 'approve', icon: 'tabler-check', color: 'success', label: t('leaves.actions.approve') },
  item.status === 'pending' && canWrite('workforce.leave_approve') && { key: 'reject', icon: 'tabler-x', color: 'error', label: t('leaves.actions.reject') },
  (item.status === 'pending' || item.status === 'approved') && { key: 'cancel', icon: 'tabler-ban', color: 'secondary', label: t('leaves.actions.cancel') },
].filter(Boolean)

// ADR-878 — another validator's decision or a new request appears without reloading.
useLiveRefresh(['leave'], () => fetchData())

const declareAbsenceOpen = ref(false) // Lot 3
const absenceFileOpen = ref(false) // ADR-910 R3
// ADR-912 (U4, UX-22) — the choices of the single « Absence » button, by effective permission (never by role name)
const absenceChoices = computed(() => [
  canWrite('workforce.leave_approve') ? { key: 'declare', icon: 'tabler-calendar-x', label: t('absenceDialog.title'), test: 'leave-declare-absence', open: () => { declareAbsenceOpen.value = true } } : null,
  canWrite('workforce.leave_request') ? { key: 'request', icon: 'tabler-calendar-plus', label: t('leaves.newRequest'), test: 'leave-new', open: () => { isDrawerOpen.value = true } } : null,
].filter(Boolean))
const absenceFileId = ref(null)
// ADR-912 U0 (UX-08) — « ?file=<id> » (notification, À décider) opens THAT absence file, not just the queue.
// The drawer's own read (AbsenceFileController::show) still decides what this account may see.
if (Number(route.query.file)) { absenceFileId.value = Number(route.query.file); absenceFileOpen.value = true }
</script>

<template>
  <div>
    <SettingsReturnLink /> <!-- ADR-781 -->
    <!-- ADR-779 (UX4) — en-tête commun « Planning & temps » (vue Absences) -->
    <TimeSpaceHeader
      active="leave"
      :subtitle="$t('leaves.subtitle')"
    >
      <template #actions>
      <!-- ADR-912 (U4, UX-22) — ONE « Absence » button : it offers what THIS user may do (declare a colleague's
           absence : leave_approve ; ask for one's own leave : leave_request) — a single choice opens it directly. -->
      <template v-if="activeTab === 'requests' && absenceChoices.length === 1">
        <VBtn
          color="primary"
          :prepend-icon="absenceChoices[0].icon"
          :data-test="absenceChoices[0].test"
          @click="absenceChoices[0].open()"
        >
          {{ absenceChoices[0].label }}
        </VBtn>
      </template>
      <VBtn
        v-else-if="activeTab === 'requests' && absenceChoices.length > 1"
        color="primary"
        prepend-icon="tabler-calendar-plus"
        append-icon="tabler-chevron-down"
        data-test="leave-absence-menu"
      >
        {{ $t('leaves.absenceButton') }}
        <VMenu activator="parent">
          <VList density="compact">
            <VListItem
              v-for="c in absenceChoices"
              :key="c.key"
              :prepend-icon="c.icon"
              :title="c.label"
              :data-test="c.test"
              @click="c.open()"
            />
          </VList>
        </VMenu>
      </VBtn>
      <VBtn
        v-if="activeTab === 'config'"
        v-can.write="'workforce.leave_manage'"
        color="primary"
        prepend-icon="tabler-plus"
        @click="openCreateType"
      >
        {{ $t('leaves.config.newType') }}
      </VBtn>
      </template>
    </TimeSpaceHeader>
    <AbsenceFileDrawer
      v-model="absenceFileOpen"
      :leave-id="absenceFileId"
      @changed="() => store.fetchLeaveRequests?.()"
    />
    <DeclareAbsenceDialog
      v-model="declareAbsenceOpen"
      @declared="() => store.fetchLeaveRequests?.()"
    />

    <!-- ADR-861 (L7.8) : the same section navigation as « Temps & pointages » (was a second pill bar under the views) -->
    <PresenceDetectionAlert /> <!-- G.1 : automatic absences depend on the detection really running -->
    <AppSectionNavigation
      v-model="activeTab"
      :sections="leaveSections"
      class="mb-6"
      data-test="leave-sections"
    />

    <VWindow v-model="activeTab">
      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: DEMANDES                                          -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="requests">
        <!-- ADR-822 — indicateurs compacts et CLIQUABLES : un clic filtre la liste (la file « à traiter »
             compte toutes les demandes en attente ; approuvées / refusées = année en cours). -->
        <VCard
          class="mb-6"
          data-test="leave-stats"
        >
          <VRow
            no-gutters
            class="text-center"
          >
            <VCol
              v-for="st in [{ key: 'pending', n: pendingCount, color: 'warning', icon: 'tabler-hourglass' }, { key: 'approved', n: approvedCount, color: 'success', icon: 'tabler-check' }, { key: 'rejected', n: rejectedCount, color: 'error', icon: 'tabler-x' }]"
              :key="st.key"
              cols="4"
              class="border-e"
            >
              <VBtn
                variant="text"
                block
                height="auto"
                class="py-4 rounded-0"
                :color="statusFilter === st.key ? st.color : undefined"
                :active="statusFilter === st.key"
                :data-test="`leave-stat-${st.key}`"
                @click="statusFilter = statusFilter === st.key ? null : st.key"
              >
                <div class="d-flex flex-column flex-sm-row align-center gap-2">
                  <VAvatar
                    :color="st.color"
                    variant="tonal"
                    rounded
                    size="36"
                  >
                    <VIcon :icon="st.icon" />
                  </VAvatar>
                  <div class="text-sm-start">
                    <div class="text-h5 font-weight-medium">
                      {{ st.n }}
                    </div>
                    <div class="text-caption text-medium-emphasis text-none">
                      {{ $t(`leaves.stats.${st.key}`) }}<span v-if="st.key !== 'pending'"> · {{ new Date().getFullYear() }}</span>
                    </div>
                  </div>
                </div>
              </VBtn>
            </VCol>
          </VRow>
        </VCard>

        <!-- Filters + Table -->
        <VCard>
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="search"
                  :placeholder="$t('leaves.searchPlaceholder')"
                  prepend-inner-icon="tabler-search"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppSelect
                  v-model="statusFilter"
                  :items="statusOptions"
                  :placeholder="$t('leaves.filterStatus')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                v-if="employeeFilter"
                cols="12"
                md="auto"
                class="d-flex align-center"
              >
                <VChip
                  closable
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-user"
                  data-test="leave-employee-filter"
                  @click:close="employeeFilter = null"
                >
                  {{ employeeFilterName || $t('leaves.filterOnePerson') }}
                </VChip>
              </VCol>
            </VRow>
          </VCardText>

          <!-- ADR-861 (L7.8) : table on desktop, compact touch list on a phone (was a table scrolling sideways) -->
          <AppResponsiveDataView
            v-model:options="options"
            :headers="headers"
            :items="store.leaveRequests"
            :items-length="store.totalRequests"
            :loading="loading"
            data-test="leave-requests"
          >
            <template #mobile-item="{ item }">
              <div class="d-flex align-center justify-space-between gap-2">
                <span class="font-weight-medium text-truncate">{{ item.employee?.first_name }} {{ item.employee?.last_name }}</span>
                <StatusChip
                  :status="item.status"
                  domain="leave"
                  size="x-small"
                >
                  {{ $t(`workforce.statuses.leave.${item.status}`) }}
                </StatusChip>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ item.leave_type?.name || '\u2014' }} · {{ formatDate(item.date_from) }} → {{ formatDate(item.date_to) }} · {{ formatDuration(item.days_count_hundredths) }}
              </div>
            </template>
            <template #mobile-append="{ item }">
              <div class="d-flex">
                <VBtn
                  v-for="a in rowActions(item)"
                  :key="a.key"
                  icon
                  variant="text"
                  size="small"
                  :color="a.color"
                  :title="a.label"
                  :aria-label="a.label"
                  @click.stop="openConfirm(a.key, item)"
                >
                  <VIcon
                    :icon="a.icon"
                    size="18"
                  />
                </VBtn>
              </div>
            </template>
            <!-- Employee -->
            <template #item.employee="{ item }">
              <div class="d-flex align-center gap-3 py-2">
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="38"
                >
                  <span class="text-sm font-weight-medium">
                    {{ (item.employee?.first_name?.[0] || '') + (item.employee?.last_name?.[0] || '') }}
                  </span>
                </VAvatar>
                <div class="font-weight-medium">
                  {{ item.employee?.first_name }} {{ item.employee?.last_name }}
                </div>
              </div>
            </template>

            <!-- Leave Type -->
            <template #item.leave_type="{ item }">
              <VChip
                :color="getLeaveTypeColor(item.leave_type)"
                size="small"
                variant="tonal"
              >
                {{ item.leave_type?.name || '\u2014' }}
              </VChip>
            </template>

            <!-- Dates -->
            <template #item.dates="{ item }">
              {{ formatDate(item.date_from) }} &rarr; {{ formatDate(item.date_to) }}
            </template>

            <!-- Duration -->
            <template #item.days_count_hundredths="{ item }">
              {{ formatDuration(item.days_count_hundredths) }}
            </template>

            <!-- Status -->
            <template #item.status="{ item }">
              <StatusChip
                :status="item.status"
                domain="leave"
              >
                {{ $t(`workforce.statuses.leave.${item.status}`) }}
              </StatusChip>
            </template>

            <!-- Actions -->
            <template #item.actions="{ item }">
              <div class="d-flex gap-1">
                <!-- ADR-910 R3 (GA-09) — the absence file straight from the list (documents, decisions, history) -->
                <VBtn
                  icon
                  variant="text"
                  size="x-small"
                  color="secondary"
                  :title="$t('absenceQueue.open')"
                  :aria-label="$t('absenceQueue.open')"
                  :data-test="`leave-file-${item.id}`"
                  @click.stop="absenceFileId = item.id; absenceFileOpen = true"
                >
                  <VIcon
                    icon="tabler-folder-open"
                    size="18"
                  />
                </VBtn>
                <VBtn
                  v-if="item.status === 'pending'"
                  v-can.write="'workforce.leave_approve'"
                  icon
                  variant="text"
                  size="x-small"
                  color="success"
                  :title="$t('leaves.actions.approve')"
                  :aria-label="$t('leaves.actions.approve')"
                  :data-test="`leave-approve-${item.id}`"
                  @click.stop="openConfirm('approve', item)"
                >
                  <VIcon
                    icon="tabler-check"
                    size="18"
                  />
                </VBtn>
                <VBtn
                  v-if="item.status === 'pending'"
                  v-can.write="'workforce.leave_approve'"
                  icon
                  variant="text"
                  size="x-small"
                  color="error"
                  :title="$t('leaves.actions.reject')"
                  :aria-label="$t('leaves.actions.reject')"
                  :data-test="`leave-reject-${item.id}`"
                  @click.stop="openConfirm('reject', item)"
                >
                  <VIcon
                    icon="tabler-x"
                    size="18"
                  />
                </VBtn>
                <VBtn
                  v-if="item.status === 'pending' || item.status === 'approved'"
                  icon
                  variant="text"
                  size="x-small"
                  color="secondary"
                  :title="$t('leaves.actions.cancel')"
                  :aria-label="$t('leaves.actions.cancel')"
                  :data-test="`leave-cancel-${item.id}`"
                  @click.stop="openConfirm('cancel', item)"
                >
                  <VIcon
                    icon="tabler-ban"
                    size="18"
                  />
                </VBtn>
              </div>
            </template>

            <!-- Empty state -->
            <template #no-data>
              <div class="text-center pa-8">
                <VIcon
                  icon="tabler-beach"
                  size="48"
                  color="success"
                  class="mb-4"
                />
                <h6 class="text-h6 mb-2">
                  {{ $t('workforce.emptyStates.leave.title') }}
                </h6>
                <p class="text-body-1 text-medium-emphasis mb-4">
                  {{ $t('workforce.emptyStates.leave.description') }}
                </p>
                <VBtn
                  v-can.write="'workforce.leave_request'"
                  color="primary"
                  prepend-icon="tabler-calendar-plus"
                  @click="isDrawerOpen = true"
                >
                  {{ $t('leaves.newRequest') }}
                </VBtn>
              </div>
            </template>
          </AppResponsiveDataView>
        </VCard>
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: CALENDRIER                                        -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="files">
        <AbsenceFilesQueue v-if="activeTab === 'files'" />
      </VWindowItem>

      <VWindowItem value="calendar">
        <VCard>
          <!-- Filtres (serveur) + l\u00e9gende -->
          <VCardText>
            <VRow>
              <VCol cols="12" sm="6" md="3">
                <AppSelect
                  v-model="calDepartment"
                  :items="calDepartmentOptions"
                  :placeholder="$t('employees.filters.department')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol cols="12" sm="6" md="3">
                <AppSelect
                  v-model="calLeaveType"
                  :items="calLeaveTypeOptions"
                  :placeholder="$t('leaves.columns.type')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol cols="12" sm="6" md="3">
                <EmployeePicker
                  v-model="calEmployee"
                  :label="$t('employees.filters.manager') ? $t('leaves.columns.employee') : ''"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol cols="12" sm="6" md="3">
                <AppSelect
                  v-model="calStatuses"
                  :items="calStatusOptions"
                  :placeholder="$t('leaves.columns.status')"
                  multiple
                  chips
                  closable-chips
                  density="compact"
                />
              </VCol>
            </VRow>
            <!-- L\u00e9gende statuts -->
            <div class="d-flex gap-4 flex-wrap mt-1 text-caption align-center">
              <span class="d-flex align-center gap-1"><span class="legend-dot legend-dot--pending" />{{ $t('workforce.statuses.leave.pending') }}</span>
              <span class="d-flex align-center gap-1"><span class="legend-dot legend-dot--approved" />{{ $t('workforce.statuses.leave.approved') }}</span>
              <span class="d-flex align-center gap-1"><span class="legend-dot legend-dot--consumed" />{{ $t('workforce.statuses.leave.consumed') }}</span>
              <VSpacer />
              <VBtn
                variant="text"
                size="small"
                prepend-icon="tabler-filter-off"
                @click="resetCalFilters"
              >
                {{ $t('employees.filters.reset') }}
              </VBtn>
            </div>
          </VCardText>

          <VDivider />

          <VCardText>
            <LeaveCalendar
              ref="calendarRef"
              :filters="calendarFilters"
              :first-day="weekStartDay"
              @select="onSelectEvent"
            />
          </VCardText>
        </VCard>

        <LeaveRequestDetailDialog
          v-model="detailOpen"
          :request="selectedRequest"
          :all-events="store.calendar"
          @updated="onCalendarUpdated"
        />
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: SOLDES                                            -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="balances">
        <LeaveAccrualRegularisations v-if="canWrite('workforce.leave_manage')" />
        <VCard>
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppAutocomplete
                  v-model="balancesEmployee"
                  :items="employeeItems"
                  :label="$t('leaves.balances.selectEmployee')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppSelect
                  v-model="balancesYear"
                  :items="yearOptions"
                  :label="$t('leaves.balances.year')"
                  density="compact"
                />
              </VCol>
            </VRow>
          </VCardText>

          <VDivider />

          <template v-if="balancesEmployee">
            <!-- MF-2 (J-03) — a backdated contract : rights HR takes over explicitly -->
            <LeaveRightsTakeOver
              v-if="canWrite('workforce.leave_manage')"
              :employee-id="balancesEmployee"
              @done="fetchBalances"
            />
            <VDataTableServer
              :headers="balancesHeaders"
              :items="store.balances"
              :items-length="store.balances.length"
              :loading="balancesLoading"
              :items-per-page="-1"
              class="text-no-wrap"
              hide-default-footer
            >
              <!-- Leave Type -->
              <template #item.leave_type="{ item }">
                <VChip
                  :color="getLeaveTypeColor(item.leave_type || item)"
                  size="small"
                  variant="tonal"
                >
                  {{ item.leave_type?.name || item.name || '\u2014' }}
                </VChip>
              </template>

              <!-- Accrued -->
              <template #item.accrued="{ item }">
                <span class="font-weight-medium">
                  {{ formatDuration(item.accrued_hundredths ?? item.accrued) }}
                </span>
              </template>

              <!-- Consumed -->
              <template #item.consumed="{ item }">
                <span class="text-error">
                  {{ formatDuration(item.consumed_hundredths ?? item.consumed) }}
                </span>
              </template>

              <!-- Pending -->
              <template #item.pending="{ item }">
                <span class="text-warning">
                  {{ formatDuration(item.pending_hundredths ?? item.pending) }}
                </span>
              </template>

              <!-- Available -->
              <template #item.available="{ item }">
                <VChip
                  :color="(item.available_hundredths ?? item.available ?? 0) > 0 ? 'success' : 'error'"
                  size="small"
                  variant="tonal"
                >
                  {{ formatDuration(item.available_hundredths ?? item.available) }}
                </VChip>
              </template>

              <!-- ADR-895 — adjusted (ledger adjustments) and the HR adjustment action -->
              <template #item.adjusted="{ item }">
                <span class="text-medium-emphasis">{{ formatDuration(item.adjusted_hundredths ?? item.adjusted ?? 0) }}</span>
              </template>
              <template #item.adjust="{ item }">
                <VBtn
                  size="small"
                  variant="text"
                  prepend-icon="tabler-adjustments"
                  :data-test="`leave-adjust-${item.leave_type_id ?? item.leave_type?.id ?? item.id}`"
                  @click="openAdjust(item)"
                >
                  {{ t('leaves.adjust.action') }}
                </VBtn>
              </template>

              <!-- Empty state -->
              <template #no-data>
                <div class="text-center pa-8">
                  <VIcon
                    icon="tabler-chart-bar-off"
                    size="48"
                    color="secondary"
                    class="mb-4"
                  />
                  <h6 class="text-h6 mb-2">
                    {{ $t('leaves.balances.empty') }}
                  </h6>
                  <p class="text-body-1 text-medium-emphasis">
                    {{ $t('leaves.balances.emptyDescription') }}
                  </p>
                </div>
              </template>
            </VDataTableServer>
          </template>

          <!-- ADR-823 — vue d'équipe : solde disponible par personne et par type (mêmes soldes du registre,
               périmètre du lecteur appliqué par le serveur) ; un clic ouvre le détail de la personne. -->
          <template v-else>
            <VProgressLinear
              v-if="teamBalancesLoading"
              indeterminate
            />
            <VTable
              v-if="teamBalanceRows.length"
              class="text-no-wrap"
              hover
              data-test="leave-team-balances"
            >
              <thead>
                <tr>
                  <th>{{ $t('leaves.columns.employee') }}</th>
                  <th
                    v-for="lt in teamBalanceTypes"
                    :key="lt.id"
                    class="text-end"
                  >
                    {{ lt.name }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in teamBalanceRows"
                  :key="row.employee_id"
                  class="cursor-pointer"
                  @click="balancesEmployee = row.employee_id"
                >
                  <td class="font-weight-medium">
                    {{ row.name }}
                  </td>
                  <td
                    v-for="lt in teamBalanceTypes"
                    :key="lt.id"
                    class="text-end"
                  >
                    <span
                      v-if="row.byType[lt.id] !== undefined"
                      :class="row.byType[lt.id] > 0 ? '' : 'text-error'"
                    >{{ formatDuration(row.byType[lt.id]) }}</span>
                    <span
                      v-else
                      class="text-disabled"
                    >—</span>
                  </td>
                </tr>
              </tbody>
            </VTable>
            <div
              v-else-if="!teamBalancesLoading"
              class="text-center pa-8"
            >
              <VIcon
                icon="tabler-chart-bar-off"
                size="48"
                color="secondary"
                class="mb-4"
              />
              <h6 class="text-h6 mb-2">
                {{ $t('leaves.balances.empty') }}
              </h6>
              <p class="text-body-1 text-medium-emphasis">
                {{ $t('leaves.balances.teamHint') }}
              </p>
            </div>
          </template>
        </VCard>
        <LeaveClosingPreview v-if="canWrite('workforce.leave_manage')" />
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: CONFIGURATION                                     -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="config">
        <LeaveReferenceReview
          v-if="canWrite('workforce.leave_manage')"
          @decided="store.fetchLeaveTypes({ all: true, force: true })"
        />
        <VAlert
          v-if="typesToReview > 0"
          type="warning"
          variant="tonal"
          class="mb-4"
          data-test="policy-review-banner"
        >
          {{ $t('policyReview.banner', { n: typesToReview }) }}
        </VAlert>
        <VCard>
          <VDataTableServer
            v-model:options="configOptions"
            :headers="configHeaders"
            :items="store.allLeaveTypes"
            :items-length="store.allLeaveTypes.length"
            :loading="configLoading"
            class="text-no-wrap"
          >
            <!-- Code -->
            <template #item.code="{ item }">
              <span class="font-weight-medium text-primary">
                {{ item.code }}
              </span>
            </template>

            <!-- Name (+ code technique, + description) -->
            <template #item.name="{ item }">
              <div class="py-2">
                <span class="font-weight-medium text-high-emphasis">{{ item.name }}</span>

                <VChip
                  v-if="item.is_system"
                  size="x-small"
                  label
                  variant="tonal"
                  class="ms-2"
                >
                  {{ $t('leaves.config.system') }}
                  <VTooltip
                    activator="parent"
                    location="top"
                    :text="$t('leaves.config.systemHint')"
                  />
                </VChip>
                <!-- ADR-962.70 — where the type comes from (read only) -->
                <VChip
                  v-if="item.metadata?.origin"
                  size="x-small"
                  label
                  variant="outlined"
                  class="ms-2"
                  :data-test="`leave-type-origin-${item.code}`"
                >
                  {{ $te(`leaves.config.origin.${item.metadata.origin}`) ? $t(`leaves.config.origin.${item.metadata.origin}`) : item.metadata.origin }}
                  <VTooltip
                    activator="parent"
                    location="top"
                    :text="$te(`leaves.config.originHint.${item.metadata.origin}`) ? $t(`leaves.config.originHint.${item.metadata.origin}`) : ''"
                  />
                </VChip>
                <div
                  v-if="item.description"
                  class="text-body-2 text-medium-emphasis"
                >
                  {{ item.description }}
                </div>
              </div>
            </template>

            <!-- Accrual Mode -->
            <template #item.accrual_mode="{ item }">
              <VChip
                size="small"
                variant="tonal"
                color="info"
              >
                {{ $t(`leaves.config.accrualModes.${item.accrual_mode}`) }}
              </VChip>
            </template>

            <!-- Annual Days -->
            <template #item.annual_entitlement_hundredths="{ item }">
              <!-- ADR-824 : « — » pour un congé sans acquisition (« 0 jour » laissait croire à un droit nul) -->
              <!-- M-D.1 : an agreement type still to decide shows no figure (the stored one was never the Company's) -->
              <span v-if="item.policy_review?.entitlement?.status === 'to_decide'" class="text-warning" :data-test="`entitlement-to-decide-${item.code}`">{{ $t('policyReview.entitlementToDecideShort') }}</span>
              <template v-else>
                {{ item.annual_entitlement_hundredths && item.accrual_mode !== 'none' ? formatDuration(item.annual_entitlement_hundredths) : '\u2014' }}
              </template>
            </template>

            <!-- Requires Approval -->
            <template #item.requires_approval="{ item }">
              <VIcon
                :icon="item.requires_approval ? 'tabler-check' : 'tabler-x'"
                :color="item.requires_approval ? 'success' : 'secondary'"
                size="20"
              />
            </template>

            <!-- Is Paid -->
            <template #item.policy_review="{ item }">
              <div v-if="item.policy_review">
                <VChip
                  size="x-small"
                  label
                  :color="{ absent: 'error', proposed: 'warning', confirmed: 'success', imposed: 'info' }[item.policy_review.state]"
                  :data-test="`policy-state-${item.code}`"
                >
                  {{ $t(`policyReview.states.${item.policy_review.state}`) }}
                </VChip>
                <div
                  v-if="item.category"
                  class="text-caption text-medium-emphasis text-wrap"
                >
                  {{ $t(`absencePolicy.categories.${item.category}`) }} · {{ $t(`absencePolicy.justification.${item.justification_policy || 'none'}`) }}
                </div>
                <div
                  v-if="item.policy_review.acquisition?.status === 'to_configure'"
                  class="text-caption text-warning text-wrap"
                  :data-test="`acquisition-to-configure-${item.code}`"
                >
                  {{ $t('policyReview.acquisitionToConfigure') }}
                </div>
                <div
                  v-else-if="item.policy_review.entitlement?.status === 'to_review'"
                  class="text-caption text-warning text-wrap"
                  :data-test="`entitlement-to-review-${item.code}`"
                >
                  {{ $t('policyReview.entitlementToReviewShort') }}
                </div>
              </div>
            </template>
            <template #item.is_paid="{ item }">
              <VIcon
                :icon="item.is_paid ? 'tabler-check' : 'tabler-x'"
                :color="item.is_paid ? 'success' : 'secondary'"
                size="20"
              />
            </template>

            <!-- Active -->
            <template #item.is_active="{ item }">
              <VChip
                :color="item.is_active !== false ? 'success' : 'error'"
                size="small"
                variant="tonal"
              >
                {{ item.is_active !== false ? $t('common.active') : $t('common.inactive') }}
              </VChip>
            </template>

            <!-- Actions -->
            <template #item.actions="{ item }">
              <div class="d-flex gap-1">
                <VBtn
                  :aria-label="$t('common.edit')"
                  icon
                  variant="text"
                  size="x-small"
                  color="primary"
                  @click.stop="openEditType(item)"
                >
                  <VIcon
                    icon="tabler-edit"
                    size="18"
                  />
                  <VTooltip
                    activator="parent"
                    :text="$t('common.edit')"
                    location="top"
                  />
                </VBtn>
                <VBtn
                  :aria-label="$t('common.delete')"
                  :title="$t('common.delete')"
                  icon
                  variant="text"
                  size="x-small"
                  color="error"
                  :disabled="item.is_system"
                  @click.stop="openDeleteType(item)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="18"
                  />
                  <VTooltip
                    activator="parent"
                    :text="$t('common.delete')"
                    location="top"
                  />
                </VBtn>
              </div>
            </template>

            <!-- Empty state -->
            <template #no-data>
              <div class="text-center pa-8">
                <VIcon
                  icon="tabler-settings"
                  size="48"
                  color="secondary"
                  class="mb-4"
                />
                <h6 class="text-h6 mb-2">
                  {{ $t('leaves.config.empty') }}
                </h6>
                <p class="text-body-1 text-medium-emphasis mb-4">
                  {{ $t('leaves.config.emptyDescription') }}
                </p>
                <VBtn
                  color="primary"
                  prepend-icon="tabler-plus"
                  @click="openCreateType"
                >
                  {{ $t('leaves.config.newType') }}
                </VBtn>
              </div>
            </template>
          </VDataTableServer>
        </VCard>
      </VWindowItem>
    </VWindow>

    <!-- ═══════════════════════════════════════════════════════ -->
    <!-- DRAWERS & DIALOGS                                       -->
    <!-- ═══════════════════════════════════════════════════════ -->

    <!-- Create Leave Request Drawer -->
    <AppDrawer
      v-model="isDrawerOpen"
      :title="$t('leaves.newRequest')"
    >
        <VForm @submit.prevent="submitLeaveRequest">
          <VRow>
            <VCol cols="12">
              <AppAutocomplete
                v-model="formData.employee_id"
                :items="employeeItems"
                :label="$t('leaves.fields.employee')"
                :rules="[v => !!v || $t('validation.required')]"
                data-test="leave-employee"
                @update:model-value="computeDeduction(); loadFormBalances()"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="formData.leave_type_id"
                :items="leaveTypeItems"
                :label="$t('leaves.fields.leaveType')"
                :rules="[v => !!v || $t('validation.required')]"
                data-test="leave-type"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="formData.date_from"
                data-test="leave-from"
                :label="$t('leaves.fields.dateFrom')"
                :rules="[v => !!v || $t('validation.required')]"
                @update:model-value="computeDeduction"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="formData.date_to"
                :min="formData.date_from || null"
                data-test="leave-to"
                :label="$t('leaves.fields.dateTo')"
                :rules="[v => !!v || $t('validation.required')]"
                @update:model-value="computeDeduction"
              />
            </VCol>
            <!-- ADR-717 — absence partielle (quelques heures / demi-journée) sur une seule journée -->
            <VCol cols="12">
              <VSwitch
                v-model="formData.partial"
                :label="$t('leaves.fields.partial')"
                color="primary"
                density="compact"
                hide-details
                @update:model-value="computeDeduction"
              />
            </VCol>
            <template v-if="formData.partial">
              <VCol cols="6">
                <AppTextField
                  v-model="formData.start_time"
                  :label="$t('leaves.fields.startTime')"
                  type="time"
                  @update:model-value="computeDeduction"
                />
              </VCol>
              <VCol cols="6">
                <AppTextField
                  v-model="formData.end_time"
                  :label="$t('leaves.fields.endTime')"
                  type="time"
                  @update:model-value="computeDeduction"
                />
              </VCol>
            </template>
            <VCol cols="12">
              <AppTextField
                v-model.number="durationDays"
                :label="$t('leaves.fields.duration')"
                :hint="computedLabel || $t('leaves.fields.durationHint')"
                persistent-hint
                type="number"
                step="0.5"
                min="0.5"
                :suffix="$t('timeSpace.leave.daysSuffix')"
                data-test="leave-duration"
                :rules="[v => (v !== null && v > 0) || $t('validation.required')]"
              />
              <div
                v-if="rangeHasWeekend"
                class="text-caption text-warning mt-2"
                data-test="leave-weekend-note"
              >
                {{ $t('timeSpace.leave.weekendNote') }}
              </div>
              <div
                v-if="selectedBalance"
                class="text-body-2 mt-2"
                :class="balanceShort ? 'text-error' : 'text-medium-emphasis'"
                data-test="leave-balance"
              >
                {{ balanceShort ? $t('timeSpace.leave.insufficient', { days: formatDuration(selectedBalance.usable ?? selectedBalance.available) }) : $t('timeSpace.leave.available', { days: formatDuration(selectedBalance.usable ?? selectedBalance.available) }) }}
              </div>
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="formData.reason"
                :label="$t('leaves.fields.reason')"
                type="textarea"
                rows="2"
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
                  type="submit"
                  color="primary"
                  :loading="formLoading"
                  data-test="leave-submit"
                >
                  {{ $t('timeSpace.leave.send') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
    </AppDrawer>

    <!-- Leave Type Create/Edit Drawer -->
    <AppDrawer
      v-model="isTypeDrawerOpen"
      :title="isEditMode ? $t('leaves.config.editType') : $t('leaves.config.newType')"
    >
        <VForm @submit.prevent="submitLeaveType">
          <VRow>
            <VCol cols="12">
              <VAlert
                v-if="editingType?.is_system"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
                data-test="leave-type-system-note"
              >
                {{ $t('absencePolicy.systemNote') }}
              </VAlert>
              <AppTextField
                v-model="typeFormData.code"
                data-test="leave-type-code"
                :label="$t('leaves.config.fields.code')"
                :rules="[v => !!v || $t('validation.required')]"
                :disabled="isEditMode"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="typeFormData.name"
                data-test="leave-type-name"
                :disabled="!!editingType?.is_system"
                :label="$t('leaves.config.fields.name')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="typeFormData.description"
                :label="$t('leaves.config.fields.description')"
                type="textarea"
                rows="2"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="typeFormData.accrual_mode"
                data-test="leave-type-accrual"
                :disabled="!!editingType?.is_system"
                :items="accrualModeOptions"
                :label="$t('leaves.config.fields.accrualMode')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model.number="typeFormData.annual_entitlement_days"
                :disabled="!!editingType?.is_system && !editingType?.policy_review?.entitlement?.editable"
                :label="$t('leaves.config.fields.annualDays')"
                :hint="editingType?.policy_review?.entitlement ? $t('policyReview.entitlementHint') : $t('leaves.config.fields.annualDaysHint')"
                :error-messages="entitlementError"
                persistent-hint
                type="number"
                step="0.5"
                min="0"
                data-test="leave-type-entitlement"
              />
              <!-- M-D.1 : a figure nobody decided (the former reference proposal) — shown, never changed silently -->
              <VAlert
                v-if="editingType?.policy_review?.entitlement?.status === 'to_review'"
                type="warning"
                variant="tonal"
                density="compact"
                class="mt-3"
                data-test="entitlement-to-review"
              >
                {{ $t('policyReview.entitlementToReview') }}
              </VAlert>
            </VCol>
            <VCol cols="6">
              <VSwitch
                v-model="typeFormData.requires_approval"
                :disabled="!!editingType?.is_system"
                :label="$t('leaves.config.fields.requiresApproval')"
                color="primary"
              />
            </VCol>
            <VCol cols="6">
              <VSwitch
                v-model="typeFormData.is_paid"
                :disabled="!!editingType?.is_system"
                :label="$t('leaves.config.fields.isPaid')"
                color="primary"
              />
            </VCol>
            <VCol cols="12">
              <AbsencePolicyFields v-model="typeFormData.policy" />
              <AppSelect
                v-if="acquisitionToConfigure"
                v-model="acquisitionFrom"
                class="mt-4"
                :items="acquisitionMonths"
                :label="$t('policyReview.acquisitionFrom')"
                :hint="$t('policyReview.acquisitionFromHint')"
                persistent-hint
                data-test="acquisition-from"
              />
              <!-- M-D.2 — end of the period of an agreement type : stated by the Company, never inferred -->
              <div v-if="editingType?.policy_review?.period_end" class="mt-6" data-test="period-end">
                <div class="text-body-1 font-weight-medium mb-1">
                  {{ $t('policyReview.periodEnd.title') }}
                </div>
                <VAlert
                  :type="editingType.policy_review.period_end.status === 'decided' ? 'success' : 'warning'"
                  variant="tonal"
                  density="compact"
                  class="mb-3"
                  :data-test="`period-end-${editingType.policy_review.period_end.status}`"
                >
                  {{ $t(`policyReview.periodEnd.status.${editingType.policy_review.period_end.status}`) }}
                </VAlert>
                <VSwitch v-model="periodEnd.stated" :label="$t('policyReview.periodEnd.state')" color="primary" data-test="period-end-stated" />
                <template v-if="periodEnd.stated">
                  <AppTextField
                    v-model.number="periodEnd.carry_days"
                    type="number"
                    step="0.5"
                    min="0"
                    :suffix="$t('timeSpace.leave.daysSuffix')"
                    :label="$t('policyReview.periodEnd.carry')"
                    :hint="$t('policyReview.periodEnd.carryHint')"
                    :error-messages="periodEndError"
                    persistent-hint
                    class="mb-4"
                    data-test="period-end-carry"
                    @update:model-value="periodEndError = []"
                  />
                  <AppSelect
                    v-model="periodEnd.deadline_month"
                    :items="periodEndMonths"
                    :label="$t('policyReview.periodEnd.deadline')"
                    :hint="$t('policyReview.periodEnd.deadlineHint')"
                    persistent-hint
                    clearable
                    data-test="period-end-deadline"
                  />
                </template>
              </div>
              <!-- ADR-926 : the paid-leave counting basis (ouvrables / ouvrés), preview then explicit adoption -->
              <PaidLeaveBasis
                v-if="isEditMode && (editingType?.code === 'annual_leave' || editingType?.category === 'paid_leave')"
                :type-id="editingType.id"
              />
            </VCol>
            <!-- ADR-782 (UX6.1) : options rares repliées (rien n'est retiré) -->
            <VCol cols="12" class="py-0">
              <VBtn variant="text" size="small" class="px-0" :prepend-icon="typeMoreOpen ? 'tabler-chevron-up' : 'tabler-chevron-down'" data-test="leave-type-more" @click="typeMoreOpen = !typeMoreOpen">
                {{ $t('settingsHub.moreOptions') }}
              </VBtn>
            </VCol>
            <template v-if="typeMoreOpen">
            <VCol cols="12">
              <AppTextField
                v-model.number="maxBalanceDays"
                step="0.5"
                :suffix="$t('timeSpace.leave.daysSuffix')"
                :label="$t('leaves.config.fields.maxBalance')"
                :hint="$t('leaves.config.fields.maxBalanceHint')"
                persistent-hint
                type="number"
                min="0"
              />
            </VCol>
            <VCol v-if="!editingType?.policy_review?.period_end" cols="12">
              <AppTextField
                v-model.number="carryOverDays"
                step="0.5"
                :suffix="$t('timeSpace.leave.daysSuffix')"
                :label="$t('leaves.config.fields.carryOver')"
                :hint="$t('leaves.config.fields.carryOverHint')"
                persistent-hint
                type="number"
                min="0"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model.number="typeFormData.sort_order"
                :label="$t('leaves.config.fields.sortOrder')"
                type="number"
                min="0"
              />
            </VCol>
            </template>
            <VCol cols="12">
              <div class="app-drawer-actions">
                <VBtn
                  variant="outlined"
                  @click="isTypeDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  :loading="typeFormLoading"
                >
                  {{ isEditMode ? $t('common.save') : $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
    </AppDrawer>

    <!-- Confirm Dialog (approve/reject/cancel request) -->
    <VDialog
      v-model="confirmDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ confirmTitle }}
        </VCardTitle>
        <VCardText>
          {{ confirmText }}
          <!-- ADR-779 (UX4) — la décision se prend en voyant la demande : type, dates, durée. -->
          <div
            v-if="confirmItem"
            class="mt-3 pa-3 rounded border text-body-2"
            data-test="leave-confirm-summary"
          >
            <div class="font-weight-medium">
              {{ confirmItem.leave_type?.name || '' }}
            </div>
            <div class="text-medium-emphasis">
              {{ formatDate(confirmItem.date_from) }} → {{ formatDate(confirmItem.date_to) }} · {{ formatDuration(confirmItem.days_count_hundredths) }}
            </div>
          </div>
          <!-- §7 — shifts publiés impactés (avertissement, pas un blocage) -->
          <VAlert
            v-if="confirmAction === 'approve' && impactedShifts.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-3"
          >
            <div class="font-weight-medium mb-1">
              {{ $t('leaves.impacted.title', { n: impactedShifts.length }) }}
            </div>
            <ul class="ps-4 mb-0">
              <li
                v-for="s in impactedShifts"
                :key="s.id"
                class="text-caption"
              >
                {{ new Date(s.date + 'T00:00:00').toLocaleDateString(locale) }}
              </li>
            </ul>
            <div class="text-caption mt-1">
              {{ $t('leaves.impacted.hint') }}
            </div>
          </VAlert>
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="confirmDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            :color="confirmAction === 'approve' ? 'success' : confirmAction === 'reject' ? 'error' : 'secondary'"
            :loading="confirmLoading"
            data-test="leave-confirm"
            @click="executeConfirmAction"
          >
            {{ $t('common.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Delete Leave Type Dialog -->
    <VDialog
      v-model="deleteTypeDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('leaves.config.deleteTitle') }}
        </VCardTitle>
        <VCardText>
          {{ $t('leaves.config.deleteText', { name: deleteTypeTarget?.name }) }}
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="deleteTypeDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            @click="confirmDeleteType"
          >
            {{ $t('common.delete') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <!-- ADR-895 — adjust a balance (days, + or -), a reason always -->
    <VDialog
      :model-value="!!adjustTarget"
      max-width="440"
      @update:model-value="v => !v && (adjustTarget = null)"
    >
      <VCard
        :title="t('leaves.adjust.title')"
        :subtitle="adjustTarget ? (adjustTarget.leave_type?.name || adjustTarget.leave_type_name || adjustTarget.name) : ''"
        data-test="leave-adjust-dialog"
      >
        <VCardText class="d-flex flex-column gap-4">
          <AppTextField
            v-model="adjustDays"
            type="number"
            step="0.5"
            :label="t('leaves.adjust.days')"
            :hint="t('leaves.adjust.daysHint')"
            persistent-hint
            :error-messages="adjustErrors.amount_hundredths"
            data-test="leave-adjust-days"
          />
          <AppTextarea
            v-model="adjustReason"
            rows="2"
            :label="t('leaves.adjust.reason')"
            :error-messages="adjustErrors.reason"
            data-test="leave-adjust-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="adjustTarget = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="adjustBusy"
            :disabled="!adjustDays || !adjustReason"
            data-test="leave-adjust-confirm"
            @click="submitAdjust"
          >
            {{ t('leaves.adjust.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.legend-dot {
  display: inline-block;
  inline-size: 10px;
  block-size: 10px;
  border-radius: 50%;
}
/* ADR-891 — legend = theme colours of the calendar statuses (light / dark) */
.legend-dot--pending { background: rgb(var(--v-theme-warning)); }
.legend-dot--approved { background: rgb(var(--v-theme-success)); }
.legend-dot--consumed { background: rgb(var(--v-theme-info)); }
</style>
