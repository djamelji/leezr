<script setup>
import PresenceDetectionAlert from '@/components/workforce/PresenceDetectionAlert.vue'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import { useTimesheetsStore } from '@/modules/company/workforce/timesheets.store'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { useAppToast } from '@/composables/useAppToast'
import StatusChip from '@/core/components/StatusChip.vue'
import AppSectionNavigation from '@/core/components/AppSectionNavigation.vue'
import AppResponsiveDataView from '@/core/components/AppResponsiveDataView.vue'
import AppAdaptiveDialog from '@/core/components/AppAdaptiveDialog.vue'
import TimeCockpit from './_TimeCockpit.vue'
import { wallOf } from '@/utils/datetime'
import { useModuleStore } from '@/core/stores/module'
import TimesheetBatchApprove from './_TimesheetBatchApprove.vue' // ADR-912 (U4)
import TimeSpaceHeader from '@/components/workforce/TimeSpaceHeader.vue'
import { formatMinutes } from '@/utils/workUnits'
// PRODUCT-UX-2 (LOT B1) → ADR-729 (M6.A) — espace « Temps & présences » (pointage/RÉEL) : Aujourd'hui
// (cockpit prévu/réel) + Présences + Feuilles de temps. Le PLANNING PRÉVISIONNEL n'est plus un onglet
// ici : il a sa propre entrée de premier niveau (company-workforce-planning). Pas de 2ᵉ moteur.
import { useCan } from '@/composables/useCan'
import { usePersonalSpaceStore } from '@/modules/company/me/personal-space.store'

// ADR-820 — l'activité est dans le CHEMIN (ADR-475) : /company/workforce/time/{entries|timesheets} ; le nom de
// route historique est conservé (liens existants), un ancien `?tab=` est réécrit en chemin.
definePage({ name: 'company-workforce-time', meta: { pageWidth: 'full', module: 'workforce', anyPermission: ['workforce.timesheet_view', 'workforce.planning_view'] } }) // R2.2 : operational page, whole width

const { t, locale } = useI18n()
const { toast } = useAppToast()
const route = useRoute()
const router = useRouter()
const store = useTimesheetsStore()
const employeesStore = useEmployeesStore()
const { can } = useCan()
const canPlanning = computed(() => can('workforce.planning_view'))
// E2 (ADR-690): tab-level gating so the space works for its capabilities.
const canTimesheet = computed(() => can('workforce.timesheet_view'))
// ADR-818 (chantier F) : un salarié (lecture de SES pointages, sans gestion) n'a pas d'écran de supervision :
// l'onglet « Aujourd'hui » (équipe) et la colonne collaborateur sont réservés à qui gère le temps. Ses
// pointages et ses feuilles (soumission) restent ici ; le serveur borne déjà les données à la personne.
const managesTime = computed(() => can('workforce.time_manage') || can('workforce.timesheet_approve') || can('workforce.timesheet_approve_team') || can('workforce.view_all'))
const tabAccess = computed(() => ({ cockpit: canTimesheet.value && managesTime.value, entries: canTimesheet.value, timesheets: canTimesheet.value }))

// ADR-729 (M6.A) — dédoublonnage « Planning → Planning ». On REDIRIGE (synchronement, avant que VTabs
// ne corrige vers le 1er onglet) les anciens deep-links `?tab=planning` ET les utilisateurs planning-only
// (sans lecture pointage) vers la page Planning autonome → favoris/notifications préservés, zéro lien mort.
if (route.query.tab === 'planning' || route.params.tab === 'planning' || (canPlanning.value && !canTimesheet.value)) {
  router.replace({ name: 'company-workforce-planning' })
}

// MF-2 (M-E J-09) — someone who follows only their OWN time (no « see all », no direct report) is served their personal
// page, « Mon espace › Mes heures » (clockings, breaks, variances, validation, sending their timesheet), never this team
// page with an « Employé » filter. A timesheet detail (/time/:id, e.g. from a notification) stays reachable.
const personalSpace = usePersonalSpaceStore()
if (!managesTime.value) {
  personalSpace.load().then(() => {
    if (personalSpace.can('employment') && !personalSpace.can('team_time'))
      router.replace({ name: 'company-my-space-tab', params: { tab: 'hours' } })
  }).catch(() => {})
}

// PRODUCT-UX-2 / LOT C2 — context preservation : when reached from the payroll
// preparation panel (?return=…), offer a one-click way back to the SAME period.
const returnTo = computed(() => (typeof route.query.return === 'string' ? route.query.return : null))
const goBackToPayroll = () => { if (returnTo.value) router.push(returnTo.value) }

// ── Tab navigation (ADR-820 : onglet dans le chemin) ─────────
const TABS = ['cockpit', 'entries', 'timesheets']

// E3-B (ADR-697) → ADR-729 (M6.A) — 3 activités « Temps & présences » via AppSectionNavigation
// (icônes seules mobile), filtrées par les capacités réellement accessibles. Deep-link ?tab= conservé.
const timeSections = computed(() => [
  { value: 'cockpit', label: t('timeWork.tabs.gaps'), icon: 'tabler-arrows-diff', show: tabAccess.value.cockpit },
  { value: 'entries', label: t('timeWork.tabs.presence'), icon: 'tabler-clock-record', show: tabAccess.value.entries },
  { value: 'timesheets', label: t('timeTracking.tabs.timesheets'), icon: 'tabler-file-analytics', show: tabAccess.value.timesheets },
].filter(s => s.show))

const firstAccessibleTab = () => TABS.find(tb => tabAccess.value[tb]) || 'cockpit'
const requested = route.params.tab || route.query.tab
const activeTab = ref(TABS.includes(requested) && tabAccess.value[requested] ? requested : firstAccessibleTab())
const syncTabPath = v => {
  const { tab: _, ...query } = route.query
  const tab = v === 'cockpit' ? undefined : v
  if (route.params.tab !== tab || route.query.tab !== undefined) router.replace({ name: 'company-workforce-time', params: { tab }, query })
}
watch(activeTab, syncTabPath)
if (route.query.tab && route.query.tab !== 'planning') syncTabPath(activeTab.value)
watch(() => route.params.tab, v => { const want = v || firstAccessibleTab(); if (TABS.includes(want) && tabAccess.value[want] && want !== activeTab.value) activeTab.value = want })

// ══════════════════════════════════════════════════════════════
// TAB 1 — POINTAGES (Time Entries)
// ══════════════════════════════════════════════════════════════
const entriesDateFrom = ref(null)
const entriesDateTo = ref(null)
const entriesEmployeeFilter = ref(null)
const entriesStatusFilter = ref(null)
const entriesOptions = ref({ page: 1, itemsPerPage: 15 })
const entriesLoading = ref(false)

const entryStatusOptions = [
  { title: t('timeTracking.statuses.idle'), value: 'idle' },
  { title: t('timeTracking.statuses.working'), value: 'working' },
  { title: t('timeTracking.statuses.on_break'), value: 'on_break' },
  { title: t('timeTracking.statuses.completed'), value: 'completed' },
]

// Priorité de colonne (AppResponsiveDataView) : tablette = essential+important ; mobile = liste tactile.
const entriesHeaders = computed(() => [
  { title: t('timeTracking.columns.date'), key: 'date', sortable: false, width: 110, priority: 'essential' },
  ...(managesTime.value ? [{ title: t('timeTracking.columns.employee'), key: 'employee', sortable: false, priority: 'essential' }] : []),
  { title: t('timeTracking.columns.clockIn'), key: 'clock_in_formatted', sortable: false, width: 90, priority: 'important' },
  { title: t('timeTracking.columns.clockOut'), key: 'clock_out_formatted', sortable: false, width: 90, priority: 'important' },
  { title: t('timeTracking.columns.breaks'), key: 'break_count', sortable: false, width: 80, priority: 'secondary' },
  { title: t('timeTracking.columns.total'), key: 'total_worked_display', sortable: false, width: 90, priority: 'important' },
  { title: t('timeTracking.columns.status'), key: 'status', sortable: false, width: 110, priority: 'essential' },
  { title: t('timeTracking.columns.anomalies'), key: 'anomalies', sortable: false, width: 100, priority: 'secondary' },
  { title: '', key: 'actions', sortable: false, width: 80 },
])

// ADR-775 : la liste « toute l'entreprise » est réservée aux capacités « voir tout » du temps (même
// règle que le serveur, WorkforceAccess::hasViewAll) ; sans elle on ne l'appelle pas — plus de 403
// derrière une entrée de menu. Ciblée sur un collaborateur, le serveur applique le périmètre.
const canViewAllTime = computed(() => can('workforce.timesheet_approve') || can('workforce.time_manage'))

const fetchEntries = async () => {
  if (!canViewAllTime.value && !entriesEmployeeFilter.value) return
  entriesLoading.value = true
  try {
    await store.fetchCompanyEntries({
      from: entriesDateFrom.value || undefined,
      to: entriesDateTo.value || undefined,
      employeeId: entriesEmployeeFilter.value || undefined,
      status: entriesStatusFilter.value || undefined,
      perPage: entriesOptions.value.itemsPerPage,
      page: entriesOptions.value.page,
    })
    openPendingEntry()
  } finally {
    entriesLoading.value = false
  }
}

// ADR-912 U0 (UX-08) — deep link « ?date=&employee=&entry= » (À décider, notifications): the list opens filtered on
// the person's day and the correction of THAT punch opens directly (the server still checks perimeter and reason).
const qd = typeof route.query.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.date) ? route.query.date : null
if (qd) { entriesDateFrom.value = qd; entriesDateTo.value = qd }
if (route.query.employee && Number(route.query.employee)) entriesEmployeeFilter.value = Number(route.query.employee)
let pendingEntryId = route.query.entry ? Number(route.query.entry) : null
function openPendingEntry() {
  if (!pendingEntryId) return
  const entry = (store.companyEntries || []).find(e => e.id === pendingEntryId)
  pendingEntryId = null
  if (entry && canCorrectEntry(entry)) openCorrection(entry)
}

watchDebounced([entriesDateFrom, entriesDateTo, entriesEmployeeFilter, entriesStatusFilter], () => {
  entriesOptions.value.page = 1
  fetchEntries()
}, { debounce: 300 })

watch(entriesOptions, fetchEntries, { deep: true })

// ── Format helpers ───────────────────────────────────────────
const formatDate = d => d ? new Date(d).toLocaleDateString(locale.value) : '-'

// ADR-779 (UX4) — heures lisibles (« 7 h 30 »), plus de décimales (« 7.5h »).
const formatHours = minutes => formatMinutes(minutes ?? 0)

const anomalyIcon = type => {
  const icons = {
    missing_clock_out: 'tabler-clock-off',
    excessive_hours: 'tabler-alert-triangle',
    missing_break: 'tabler-coffee-off',
    zero_worked: 'tabler-clock-x',
  }

  return icons[type] || 'tabler-alert-circle'
}

const anomalyColor = type => {
  const colors = {
    missing_clock_out: 'error',
    excessive_hours: 'warning',
    missing_break: 'warning',
    zero_worked: 'info',
  }

  return colors[type] || 'secondary'
}

const statusColor = status => {
  const colors = {
    idle: 'secondary',
    working: 'success',
    on_break: 'warning',
    completed: 'primary',
  }

  return colors[status] || 'default'
}

// ── Correction (workflow TRACÉ : motif obligatoire, pas de modification silencieuse) ──
// B2 (ADR-698) — la correction passe par correctTimeEntry (envoie `reason`, requis côté serveur) ;
// updateTimeEntry sans motif renvoyait un 422. Le serveur n'autorise que les pointages completed/idle
// et refuse si la feuille couvrante est approuvée/verrouillée.
// ADR-818 (chantier F) : un pointage resté OUVERT (oubli de sortie) se clôture aussi par correction.
const CORRECTABLE_STATUSES = ['completed', 'idle', 'working', 'on_break']
const isOpenEntry = entry => ['working', 'on_break'].includes(entry?.status)
const canCorrectEntry = entry => can('workforce.time_manage') && CORRECTABLE_STATUSES.includes(entry.status)

const isCorrectionOpen = ref(false)
const correctionEntry = ref(null)
const correctionLoading = ref(false)
const correctionData = ref({
  clockIn: '',
  clockOut: '',
  reason: '',
})

// ADR-953.1 (A) — the field shows the WORKPLACE wall clock of the punch ; the server reads a time without offset in
// that same zone (never as UTC).
const toLocalInput = (v, tz) => (v ? wallOf(v, tz).slice(0, 16) : '')

const openCorrection = entry => {
  correctionEntry.value = entry
  correctionData.value = {
    clockIn: toLocalInput(entry.clock_in, entry.timezone),
    clockOut: toLocalInput(entry.clock_out, entry.timezone),
    reason: '',
  }
  isCorrectionOpen.value = true
}

const submitCorrection = async () => {
  if (!correctionData.value.reason) return
  if (isOpenEntry(correctionEntry.value) && !correctionData.value.clockOut) {
    toast(t('timeTracking.clockOutRequired'), 'warning')

    return
  }
  correctionLoading.value = true
  try {
    await store.correctTimeEntry(correctionEntry.value.id, {
      clockIn: correctionData.value.clockIn ? correctionData.value.clockIn + ':00' : undefined,
      clockOut: correctionData.value.clockOut ? correctionData.value.clockOut + ':00' : undefined,
      reason: correctionData.value.reason,
    })
    toast(t('timeTracking.corrected'), 'success')
    isCorrectionOpen.value = false
    fetchEntries()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    correctionLoading.value = false
  }
}

// ── Delete dialog ────────────────────────────────────────────
const isDeleteOpen = ref(false)
const deleteEntry = ref(null)
const deleteLoading = ref(false)

const openDelete = entry => {
  deleteEntry.value = entry
  isDeleteOpen.value = true
}

const confirmDelete = async () => {
  deleteLoading.value = true
  try {
    await store.deleteTimeEntry(deleteEntry.value.id)
    toast(t('timeTracking.deleted'), 'success')
    isDeleteOpen.value = false
    fetchEntries()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    deleteLoading.value = false
  }
}

// ── Manual entry drawer ──────────────────────────────────────
const isManualOpen = ref(false)
const manualLoading = ref(false)
const manualData = ref({
  employeeId: null,
  date: '',
  clockIn: '',
  clockOut: '',
  reason: '', // ADR-910 R3 (GA-13) : who / why, audited
})

const resetManual = () => {
  manualData.value = { employeeId: null, date: '', clockIn: '', clockOut: '', reason: '' }
}

const submitManual = async () => {
  manualLoading.value = true
  try {
    await store.createManualEntry(manualData.value)
    toast(t('timeTracking.created'), 'success')
    isManualOpen.value = false
    resetManual()
    fetchEntries()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    manualLoading.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// TAB 2 — FEUILLES DE TEMPS (Timesheets) — unchanged logic
// ══════════════════════════════════════════════════════════════
// ADR-962.11 — the home shortcut « Feuille de temps à envoyer » opens the list on the drafts
const tsStatusFilter = ref(['draft', 'submitted', 'approved', 'locked'].includes(route.query.status) ? route.query.status : null)
const tsSearch = ref('') // ADR-910 R7 — one person's sheet among dozens
const tsPeriodStart = ref(null)
const tsPeriodEnd = ref(null)
const tsOptions = ref({ page: 1, itemsPerPage: 15 })
const tsLoading = ref(false)

const tsStatusOptions = [
  { title: t('workforce.statuses.timesheet.draft'), value: 'draft' },
  { title: t('workforce.statuses.timesheet.submitted'), value: 'submitted' },
  { title: t('workforce.statuses.timesheet.approved'), value: 'approved' },
  { title: t('workforce.statuses.timesheet.rejected'), value: 'rejected' },
  { title: t('workforce.statuses.timesheet.locked'), value: 'locked' },
]

const tsHeaders = computed(() => [
  { title: t('timesheets.columns.employee'), key: 'employee', sortable: false, priority: 'essential' },
  { title: t('timesheets.columns.period'), key: 'period', sortable: false, priority: 'important' },
  { title: t('timesheets.columns.status'), key: 'status', sortable: false, width: 120, priority: 'essential' },
  { title: t('timesheets.columns.worked'), key: 'total_worked_minutes', sortable: false, width: 120, priority: 'important' },
  { title: t('timesheets.columns.overtime'), key: 'total_overtime_minutes', sortable: false, width: 120, priority: 'secondary' },
  // Champ serveur réel : `anomaly_count` (et non `anomalies_count`).
  { title: t('timesheets.columns.anomalies'), key: 'anomaly_count', sortable: false, width: 120, priority: 'important' },
  { title: '', key: 'actions', sortable: false, width: 140 },
])

const fetchTimesheets = async () => {
  tsLoading.value = true
  try {
    await store.fetchTimesheets({
      periodStart: tsPeriodStart.value || undefined,
      periodEnd: tsPeriodEnd.value || undefined,
      status: tsStatusFilter.value || undefined,
      search: tsSearch.value?.trim() || undefined,
      perPage: tsOptions.value.itemsPerPage,
      page: tsOptions.value.page,
    })
  } finally {
    tsLoading.value = false
  }
}

const fetchStats = async () => {
  try {
    await store.fetchStatistics({
      periodStart: tsPeriodStart.value || undefined,
      periodEnd: tsPeriodEnd.value || undefined,
    })
  } catch {
    // Statistics are optional
  }
}

watchDebounced([tsStatusFilter, tsPeriodStart, tsPeriodEnd, tsSearch], () => {
  tsOptions.value.page = 1
  fetchTimesheets()
  fetchStats()
}, { debounce: 300 })

watch(tsOptions, fetchTimesheets, { deep: true })

const goToTimesheet = id => {
  router.push({ name: 'company-workforce-time-id', params: { id } })
}

// ── Timesheet workflow actions ───────────────────────────────
const showTsApproveDialog = ref(false)
const showTsRejectDialog = ref(false)
const tsApprovalNote = ref('')
const tsRejectionReason = ref('')
const tsActionLoading = ref(false)
const tsActionTargetId = ref(null)

const handleTsSubmit = async id => {
  tsActionLoading.value = true
  try {
    await store.submitTimesheet(id)
    toast(t('timesheets.submitted'), 'success')
    fetchTimesheets()
    fetchStats()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    tsActionLoading.value = false
  }
}

const openTsApprove = id => {
  tsActionTargetId.value = id
  tsApprovalNote.value = ''
  showTsApproveDialog.value = true
}

const confirmTsApprove = async () => {
  tsActionLoading.value = true
  try {
    await store.approveTimesheet(tsActionTargetId.value, {
      approvalNote: tsApprovalNote.value || undefined,
    })
    toast(t('timesheets.approved'), 'success')
    showTsApproveDialog.value = false
    tsApprovalNote.value = ''
    fetchTimesheets()
    fetchStats()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    tsActionLoading.value = false
  }
}

const openTsReject = id => {
  tsActionTargetId.value = id
  tsRejectionReason.value = ''
  showTsRejectDialog.value = true
}

const confirmTsReject = async () => {
  tsActionLoading.value = true
  try {
    await store.rejectTimesheet(tsActionTargetId.value, {
      rejectionReason: tsRejectionReason.value,
    })
    toast(t('timesheets.rejected'), 'success')
    showTsRejectDialog.value = false
    tsRejectionReason.value = ''
    fetchTimesheets()
    fetchStats()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    tsActionLoading.value = false
  }
}

const handleTsLock = async id => {
  tsActionLoading.value = true
  try {
    await store.lockTimesheet(id)
    toast(t('timesheets.locked'), 'success')
    fetchTimesheets()
    fetchStats()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    tsActionLoading.value = false
  }
}

const handleTsReopen = async id => {
  tsActionLoading.value = true
  try {
    await store.reopenTimesheet(id)
    toast(t('timesheets.reopened'), 'success')
    fetchTimesheets()
    fetchStats()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    tsActionLoading.value = false
  }
}

// ── Generate timesheet drawer ────────────────────────────────
const isGenerateOpen = ref(false)
const generateLoading = ref(false)
const generateData = ref({
  employeeId: null,
  periodStart: '',
  periodEnd: '',
})

const resetGenerate = () => {
  generateData.value = { employeeId: null, periodStart: '', periodEnd: '' }
}

const submitGenerate = async () => {
  generateLoading.value = true
  try {
    await store.generateTimesheet({
      employeeId: generateData.value.employeeId,
      periodStart: generateData.value.periodStart,
      periodEnd: generateData.value.periodEnd,
    })
    toast(t('timesheets.generated'), 'success')
    isGenerateOpen.value = false
    resetGenerate()
    fetchTimesheets()
    fetchStats()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    generateLoading.value = false
  }
}

// ── Shared ───────────────────────────────────────────────────
const employeeItems = computed(() => {
  return employeesStore.employees.map(e => ({
    title: `${e.first_name} ${e.last_name}`,
    value: e.id,
  }))
})

const stats = computed(() => store.statistics)

// ADR-962.18 (C-024, operations view) — a person in focus : the punches of THAT person, with links to their planning and
// their day's gaps. Built from the screens this reader already has (same rights, same perimeter) — never the HR file.
const focusedName = computed(() => employeeItems.value.find(e => e.value === entriesEmployeeFilter.value)?.title
  || [store.companyEntries[0]?.employee?.first_name, store.companyEntries[0]?.employee?.last_name].filter(Boolean).join(' ') || '')
const focusPerson = item => { if (item?.employee_id) entriesEmployeeFilter.value = Number(item.employee_id) }
const planningActive = computed(() => useModuleStore().isActive('workforce_planning'))
const todayIso = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }

// E3-B/B3 — KPI DÉCISIONNELS (pas décoratifs) : combien à contrôler / à approuver / approuvées /
// verrouillées. Cliquables → filtrent la liste par statut (aide à prioriser sans ouvrir chaque feuille).
const tsKpis = computed(() => {
  const by = stats.value?.by_status || {}

  return [
    { key: 'draft', icon: 'tabler-pencil', color: 'secondary', value: by.draft ?? 0, status: 'draft' },
    { key: 'submitted', icon: 'tabler-clock-pause', color: 'warning', value: by.submitted ?? 0, status: 'submitted' },
    { key: 'approved', icon: 'tabler-check', color: 'success', value: by.approved ?? 0, status: 'approved' },
    { key: 'locked', icon: 'tabler-lock', color: 'primary', value: by.locked ?? 0, status: 'locked' },
  ]
})
const applyTsStatus = status => { tsStatusFilter.value = tsStatusFilter.value === status ? null : status }

// ── Init ─────────────────────────────────────────────────────
onMounted(() => {
  // ADR-912 — a reader without the timesheet right (redirected to the planning) never calls the timesheet APIs (403)
  if (!canTimesheet.value) return
  fetchEntries()
  fetchTimesheets()
  fetchStats()
  if (can('workforce.view')) employeesStore.fetchEmployees({ perPage: 100 })
})

// ADR-878 — punches and timesheet decisions made elsewhere appear without reloading.
useLiveRefresh(['time.', 'timesheet'], () => { if (canTimesheet.value) { fetchEntries(); fetchStats() } })

</script>

<template>
  <div>
    <!-- Return to payroll preparation (context preservation, C2) -->
    <VAlert
      v-if="returnTo"
      type="info"
      variant="tonal"
      density="comfortable"
      class="mb-4"
      border="start"
    >
      <div class="d-flex align-center justify-space-between flex-wrap gap-2">
        <span>{{ $t('timeWork.returnToPayroll') }}</span>
        <VBtn size="small" color="primary" prepend-icon="tabler-arrow-back-up" @click="goBackToPayroll">
          {{ $t('timeWork.backToPayroll') }}
        </VBtn>
      </div>
    </VAlert>

    <!-- ADR-779 (UX4) — en-tête commun « Planning & temps » (vue Temps & pointages) -->
    <TimeSpaceHeader
      active="time"
      :subtitle="$t(managesTime ? 'timeWork.spaceSubtitle' : 'timeWork.spaceSubtitleSelf')"
    />

    <!-- 3 activités : Aujourd'hui · Présences · Feuilles de temps (navigation supérieure) -->
    <PresenceDetectionAlert /> <!-- G.1 : automatic absences depend on the detection really running -->
    <AppSectionNavigation
      v-model="activeTab"
      :sections="timeSections"
      class="mb-5"
    />

    <VWindow v-model="activeTab" :touch="false">
      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: AUJOURD'HUI — cockpit prévu/réel (W-G5)           -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="cockpit">
        <TimeCockpit v-if="activeTab === 'cockpit'" @navigate="p => { activeTab = p.tab }" />
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: POINTAGES                                         -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="entries">
        <!-- Action bar -->
        <div class="d-flex justify-end mb-4">
          <VBtn
            v-can="'workforce.time_manage'"
            color="primary"
            prepend-icon="tabler-clock-plus"
            @click="isManualOpen = true"
          >
            {{ $t('timeTracking.addEntry') }}
          </VBtn>
        </div>

        <VCard>
          <!-- ADR-962.18 — the person in focus and their other operational views -->
          <VAlert
            v-if="entriesEmployeeFilter"
            type="info"
            variant="tonal"
            density="compact"
            class="ma-4 mb-0"
            icon="tabler-user"
            data-test="entries-person-focus"
          >
            <div class="d-flex align-center flex-wrap gap-2">
              <span class="font-weight-medium me-2">{{ focusedName }}</span>
              <VBtn
                v-if="canPlanning && planningActive && focusedName"
                size="small"
                variant="text"
                prepend-icon="tabler-calendar-event"
                data-test="entries-person-planning"
                :to="{ path: '/company/workforce/planning', query: { search: focusedName } }"
              >
                {{ $t('timeTracking.focus.planning') }}
              </VBtn>
              <VBtn
                v-if="tabAccess.cockpit"
                size="small"
                variant="text"
                prepend-icon="tabler-arrows-diff"
                data-test="entries-person-gaps"
                :to="{ name: 'company-workforce-time', params: { tab: 'cockpit' }, query: { date: todayIso(), employee: entriesEmployeeFilter } }"
              >
                {{ $t('timeTracking.focus.gaps') }}
              </VBtn>
              <VBtn
                size="small"
                variant="text"
                prepend-icon="tabler-x"
                data-test="entries-person-clear"
                @click="entriesEmployeeFilter = null"
              >
                {{ $t('timeTracking.focus.clear') }}
              </VBtn>
            </div>
          </VAlert>
          <!-- Filters -->
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="3"
              >
                <AppDateField
                  v-model="entriesDateFrom"
                  :label="$t('timeTracking.filters.from')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppDateField
                  v-model="entriesDateTo"
                  :min="entriesDateFrom || null"
                  :label="$t('timeTracking.filters.to')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppAutocomplete
                  v-model="entriesEmployeeFilter"
                  :items="employeeItems"
                  :label="$t('timeTracking.filters.employee')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppSelect
                  v-model="entriesStatusFilter"
                  :items="entryStatusOptions"
                  :label="$t('timeTracking.filters.status')"
                  clearable
                  density="compact"
                />
              </VCol>
            </VRow>
          </VCardText>

          <!-- Table (desktop/tablette) + liste tactile (mobile) — présentation adaptative, logique partagée -->
          <AppResponsiveDataView
            v-model:options="entriesOptions"
            :headers="entriesHeaders"
            :items="store.companyEntries"
            :items-length="store.totalCompanyEntries"
            :loading="entriesLoading"
          >
            <!-- Mobile : nom + statut, date, pointage, total, indicateur anomalie -->
            <template #mobile-item="{ item }">
              <div class="d-flex align-center justify-space-between gap-2">
                <a
                  href="#"
                  class="font-weight-medium text-truncate"
                  :data-test="`entries-person-${item.employee_id}`"
                  @click.prevent.stop="focusPerson(item)"
                >{{ item.employee?.first_name }} {{ item.employee?.last_name }}</a>
                <VChip :color="statusColor(item.status)" size="x-small" variant="tonal">
                  {{ $t(`timeTracking.statuses.${item.status}`) }}
                </VChip>
              </div>
              <div class="d-flex align-center flex-wrap gap-x-3 text-caption text-medium-emphasis mt-1">
                <span>{{ formatDate(item.date) }}</span>
                <span>
                  <VIcon icon="tabler-clock-record" size="13" class="me-1" />
                  {{ item.clock_in_formatted || '—' }}–{{ item.clock_out_formatted || '…' }}
                </span>
                <span class="font-weight-medium">{{ item.total_worked_display }}</span>
                <VIcon v-if="item.anomalies?.length" icon="tabler-alert-circle" color="warning" size="16" />
              </div>
            </template>
            <template #mobile-append="{ item }">
              <VMenu v-if="can('workforce.time_manage') && CORRECTABLE_STATUSES.includes(item.status)" location="bottom end">
                <template #activator="{ props: menuProps }">
                  <VBtn :aria-label="$t('common.actions')" v-bind="menuProps" icon="tabler-dots-vertical" variant="text" size="small" @click.stop />
                </template>
                <VList density="compact">
                  <VListItem
                    v-if="canCorrectEntry(item)"
                    prepend-icon="tabler-edit"
                    :title="isOpenEntry(item) ? $t('timeTracking.closeEntry') : $t('timeTracking.correct')"
                    @click="openCorrection(item)"
                  />
                  <VListItem
                    v-if="!isOpenEntry(item)"
                    prepend-icon="tabler-trash"
                    :title="$t('common.delete')"
                    class="text-error"
                    @click="openDelete(item)"
                  />
                </VList>
              </VMenu>
            </template>

            <!-- Date -->
            <template #item.date="{ item }">
              {{ formatDate(item.date) }}
            </template>

            <!-- Employee -->
            <template #item.employee="{ item }">
              <div class="d-flex align-center gap-2 py-2">
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="32"
                >
                  <span class="text-xs font-weight-medium">
                    {{ (item.employee?.first_name?.[0] || '') + (item.employee?.last_name?.[0] || '') }}
                  </span>
                </VAvatar>
                <a
                  href="#"
                  class="font-weight-medium"
                  :data-test="`entries-person-${item.employee_id}`"
                  @click.prevent.stop="focusPerson(item)"
                >
                  {{ item.employee?.first_name }} {{ item.employee?.last_name }}
                </a>
              </div>
            </template>

            <!-- Clock In -->
            <template #item.clock_in_formatted="{ item }">
              <span class="font-weight-medium text-success">
                {{ item.clock_in_formatted || '-' }}
              </span>
            </template>

            <!-- Clock Out -->
            <template #item.clock_out_formatted="{ item }">
              <span :class="['font-weight-medium', item.clock_out_formatted ? 'text-error' : 'text-medium-emphasis']">
                {{ item.clock_out_formatted || '-' }}
              </span>
            </template>

            <!-- Breaks -->
            <template #item.break_count="{ item }">
              <VChip
                v-if="item.break_count > 0"
                size="small"
                variant="tonal"
                color="info"
              >
                {{ item.break_count }} ({{ item.total_break_display }})
              </VChip>
              <span
                v-else
                class="text-medium-emphasis"
              >-</span>
            </template>

            <!-- Total worked -->
            <template #item.total_worked_display="{ item }">
              <span class="font-weight-bold">
                {{ item.total_worked_display }}
              </span>
            </template>

            <!-- Status -->
            <template #item.status="{ item }">
              <VChip
                :color="statusColor(item.status)"
                size="small"
                variant="tonal"
              >
                {{ $t(`timeTracking.statuses.${item.status}`) }}
              </VChip>
            </template>

            <!-- Anomalies -->
            <template #item.anomalies="{ item }">
              <template v-if="item.anomalies?.length">
                <VTooltip
                  v-for="(anomaly, i) in item.anomalies"
                  :key="i"
                  :text="$t(`timeTracking.anomalies.${anomaly.type}`, anomaly.message)"
                  location="top"
                >
                  <template #activator="{ props: tooltipProps }">
                    <!-- ADR-824 : anomalie lisible (libellé court) au lieu d'une icône seule -->
                    <VChip
                      v-bind="tooltipProps"
                      :color="anomalyColor(anomaly.type)"
                      :prepend-icon="anomalyIcon(anomaly.type)"
                      size="x-small"
                      label
                      variant="tonal"
                      class="me-1"
                    >
                      {{ $t(`timeTracking.anomalyShort.${anomaly.type}`, $t(`timeTracking.anomalies.${anomaly.type}`, anomaly.type)) }}
                    </VChip>
                  </template>
                </VTooltip>
              </template>
              <span
                v-else
                class="text-medium-emphasis"
              >-</span>
            </template>

            <!-- Actions -->
            <template #item.actions="{ item }">
              <div class="d-flex gap-1">
                <VBtn
                  :aria-label="isOpenEntry(item) ? $t('l7.a11y.closeEntry') : $t('l7.a11y.correctEntry')"
                  v-if="canCorrectEntry(item)"
                  icon
                  variant="text"
                  size="x-small"
                  color="primary"
                  data-test="entry-correct"
                  @click.stop="openCorrection(item)"
                >
                  <VIcon
                    :icon="isOpenEntry(item) ? 'tabler-clock-stop' : 'tabler-edit'"
                    size="18"
                  />
                  <VTooltip
                    activator="parent"
                    :text="isOpenEntry(item) ? $t('timeTracking.closeEntry') : $t('timeTracking.correct')"
                    location="top"
                  />
                </VBtn>
                <VBtn
                  :aria-label="$t('common.delete')"
                  :title="$t('common.delete')"
                  v-if="item.status === 'completed' || item.status === 'idle'"
                  v-can="'workforce.time_manage'"
                  icon
                  variant="text"
                  size="x-small"
                  color="error"
                  @click.stop="openDelete(item)"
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
                  icon="tabler-clock"
                  size="48"
                  color="secondary"
                  class="mb-4"
                />
                <h6 class="text-h6 mb-2">
                  {{ $t('timeTracking.emptyState.title') }}
                </h6>
                <p class="text-body-1 text-medium-emphasis mb-4">
                  {{ $t('timeTracking.emptyState.description') }}
                </p>
              </div>
            </template>
          </AppResponsiveDataView>
        </VCard>
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: FEUILLES DE TEMPS                                 -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="timesheets">
        <!-- Action bar — ADR-912 (U4) : approve the ready sheets in one gesture, beside « Générer » -->
        <div class="d-flex justify-end flex-wrap gap-2 mb-4">
          <TimesheetBatchApprove
            :period-start="tsPeriodStart"
            :period-end="tsPeriodEnd"
            @done="() => { fetchTimesheets(); fetchStats() }"
          />
          <VBtn
            v-can="'workforce.time_manage'"
            color="primary"
            data-test="ts-generate-open"
            prepend-icon="tabler-clock-plus"
            @click="isGenerateOpen = true"
          >
            {{ $t('timesheets.generateTimesheet') }}
          </VBtn>
        </div>

        <!-- KPI décisionnels cliquables (filtrent par statut) -->
        <!-- ADR-823 : même bande compacte que « Aujourd'hui » -->
        <VCard
          v-if="stats"
          class="mb-6"
        >
          <div class="d-flex flex-wrap">
            <div
              v-for="(k, i) in tsKpis"
              :key="k.key"
              class="d-flex align-center gap-3 pa-4 flex-grow-1 cursor-pointer"
              :class="{ 'border-e': i < tsKpis.length - 1, 'ts-kpi-active': tsStatusFilter === k.status }"
              style="min-inline-size: 150px;"
              :data-test="`ts-kpi-${k.key}`"
              @click="applyTsStatus(k.status)"
            >
              <VAvatar
                :color="k.color"
                variant="tonal"
                rounded
                size="34"
              >
                <VIcon
                  :icon="k.icon"
                  size="20"
                />
              </VAvatar>
              <div>
                <div class="text-h6 font-weight-medium">
                  {{ k.value }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ $t(`workforce.statuses.timesheet.${k.key}`) }}
                </div>
              </div>
            </div>
          </div>
        </VCard>

        <VCard>
          <!-- Filters -->
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="3"
              >
                <AppDateField
                  v-model="tsPeriodStart"
                  :placeholder="$t('timesheets.filters.periodStart')"
                  mode="month"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppDateField
                  v-model="tsPeriodEnd"
                  :min="tsPeriodStart || null"
                  :placeholder="$t('timesheets.filters.periodEnd')"
                  mode="month"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppTextField
                  v-model="tsSearch"
                  :placeholder="$t('timesheets.filters.search')"
                  :aria-label="$t('timesheets.filters.search')"
                  prepend-inner-icon="tabler-search"
                  clearable
                  density="compact"
                  data-test="ts-search"
                />
              </VCol>
              <VCol
                cols="12"
                md="3"
              >
                <AppSelect
                  v-model="tsStatusFilter"
                  :items="tsStatusOptions"
                  :placeholder="$t('timesheets.filters.status')"
                  clearable
                  density="compact"
                />
              </VCol>
            </VRow>
          </VCardText>

          <!-- Table (desktop/tablette) + liste tactile (mobile) -->
          <AppResponsiveDataView
            v-model:options="tsOptions"
            :headers="tsHeaders"
            :items="store.periods"
            :items-length="store.totalPeriods"
            :loading="tsLoading"
            @row-click="item => goToTimesheet(item.id)"
          >
            <!-- Mobile : collaborateur + statut, période, heures, anomalies -->
            <template #mobile-item="{ item }">
              <div class="d-flex align-center justify-space-between gap-2">
                <span class="font-weight-medium text-truncate">{{ item.employee?.first_name }} {{ item.employee?.last_name }}</span>
                <StatusChip :status="item.status" domain="timesheet">
                  {{ $t(`workforce.statuses.timesheet.${item.status}`) }}
                </StatusChip>
              </div>
              <div class="d-flex align-center flex-wrap gap-x-3 text-caption text-medium-emphasis mt-1">
                <span>{{ formatDate(item.period_start) }} — {{ formatDate(item.period_end) }}</span>
                <span class="font-weight-medium">{{ ['days', 'unknown'].includes(item.counting) ? $t('tracking.daysValue', { n: Number(item.total_worked_days ?? 0).toLocaleString($i18n.locale) }) : formatHours(item.total_worked_minutes) }}</span>
                <span v-if="item.anomaly_count > 0" class="text-error"><VIcon icon="tabler-alert-triangle" size="14" class="me-1" />{{ item.anomaly_count }}</span>
              </div>
              <!-- ADR-962.8 — on a phone too, a draft sheet is sent from the list (the cards had no action) -->
              <VBtn
                v-if="item.status === 'draft'"
                v-can="'workforce.timesheet_submit'"
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-send"
                class="mt-2"
                :loading="tsActionLoading"
                data-test="ts-row-submit"
                @click.stop="handleTsSubmit(item.id)"
              >
                {{ $t('timesheets.actions.submit') }}
              </VBtn>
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

            <!-- Period -->
            <template #item.period="{ item }">
              {{ formatDate(item.period_start) }} — {{ formatDate(item.period_end) }}
            </template>

            <!-- Status -->
            <template #item.status="{ item }">
              <StatusChip
                :status="item.status"
                domain="timesheet"
              >
                {{ $t(`workforce.statuses.timesheet.${item.status}`) }}
              </StatusChip>
            </template>

            <!-- Worked hours -->
            <template #item.total_worked_minutes="{ item }">
              {{ ['days', 'unknown'].includes(item.counting) ? $t('tracking.daysValue', { n: Number(item.total_worked_days ?? 0).toLocaleString($i18n.locale) }) : formatHours(item.total_worked_minutes) }}
            </template>

            <!-- Overtime -->
            <template #item.total_overtime_minutes="{ item }">
              <span :class="item.total_overtime_minutes > 0 ? 'text-warning' : ''">
                {{ formatHours(item.total_overtime_minutes) }}
              </span>
            </template>

            <!-- Anomalies (champ serveur réel : anomaly_count) -->
            <template #item.anomaly_count="{ item }">
              <VChip
                v-if="item.anomaly_count > 0"
                size="small"
                color="error"
                variant="tonal"
              >
                {{ item.anomaly_count }}
              </VChip>
              <span
                v-else
                class="text-medium-emphasis"
              >0</span>
            </template>

            <!-- Actions -->
            <template #item.actions="{ item }">
              <div class="d-flex align-center gap-1">
                <!-- Draft → Submit -->
                <VBtn
                  :aria-label="$t('common.send')"
                  v-if="item.status === 'draft'"
                  v-can="'workforce.timesheet_submit'"
                  data-test="ts-row-submit"
                  icon
                  variant="text"
                  size="small"
                  color="primary"
                  :loading="tsActionLoading"
                  @click.stop="handleTsSubmit(item.id)"
                >
                  <VIcon icon="tabler-send" />
                  <VTooltip
                    activator="parent"
                    :text="$t('timesheets.actions.submit')"
                    location="top"
                  />
                </VBtn>

                <!-- Submitted → Approve -->
                <VBtn
                  :aria-label="$t('l7.a11y.approveTimesheet')"
                  v-if="item.status === 'submitted'"
                  v-can="'workforce.time_manage'"
                  icon
                  variant="text"
                  size="small"
                  color="success"
                  @click.stop="openTsApprove(item.id)"
                >
                  <VIcon icon="tabler-check" />
                  <VTooltip
                    activator="parent"
                    :text="$t('timesheets.actions.approve')"
                    location="top"
                  />
                </VBtn>

                <!-- Submitted → Reject -->
                <VBtn
                  :aria-label="$t('common.close')"
                  v-if="item.status === 'submitted'"
                  v-can="'workforce.time_manage'"
                  icon
                  variant="text"
                  size="small"
                  color="error"
                  @click.stop="openTsReject(item.id)"
                >
                  <VIcon icon="tabler-x" />
                  <VTooltip
                    activator="parent"
                    :text="$t('timesheets.actions.reject')"
                    location="top"
                  />
                </VBtn>

                <!-- Approved → Lock -->
                <VBtn
                  :aria-label="$t('l7.a11y.lockTimesheet')"
                  v-if="item.status === 'approved'"
                  v-can="'workforce.time_manage'"
                  icon
                  variant="text"
                  size="small"
                  color="warning"
                  :loading="tsActionLoading"
                  @click.stop="handleTsLock(item.id)"
                >
                  <VIcon icon="tabler-lock" />
                  <VTooltip
                    activator="parent"
                    :text="$t('timesheets.actions.lock')"
                    location="top"
                  />
                </VBtn>

                <!-- Rejected → Reopen -->
                <VBtn
                  :aria-label="$t('common.refresh')"
                  v-if="item.status === 'rejected'"
                  v-can="'workforce.time_manage'"
                  icon
                  variant="text"
                  size="small"
                  color="info"
                  :loading="tsActionLoading"
                  @click.stop="handleTsReopen(item.id)"
                >
                  <VIcon icon="tabler-refresh" />
                  <VTooltip
                    activator="parent"
                    :text="$t('timesheets.actions.reopen')"
                    location="top"
                  />
                </VBtn>

                <!-- View (always) -->
                <VBtn
                  :aria-label="$t('common.next')"
                  icon
                  variant="text"
                  size="small"
                  @click.stop="goToTimesheet(item.id)"
                >
                  <VIcon icon="tabler-chevron-right" />
                </VBtn>
              </div>
            </template>

            <!-- Empty state -->
            <template #no-data>
              <div class="text-center pa-8">
                <VIcon
                  icon="tabler-clock"
                  size="48"
                  color="secondary"
                  class="mb-4"
                />
                <h6 class="text-h6 mb-2">
                  {{ $t('timesheets.emptyState.title') }}
                </h6>
                <p class="text-body-1 text-medium-emphasis mb-4">
                  {{ $t('timesheets.emptyState.description') }}
                </p>
                <VBtn
                  v-can="'workforce.time_manage'"
                  color="primary"
                  prepend-icon="tabler-clock-plus"
                  @click="isGenerateOpen = true"
                >
                  {{ $t('timesheets.generateTimesheet') }}
                </VBtn>
              </div>
            </template>
          </AppResponsiveDataView>
        </VCard>
      </VWindowItem>
    </VWindow>

    <!-- ═══════════════════════════════════════════════════════ -->
    <!-- DRAWERS & DIALOGS                                       -->
    <!-- ═══════════════════════════════════════════════════════ -->

    <!-- Manual Entry Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isManualOpen"
      temporary
      location="end"
      width="400"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('timeTracking.addEntry') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isManualOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <VForm @submit.prevent="submitManual">
          <VRow>
            <VCol cols="12">
              <AppAutocomplete
                v-model="manualData.employeeId"
                :items="employeeItems"
                :label="$t('timeTracking.fields.employee')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="manualData.date"
                :label="$t('timeTracking.fields.date')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="manualData.clockIn"
                :label="$t('timeTracking.fields.clockIn')"
                mode="datetime"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="manualData.clockOut"
                :min="manualData.clockIn || null"
                :label="$t('timeTracking.fields.clockOut')"
                mode="datetime"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="manualData.reason"
                :label="$t('timeTracking.fields.manualReason')"
                :hint="$t('timeTracking.fields.manualReasonHint')"
                persistent-hint
                data-test="manual-entry-reason"
                :rules="[v => (v || '').trim().length >= 5 || $t('timeTracking.fields.manualReasonHint')]"
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="isManualOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  :loading="manualLoading"
                >
                  {{ $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Correction (dialogue adaptatif : plein écran mobile, motif OBLIGATOIRE, workflow tracé) -->
    <AppAdaptiveDialog
      v-model="isCorrectionOpen"
      :title="isOpenEntry(correctionEntry) ? $t('timeTracking.closeEntry') : $t('timeTracking.correctEntry')"
      :max-width="460"
    >
      <VAlert
        :type="isOpenEntry(correctionEntry) ? 'warning' : 'info'"
        variant="tonal"
        density="comfortable"
        class="mb-4"
        data-test="entry-correct-hint"
      >
        {{ isOpenEntry(correctionEntry) ? $t('timeTracking.closeEntryHint') : $t('timeTracking.correctionHint') }}
      </VAlert>
      <div
        v-if="correctionEntry"
        class="text-body-2 mb-4"
      >
        <span class="font-weight-medium">{{ correctionEntry.employee?.first_name }} {{ correctionEntry.employee?.last_name }}</span>
        <span class="text-medium-emphasis"> · {{ formatDate(correctionEntry.date) }}</span>
      </div>
      <VForm @submit.prevent="submitCorrection">
        <AppTextField
          v-model="correctionData.clockIn"
          :label="$t('timeTracking.fields.clockIn')"
          type="datetime-local"
          data-test="entry-correct-in"
          class="mb-3"
        />
        <AppTextField
          v-model="correctionData.clockOut"
          :label="$t('timeTracking.fields.clockOut') + (isOpenEntry(correctionEntry) ? ' *' : '')"
          type="datetime-local"
          data-test="entry-correct-out"
          class="mb-3"
        />
        <VTextarea
          v-model="correctionData.reason"
          :label="$t('timeCockpit.reason') + ' *'"
          :rules="[v => !!v || $t('validation.required')]"
          rows="2"
          auto-grow
          data-test="entry-correct-reason"
        />
      </VForm>
      <template #actions="{ close }">
        <VSpacer />
        <VBtn variant="outlined" @click="close">
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="correctionLoading"
          :disabled="!correctionData.reason"
          data-test="entry-correct-submit"
          @click="submitCorrection"
        >
          {{ $t('timeTracking.applyCorrection') }}
        </VBtn>
      </template>
    </AppAdaptiveDialog>

    <!-- Generate Timesheet Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isGenerateOpen"
      temporary
      location="end"
      width="400"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('timesheets.generateTimesheet') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isGenerateOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <VForm @submit.prevent="submitGenerate">
          <VRow>
            <VCol cols="12">
              <AppAutocomplete
                v-model="generateData.employeeId"
                data-test="ts-gen-employee"
                :items="employeeItems"
                :label="$t('timesheets.fields.employee')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="generateData.periodStart"
                data-test="ts-gen-start"
                :label="$t('timesheets.fields.periodStart')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="generateData.periodEnd"
                :min="generateData.periodStart || null"
                data-test="ts-gen-end"
                :label="$t('timesheets.fields.periodEnd')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="isGenerateOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  data-test="ts-gen-submit"
                  :loading="generateLoading"
                >
                  {{ $t('timesheets.generate') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Delete Confirmation Dialog -->
    <VDialog
      v-model="isDeleteOpen"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('timeTracking.deleteConfirm.title') }}
        </VCardTitle>
        <VDivider />
        <VCardText>
          <p class="text-body-1">
            {{ $t('timeTracking.deleteConfirm.message') }}
          </p>
          <div
            v-if="deleteEntry"
            class="d-flex gap-4 mt-3 pa-3 bg-light rounded"
          >
            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ $t('timeTracking.columns.date') }}
              </div>
              <div class="font-weight-medium">
                {{ formatDate(deleteEntry.date) }}
              </div>
            </div>
            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ $t('timeTracking.columns.clockIn') }}
              </div>
              <div class="font-weight-medium">
                {{ deleteEntry.clock_in_formatted || '-' }}
              </div>
            </div>
            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ $t('timeTracking.columns.clockOut') }}
              </div>
              <div class="font-weight-medium">
                {{ deleteEntry.clock_out_formatted || '-' }}
              </div>
            </div>
          </div>
        </VCardText>
        <VCardActions class="justify-end pa-4">
          <VBtn
            variant="outlined"
            @click="isDeleteOpen = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            :loading="deleteLoading"
            @click="confirmDelete"
          >
            {{ $t('common.delete') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Timesheet Approve Dialog -->
    <VDialog
      v-model="showTsApproveDialog"
      max-width="500"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('timesheets.dialogs.approve.title') }}
        </VCardTitle>
        <VDivider />
        <VCardText>
          <p class="text-body-1 mb-4">
            {{ $t('timesheets.dialogs.approve.message') }}
          </p>
          <AppTextField
            v-model="tsApprovalNote"
            :label="$t('timesheets.dialogs.approve.noteLabel')"
            :placeholder="$t('timesheets.dialogs.approve.notePlaceholder')"
          />
        </VCardText>
        <VCardActions class="justify-end pa-4">
          <VBtn
            variant="outlined"
            @click="showTsApproveDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="success"
            :loading="tsActionLoading"
            @click="confirmTsApprove"
          >
            {{ $t('timesheets.actions.approve') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Timesheet Reject Dialog -->
    <VDialog
      v-model="showTsRejectDialog"
      max-width="500"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('timesheets.dialogs.reject.title') }}
        </VCardTitle>
        <VDivider />
        <VCardText>
          <p class="text-body-1 mb-4">
            {{ $t('timesheets.dialogs.reject.message') }}
          </p>
          <AppTextField
            v-model="tsRejectionReason"
            :label="$t('timesheets.dialogs.reject.reasonLabel')"
            :placeholder="$t('timesheets.dialogs.reject.reasonPlaceholder')"
            :rules="[v => !!v || $t('validation.required')]"
          />
        </VCardText>
        <VCardActions class="justify-end pa-4">
          <VBtn
            variant="outlined"
            @click="showTsRejectDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            :loading="tsActionLoading"
            :disabled="!tsRejectionReason"
            @click="confirmTsReject"
          >
            {{ $t('timesheets.actions.reject') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.ts-kpi-active { background: rgba(var(--v-theme-primary), 0.08); }
</style>
