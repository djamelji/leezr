<script setup>
import { live } from '@/core/live/liveClient'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import { useAuthStore } from '@/core/stores/auth'
import { usePlanningStore } from '@/modules/company/workforce/planning.store'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { useDisplay } from 'vuetify'
import EmployeePicker from '@/components/workforce/EmployeePicker.vue'
import TimeSpaceHeader from '@/components/workforce/TimeSpaceHeader.vue'
import { formatMinutes } from '@/utils/workUnits'
import PlanningCalendar from './_PlanningCalendar.vue'
import ActivityDay from './_ActivityDay.vue'
import PostsView from './_PostsView.vue'
import MonthView from './_MonthView.vue'
import ConflictResolver from '@/components/app/ConflictResolver.vue'
import AppQrCode from '@/core/components/AppQrCode.vue'
import { $api } from '@/utils/api'

definePage({ meta: { module: 'workforce_planning', permission: 'workforce.planning_view' } })

// PRODUCT-UX-2 (LOT B1) — `embedded` : masque l'en-tête de page quand monté comme onglet « Planning »
// de l'espace « Temps de travail » (évite le doublon de titre). Logique 100 % réutilisée.
defineProps({ embedded: { type: Boolean, default: false } })

const { t, locale } = useI18n()
const { toast } = useAppToast()
const store = usePlanningStore()
const employeesStore = useEmployeesStore()
const { can } = useCan()

const { smAndDown, width: viewportWidth } = useDisplay()
// Tiroirs : pleine largeur sur smartphone (jamais plus large que l'écran).
const drawerWidth = computed(() => Math.min(400, viewportWidth.value || 400))

// ── M6.D — ÉTAT DE VUE PARTAGÉ : une seule expérience Planning, 4 modes ──────
// Un unique ancrage de date (planningAnchor) + des filtres partagés alimentent
// les modes Semaine / Jour / Postes / Mois. Changer de mode NE réinitialise PAS
// le travail du manager : date, site, équipe, recherche, statut sont conservés.
const viewMode = useCookie('planningViewMode', { default: () => 'week' }) // week|day|posts|month|templates
const planningAnchor = ref(new Date())

// Filtres partagés (source unique ; les anciens noms grille/agenda y sont ré-aliasés plus bas).
const fTeam = ref(null)      // département / équipe
const fSite = ref(null)      // lieu de travail (site)
const fStatus = ref(null)    // statut shift
const fActivity = ref(null)  // type d'activité (grille)
const fSearch = ref('')      // recherche texte
const fEmployee = ref(null)  // collaborateur ciblé (agenda/jour)

const sharedFilters = computed(() => ({
  departmentId: fTeam.value || undefined,
  locationId: fSite.value || undefined,
  status: fStatus.value || undefined,
}))

// Sous-navigation UNIQUE (4 modes opérationnels — pas de « Planning → Planning »).
// « Modèles » reste accessible via une entrée secondaire (gestion contextuelle).
const planningModes = computed(() => [
  // `testid` = alias de hook e2e LEGACY conservé (compat M6.A/B/C) ; il ne suit pas la valeur viewMode.
  { value: 'week', testid: 'plan-view-planning', label: t('planning.modes.week', 'Semaine'), icon: 'tabler-layout-grid' },
  { value: 'day', testid: 'plan-view-calendar', label: t('planning.modes.day', 'Jour'), icon: 'tabler-calendar-time' },
  { value: 'posts', testid: 'plan-view-posts', label: t('planning.modes.posts', 'Postes'), icon: 'tabler-users-group' },
  { value: 'month', testid: 'plan-view-month', label: t('planning.modes.month', 'Mois'), icon: 'tabler-calendar-month' },
])

// La fenêtre interne (VWindow) et la GRILLE D1 restent INTACTES : viewMode y est projeté.
// activeTab = computed inscriptible → tous les usages existants (v-model, assignations) continuent.
const activeTab = computed({
  get() {
    if (viewMode.value === 'templates') return 'templates'
    if (viewMode.value === 'day') return 'calendar'
    if (viewMode.value === 'month') return 'month'
    if (viewMode.value === 'posts') return 'posts'

    return 'planning' // week
  },
  set(v) {
    if (v === 'templates') viewMode.value = 'templates'
    else if (v === 'calendar') viewMode.value = 'day'
    else if (v === 'month') viewMode.value = 'month'
    else if (v === 'posts') viewMode.value = 'posts'
    else viewMode.value = 'week'
  },
})

// ── Calendrier Planning (W-G4A : scope + filtres serveur, absences + conflits) ──
const calRef = ref()
// M6.D — ré-aliasés sur l'état partagé (même ref ⇒ filtres cohérents entre tous les modes).
const calEmployee = fEmployee
const calDepartment = fTeam
const calStatus = fStatus
const calConflicts = ref([])
const calFilters = computed(() => ({
  employeeId: calEmployee.value || undefined,
  departmentId: calDepartment.value || undefined,
  status: calStatus.value || undefined,
}))
const calDepartmentOptions = computed(() => employeesStore.departments.map(d => ({ title: d.name, value: d.id })))
const calStatusOptions = [
  { title: t('workforce.statuses.shift.draft', 'Brouillon'), value: 'draft' },
  { title: t('workforce.statuses.shift.published', 'Publié'), value: 'published' },
]
const calSelected = ref(null)
const calDetailOpen = ref(false)
const onSelectEvent = ev => { calSelected.value = ev; calDetailOpen.value = true }
const calLoaded = ref(false)
const fmtTime = iso => iso ? new Date(iso).toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' }) : '—'
const fmtDateTime = iso => iso ? new Date(iso).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : '—'

// ── W-G4B : premier jour de semaine (préférence Company) ──
// Convention serveur `week_start_day` = 0 (dimanche) … 6 (samedi) ; NULL = pas de préférence → lundi (ISO).
// E3-B/B2 (réserve B1 #1) : la GRILLE hebdo utilisait le lundi en dur ; elle respecte désormais cette
// même préférence (une seule source de vérité, pas de 2ᵉ configuration de calendrier).
const weekStartDay = ref(null)
const effectiveFirstDay = computed(() => weekStartDay.value ?? 1)
const canEditShifts = computed(() => can('workforce.planning_manage'))
const canManageCoverage = computed(() => can('workforce.coverage_manage')) // ADR-823 : entrée du menu « Plus »
onMounted(async () => {
  try { weekStartDay.value = (await store.fetchWeekStart()).week_start_day } catch { /* repli locale */ }
})

// ── W-G4B : drag-and-drop d'un brouillon → confirmation + verrou optimiste + revert ──
const moveDialog = ref(false)
const moveLoading = ref(false)
const pendingMove = ref(null)
const onShiftMove = payload => { pendingMove.value = payload; moveDialog.value = true }
const cancelMove = () => { pendingMove.value?.revert(); pendingMove.value = null; moveDialog.value = false }
const confirmMove = async () => {
  moveLoading.value = true
  try {
    await store.updateShift(pendingMove.value.shift.shift_id, {
      start_at: pendingMove.value.start,
      end_at: pendingMove.value.end,
      expected_updated_at: pendingMove.value.shift.updated_at,
    })
    toast(t('planning.ops.moved'), 'success')
    moveDialog.value = false
    pendingMove.value = null
    calRef.value?.refetch()
  } catch (e) {
    const body = e.data || e.response?._data || {}
    moveDialog.value = false
    // ADR-869 — concurrent change (409): show « theirs vs mine » instead of a bare error; nothing is overwritten
    // unless the user explicitly re-applies their version on top of the CURRENT one.
    if ((e.statusCode || e.response?.status) === 409 && body.current) {
      const hm = d => new Date(d).toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' })
      conflict.value = {
        move: pendingMove.value, current: body.current, updatedAt: body.current_updated_at,
        rows: [{ key: 'time', label: t('planning.conflict.time'), theirs: `${hm(body.current.start_at)} – ${hm(body.current.end_at)}`, mine: `${hm(pendingMove.value.start)} – ${hm(pendingMove.value.end)}` }],
      }
      conflictOpen.value = true

      return
    }
    pendingMove.value?.revert()
    toast(body.message || t('common.error'), 'error')
    pendingMove.value = null
  } finally { moveLoading.value = false }
}

// ADR-869 — conflict resolution after a 409 on a move
const conflict = ref(null)
const conflictOpen = ref(false)
const onConflictResolved = async choice => {
  const c = conflict.value
  conflict.value = null
  pendingMove.value = null
  if (choice !== 'mine') {
    c?.move?.revert()
    calRef.value?.refetch()

    return
  }
  try {
    await store.updateShift(c.move.shift.shift_id, { start_at: c.move.start, end_at: c.move.end, expected_updated_at: c.updatedAt })
    toast(t('planning.ops.moved'), 'success')
  } catch (e) {
    c.move.revert()
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  }
  calRef.value?.refetch()
}

// ── W-G4B : résolution / réaffectation d'un brouillon ──
const reassignOpen = ref(false)
const reassignLoading = ref(false)
const reassignCandidates = ref([])
const reassignTarget = ref(null)
const openReassign = async () => {
  reassignOpen.value = true
  reassignTarget.value = null
  reassignCandidates.value = []
  try {
    reassignCandidates.value = await store.fetchAvailability({
      start: calSelected.value.start,
      end: calSelected.value.end,
      excludeShiftId: calSelected.value.shift_id,
    })
  } catch { /* liste vide */ }
}
const availColor = a => ({ available: 'success', to_verify: 'warning', busy: 'secondary', unavailable: 'error' }[a] || 'secondary')
const confirmReassign = async () => {
  reassignLoading.value = true
  try {
    await store.updateShift(calSelected.value.shift_id, {
      employee_id: reassignTarget.value,
      expected_updated_at: calSelected.value.updated_at,
    })
    toast(t('planning.ops.reassigned'), 'success')
    reassignOpen.value = false
    calDetailOpen.value = false
    calRef.value?.refetch()
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  } finally { reassignLoading.value = false }
}

// ── Shared helpers ───────────────────────────────────────────
const employeeItems = computed(() =>
  employeesStore.employees.map(e => ({
    title: `${e.first_name} ${e.last_name}`,
    value: e.id,
  })),
)

const locationNameById = id => (id ? store.allLocations.find(l => l.id === id)?.name : null) || null
const locationItems = computed(() =>
  store.allLocations.map(l => ({
    title: l.name,
    value: l.id,
  })),
)

const templateItems = computed(() =>
  store.allTemplates.map(t => ({
    title: t.name,
    value: t.id,
    raw: t,
  })),
)

// Libellés de jours pivotés pour COMMENCER au premier jour de semaine effectif (préférence Company).
const weekdayLabels = format => {
  const days = []
  const sunday = new Date(2024, 0, 7) // 7 janvier 2024 = dimanche (getDay() === 0)
  for (let i = 0; i < 7; i++) {
    const d = new Date(sunday)
    d.setDate(d.getDate() + effectiveFirstDay.value + i)
    days.push(d.toLocaleDateString(locale.value, { weekday: format }))
  }

  return days
}
const dayNames = computed(() => weekdayLabels('short'))
const dayNamesLong = computed(() => weekdayLabels('long'))

const formatTime = timeStr => {
  if (!timeStr) return ''
  const parts = timeStr.split(':')

  return `${parseInt(parts[0])}h${parts[1] !== '00' ? parts[1] : ''}`
}

// Extrait l'heure locale HH:MM d'un datetime ISO/SQL sans conversion de fuseau (heure murale stockée).
const timeOfDay = dt => {
  if (!dt) return ''
  const m = String(dt).match(/[T ](\d{2}):(\d{2})/)

  return m ? `${m[1]}:${m[2]}` : ''
}

const formatShiftRange = shift => {
  if (!shift) return ''

  return `${timeOfDay(shift.start_at)}–${timeOfDay(shift.end_at)}`
}

// Couleur/état d'un chip de shift : couleur du modèle (snapshot) ; brouillon = contour, publié = plein.
const shiftColor = shift => shift?.template_snapshot?.color || shift?.template_color || (shift?.status === 'published' ? 'success' : 'secondary')
const shiftVariant = shift => {
  if (shift?.status === 'cancelled') return 'tonal'
  if (shift?.status === 'draft') return 'outlined'

  return 'flat'
}
const shiftActivityCount = shift => shift?.scheduled_activities_count ?? shift?.activities_count ?? 0

// Nom du POSTE/mission d'un shift (bloc métier) : catégorie de couverture > modèle > type d'activité.
const categoryNameById = id => store.coverageCategories.find(c => c.id === id)?.name
const shiftPoste = shift => categoryNameById(shift?.template_snapshot?.coverage_category_id)
  || shift?.template_snapshot?.template_name
  || shift?.template_snapshot?.activity_type
  // ADR-876 — without a post or template, the duration says more than a generic « Créneau »
  || (shift?.start_at && shift?.end_at ? formatMinutes(Math.max(0, (new Date(shift.end_at) - new Date(shift.start_at)) / 60000 - (shift?.template_snapshot?.break_duration_minutes || 0))) : t('planning.shift.untitled'))

// ADR-882 — contract of the row (weekly hours, active or not) and day totals for the grid header.
const rowContract = row => row.employee?.current_contract || null
const rowHasActiveContract = row => rowContract(row)?.status === 'active'
const rowLoad = row => {
  const target = Number(rowContract(row)?.weekly_hours || 0) * 60
  let mins = 0
  Object.values(row.shifts || {}).forEach(list => (list || []).filter(x => x.status !== 'cancelled').forEach(x => {
    const d = (new Date(x.end_at) - new Date(x.start_at)) / 60000 - (x.template_snapshot?.break_duration_minutes || 0)
    if (d > 0) mins += d
  }))

  return { mins, target, pct: target ? Math.min(100, Math.round(mins / target * 100)) : 0, over: target > 0 && mins > target }
}
const dayTotals = computed(() => weekDates.value.map((_, i) => {
  let mins = 0
  let people = 0
  searchedGridRows.value.forEach(r => {
    const list = (r.shifts?.[i] || []).filter(x => x.status !== 'cancelled')
    if (list.length) people++
    list.forEach(x => { const d = (new Date(x.end_at) - new Date(x.start_at)) / 60000 - (x.template_snapshot?.break_duration_minutes || 0); if (d > 0) mins += d })
  })

  return { mins, people }
}))
const deptHue = id => (id ? (Number(id) * 67) % 360 : 220)

// Résumé par collaborateur : heures planifiées + jours travaillés (depuis les shifts de la ligne).
const rowSummary = row => {
  let mins = 0
  let days = 0
  Object.values(row.shifts || {}).forEach(list => {
    const active = list.filter(s => s.status !== 'cancelled')
    if (active.length) days++
    active.forEach(s => {
      const d = (new Date(s.end_at) - new Date(s.start_at)) / 60000
      const brk = s.template_snapshot?.break_duration_minutes || 0
      if (d > 0) mins += Math.max(0, d - brk)
    })
  })

  return { hours: (mins / 60).toFixed(mins % 60 === 0 ? 0 : 1), label: formatMinutes(mins), days }
}
const shiftHex = shift => shift?.template_snapshot?.color || shift?.template_color
  || (shift?.status === 'published' ? '#1f8a54' : shift?.status === 'cancelled' ? '#c23b3b' : '#8691a8')

// ══════════════════════════════════════════════════════════════
// TAB 1 — PLANNING (Weekly Grid)
// ══════════════════════════════════════════════════════════════

// ── Week navigation ────────────────────────────────────────
// Début de semaine générique : ramène `d` au premier jour de semaine effectif (lun/dim/autre).
function getWeekStart(d, firstDay = 1) {
  const date = new Date(d)
  date.setHours(0, 0, 0, 0)
  const diff = (date.getDay() - firstDay + 7) % 7
  date.setDate(date.getDate() - diff)

  return date
}

// M6.D — dérivée de l'ancrage partagé : la semaine affichée contient TOUJOURS planningAnchor,
// alignée sur le premier jour de semaine Company. Plus de source de date séparée pour la grille.
const currentWeekStart = computed(() => getWeekStart(planningAnchor.value, effectiveFirstDay.value))

const weekEnd = computed(() => {
  const d = new Date(currentWeekStart.value)
  d.setDate(d.getDate() + 6)

  return d
})

const weekLabel = computed(() => {
  // M6.B — format compact (une seule ligne) : « 2 – 8 nov. 2026 » (l'ancien format long s'enroulait).
  const start = currentWeekStart.value.toLocaleDateString(locale.value, { day: 'numeric', month: 'short' })
  const end = weekEnd.value.toLocaleDateString(locale.value, { day: 'numeric', month: 'short', year: 'numeric' })

  return `${start} – ${end}`
})

const weekDates = computed(() => {
  const dates = []
  for (let i = 0; i < 7; i++) {
    const d = new Date(currentWeekStart.value)
    d.setDate(d.getDate() + i)
    dates.push(d.toISOString().slice(0, 10))
  }

  return dates
})

const weekDateIso = computed(() => currentWeekStart.value.toISOString().slice(0, 10))

// M6.D — toute navigation mute l'ancrage partagé (jamais currentWeekStart, désormais dérivé).
const stepAnchor = days => {
  const d = new Date(planningAnchor.value)
  d.setDate(d.getDate() + days)
  planningAnchor.value = d
}
const prevWeek = () => stepAnchor(-7)
const nextWeek = () => stepAnchor(7)
const goToToday = () => { planningAnchor.value = new Date() }

// Navigateur partagé (Jour/Postes/Mois) : le pas s'adapte au mode. La grille Semaine garde sa propre nav hebdo.
const planningNav = dir => {
  if (dir === 0) { planningAnchor.value = new Date(); return }
  const d = new Date(planningAnchor.value)
  if (viewMode.value === 'day') d.setDate(d.getDate() + dir)
  else if (viewMode.value === 'month') d.setMonth(d.getMonth() + dir)
  else d.setDate(d.getDate() + dir * 7)
  planningAnchor.value = d
}
// ISO civil TZ-safe de l'ancrage (props des vues Jour/Postes/Mois).
const anchorIso = computed(() => {
  const d = planningAnchor.value
  const p = n => String(n).padStart(2, '0')

  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
})
const anchorLabel = computed(() => {
  const d = planningAnchor.value
  if (viewMode.value === 'day') return d.toLocaleDateString(locale.value, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
  if (viewMode.value === 'month') return d.toLocaleDateString(locale.value, { month: 'long', year: 'numeric' })

  return weekLabel.value
})

// M6.D — depuis Postes/Mois : aller à la vue Jour sur une date donnée (ancrage partagé conservé).
const goToDay = iso => {
  if (!iso) return
  planningAnchor.value = new Date(`${iso}T00:00:00`)
  viewMode.value = 'day'
}

// ── Data loading ────────────────────────────────────────────
const gridLoading = ref(false)

const fetchWeekData = async () => {
  gridLoading.value = true
  try {
    await Promise.all([
      store.fetchWeekShifts(weekDateIso.value),
      store.fetchStatistics({ from: weekDates.value[0], to: weekDates.value[6] }),
      loadCoverage(),
      loadAbsences(),
    ])
  } finally {
    gridLoading.value = false
  }
}

// ── Indisponibilités (Lot 3 §3, ADR-716) ────────────────────
// RÉUTILISE le tableau Planning (W-G4A) comme PROJECTION autorisée des congés/absences du module RH
// (LeaveRequest) — pas de 2ᵉ table de congés dans Planning. On n'affiche QUE le TYPE (jamais le motif
// médical détaillé : le board n'expose pas le champ `reason`). On distingue CONFIRMÉ (approved/consumed,
// opposable) de EN ATTENTE (pending, non opposable → n'altère pas la couverture confirmée).
const weekAbsences = ref([])
const loadAbsences = async () => {
  try {
    const resp = await store.fetchBoard({ from: weekDates.value[0], to: weekDates.value[6] })
    weekAbsences.value = resp.absences ?? []
  } catch {
    weekAbsences.value = []
  }
}

// Map employeeId → dayIdx → [absences] (une absence jour-granulaire peut couvrir plusieurs jours).
const absencesByEmployeeDay = computed(() => {
  const map = {}
  weekAbsences.value.forEach(a => {
    weekDates.value.forEach((date, dayIdx) => {
      // board renvoie `end` exclusif (FullCalendar) → borne haute = end - 1 jour, donc date < end.
      if (date >= a.start && date < a.end) {
        const empId = a.employee_id
        if (!map[empId]) map[empId] = {}
        if (!map[empId][dayIdx]) map[empId][dayIdx] = []
        map[empId][dayIdx].push(a)
      }
    })
  })

  return map
})
const absencesFor = (employeeId, dayIdx) => absencesByEmployeeDay.value[employeeId]?.[dayIdx] ?? []
const isConfirmedAbsence = a => a.status === 'approved' || a.status === 'consumed'
const absenceChipColor = a => (isConfirmedAbsence(a) ? 'error' : 'warning')
const absenceChipLabel = a => {
  const win = (a.start_time || a.end_time) ? ` ${a.start_time || ''}–${a.end_time || ''}` : ''

  return (a.leave_type || t('planning.absence.generic')) + win
    + (isConfirmedAbsence(a) ? '' : ' · ' + t('planning.absence.pending'))
}
// Un shift publié est-il impacté par une absence CONFIRMÉE du collaborateur ce jour-là ?
const shiftHasConfirmedAbsence = (employeeId, dayIdx) =>
  absencesFor(employeeId, dayIdx).some(isConfirmedAbsence)

// ── Remplacement guidé (Lot 3 §2, ADR-717) ──────────────────
const replacementOpen = ref(false)
const replacementLoading = ref(false)
const replacementFetching = ref(false)
const replacementShift = ref(null)
const replacementData = ref({ candidates: [], window: null, unassured: [], coverage_category_id: null })
const replacementTarget = ref(null)
const replacementWindow = ref({ start: '', end: '' })
const replacementAvailColor = s => ({ available: 'success', to_verify: 'warning', busy: 'secondary', unavailable: 'error' }[s] || 'secondary')

const openReplacement = async shift => {
  replacementShift.value = shift
  replacementTarget.value = null
  replacementOpen.value = true
  replacementFetching.value = true
  try {
    const data = await store.fetchReplacementCandidates(shift.id)
    replacementData.value = data
    replacementWindow.value = { start: data.window?.start || shift.start_at, end: data.window?.end || shift.end_at }
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
    replacementOpen.value = false
  } finally {
    replacementFetching.value = false
  }
}
const confirmReplacement = async () => {
  if (!replacementTarget.value) return
  replacementLoading.value = true
  try {
    await store.replaceShift(replacementShift.value.id, {
      employeeId: replacementTarget.value,
      startAt: timeOfDay(replacementWindow.value.start)
        ? `${replacementShift.value.date?.split('T')[0] || replacementShift.value.date} ${timeOfDay(replacementWindow.value.start)}`
        : replacementWindow.value.start,
      endAt: timeOfDay(replacementWindow.value.end)
        ? `${replacementShift.value.date?.split('T')[0] || replacementShift.value.date} ${timeOfDay(replacementWindow.value.end)}`
        : replacementWindow.value.end,
    })
    toast(t('planning.replacement.done'), 'success')
    replacementOpen.value = false
    fetchWeekData()
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  } finally {
    replacementLoading.value = false
  }
}

watch(currentWeekStart, () => fetchWeekData())

// ── ADR-868 — living core: changes made by others (another manager, an employee swap, a connector) refresh the
// week in place (no full reload, debounced), and the managers looking at the same week see each other.
const authStore = useAuthStore()
const liveFlash = ref(null)
let liveTimer = null
const offLive = live.on('shift', evt => {
  const d = evt.payload?.date
  if (d && !weekDates.value.includes(d)) return // another week: nothing to refresh here
  clearTimeout(liveTimer)
  liveTimer = setTimeout(() => {
    fetchWeekData()
    calRef.value?.refetch?.()
    if (evt.origin && evt.origin !== `user:${authStore.user?.id}`) liveFlash.value = { at: Date.now(), origin: evt.origin }
  }, 250)
})
// ADR-878 — an approved / cancelled leave changes the week's absences (and coverage) live.
const offLeave = live.on('leave', () => { loadAbsences(); loadCoverage?.() })
const offResync = live.on('live.resync_required', () => { fetchWeekData(); calRef.value?.refetch?.() })
const presenceView = computed(() => `planning-${weekDateIso.value}`)
let leavePresence = () => {}
watch(presenceView, v => { leavePresence(); leavePresence = live.join(v) }, { immediate: true })
onBeforeUnmount(() => { offLeave(); offLive(); offResync(); leavePresence(); clearTimeout(liveTimer) })

// ── Grid data ───────────────────────────────────────────────
const gridHeaders = computed(() => {
  const cols = [
    { title: t('planning.columns.employee'), key: 'employee', sortable: false, width: 200 },
  ]
  for (let i = 0; i < 7; i++) {
    const dayDate = new Date(currentWeekStart.value)
    dayDate.setDate(dayDate.getDate() + i)
    const label = `${dayNames.value[i]} ${dayDate.getDate()}`
    cols.push({ title: label, key: `day_${i}`, sortable: false, align: 'center', width: 130 })
  }

  return cols
})

// SP1a.1 §4 — le endpoint /shifts/week renvoie une liste PLATE de shifts (et non des entrées groupées par
// employé). On groupe donc par employé, en semant une ligne pour CHAQUE collaborateur (même sans shift) afin
// de permettre l'affectation sur cellule vide. Supporte aussi un éventuel format déjà groupé (rétro-compat).
const pushShiftToRow = (row, shift) => {
  const shiftDate = shift.date?.split('T')[0] || shift.date
  const dayIdx = weekDates.value.indexOf(shiftDate)
  if (dayIdx !== -1) {
    if (!row.shifts[dayIdx]) row.shifts[dayIdx] = []
    row.shifts[dayIdx].push(shift)
  }
}

const gridRows = computed(() => {
  const data = store.weekShifts
  if (!Array.isArray(data)) return []

  const rows = new Map()
  const ensure = (employee, employeeId) => {
    if (!employeeId) return null
    if (!rows.has(employeeId)) rows.set(employeeId, { employee: employee || { id: employeeId }, employee_id: employeeId, shifts: {} })
    else if (employee && !rows.get(employeeId).employee?.first_name) rows.get(employeeId).employee = employee

    return rows.get(employeeId)
  }

  // Semences : tous les collaborateurs chargés (lignes assignables même vides).
  ;(employeesStore.employees || []).forEach(e => ensure(e, e.id))

  const grouped = data.length > 0 && data[0] && data[0].shifts !== undefined && data[0].start_at === undefined
  if (grouped) {
    data.forEach(entry => {
      const row = ensure(entry.employee, entry.employee?.id || entry.employee_id)
      if (row) (entry.shifts || []).forEach(s => pushShiftToRow(row, s))
    })
  } else {
    data.forEach(shift => {
      const row = ensure(shift.employee, shift.employee?.id || shift.employee_id)
      if (row) pushShiftToRow(row, shift)
    })
  }

  return [...rows.values()]
})

// ── Vue par collaborateurs / par postes (Skello-like, même moteur) ──
// Mapping explicite : un « poste » = une CATÉGORIE de couverture du shift (snapshot). Les shifts sans
// catégorie sont regroupés sous « Non catégorisé » (une catégorie n'est pas présumée être un poste RH).
const gridView = useCookie('planningGridView', { default: () => 'employees' })
// ADR-884 — « Par postes » = POSTE MÉTIER du collaborateur (fiche RH) ; la catégorie de couverture du modèle ne sert
// que de repli pour un créneau dont le collaborateur n'a pas de poste. Chaque cellule liste les créneaux triés par heure.
const shiftMins = x => Math.max(0, (new Date(x.end_at) - new Date(x.start_at)) / 60000 - (x.template_snapshot?.break_duration_minutes || 0))
const postRows = computed(() => {
  const groups = new Map()
  const data = Array.isArray(store.weekShifts) ? store.weekShifts : []
  const empById = new Map((employeesStore.employees || []).map(e => [e.id, e]))
  const q = (rowSearch.value || '').trim().toLowerCase()
  data.filter(s => s && s.status !== 'cancelled').forEach(s => {
    if (gridActivity.value && (s.template_snapshot?.activity_type ?? null) !== gridActivity.value) return
    if (gridLocation.value && s.work_location_id !== gridLocation.value) return
    if (gridStatus.value && s.status !== gridStatus.value) return
    if (q && !empName(s).toLowerCase().includes(q)) return
    const emp = empById.get(s.employee_id)
    const role = emp?.job_role || null
    const catId = s.template_snapshot?.coverage_category_id || null
    const key = role ? `role-${role.id}` : (catId ? `cat-${catId}` : 'none')
    if (!groups.has(key)) {
      const label = role?.title || categoryNameById(catId) || t('planning.posts.noPost')
      groups.set(key, { key, label, hue: role ? (Number(role.id) * 53) % 360 : 220, days: {}, people: new Set(), mins: 0 })
    }
    const g = groups.get(key)
    const d = s.date?.split('T')[0] || s.date
    const idx = weekDates.value.indexOf(d)
    if (idx === -1) return
    ;(g.days[idx] ||= []).push(s)
    g.people.add(s.employee_id)
    g.mins += shiftMins(s)
  })
  const rows = [...groups.values()]
  rows.forEach(g => Object.values(g.days).forEach(list => list.sort((x, y) => String(x.start_at).localeCompare(String(y.start_at)))))

  return rows.sort((x, y) => (x.key === 'none') - (y.key === 'none') || x.label.localeCompare(y.label))
})
const postDayMins = (pr, i) => (pr.days[i] || []).reduce((m, x) => m + shiftMins(x), 0)
const empInitials = s => (s.employee?.first_name?.[0] || '') + (s.employee?.last_name?.[0] || '')
const empName = s => `${s.employee?.first_name ?? ''} ${s.employee?.last_name ?? ''}`.trim()

// ── Vue JOUR mobile (§8) : navigation par jour + lignes collaborateurs avec blocs métier ──
const mobileDayIdx = ref(0)
// ADR-779 (UX4) — sur smartphone, la journée affichée par défaut est AUJOURD'HUI (si elle est dans la
// semaine chargée), pas le premier jour de la semaine.
const todayIso = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
// ADR-876 — re-applied while the user has not navigated: the company's week start (loaded asynchronously) shifts the
// week after the first render, which used to leave the agenda on the first day of the week instead of today.
let mobileDayTouched = false
watch(() => weekDates.value, dates => {
  if (mobileDayTouched || !dates?.length) return
  const iso = dates.map(d => (d instanceof Date ? `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` : String(d).slice(0, 10)))
  const i = iso.indexOf(todayIso())
  if (i >= 0) mobileDayIdx.value = i
}, { immediate: true })
const mobileUncoveredOpen = ref(false)
const mobileDayDate = computed(() => weekDates.value[mobileDayIdx.value])
const mobileDayLabel = computed(() => {
  const d = mobileDayDate.value
  if (!d) return ''

  return new Date(d + 'T00:00:00').toLocaleDateString(locale.value, { weekday: 'long', day: 'numeric', month: 'long' })
})
const mobilePrevDay = () => {
  mobileDayTouched = true
  if (mobileDayIdx.value > 0) mobileDayIdx.value--
  else { prevWeek(); mobileDayIdx.value = 6 }
}
const mobileNextDay = () => {
  mobileDayTouched = true
  if (mobileDayIdx.value < 6) mobileDayIdx.value++
  else { nextWeek(); mobileDayIdx.value = 0 }
}
// Collaborateurs ayant un shift ce jour-là (pour la vue jour mobile).
const mobileDayRows = computed(() => filteredGridRows.value
  .filter(r => r.shifts[mobileDayIdx.value]?.length)
  .map(r => ({ employee: r.employee, employee_id: r.employee_id, shifts: r.shifts[mobileDayIdx.value] }))
  // ADR-884 — « Par postes » on the phone: the day is ordered by position, then by start time
  .sort((x, y) => (gridView.value === 'posts' ? (x.employee?.job_role?.title || '~').localeCompare(y.employee?.job_role?.title || '~') : 0)
    || String(x.shifts[0]?.start_at).localeCompare(String(y.shifts[0]?.start_at))))
// §3/§8 — indisponibilités du jour affiché (mobile), avec nom du collaborateur.
const mobileDayAbsences = computed(() => weekAbsences.value.filter(a => {
  const date = mobileDayDate.value

  return date && date >= a.start && date < a.end
}))

// ══════════════════════════════════════════════════════════════
// LOT 4C.1 — MOBILE & TACTILE : actions par shift (réutilise les UseCases), « Déplacer vers », collage.
// Pas de drag qui bloque le scroll : l'alternative explicite « Déplacer vers » est TOUJOURS disponible.
// ══════════════════════════════════════════════════════════════
const mobileEmployeeOptions = computed(() => (employeesStore.employees || []).map(e => ({ title: `${e.first_name} ${e.last_name}`, value: e.id })))
const mobileDayItems = computed(() => weekDates.value.map((d, i) => ({ title: `${dayNamesLong.value[i]} ${new Date(d + 'T00:00:00').getDate()}`, value: d })))

// « Déplacer vers » — dialog tactile (jour + salarié cible) → updateShift (undo + sureffactif réutilisés).
const moveToOpen = ref(false)
const moveToShift = ref(null)
const moveToTarget = ref({ date: null, employeeId: null })
const openMoveTo = shift => {
  if (shift.status !== 'draft') { toast(t('planning.dnd.publishedLocked'), 'warning'); return }
  moveToShift.value = shift
  moveToTarget.value = { date: mobileDayDate.value, employeeId: shift.employee_id }
  moveToOpen.value = true
}
const confirmMoveTo = async () => {
  const shift = moveToShift.value
  const { date, employeeId } = moveToTarget.value
  if (!date || !employeeId) return
  moveToOpen.value = false
  await performWrite((ack, reason) => moveShift(shift, employeeId, date, ack, reason), t('planning.dnd.moved'))
}

// Collage mobile : choisir le salarié cible sur le jour affiché.
const mobilePasteOpen = ref(false)
const mobilePasteEmp = ref(null)
const openMobilePaste = () => { mobilePasteEmp.value = null; mobilePasteOpen.value = true }
const confirmMobilePaste = async () => {
  if (!mobilePasteEmp.value) return
  mobilePasteOpen.value = false
  await pasteOnCell(mobilePasteEmp.value, mobileDayDate.value)
}

// Création rapide mobile : ouvre le drawer existant pré-rempli sur le jour affiché.
const mobileCreate = () => openCreateShift(null, mobileDayDate.value)

// Besoins NON couverts du jour (mobile) : lignes de couverture avec gap > 0.
const mobileUncovered = computed(() => coverageReqs.value.filter(r => r.date === mobileDayDate.value && r.gap > 0)
  .map(r => ({ label: r.category_name || r.label || t('planning.coverage.anyPresence'), window: r.start_time && r.end_time ? `${r.start_time.slice(0, 5)}–${r.end_time.slice(0, 5)}` : '', assigned: r.assigned, headcount: r.headcount })))

// ── Grid filters (Smart Planning SP1a) ──────────────────────
// M6.D — ré-aliasés sur l'état partagé (filtres communs à Semaine/Jour/Postes/Mois).
const gridDepartment = fTeam
const gridLocation = fSite
const gridActivity = fActivity
const gridStatus = fStatus
const gridFiltersOpen = ref(false)
const gridFilterCount = computed(() => [gridDepartment.value, gridLocation.value, gridActivity.value, gridStatus.value].filter(v => v !== null && v !== undefined && v !== '').length)

const departmentItems = computed(() => employeesStore.departments.map(d => ({ title: d.name, value: d.id })))
const coverageCategoryItems = computed(() => store.coverageCategories.filter(c => c.enabled !== false).map(c => ({ title: c.name, value: c.id })))
const activityTypeItems = computed(() => {
  const set = new Set()
  store.allTemplates.forEach(t => { if (t.activity_type) set.add(t.activity_type) })

  return [...set].map(a => ({ title: a, value: a }))
})

const hasGridFilters = computed(() => !!(gridDepartment.value || gridLocation.value || gridActivity.value || gridStatus.value))
const clearGridFilters = () => { gridDepartment.value = null; gridLocation.value = null; gridActivity.value = null; gridStatus.value = null }

// Filtre les lignes par département (employé) et les shifts de chaque cellule par statut/lieu/activité.
const filteredGridRows = computed(() => {
  return gridRows.value
    .filter(row => !gridDepartment.value || row.employee?.department_id === gridDepartment.value)
    .map(row => {
      if (!gridLocation.value && !gridActivity.value && !gridStatus.value) return row
      const shifts = {}
      Object.entries(row.shifts).forEach(([dayIdx, list]) => {
        const kept = list.filter(s =>
          (!gridLocation.value || s.work_location_id === gridLocation.value)
          && (!gridStatus.value || s.status === gridStatus.value)
          && (!gridActivity.value || (s.template_snapshot?.activity_type ?? s.activity_type) === gridActivity.value))
        if (kept.length) shifts[dayIdx] = kept
      })

      return { ...row, shifts }
    })
})

// ── M6.B (ADR-730) — lisibilité 50-100 collaborateurs : recherche, regroupement par équipe, densité ──
// Purement présentationnel : repose sur filteredGridRows (même moteur de données), ne mute rien.
const rowSearch = fSearch // M6.D — recherche partagée entre modes
const groupBy = useCookie('planningGroupBy', { default: () => 'team' }) // 'team' | 'none'
const density = useCookie('planningDensity', { default: () => 'comfortable' }) // 'comfortable' | 'compact'
const collapsedGroups = ref(new Set())
const toggleGroup = key => {
  const s = new Set(collapsedGroups.value)
  s.has(key) ? s.delete(key) : s.add(key)
  collapsedGroups.value = s
}
const isGroupCollapsed = key => collapsedGroups.value.has(key)

// ADR-876 — « Planifiés cette semaine » (défaut) : la grille montre d'abord ce qui est réellement planifié (un créneau
// ou une absence dans la semaine) au lieu d'un mur de 90 lignes vides ou de groupes repliés ; « Afficher tous » à un clic.
// ADR-882 — « Tous » par défaut : chaque collaborateur planifiable (fiche RH active) est visible, même sans créneau.
// « Planifiés » reste un filtre à un clic. (ADR-876 avait mis « Planifiés » par défaut : 2 lignes sur 52 chez la Company 1.)
const rowsMode = useCookie('planningRowsMode', { default: () => 'all' })
const onlyScheduled = computed({ get: () => rowsMode.value === 'scheduled', set: v => { rowsMode.value = v ? 'scheduled' : 'all' } })
const rowIsScheduled = r => Object.values(r.shifts || {}).some(list => list?.length) || Object.keys(absencesByEmployeeDay.value[r.employee_id] || {}).length > 0
const hiddenUnscheduled = computed(() => (onlyScheduled.value && !rowSearch.value) ? filteredGridRows.value.filter(r => !rowIsScheduled(r)).length : 0)
const searchedGridRows = computed(() => {
  const q = (rowSearch.value || '').trim().toLowerCase()
  if (!q) return onlyScheduled.value ? filteredGridRows.value.filter(rowIsScheduled) : filteredGridRows.value

  return filteredGridRows.value.filter(r =>
    `${r.employee?.first_name || ''} ${r.employee?.last_name || ''}`.toLowerCase().includes(q))
})

// Index de chaque ligne DANS filteredGridRows (référentiel de selectRange) : la sélection par plage
// (shift-clic) reste correcte même si l'affichage est regroupé/filtré par la recherche.
const rowIndexByEmp = computed(() => {
  const m = new Map()
  filteredGridRows.value.forEach((r, i) => m.set(r.employee_id, i))

  return m
})

const departmentNameById = id => employeesStore.departments.find(d => d.id === id)?.name

// Regroupement par équipe (département) avec sections repliables. Fallback plat si aucune équipe définie
// (ne JAMAIS imposer une structure à une TPE sans départements — §9 « propositions, pas contraintes »).
const groupedRows = computed(() => {
  const rows = searchedGridRows.value
  if (groupBy.value !== 'team' || !employeesStore.departments.length)
    return [{ key: 'all', label: null, rows, count: rows.length }]

  const groups = new Map()
  rows.forEach(r => {
    const did = r.employee?.department_id ?? '__none'
    if (!groups.has(did)) groups.set(did, [])
    groups.get(did).push(r)
  })
  const order = [...employeesStore.departments.map(d => d.id), '__none']
  const out = []
  order.forEach(did => {
    if (!groups.has(did)) return
    const rws = groups.get(did)
    out.push({ key: String(did), label: did === '__none' ? t('planning.grid.noTeam') : (departmentNameById(did) || '—'), rows: rws, count: rws.length })
  })

  return out
})

// M6.E perf — à fort effectif, le coût de rendu est la MÉGA-TABLE (100 lignes × 7 jours montées d'un bloc).
// Les lignes d'un groupe REPLIÉ ne sont plus rendues (DOM retiré, pas un simple v-show) → rendu initial =
// en-têtes d'équipe seulement, expansion à la demande. Sans virtualisation, actions/DnD intacts une fois déplié.
const visibleRowsOf = group => (group.label && isGroupCollapsed(group.key)) ? [] : group.rows

// Repli AUTO des équipes au-delà du seuil (défaut = replié) : rend le palier 100 collaborateurs fluide.
// En recherche active, tout est déplié (les résultats doivent rester visibles). Respecte ensuite les
// bascules manuelles (ne re-replie que si l'ensemble des équipes change).
const COLLAPSE_THRESHOLD = 60
const autoCollapsedSig = ref(null)
watch([groupedRows, rowSearch], ([groups, q]) => {
  if (q) { if (collapsedGroups.value.size) collapsedGroups.value = new Set(); autoCollapsedSig.value = null; return }
  const labeled = groups.filter(g => g.label)
  const total = labeled.reduce((n, g) => n + g.count, 0)
  const sig = labeled.map(g => g.key).join(',')
  if (total > COLLAPSE_THRESHOLD && labeled.length >= 2 && autoCollapsedSig.value !== sig) {
    collapsedGroups.value = new Set(labeled.map(g => g.key))
    autoCollapsedSig.value = sig
  }
}, { immediate: true })

const groupHours = rows => {
  let mins = 0
  rows.forEach(r => Object.values(r.shifts || {}).forEach(list => list.filter(s => s.status !== 'cancelled').forEach(s => {
    const d = (new Date(s.end_at) - new Date(s.start_at)) / 60000
    const brk = s.template_snapshot?.break_duration_minutes || 0
    if (d > 0) mins += Math.max(0, d - brk)
  })))

  return formatMinutes(mins)
}
// Un shift traverse minuit si son heure de fin murale précède son heure de début (marqueur « nuit »).
const shiftCrossesMidnight = shift => {
  if (!shift?.start_at || !shift?.end_at) return false
  const s = new Date(shift.start_at); const e = new Date(shift.end_at)

  return (e.getHours() * 60 + e.getMinutes()) <= (s.getHours() * 60 + s.getMinutes()) && (e - s) > 0
}

// ── Coverage QUALIFIÉE (Lot A) — lignes par catégorie + édition inline ──────
const coverageDaily = ref({})
const coverageReqs = ref([])
const loadCoverage = async () => {
  try {
    const resp = await store.fetchCoverageSummary({ from: weekDates.value[0], to: weekDates.value[6] })
    coverageDaily.value = resp.daily ?? {}
    coverageReqs.value = resp.requirements ?? []
  } catch {
    coverageDaily.value = {}
    coverageReqs.value = []
  }
}
const hasCoverage = computed(() => coverageReqs.value.length > 0)

// Regroupe les besoins en LIGNES (par catégorie + fenêtre), chaque ligne portant une cellule par jour.
const coverageLines = computed(() => {
  const lines = new Map()
  coverageReqs.value.forEach(r => {
    const key = `${r.coverage_category_id ?? 'none'}|${r.start_time ?? ''}|${r.end_time ?? ''}`
    if (!lines.has(key)) {
      lines.set(key, {
        key,
        categoryId: r.coverage_category_id,
        label: r.category_name || r.label || t('planning.coverage.anyPresence'),
        color: r.category_color || null,
        window: r.start_time ? `${r.start_time.slice(0, 5)}–${(r.end_time || '').slice(0, 5)}` : null,
        byDate: {},
      })
    }
    lines.get(key).byDate[r.date] = r
  })

  return [...lines.values()]
})
const covCellColor = cell => {
  if (!cell) return 'default'
  if (cell.gap > 0) return 'error'
  if (cell.status === 'over') return 'warning'

  return 'success'
}

// Bandeau de couverture rétractable + synthèse compacte (état conservé en cookie).
// ADR-782 (UX6.1) : grille moins dense par défaut — détail de couverture et palette repliés (synthèse visible ; choix mémorisé).
const coverageCollapsed = useCookie('planningCoverageCollapsed', { default: () => true })
const coverageSummary = computed(() => {
  let under = 0
  let over = 0
  coverageReqs.value.forEach(r => {
    if (r.status === 'under') under++
    else if (r.status === 'over') over++
  })

  return { under, over }
})

// Édition inline d'un besoin (headcount) depuis la grille.
const covEdit = ref({ open: false, requirementId: null, headcount: 1, date: null, line: null })
const openCovEdit = (cell, line, date) => {
  covEdit.value = { open: true, requirementId: cell?.requirement_id ?? null, headcount: cell?.headcount ?? 1, date, line }
}
const saveCovEdit = async () => {
  try {
    if (covEdit.value.requirementId) {
      await store.updateCoverage(covEdit.value.requirementId, { headcount: Number(covEdit.value.headcount) })
    } else if (covEdit.value.line) {
      // Pas de besoin ce jour-là → en créer un pour ce jour de semaine, même catégorie/fenêtre.
      const dow = new Date(covEdit.value.date + 'T00:00:00').getDay()
      const sample = Object.values(covEdit.value.line.byDate)[0]
      await store.createCoverage({
        day_of_week: dow, headcount: Number(covEdit.value.headcount),
        coverage_category_id: covEdit.value.line.categoryId,
        start_time: sample?.start_time || undefined, end_time: sample?.end_time || undefined,
        priority: 'normal',
      })
    }
    covEdit.value.open = false
    await loadCoverage()
    toast(t('planning.coverage.updated'), 'success')
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  }
}
const replicateCovLine = async line => {
  const sample = Object.values(line.byDate).find(r => r.requirement_id)
  if (!sample) return
  try {
    const r = await store.replicateCoverage(sample.requirement_id, [1, 2, 3, 4, 5])
    toast(t('planning.coverage.replicated', { n: r.created }), 'success')
    await Promise.all([store.fetchCoverage(), loadCoverage()])
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  }
}

// ── SP1a.1 — copie de semaine, duplication, affectation rapide par modèle ──
const armedTemplateId = ref(null)
const gridFiltersVisible = computed(() => gridFiltersOpen.value || gridFilterCount.value > 0 || !!armedTemplateId.value)
const armedTemplateItems = computed(() => store.allTemplates.filter(t => t.enabled !== false).map(t => ({ title: t.name, value: t.id })))

const copyPreviousWeek = async () => {
  const prev = new Date(currentWeekStart.value)
  prev.setDate(prev.getDate() - 7)
  const fromIso = prev.toISOString().slice(0, 10)
  try {
    const r = await store.copyWeek({ fromWeekStart: fromIso, toWeekStart: weekDateIso.value })
    toast(t('planning.copyWeek.done', { created: r.created, skipped: r.skipped }), r.created ? 'success' : 'warning')
    fetchWeekData()
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  }
}

const duplicateShiftAction = async shift => {
  try {
    const res = await store.duplicateShift(shift.id, {})
    pushUndo(res, t('planning.duplicateShift.menu'))
    toast(t('planning.duplicateShift.done'), 'success')
    fetchWeekData()
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  }
}

// Clic sur cellule vide : modèle « armé » → affecte directement ; sinon → M6.C picker rapide
// (favoris / modèles pertinents / recherche / création avancée) ancré sur la cellule.
const onEmptyCell = (employeeId, date, event = null) => {
  if (armedTemplateId.value) return quickAssign(employeeId, date)

  return openQuickPick(employeeId, date, event)
}
const quickAssign = (employeeId, date) => {
  const tpl = store.allTemplates.find(t => t.id === armedTemplateId.value)
  if (!tpl) return openCreateShift(employeeId, date)

  return performWrite((ack, reason) => applyTemplateToCell(tpl, employeeId, date, ack, reason), t('planning.quickAssign.done'))
}

// Applique un modèle à une cellule (salarié+jour) → crée un Shift via le UseCase serveur (règles revalidées).
// Aucune écriture optimiste : la grille n'est rafraîchie qu'après confirmation serveur.
const applyTemplateToCell = (tpl, employeeId, date, ack = null, reason = null) =>
  store.createShift({
    employee_id: employeeId, date,
    start_at: `${date} ${tpl.start_time}`, end_at: `${date} ${tpl.end_time}`,
    timezone: 'Europe/Paris', schedule_template_id: tpl.id, work_location_id: tpl.work_location_id,
    overstaffing_ack: ack, overstaffing_reason: reason,
  })

// ── M6.C (ADR-731) — PICKER RAPIDE depuis une cellule vide : favoris → modèles pertinents → recherche
// → création avancée. Réutilise applyTemplateToCell/performWrite (règles serveur). Aucun créneau codé en dur.
const quickPickOpen = ref(false)
const quickPickTarget = ref([0, 0])
const quickPickCtx = ref(null)
const quickPickSearch = ref('')
const openQuickPick = (employeeId, date, event = null) => {
  quickPickCtx.value = { employeeId, date }
  quickPickSearch.value = ''
  quickPickTarget.value = event ? [event.clientX, event.clientY] : [window.innerWidth / 2, 200]
  if (!(store.favorites || []).length) store.fetchFavorites().catch(() => {})
  quickPickOpen.value = true
}
const quickPickFavorites = computed(() =>
  store.allTemplates.filter(t => t.enabled !== false && store.isFavorite('schedule_template', t.id)))
const quickPickModels = computed(() => {
  const q = (quickPickSearch.value || '').trim().toLowerCase()
  const favIds = new Set(quickPickFavorites.value.map(t => t.id))
  let list = store.allTemplates.filter(t => t.enabled !== false && !favIds.has(t.id))
  if (q) list = list.filter(t => (t.name || '').toLowerCase().includes(q))

  return list.slice(0, q ? 25 : 8)
})
const quickPickApply = tpl => {
  const ctx = quickPickCtx.value
  quickPickOpen.value = false
  if (ctx && tpl) performWrite((ack, reason) => applyTemplateToCell(tpl, ctx.employeeId, ctx.date, ack, reason), t('planning.quickAssign.done'))
}
const quickPickAdvanced = () => {
  const ctx = quickPickCtx.value
  quickPickOpen.value = false
  if (ctx) openCreateShift(ctx.employeeId, ctx.date)
}

// ── M6.C — « PRÉPARER MA SEMAINE » : point d'entrée UNIQUE vers les parcours de construction existants
// (copie, semaine type, répétition, modèles). N'introduit aucun moteur : oriente vers les handlers/dialogs
// déjà livrés (M3/M4/M5). Chargement à la demande des semaines types (§13).
const prepareOpen = ref(false)
const prepareLoading = ref(false)
const openPrepareWeek = async () => {
  quickPickOpen.value = false
  prepareOpen.value = true
  prepareLoading.value = true
  try { await store.fetchWeekTemplates() } catch (e) { /* non bloquant */ } finally { prepareLoading.value = false }
}
const hasWeekShifts = computed(() => Array.isArray(store.weekShifts) && store.weekShifts.length > 0)
const hasWeekTemplates = computed(() => (store.weekTemplates || []).length > 0)
// Recommandation contextuelle (proposition, pas contrainte — §4/§9) : semaine type si disponible,
// sinon reprendre la semaine précédente si la semaine courante est vide, sinon partir des modèles.
const prepareRecommended = computed(() => {
  if (hasWeekTemplates.value) return 'weektpl'
  if (!hasWeekShifts.value) return 'copyprev'

  return 'templates'
})
const prepareChoose = async key => {
  prepareOpen.value = false
  await nextTick()
  if (key === 'copyprev') return copyPreviousWeek()
  if (key === 'copyweek') return openCopyWeek()
  if (key === 'weektpl') return openWeekLibrary()
  if (key === 'templates') { activeTab.value = 'planning'; paletteOpen.value = true }
  // 'scratch' → rien : l'utilisateur construit à la main dans la grille.
}
const prepareOptions = [
  { key: 'copyprev', icon: 'tabler-copy', color: 'primary', title: 'planning.prepare.copyPrev', desc: 'planning.prepare.copyPrevDesc' },
  { key: 'copyweek', icon: 'tabler-calendar-share', color: 'info', title: 'planning.prepare.copyWeek', desc: 'planning.prepare.copyWeekDesc' },
  { key: 'weektpl', icon: 'tabler-calendar-check', color: 'success', title: 'planning.prepare.weekTpl', desc: 'planning.prepare.weekTplDesc' },
  { key: 'templates', icon: 'tabler-layout-grid-add', color: 'warning', title: 'planning.prepare.templatesStart', desc: 'planning.prepare.templatesStartDesc' },
  { key: 'scratch', icon: 'tabler-pencil', color: 'secondary', title: 'planning.prepare.scratch', desc: 'planning.prepare.scratchDesc' },
]

// ── Contrat SUREFFECTIF (Lot 4B.1, ADR-719) : 422 overstaffing → dialog → retry avec ack serveur ──
const overstaffingDialog = ref(false)
const overstaffingInfo = ref(null)         // { impacts, mode, requires_reason, signature }
const overstaffingReason = ref('')
const overstaffingBusy = ref(false)
let overstaffingRetry = null               // (ack, reason) => Promise

const isOverstaffingError = e => (e?.data?.code || e?.response?._data?.code) === 'overstaffing_requires_confirmation'
const overstaffingPayload = e => e?.data || e?.response?._data || {}

// Exécute une écriture ; si le serveur exige une confirmation de sureffactif, ouvre le dialog et
// attend la décision du responsable (puis rejoue AVEC la signature serveur). Renvoie true si succès.
const performWrite = async (writeFn, successMsg, label = null) => {
  try {
    const res = await writeFn(null, null)
    pushUndo(res, label || successMsg)
    toast(successMsg, 'success')
    await fetchWeekData()

    return true
  } catch (e) {
    if (isOverstaffingError(e)) {
      const p = overstaffingPayload(e)
      overstaffingInfo.value = p
      overstaffingReason.value = ''
      overstaffingRetry = async (ack, reason) => {
        const res = await writeFn(ack, reason)
        pushUndo(res, label || successMsg)
        toast(successMsg, 'success')
        await fetchWeekData()
      }
      overstaffingDialog.value = true

      return false
    }
    toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')

    return false
  }
}
const confirmOverstaffing = async () => {
  if (!overstaffingRetry) return
  overstaffingBusy.value = true
  try {
    await overstaffingRetry(overstaffingInfo.value.signature, overstaffingReason.value || null)
    overstaffingDialog.value = false
  } catch (e) {
    // Impact changé entre-temps (concurrence) → nouvelle signature → on ré-ouvre avec le nouvel impact.
    if (isOverstaffingError(e)) {
      overstaffingInfo.value = overstaffingPayload(e)
      toast(t('planning.overstaffing.changed'), 'warning')
    } else {
      toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')
      overstaffingDialog.value = false
    }
  } finally {
    overstaffingBusy.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// LOT 4A — DRAG & DROP RÉEL (palette + modèle→cellule + déplacement brouillon) — ADR-718
// Interactions POINTEUR (mousedown/move/up) : ghost, cible, zones autorisée/interdite, auto-scroll bords.
// Appelle les MÊMES UseCases que les formulaires (createShift / updateShift). Shift publié = non déplaçable.
// ══════════════════════════════════════════════════════════════

// ── Palette de modèles ──
const paletteOpen = useCookie('planningPaletteOpen', { default: () => false })
const paletteSearch = ref('')
const favoriteTemplates = useCookie('planningTemplateFavorites', { default: () => [] })
const isFavorite = id => (favoriteTemplates.value || []).includes(id)
const toggleFavorite = id => {
  const list = [...(favoriteTemplates.value || [])]
  const i = list.indexOf(id)
  if (i === -1) list.push(id); else list.splice(i, 1)
  favoriteTemplates.value = list
}
const templateDuration = tpl => {
  if (!tpl?.start_time || !tpl?.end_time) return ''
  const [sh, sm] = tpl.start_time.split(':').map(Number)
  const [eh, em] = tpl.end_time.split(':').map(Number)
  let mins = (eh * 60 + em) - (sh * 60 + sm)
  if (mins < 0) mins += 1440 // shift de nuit
  mins -= (tpl.break_duration_minutes || 0)

  return `${Math.floor(mins / 60)}h${mins % 60 ? String(mins % 60).padStart(2, '0') : ''}`
}
const paletteTemplates = computed(() => {
  const q = paletteSearch.value.trim().toLowerCase()
  let list = store.allTemplates.filter(tpl => tpl.enabled !== false)
  if (gridLocation.value) list = list.filter(tpl => tpl.work_location_id === gridLocation.value)
  if (q) list = list.filter(tpl => (tpl.name || '').toLowerCase().includes(q) || (tpl.activity_type || '').toLowerCase().includes(q))

  return [...list].sort((a, b) => (isFavorite(b.id) ? 1 : 0) - (isFavorite(a.id) ? 1 : 0))
})
const templateHex = tpl => tpl?.color || '#8691a8'
const locationName = id => store.allLocations.find(l => l.id === id)?.name

// ── État du drag ──
// M6.E perf — menu contextuel de shift PARTAGÉ (1 instance pour toute la grille). Ouvert au clic d'un
// activateur léger ; positionné aux coordonnées du clic. Réduit massivement le coût de rendu à fort effectif.
const shiftMenuOpen = ref(false)
const shiftMenuTarget = ref([0, 0])
const shiftMenuCtx = ref({ shift: null, row: null, dayIdx: null })
const openShiftMenu = (shift, row, dayIdx, ev) => {
  shiftMenuCtx.value = { shift, row, dayIdx }
  shiftMenuTarget.value = [ev.clientX, ev.clientY]
  shiftMenuOpen.value = true
}

const drag = ref(null)              // { kind:'template'|'shift', label, color, tpl?, shift?, row? }
const dragGhost = reactive({ x: 0, y: 0 })
const dragTarget = ref(null)        // { employeeId, date, dayIdx }
const dragValid = ref(false)
const dragReason = ref('')
const dragBusy = ref(false)
let pending = null                  // seuil de démarrage (distingue clic vs drag)

const cellIsAbsentConfirmed = (employeeId, dayIdx) => shiftHasConfirmedAbsence(employeeId, dayIdx)

const beginTemplateDrag = (tpl, e) => {
  pending = { kind: 'template', tpl, label: tpl.name, color: templateHex(tpl), x: e.clientX, y: e.clientY }
  attachDragListeners()
}
const beginShiftDrag = (shift, row, e) => {
  if (shift.status !== 'draft') return // publié = non déplaçable (immutabilité)
  pending = { kind: 'shift', shift, row, label: shiftPoste(shift), color: shiftHex(shift), x: e.clientX, y: e.clientY }
  attachDragListeners()
}
const attachDragListeners = () => {
  window.addEventListener('mousemove', onPointerMove, { passive: false })
  window.addEventListener('mouseup', onPointerUp, { passive: false })
}
const detachDragListeners = () => {
  window.removeEventListener('mousemove', onPointerMove)
  window.removeEventListener('mouseup', onPointerUp)
}

const onPointerMove = e => {
  // Démarrage réel au-delà d'un seuil (sinon on laisse le clic se produire).
  if (!drag.value) {
    if (!pending) return
    if (Math.abs(e.clientX - pending.x) < 5 && Math.abs(e.clientY - pending.y) < 5) return
    drag.value = { kind: pending.kind, label: pending.label, color: pending.color, tpl: pending.tpl, shift: pending.shift, row: pending.row }
    document.body.classList.add('plan-dragging')
  }
  e.preventDefault()
  dragGhost.x = e.clientX
  dragGhost.y = e.clientY
  autoScrollEdges(e)

  const cell = document.elementFromPoint(e.clientX, e.clientY)?.closest('[data-droppable="1"]')
  if (!cell) { dragTarget.value = null; dragValid.value = false; dragReason.value = ''; return }
  const employeeId = Number(cell.dataset.emp)
  const date = cell.dataset.date
  const dayIdx = Number(cell.dataset.dayidx)
  dragTarget.value = { employeeId, date, dayIdx }

  // Validité côté client (indicative ; le serveur reste l'autorité).
  if (drag.value.kind === 'shift') {
    const s = drag.value.shift
    const sameCell = s.employee_id === employeeId && (s.date?.split('T')[0] || s.date) === date
    if (sameCell) { dragValid.value = false; dragReason.value = t('planning.dnd.sameCell'); return }
  }
  if (cellIsAbsentConfirmed(employeeId, dayIdx)) {
    dragValid.value = false; dragReason.value = t('planning.dnd.absent'); return
  }
  dragValid.value = true; dragReason.value = ''
}

const autoScrollEdges = e => {
  const sc = document.querySelector('.planning-scroll')
  if (!sc) return
  const r = sc.getBoundingClientRect()
  const m = 48
  if (e.clientX > r.right - m) sc.scrollLeft += 18
  else if (e.clientX < r.left + m) sc.scrollLeft -= 18
  if (e.clientY > r.bottom - m) sc.scrollTop += 18
  else if (e.clientY < r.top + m) sc.scrollTop -= 18
}

const onPointerUp = async () => {
  detachDragListeners()
  const active = drag.value
  const target = dragTarget.value
  const valid = dragValid.value
  pending = null
  if (!active) return // simple clic : rien à faire (les handlers click natifs s'exécutent)

  if (!target || !valid) { clearDrag(); return }

  dragBusy.value = true
  try {
    if (active.kind === 'template') {
      await performWrite((ack, reason) => applyTemplateToCell(active.tpl, target.employeeId, target.date, ack, reason), t('planning.dnd.created'))
    } else {
      await performWrite((ack, reason) => moveShift(active.shift, target.employeeId, target.date, ack, reason), t('planning.dnd.moved'))
    }
  } finally {
    dragBusy.value = false
    clearDrag()
  }
}

const clearDrag = () => {
  drag.value = null
  dragTarget.value = null
  dragValid.value = false
  dragReason.value = ''
  document.body.classList.remove('plan-dragging')
}

// Déplace un Shift BROUILLON vers (salarié, jour) en conservant l'heure murale ; verrou optimiste.
const moveShift = (shift, employeeId, date, ack = null, reason = null) => {
  return store.updateShift(shift.id, {
    employee_id: employeeId,
    date,
    start_at: `${date} ${timeOfDay(shift.start_at)}`,
    end_at: `${date} ${timeOfDay(shift.end_at)}`,
    timezone: shift.timezone || 'Europe/Paris',
    expected_updated_at: shift.updated_at,
    overstaffing_ack: ack, overstaffing_reason: reason,
  })
}

// La cellule (emp,jour) est-elle la cible courante du drag ?
const isDragTargetCell = (employeeId, dayIdx) =>
  !!drag.value && dragTarget.value?.employeeId === employeeId && dragTarget.value?.dayIdx === dayIdx

onBeforeUnmount(() => detachDragListeners())

// ══════════════════════════════════════════════════════════════
// LOT 4B.2 — MULTI-SÉLECTION + ACTIONS GROUPÉES (application de modèle) — ADR-720
// Sélection par modificateurs (le clic simple garde le comportement existant : créer / armer).
// ══════════════════════════════════════════════════════════════
const selectedCells = ref(new Set())           // clés `${empId}:${date}`
const selectionAnchor = ref(null)              // { empId, date, rowIdx, dayIdx }
const cellKey = (empId, date) => `${empId}:${date}`
const isCellSelected = (empId, date) => selectedCells.value.has(cellKey(empId, date))
const clearSelection = () => { selectedCells.value = new Set(); selectionAnchor.value = null }

// Clic sur cellule : Ctrl/Cmd = toggle ; Shift = plage rectangulaire ; sinon comportement existant.
const onCellClick = (employeeId, date, dayIdx, rowIdx, event) => {
  if (event && (event.ctrlKey || event.metaKey)) {
    event.preventDefault()
    const k = cellKey(employeeId, date)
    const next = new Set(selectedCells.value)
    next.has(k) ? next.delete(k) : next.add(k)
    selectedCells.value = next
    selectionAnchor.value = { empId: employeeId, date, rowIdx, dayIdx }

    return
  }
  if (event && event.shiftKey && selectionAnchor.value) {
    event.preventDefault()
    selectRange(selectionAnchor.value, { rowIdx, dayIdx })

    return
  }
  // Comportement existant (création / affectation rapide) uniquement sur cellule libre sans sélection active.
  if (!selectedCells.value.size && !row_hasShiftOrAbsence(employeeId, dayIdx)) {
    return onEmptyCell(employeeId, date, event)
  }
  // Clic simple avec sélection active → démarre une nouvelle sélection d'une cellule.
  selectedCells.value = new Set([cellKey(employeeId, date)])
  selectionAnchor.value = { empId: employeeId, date, rowIdx, dayIdx }
}
const row_hasShiftOrAbsence = (employeeId, dayIdx) => {
  const r = filteredGridRows.value.find(x => x.employee_id === employeeId)

  return !!(r?.shifts[dayIdx]?.length) || absencesFor(employeeId, dayIdx).length > 0
}

// Plage rectangulaire entre deux cellules (salariés visibles × jours).
const selectRange = (a, b) => {
  const rows = filteredGridRows.value
  const r0 = Math.min(a.rowIdx, b.rowIdx)
  const r1 = Math.max(a.rowIdx, b.rowIdx)
  const d0 = Math.min(a.dayIdx, b.dayIdx)
  const d1 = Math.max(a.dayIdx, b.dayIdx)
  const next = new Set(selectedCells.value)
  for (let r = r0; r <= r1; r++) {
    const row = rows[r]
    if (!row) continue
    for (let d = d0; d <= d1; d++) {
      next.add(cellKey(row.employee_id, weekDates.value[d]))
    }
  }
  selectedCells.value = next
}

// Esc pour tout désélectionner (clavier).
const onSelectionKeydown = e => { if (e.key === 'Escape' && selectedCells.value.size) clearSelection() }
onMounted(() => window.addEventListener('keydown', onSelectionKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onSelectionKeydown))

// Shifts brouillons dans la sélection (pour « Publier la sélection »).
const selectedDraftShiftIds = computed(() => {
  const ids = []
  filteredGridRows.value.forEach((row, rowIdx) => {
    weekDates.value.forEach((date, dayIdx) => {
      if (!isCellSelected(row.employee_id, date)) return
      ;(row.shifts[dayIdx] || []).forEach(s => { if (s.status === 'draft') ids.push(s.id) })
    })
  })

  return ids
})

// ── Application groupée d'un modèle (preview + commit) ──
const bulkTemplateId = ref(null)
const bulkDialog = ref(false)
const bulkPreview = ref(null)                  // réponse serveur preview
const bulkLoading = ref(false)
const bulkReason = ref('')
const bulkEmpName = empId => {
  const e = (employeesStore.employees || []).find(x => x.id === empId)

  return e ? `${e.first_name} ${e.last_name}` : `#${empId}`
}
const selectedCellsPayload = () => [...selectedCells.value].map(k => {
  const [employee_id, date] = k.split(':')

  return { employee_id: Number(employee_id), date }
})
const bulkBlockedLabel = reason => t('planning.bulk.reasons.' + (reason || 'unknown'))

const openBulkApply = async () => {
  if (!bulkTemplateId.value || !selectedCells.value.size) return
  bulkLoading.value = true
  try {
    bulkPreview.value = await store.bulkApplyTemplatePreview({ templateId: bulkTemplateId.value, cells: selectedCellsPayload() })
    bulkReason.value = ''
    bulkDialog.value = true
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')
  } finally {
    bulkLoading.value = false
  }
}
const bulkApplicableCount = computed(() => bulkPreview.value?.applicable_count ?? 0)
const bulkNeedsReason = computed(() => bulkPreview.value?.overstaffing?.overstaffed
  && bulkPreview.value?.mode === 'warn_confirm_reason')
const confirmBulkApply = async () => {
  if (!bulkApplicableCount.value) { bulkDialog.value = false; return }
  bulkLoading.value = true
  try {
    const os = bulkPreview.value.overstaffing
    const res = await store.bulkApplyTemplate({
      templateId: bulkTemplateId.value,
      cells: selectedCellsPayload(),
      ack: os?.overstaffed ? os.signature : null,
      reason: bulkNeedsReason.value ? (bulkReason.value || null) : null,
    })
    pushUndo(res, t('planning.bulk.apply'))
    toast(t('planning.bulk.created', { n: res.created_count, blocked: res.blocked.length }), 'success')
    bulkDialog.value = false
    clearSelection()
    await fetchWeekData()
  } catch (e) {
    // Sureffactif : impact changé entre preview et commit → rafraîchir et redemander confirmation.
    if ((e?.data?.code || e?.response?._data?.code) === 'overstaffing_requires_confirmation') {
      bulkPreview.value = await store.bulkApplyTemplatePreview({ templateId: bulkTemplateId.value, cells: selectedCellsPayload() })
      toast(t('planning.overstaffing.changed'), 'warning')
    } else {
      toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')
    }
  } finally {
    bulkLoading.value = false
  }
}
const publishSelectedCells = () => {
  if (selectedDraftShiftIds.value.length) openPublish(selectedDraftShiftIds.value)
}

// ══════════════════════════════════════════════════════════════
// LOT 4B.3-A — COPIER-COLLER + COPIE DE SEMAINE — ADR-721
// Le presse-papiers ne contient que des IDENTIFIANTS source ; la copie serveur fige le snapshot + clone
// les activités (brouillons indépendants). Jamais d'écriture optimiste ; confirmation sureffactif réutilisée.
// ══════════════════════════════════════════════════════════════
const clipboard = ref(null)   // { kind:'shift'|'day', shiftIds:[], label }

const shiftsOfCell = (employeeId, dayIdx) => {
  const r = filteredGridRows.value.find(x => x.employee_id === employeeId)

  return (r?.shifts[dayIdx] || []).filter(s => s.status !== 'cancelled')
}
const copyShiftToClipboard = shift => {
  clipboard.value = { kind: 'shift', shiftIds: [shift.id], label: shiftPoste(shift) }
  toast(t('planning.copy.copied', { n: 1 }), 'info')
}
const copyDayToClipboard = (row, dayIdx) => {
  const ids = (row.shifts[dayIdx] || []).filter(s => s.status !== 'cancelled').map(s => s.id)
  if (!ids.length) return
  clipboard.value = { kind: 'day', shiftIds: ids, label: t('planning.copy.dayLabel', { n: ids.length }) }
  toast(t('planning.copy.copied', { n: ids.length }), 'info')
}
const clearClipboard = () => { clipboard.value = null }

// Collage : construit les opérations (chaque shift copié → salarié/jour cible) → preview → commit (dialog si sureffactif).
const pasteOnCell = async (employeeId, date) => {
  if (!clipboard.value) return
  const operations = clipboard.value.shiftIds.map(id => ({ source_shift_id: id, target_employee_id: employeeId, target_date: date }))
  await runCopy(operations)
}
const copyBusy = ref(false)
const runCopy = async operations => {
  copyBusy.value = true
  try {
    // Prévisualisation serveur (conflits + sureffactif cumulatif).
    const preview = await store.copyShiftsPreview(operations)
    if (preview.applicable_count === 0) {
      toast(t('planning.copy.noneApplicable'), 'warning')

      return
    }
    const os = preview.overstaffing
    const doCommit = (ack, reason) => store.copyShifts({ operations, ack, reason })
    if (os?.overstaffed) {
      // Réutilise le dialog de sureffactif : confirmation serveur avec signature.
      overstaffingInfo.value = { impacts: os.impacts, mode: preview.mode, requires_reason: preview.mode === 'warn_confirm_reason', signature: os.signature }
      overstaffingReason.value = ''
      overstaffingRetry = async (a, r) => {
        const res = await doCommit(a, r)
        pushUndo(res, t('planning.copy.copyShift'))
        toast(t('planning.copy.done', { n: res.created_count, blocked: res.blocked.length }), 'success')
        await fetchWeekData()
      }
      overstaffingDialog.value = true

      return
    }
    const res = await doCommit(null, null)
    pushUndo(res, t('planning.copy.copyShift'))
    toast(t('planning.copy.done', { n: res.created_count, blocked: res.blocked.length }), 'success')
    await fetchWeekData()
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')
  } finally {
    copyBusy.value = false
  }
}

// Raccourcis clavier Ctrl/Cmd + C / V (hors champs de saisie).
const onCopyPasteKeydown = e => {
  const tag = (e.target?.tagName || '').toLowerCase()
  if (['input', 'textarea', 'select'].includes(tag) || e.target?.isContentEditable) return
  if (!(e.ctrlKey || e.metaKey)) return
  if (e.key === 'c' && selectedCells.value.size) {
    // Copie les shifts des cellules sélectionnées.
    const ids = []
    filteredGridRows.value.forEach((row, rowIdx) => {
      weekDates.value.forEach((date, dayIdx) => {
        if (isCellSelected(row.employee_id, date)) (row.shifts[dayIdx] || []).filter(s => s.status !== 'cancelled').forEach(s => ids.push(s.id))
      })
    })
    if (ids.length) { clipboard.value = { kind: 'day', shiftIds: ids, label: t('planning.copy.dayLabel', { n: ids.length }) }; toast(t('planning.copy.copied', { n: ids.length }), 'info') }
  } else if (e.key === 'v' && clipboard.value && selectionAnchor.value) {
    e.preventDefault()
    pasteOnCell(selectionAnchor.value.empId, selectionAnchor.value.date)
  }
}
onMounted(() => window.addEventListener('keydown', onCopyPasteKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onCopyPasteKeydown))

// ── Copie de semaine (drawer dédié) ──
const copyWeekOpen = ref(false)
const copyWeekForm = ref({ fromOffset: -1, employeeIds: [], repeatWeeks: 1 })
const copyWeekPreviewData = ref(null)
const copyWeekBusy = ref(false)
const weekStartIso = offset => {
  const d = new Date(currentWeekStart.value)
  d.setDate(d.getDate() + offset * 7)

  return d.toISOString().slice(0, 10)
}
const openCopyWeek = () => {
  copyWeekForm.value = { fromOffset: -1, employeeIds: [], repeatWeeks: 1 }
  copyWeekPreviewData.value = null
  copyWeekOpen.value = true
}
const runCopyWeekPreview = async () => {
  copyWeekBusy.value = true
  try {
    copyWeekPreviewData.value = await store.copyWeekPreview({
      from_week_start: weekStartIso(copyWeekForm.value.fromOffset),
      to_week_start: weekDateIso.value,
      employee_ids: copyWeekForm.value.employeeIds.length ? copyWeekForm.value.employeeIds : undefined,
    })
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')
  } finally {
    copyWeekBusy.value = false
  }
}
const confirmCopyWeek = async () => {
  copyWeekBusy.value = true
  try {
    const os = copyWeekPreviewData.value?.overstaffing
    const base = {
      from_week_start: weekStartIso(copyWeekForm.value.fromOffset),
      to_week_start: weekDateIso.value,
      employee_ids: copyWeekForm.value.employeeIds.length ? copyWeekForm.value.employeeIds : undefined,
    }
    const res = await store.copyWeekApply({ ...base, overstaffing_ack: os?.overstaffed ? os.signature : null })
    pushUndo(res, t('planning.copy.copyWeek'))
    toast(t('planning.copy.done', { n: res.created_count, blocked: res.blocked.length }), 'success')
    copyWeekOpen.value = false
    fetchWeekData()
  } catch (e) {
    if ((e?.data?.code || e?.response?._data?.code) === 'overstaffing_requires_confirmation') {
      await runCopyWeekPreview()
      toast(t('planning.overstaffing.changed'), 'warning')
    } else {
      toast((e?.data?.message || e?.response?._data?.message) || t('common.error'), 'error')
    }
  } finally {
    copyWeekBusy.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// LOT 4B.3-B — ANNULER / RÉTABLIR (pile de SESSION ; commandes inverses validées SERVEUR) — ADR-722
// La pile UI n'est qu'un ordre ; l'état réversible fait autorité côté serveur (statut de l'opération).
// ══════════════════════════════════════════════════════════════
const undoStack = ref([])   // [{ id, label }]
const redoStack = ref([])
const undoBusy = ref(false)
const UNDO_LIMIT = 50
const canUndo = computed(() => undoStack.value.length > 0)
const canRedo = computed(() => redoStack.value.length > 0)
const lastUndoLabel = computed(() => undoStack.value.at(-1)?.label || '')

// Empile une opération réversible renvoyée par le serveur (operation_id). Une nouvelle action vide le redo.
const pushUndo = (res, label) => {
  const id = res?.operation_id
  if (!id) return
  undoStack.value.push({ id, label })
  if (undoStack.value.length > UNDO_LIMIT) undoStack.value.shift()
  redoStack.value = []
}

const runUndoRedo = async (mode, entry, ack = null, reason = null) => {
  undoBusy.value = true
  try {
    const res = mode === 'undo'
      ? await store.undoOperation(entry.id, { ack, reason })
      : await store.redoOperation(entry.id, { ack, reason })
    if (mode === 'undo') { undoStack.value.pop(); redoStack.value.push(entry) } else { redoStack.value.pop(); undoStack.value.push(entry) }
    toast(t(mode === 'undo' ? 'planning.undo.done' : 'planning.undo.redone'), 'success')
    await fetchWeekData()

    return res
  } catch (e) {
    const code = e?.data?.code || e?.response?._data?.code
    if (code === 'overstaffing_requires_confirmation') {
      const p = e?.data || e?.response?._data
      overstaffingInfo.value = p
      overstaffingReason.value = ''
      overstaffingRetry = async (a, r) => { await runUndoRedo(mode, entry, a, r) }
      overstaffingDialog.value = true
    } else if (code === 'concurrent_change') {
      // Modification concurrente d'un autre utilisateur → refus, pas d'écrasement ; on resynchronise.
      toast(t('planning.undo.concurrent'), 'error')
      if (mode === 'undo') undoStack.value.pop() // l'opération n'est plus annulable fiablement
      await fetchWeekData()
    } else {
      toast((e?.data?.message || e?.response?._data?.message) || t('planning.undo.failed'), 'error')
      if (mode === 'undo') undoStack.value.pop()
      await fetchWeekData()
    }
  } finally {
    undoBusy.value = false
  }
}
const doUndo = () => { if (canUndo.value && !undoBusy.value) runUndoRedo('undo', undoStack.value.at(-1)) }
const doRedo = () => { if (canRedo.value && !undoBusy.value) runUndoRedo('redo', redoStack.value.at(-1)) }

// Raccourcis Ctrl/Cmd+Z / Ctrl/Cmd+Shift+Z (hors champs de saisie).
const onUndoKeydown = e => {
  const tag = (e.target?.tagName || '').toLowerCase()
  if (['input', 'textarea', 'select'].includes(tag) || e.target?.isContentEditable) return
  if (!(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'z') return
  e.preventDefault()
  e.shiftKey ? doRedo() : doUndo()
}
onMounted(() => window.addEventListener('keydown', onUndoKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onUndoKeydown))
// La pile ne survit pas au changement de semaine (les opérations ciblent des shifts précis ; données déjà persistées).
watch(currentWeekStart, () => { undoStack.value = []; redoStack.value = [] })

// ── Day detail (multi-activités) — Smart Planning SP1b ───────
const activityDayOpen = ref(false)
const activityDayShift = ref(null)
const activityDayEmployee = ref('')
const openActivityDay = (shift, row) => {
  activityDayShift.value = shift
  activityDayEmployee.value = row?.employee ? `${row.employee.first_name ?? ''} ${row.employee.last_name ?? ''}`.trim() : ''
  activityDayOpen.value = true
}

// ── Coverage management drawer (besoins de personnel) ────────
const isCoverageDrawerOpen = ref(false)
const coverageFormLoading = ref(false)
const editingCoverage = ref(null)
const coverageMode = ref('recurrent') // 'recurrent' (jour de semaine) | 'ponctuel' (date)
const coverageModeItems = computed(() => [
  { title: t('planning.coverage.modeRecurrent'), value: 'recurrent' },
  { title: t('planning.coverage.modePonctuel'), value: 'ponctuel' },
])
const coverageForm = ref({ label: '', day_of_week: null, date: null, start_time: '', end_time: '', department_id: null, coverage_category_id: null, headcount: 1, priority: 'normal' })
const weekdayItems = computed(() => [
  { title: t('planning.coverage.weekdays.1'), value: 1 },
  { title: t('planning.coverage.weekdays.2'), value: 2 },
  { title: t('planning.coverage.weekdays.3'), value: 3 },
  { title: t('planning.coverage.weekdays.4'), value: 4 },
  { title: t('planning.coverage.weekdays.5'), value: 5 },
  { title: t('planning.coverage.weekdays.6'), value: 6 },
  { title: t('planning.coverage.weekdays.0'), value: 0 },
])
const priorityItems = computed(() => ['low', 'normal', 'high', 'critical'].map(p => ({ title: t(`planning.coverage.priorities.${p}`), value: p })))
const weekdayLabel = v => weekdayItems.value.find(w => w.value === v)?.title ?? '—'
const categoryName = id => store.coverageCategories.find(c => c.id === id)?.name
const coverageTitle = c => categoryName(c.coverage_category_id) || c.label || t('planning.coverage.anyPresence')
const coverageWhen = c => {
  const w = c.date
    ? new Date(c.date + 'T00:00:00').toLocaleDateString(locale.value, { weekday: 'short', day: 'numeric', month: 'short' })
    : weekdayLabel(c.day_of_week)
  const slot = c.start_time ? `${c.start_time.slice(0, 5)}–${(c.end_time || '').slice(0, 5)}` : t('planning.coverage.allDay')

  return `${w} · ${slot} · ${c.headcount}p`
}

const resetCoverageForm = () => {
  editingCoverage.value = null
  coverageMode.value = 'recurrent'
  coverageForm.value = { label: '', day_of_week: null, date: null, start_time: '', end_time: '', department_id: null, coverage_category_id: null, headcount: 1, priority: 'normal' }
}
const openCoverageManager = async () => {
  resetCoverageForm()
  isCoverageDrawerOpen.value = true
  await Promise.all([store.fetchCoverage(), store.fetchCoverageCategories()])
}

// Catalogue de catégories de couverture (Lot A).
const newCategory = ref({ name: '', code: '', color: '#4b4bd6' })
const addCategory = async () => {
  if (!newCategory.value.name || !newCategory.value.code) { toast(t('validation.required'), 'error'); return }
  try {
    await store.createCoverageCategory({ ...newCategory.value })
    toast(t('planning.coverage.categoryCreated'), 'success')
    newCategory.value = { name: '', code: '', color: '#4b4bd6' }
  } catch (e) {
    toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error')
  }
}
const removeCategory = async c => {
  try { await store.deleteCoverageCategory(c.id); toast(t('planning.coverage.categoryDeleted'), 'success') } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
}
const editCoverage = c => {
  editingCoverage.value = c
  coverageMode.value = c.date ? 'ponctuel' : 'recurrent'
  coverageForm.value = {
    label: c.label || '', day_of_week: c.day_of_week, date: c.date ? c.date.slice(0, 10) : null,
    start_time: c.start_time ? c.start_time.slice(0, 5) : '', end_time: c.end_time ? c.end_time.slice(0, 5) : '',
    department_id: c.department_id || null, coverage_category_id: c.coverage_category_id || null, headcount: c.headcount || 1, priority: c.priority || 'normal',
  }
}
const submitCoverage = async () => {
  // Validation front : récurrent → jour requis ; ponctuel → date requise.
  if (coverageMode.value === 'recurrent' && (coverageForm.value.day_of_week === null || coverageForm.value.day_of_week === undefined)) {
    toast(t('planning.coverage.needWeekday'), 'error'); return
  }
  if (coverageMode.value === 'ponctuel' && !coverageForm.value.date) {
    toast(t('planning.coverage.needDate'), 'error'); return
  }
  coverageFormLoading.value = true
  try {
    const payload = { ...coverageForm.value }
    // Exclusivité date / jour selon le mode.
    if (coverageMode.value === 'ponctuel') { payload.day_of_week = null } else { payload.date = null }
    if (!payload.start_time) delete payload.start_time
    if (!payload.end_time) delete payload.end_time
    if (editingCoverage.value) {
      await store.updateCoverage(editingCoverage.value.id, payload)
      toast(t('planning.coverage.updated'), 'success')
    } else {
      await store.createCoverage(payload)
      toast(t('planning.coverage.created'), 'success')
    }
    resetCoverageForm()
    await Promise.all([store.fetchCoverage(), loadCoverage()])
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    coverageFormLoading.value = false
  }
}
const removeCoverage = async c => {
  try {
    await store.deleteCoverage(c.id)
    toast(t('planning.coverage.deleted'), 'success')
    await loadCoverage()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  }
}

// ── Stats ───────────────────────────────────────────────────
const stats = computed(() => store.statistics || {})

// Synthèse de la semaine affichée, calculée depuis les shifts RÉELS (fiable, contrairement à l'endpoint
// statistics agrégé) : total / brouillons / publiés / heures planifiées.
const weekSummary = computed(() => {
  const list = Array.isArray(store.weekShifts) ? store.weekShifts.filter(s => s && s.status !== 'cancelled') : []
  let draft = 0
  let published = 0
  let mins = 0
  list.forEach(s => {
    if (s.status === 'draft') draft++
    else if (s.status === 'published') published++
    const d = (new Date(s.end_at) - new Date(s.start_at)) / 60000
    const brk = s.template_snapshot?.break_duration_minutes || 0
    if (d > 0) mins += Math.max(0, d - brk)
  })

  return { total: list.length, draft, published, hours: formatMinutes(mins) }
})

// ── Shift status helpers ─────────────────────────────────────
const shiftChipColor = status => {
  const colors = {
    draft: 'default',
    published: 'success',
    completed: 'info',
    cancelled: 'error',
  }

  return colors[status] || 'default'
}

const shiftChipVariant = status => {
  if (status === 'draft') return 'outlined'
  if (status === 'cancelled') return 'tonal'

  return 'flat'
}

// ── Selection for batch publish ─────────────────────────────
const selectedDraftIds = ref([])

const allDraftShiftIds = computed(() => {
  const ids = []
  gridRows.value.forEach(row => {
    Object.values(row.shifts).forEach(dayShifts => {
      dayShifts.forEach(s => {
        if (s.status === 'draft') ids.push(s.id)
      })
    })
  })

  return ids
})

const toggleSelectAll = () => {
  if (selectedDraftIds.value.length === allDraftShiftIds.value.length) {
    selectedDraftIds.value = []
  } else {
    selectedDraftIds.value = [...allDraftShiftIds.value]
  }
}

const toggleShiftSelection = id => {
  const idx = selectedDraftIds.value.indexOf(id)
  if (idx === -1) {
    selectedDraftIds.value.push(id)
  } else {
    selectedDraftIds.value.splice(idx, 1)
  }
}

// ── Publication avec aperçu + confirmation (§3) ──────────────
const publishDialog = ref(false)
const publishTargetIds = ref([])
const publishLoading = ref(false)
const publishPreview = computed(() => {
  const ids = new Set(publishTargetIds.value)
  const emp = new Set()
  gridRows.value.forEach(row => {
    Object.values(row.shifts).forEach(list => list.forEach(s => { if (ids.has(s.id)) emp.add(row.employee_id) }))
  })

  return { shifts: publishTargetIds.value.length, employees: emp.size }
})
const openPublish = ids => {
  publishTargetIds.value = [...new Set(ids)].filter(Boolean)
  if (!publishTargetIds.value.length) { toast(t('planning.publishNoDraft'), 'warning'); return }
  publishDialog.value = true
}
const confirmPublish = async () => {
  publishLoading.value = true
  try {
    await store.publishShifts(publishTargetIds.value)
    toast(t('planning.published'), 'success')
    selectedDraftIds.value = []
    publishDialog.value = false
    fetchWeekData()
  } catch (error) {
    // Publication atomique : un conflit annule tout → message serveur explicite.
    toast((error.data?.message || error.response?._data?.message) || t('planning.publishConflict'), 'error')
  } finally {
    publishLoading.value = false
  }
}
const publishSelected = () => openPublish(selectedDraftIds.value)
const publishWeek = () => openPublish(allDraftShiftIds.value)

// ── Shift create/edit dialog ────────────────────────────────
const isShiftDrawerOpen = ref(false)
const editingShift = ref(null)
const shiftFormLoading = ref(false)
const shiftFormData = ref({
  employee_id: null,
  date: '',
  start_at: '',
  end_at: '',
  timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
  schedule_template_id: null,
  work_location_id: null,
  notes: '',
})

const isShiftEditMode = computed(() => !!editingShift.value)

const resetShiftForm = () => {
  editingShift.value = null
  shiftFormData.value = {
    employee_id: null,
    date: '',
    start_at: '',
    end_at: '',
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    schedule_template_id: null,
    work_location_id: null,
    notes: '',
  }
}

// ADR-779 (UX4) — création préremplie : collaborateur, date et plage horaire connus d'avance
// (sélection dans le calendrier jour, cellule de la grille, jour mobile). Rien n'est enregistré
// sans « Créer » : les contrôles serveur (conflits, absences, règles légales) s'appliquent à la soumission.
const openCreateShift = (employeeId = null, date = null, startTime = null, endTime = null) => {
  resetShiftForm()
  if (employeeId) shiftFormData.value.employee_id = employeeId
  if (date) shiftFormData.value.date = date
  if (startTime) shiftFormData.value.start_at = startTime
  if (endTime) shiftFormData.value.end_at = endTime
  // Un seul lieu actif : il est appliqué d'office (modifiable).
  if (store.allLocations.length === 1) shiftFormData.value.work_location_id = store.allLocations[0].id
  shiftMoreOpen.value = false
  isShiftDrawerOpen.value = true
}
const shiftMoreOpen = ref(false)
// Durée lisible du créneau (nuit comprise : fin ≤ début ⇒ lendemain). Affichage seulement.
const shiftDurationLabel = computed(() => {
  const toMin = v => { const m = /^(\d{2}):(\d{2})/.exec(v || ''); return m ? (+m[1]) * 60 + (+m[2]) : null }
  const a = toMin(shiftFormData.value.start_at)
  const b = toMin(shiftFormData.value.end_at)
  if (a === null || b === null) return ''
  const d = b > a ? b - a : b + 1440 - a

  return t('timeSpace.duration', { h: Math.floor(d / 60), m: String(d % 60).padStart(2, '0') }) + (b <= a ? ` · ${t('timeSpace.overnight')}` : '')
})
// ADR-779 (UX4) — « Modifier » depuis la fiche d'un créneau du calendrier jour : on relit le créneau
// exact (liste existante bornée au jour et au collaborateur) puis on ouvre le tiroir d'édition.
const editFromCalendar = async () => {
  const sel = calSelected.value
  if (!sel?.shift_id) return
  let shift = (store.weekShifts || []).find(x => x.id === sel.shift_id)
  if (!shift) {
    const day = String(sel.start || '').slice(0, 10)
    try {
      const res = await store.fetchShifts({ employeeId: sel.employee_id, from: day, to: day, perPage: 50 })
      shift = (res?.data ?? []).find(x => x.id === sel.shift_id)
    } catch { shift = null }
  }
  if (!shift) { toast(t('common.error'), 'error'); return }
  calDetailOpen.value = false
  openEditShift(shift)
}
// Calendrier jour : une plage sélectionnée ouvre la création préremplie (date + heures).
const onCalendarRange = ({ date, start, end }) => { if (canEditShifts.value) openCreateShift(null, date, start, end) }
// Dupliquer depuis l'édition : même collaborateur, mêmes heures, lieu et modèle ; le lendemain par défaut.
const duplicateFromEdit = () => {
  const src = { ...shiftFormData.value }
  const d = src.date ? new Date(`${src.date}T00:00:00`) : null
  if (d) d.setDate(d.getDate() + 1)
  const next = d ? `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` : ''
  editingShift.value = null
  shiftFormData.value = { ...src, date: next }
}

// ANO-009: the time inputs are type="time" and need "HH:MM", but the backend stores
// start_at/end_at as full datetimes. Extract the time part for display, and (on submit)
// recombine with the picked date into a full datetime the backend's `date` rule accepts.
const toTimeInput = v => {
  if (!v) return ''
  const m = String(v).match(/[T\s](\d{2}:\d{2})/)
  if (m) return m[1]

  return /^\d{2}:\d{2}/.test(v) ? v.slice(0, 5) : ''
}

const combineDateTime = (date, time) => {
  if (!date || !time) return time || null
  if (/^\d{4}-\d{2}-\d{2}[T ]/.test(time)) return time // already a full datetime

  return `${date}T${time}:00`
}

const openEditShift = shift => {
  editingShift.value = shift
  shiftFormData.value = {
    employee_id: shift.employee_id,
    date: shift.date?.split('T')[0] || shift.date || '',
    start_at: toTimeInput(shift.start_at),
    end_at: toTimeInput(shift.end_at),
    timezone: shift.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone,
    schedule_template_id: shift.schedule_template_id || null,
    work_location_id: shift.work_location_id || null,
    notes: shift.notes || '',
  }
  isShiftDrawerOpen.value = true
}

// Auto-fill times when a template is selected
watch(() => shiftFormData.value.schedule_template_id, templateId => {
  if (!templateId) return
  const tpl = store.allTemplates.find(t => t.id === templateId)
  if (tpl) {
    shiftFormData.value.start_at = tpl.start_time || ''
    shiftFormData.value.end_at = tpl.end_time || ''
    if (tpl.work_location_id) {
      shiftFormData.value.work_location_id = tpl.work_location_id
    }
  }
})

const submitShift = async () => {
  shiftFormLoading.value = true
  try {
    const payload = {
      employee_id: shiftFormData.value.employee_id,
      date: shiftFormData.value.date,
      start_at: combineDateTime(shiftFormData.value.date, shiftFormData.value.start_at),
      end_at: combineDateTime(shiftFormData.value.date, shiftFormData.value.end_at),
      timezone: shiftFormData.value.timezone,
      schedule_template_id: shiftFormData.value.schedule_template_id || null,
      work_location_id: shiftFormData.value.work_location_id || null,
      notes: shiftFormData.value.notes || null,
    }

    const editing = isShiftEditMode.value
    const shiftId = editingShift.value?.id
    const successMsg = t(editing ? 'planning.shiftUpdated' : 'planning.shiftCreated')
    // ADR-831 — the shift drawer follows the SAME over-staffing confirmation as the grid writes (Lot 4B1) : the
    // server refuses (422, nothing written) and returns a signature ; the manager confirms in the existing dialog
    // and the write is replayed WITH that signature. Before, the drawer only showed the refusal as an error toast.
    const write = (ack = null, reason = null) => {
      const body = ack ? { ...payload, overstaffing_ack: ack, overstaffing_reason: reason } : payload

      return editing ? store.updateShift(shiftId, body) : store.createShift(body)
    }
    const done = async () => {
      toast(successMsg, 'success')
      isShiftDrawerOpen.value = false
      resetShiftForm()
      fetchWeekData()
      calRef.value?.refetch?.() // ADR-779 : la vue Jour montre aussitôt le créneau créé/modifié
    }

    try {
      await write()
    } catch (e) {
      if (!isOverstaffingError(e)) throw e
      overstaffingInfo.value = overstaffingPayload(e)
      overstaffingReason.value = ''
      overstaffingRetry = async (ack, reason) => {
        await write(ack, reason)
        await done()
      }
      overstaffingDialog.value = true

      return
    }
    await done()
  } catch (error) {
    toast(shiftErrorMessage(error.data?.message || error.response?._data?.message), 'error')
  } finally {
    shiftFormLoading.value = false
  }
}

// ADR-812 (ADR-811 D3) : refus métier connus du serveur → message traduit et action à mener.
const SHIFT_ERRORS = {
  'Employee must have an active contract.': 'planning.errorNoActiveContract',
  'Employee must be active to be assigned a shift.': 'planning.errorEmployeeInactive',
}
const shiftErrorMessage = message => (SHIFT_ERRORS[message] ? t(SHIFT_ERRORS[message]) : (message || t('common.error')))

// ── Shift delete ────────────────────────────────────────────
const deleteShiftDialog = ref(false)
const deleteShiftTarget = ref(null)

const openDeleteShift = shift => {
  deleteShiftTarget.value = shift
  deleteShiftDialog.value = true
}

const confirmDeleteShift = async () => {
  try {
    await store.deleteShift(deleteShiftTarget.value.id)
    toast(t('planning.shiftDeleted'), 'success')
    deleteShiftDialog.value = false
    deleteShiftTarget.value = null
    fetchWeekData()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
    deleteShiftDialog.value = false
  }
}

// ── Cancel shift ────────────────────────────────────────────
const cancelShiftDialog = ref(false)
const cancelShiftTarget = ref(null)
const cancelReason = ref('')

const openCancelShift = shift => {
  cancelShiftTarget.value = shift
  cancelReason.value = ''
  cancelShiftDialog.value = true
}

const confirmCancelShift = async () => {
  try {
    await store.cancelShift(cancelShiftTarget.value.id, cancelReason.value || null)
    toast(t('planning.shiftCancelled'), 'success')
    cancelShiftDialog.value = false
    cancelShiftTarget.value = null
    cancelReason.value = ''
    fetchWeekData()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
    cancelShiftDialog.value = false
  }
}

// ── Bulk create drawer ──────────────────────────────────────
const isBulkDrawerOpen = ref(false)
const bulkFormLoading = ref(false)
const bulkFormData = ref({
  schedule_template_id: null,
  employee_ids: [],
  date_from: '',
  date_to: '',
  work_location_id: null,
})

const resetBulkForm = () => {
  bulkFormData.value = {
    schedule_template_id: null,
    employee_ids: [],
    date_from: '',
    date_to: '',
    work_location_id: null,
  }
}

const submitBulk = async () => {
  bulkFormLoading.value = true
  try {
    await store.bulkCreateShifts({
      schedule_template_id: bulkFormData.value.schedule_template_id,
      employee_ids: bulkFormData.value.employee_ids,
      date_from: bulkFormData.value.date_from,
      date_to: bulkFormData.value.date_to,
      work_location_id: bulkFormData.value.work_location_id || null,
    })
    toast(t('planning.bulkCreated'), 'success')
    isBulkDrawerOpen.value = false
    resetBulkForm()
    fetchWeekData()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    bulkFormLoading.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// TAB 2 — MODELES (Schedule Templates)
// ══════════════════════════════════════════════════════════════
const templatesLoading = ref(false)

const templateHeaders = computed(() => [
  { title: t('planning.templates.columns.name'), key: 'name', sortable: false },
  { title: t('planning.templates.columns.hours'), key: 'hours', sortable: false, width: 140 },
  { title: t('planning.templates.columns.break'), key: 'break_duration_minutes', sortable: false, width: 100 },
  { title: t('planning.templates.columns.location'), key: 'location', sortable: false, width: 160 },
  { title: t('planning.templates.columns.color'), key: 'color', sortable: false, width: 100 },
  { title: t('planning.templates.columns.active'), key: 'is_active', sortable: false, width: 100 },
  { title: '', key: 'actions', sortable: false, width: 100 },
])

const fetchAllTemplates = async () => {
  templatesLoading.value = true
  try {
    await store.fetchTemplates({ all: true, force: true })
    store.fetchFavorites().catch(() => {}) // M5 — favoris personnels (non bloquant)
  } finally {
    templatesLoading.value = false
  }
}

// ── Template drawer ─────────────────────────────────────────
const isTemplateDrawerOpen = ref(false)
const editingTemplate = ref(null)
const templateFormLoading = ref(false)
const templateFormData = ref({
  name: '',
  code: '',
  activity_type: '',
  coverage_category_id: null,
  start_time: '',
  end_time: '',
  break_duration_minutes: 0,
  color: '#1976D2',
  icon: '',
  work_location_id: null,
  department_id: null,
})

// M1.b (ADR-724) — composition éditée en HH:MM côté UI, convertie en offsets relatifs (contrat
// composition.schema_version=1) à la soumission. Zone avancée : facultative, repliée par défaut.
const showComposition = ref(false)
const compositionActivities = ref([]) // { label, activity_type, start, end } en HH:MM
const compositionBreaks = ref([])     // { start, end } en HH:MM

const _hhmm = v => (v || '').slice(0, 5)
const _toMin = v => { const [h, m] = _hhmm(v).split(':').map(Number); return (h || 0) * 60 + (m || 0) }
const _fromMin = min => { const m = ((min % 1440) + 1440) % 1440; return String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0') }
const _offset = (base, t0) => (((_toMin(t0) - base) % 1440) + 1440) % 1440
const _dur = (a, b) => { let d = _toMin(b) - _toMin(a); if (d <= 0) d += 1440; return d }

const shiftDurationMin = computed(() => {
  const s = _toMin(templateFormData.value.start_time), e = _toMin(templateFormData.value.end_time)
  let d = e - s; if (d <= 0) d += 1440
  return d
})
const compositionActivitiesSorted = computed(() => {
  const s0 = _toMin(templateFormData.value.start_time)
  return [...compositionActivities.value].filter(a => a.start && a.end)
    .sort((x, y) => _offset(s0, x.start) - _offset(s0, y.start))
})
const compositionWorkedMin = computed(() => {
  const brk = compositionBreaks.value.filter(b => b.start && b.end).reduce((s, b) => s + _dur(b.start, b.end), 0)
  const fallback = Number(templateFormData.value.break_duration_minutes) || 0
  return Math.max(0, shiftDurationMin.value - (brk || fallback))
})
// Incohérences immédiates (retour UX) — l'autorité reste la validation serveur M1.
const compositionIssues = computed(() => {
  const issues = []; const dur = shiftDurationMin.value; const s0 = _toMin(templateFormData.value.start_time)
  const rng = (st, en) => { const o = _offset(s0, st); return [o, o + _dur(st, en)] }
  const acts = compositionActivities.value.filter(a => a.start && a.end).map(a => ({ ...a, r: rng(a.start, a.end) }))
  const brks = compositionBreaks.value.filter(b => b.start && b.end).map(b => ({ ...b, r: rng(b.start, b.end) }))
  const ov = (x, y) => x.r[0] < y.r[1] && y.r[0] < x.r[1]
  for (const a of acts) {
    if (_toMin(a.end) === _toMin(a.start)) issues.push(t('planning.templates.composition.issueZero', { label: a.label || '—' }))
    if (a.r[1] > dur) issues.push(t('planning.templates.composition.issueBounds', { label: a.label || '—' }))
  }
  for (const b of brks) if (b.r[1] > dur) issues.push(t('planning.templates.composition.issueBreakBounds'))
  for (let i = 0; i < acts.length; i++) for (let j = i + 1; j < acts.length; j++) if (ov(acts[i], acts[j])) issues.push(t('planning.templates.composition.issueOverlap'))
  for (const a of acts) for (const b of brks) if (ov(a, b)) issues.push(t('planning.templates.composition.issueBreakOverlap', { label: a.label || '—' }))
  return [...new Set(issues)]
})
const addCompositionActivity = () => compositionActivities.value.push({ label: '', activity_type: '', coverage_category_id: null, preset_id: null, color: null, start: _hhmm(templateFormData.value.start_time), end: '' })
const removeCompositionActivity = i => compositionActivities.value.splice(i, 1)
const addCompositionBreak = () => compositionBreaks.value.push({ start: '', end: '' })
const removeCompositionBreak = i => compositionBreaks.value.splice(i, 1)
const buildComposition = () => {
  const acts = compositionActivities.value.filter(a => a.start && a.end)
  const brks = compositionBreaks.value.filter(b => b.start && b.end)
  if (!acts.length && !brks.length) return null
  const s0 = _toMin(templateFormData.value.start_time)
  return {
    schema_version: 1,
    activities: acts.map(a => ({ preset_id: a.preset_id ?? null, label: a.label || null, activity_type: a.activity_type || null, coverage_category_id: a.coverage_category_id ?? null, offset_minutes: _offset(s0, a.start), duration_minutes: _dur(a.start, a.end) })),
    breaks: brks.map(b => ({ offset_minutes: _offset(s0, b.start), duration_minutes: _dur(b.start, b.end) })),
  }
}
const loadComposition = tpl => {
  compositionActivities.value = []
  compositionBreaks.value = []
  showComposition.value = false
  const comp = tpl?.metadata?.composition
  if (!comp) return
  const s0 = _toMin(tpl.start_time)
  compositionActivities.value = (comp.activities || []).map(a => ({
    label: a.label || '', activity_type: a.activity_type || '',
    coverage_category_id: a.coverage_category_id ?? null, preset_id: a.preset_id ?? null, color: null,
    start: _fromMin(s0 + (a.offset_minutes || 0)), end: _fromMin(s0 + (a.offset_minutes || 0) + (a.duration_minutes || 0)),
  }))
  compositionBreaks.value = (comp.breaks || []).map(b => ({
    start: _fromMin(s0 + (b.offset_minutes || 0)), end: _fromMin(s0 + (b.offset_minutes || 0) + (b.duration_minutes || 0)),
  }))
  if (compositionActivities.value.length || compositionBreaks.value.length) showComposition.value = true
}

// ── M2 (ADR-725) — Catalogue de tâches types (ActivityPreset) ──
const emptyPreset = () => ({ id: null, name: '', activity_type: '', default_duration_minutes: null, coverage_category_id: null, color: '#4b4bd6', enabled: true })
const presetLibraryOpen = ref(false)
const presetForm = ref(emptyPreset())
const presetFormLoading = ref(false)
const openPresetLibrary = async () => { presetForm.value = emptyPreset(); presetLibraryOpen.value = true; await store.fetchActivityPresets() }
const editPreset = p => { presetForm.value = { id: p.id, name: p.name || '', activity_type: p.activity_type || '', default_duration_minutes: p.default_duration_minutes ?? null, coverage_category_id: p.coverage_category_id ?? null, color: p.color || '#4b4bd6', enabled: p.enabled !== false } }
const savePreset = async () => {
  if (!presetForm.value.name) { toast(t('validation.required'), 'error'); return }
  presetFormLoading.value = true
  try {
    const body = {
      name: presetForm.value.name,
      activity_type: presetForm.value.activity_type || null,
      default_duration_minutes: presetForm.value.default_duration_minutes || null,
      coverage_category_id: presetForm.value.coverage_category_id || null,
      color: presetForm.value.color || null,
      enabled: presetForm.value.enabled,
    }
    if (presetForm.value.id) { await store.updateActivityPreset(presetForm.value.id, body); toast(t('planning.presets.updated'), 'success') }
    else { await store.createActivityPreset(body); toast(t('planning.presets.created'), 'success') }
    presetForm.value = emptyPreset()
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { presetFormLoading.value = false }
}
const togglePreset = async p => { try { await store.updateActivityPreset(p.id, { enabled: !p.enabled }) } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } }
const removePreset = async p => { try { await store.deleteActivityPreset(p.id); toast(t('planning.presets.deleted'), 'success') } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } }

// Sélecteur « Utiliser une tâche type » (chargement à la demande — perf).
const presetPickerOpen = ref(false)
const presetSearch = ref('')
const openPresetPicker = async () => { presetSearch.value = ''; presetPickerOpen.value = true; await store.fetchActivityPresets() }
const filteredPresets = computed(() => {
  const q = presetSearch.value.toLowerCase()
  return store.activityPresets.filter(p => p.enabled !== false && (!q || (p.name || '').toLowerCase().includes(q) || (p.activity_type || '').toLowerCase().includes(q)))
})
const insertPreset = p => {
  const s0 = _toMin(templateFormData.value.start_time)
  const end = p.default_duration_minutes ? _fromMin(s0 + Number(p.default_duration_minutes)) : ''
  // COPIE PAR VALEUR des propriétés métier + provenance (preset_id). L'occurrence reste éditable.
  compositionActivities.value.push({
    label: p.name || '', activity_type: p.activity_type || '', coverage_category_id: p.coverage_category_id ?? null,
    preset_id: p.id, color: p.color || null, start: _hhmm(templateFormData.value.start_time), end,
  })
  presetPickerOpen.value = false
  showComposition.value = true
}

// ── M3 (ADR-726) — Semaines types ──
const WEEKDAY_NAMES = computed(() => [0, 1, 2, 3, 4, 5, 6].map(dow => new Date(2023, 0, 1 + dow).toLocaleDateString(locale.value, { weekday: 'short' })))
const weekDayLabel = i => WEEKDAY_NAMES.value[((effectiveFirstDay.value + i) % 7 + 7) % 7]
const weekDayItems = computed(() => [0, 1, 2, 3, 4, 5, 6].map(i => ({ title: weekDayLabel(i), value: i })))
const weekStrategyItems = computed(() => [
  { title: t('planning.week.stratNominative'), value: 'nominative' },
  { title: t('planning.week.stratNeeds'), value: 'needs' },
  { title: t('planning.week.stratMixed'), value: 'mixed' },
])
const weekKindItems = computed(() => [
  { title: t('planning.week.kindNominative'), value: 'nominative' },
  { title: t('planning.week.kindNeeds'), value: 'needs' },
])

const emptyWeek = () => ({ id: null, name: '', description: '', strategy: 'nominative', scope: 'company', lines: [] })
const weekLibraryOpen = ref(false)
const weekEditorOpen = ref(false)
const weekForm = ref(emptyWeek())
const weekFormLoading = ref(false)
const weekCaptureName = ref('')

const openWeekLibrary = async () => {
  weekLibraryOpen.value = true
  await Promise.all([store.fetchWeekTemplates(), store.fetchTemplates({ all: true }), employeesStore.fetchEmployees?.({ perPage: 200, status: 'active' })])
}
const newWeek = () => { weekForm.value = emptyWeek(); weekEditorOpen.value = true }
const editWeek = w => {
  weekForm.value = {
    id: w.id, name: w.name || '', description: w.description || '', strategy: w.strategy || 'nominative', scope: w.scope || 'company',
    lines: (w.lines || []).map(l => ({ day_index: l.day_index, schedule_template_id: l.schedule_template_id, kind: l.kind, employee_id: l.employee_id, headcount: l.headcount || 1 })),
  }
  weekEditorOpen.value = true
}
const addWeekLine = (day = 0) => weekForm.value.lines.push({
  day_index: day, schedule_template_id: store.allTemplates[0]?.id ?? null,
  kind: weekForm.value.strategy === 'needs' ? 'needs' : 'nominative', employee_id: null, headcount: 1,
})
const removeWeekLine = idx => weekForm.value.lines.splice(idx, 1)
const duplicateWeekLine = idx => weekForm.value.lines.splice(idx + 1, 0, { ...weekForm.value.lines[idx] })
const weekLinesByDay = computed(() => [0, 1, 2, 3, 4, 5, 6].map(d => ({
  day: d, lines: weekForm.value.lines.map((l, idx) => ({ ...l, idx })).filter(l => l.day_index === d),
})))
const saveWeek = async () => {
  if (!weekForm.value.name) { toast(t('validation.required'), 'error'); return }
  if (!weekForm.value.lines.length) { toast(t('planning.week.needLines'), 'error'); return }
  weekFormLoading.value = true
  try {
    const payload = {
      name: weekForm.value.name, description: weekForm.value.description || null, strategy: weekForm.value.strategy, scope: weekForm.value.scope,
      lines: weekForm.value.lines.map(l => ({
        day_index: l.day_index, schedule_template_id: l.schedule_template_id, kind: l.kind,
        employee_id: l.kind === 'nominative' ? l.employee_id : null, headcount: l.kind === 'needs' ? (l.headcount || 1) : null,
      })),
    }
    if (weekForm.value.id) { await store.updateWeekTemplate(weekForm.value.id, payload); toast(t('planning.week.updated'), 'success') }
    else { await store.createWeekTemplate(payload); toast(t('planning.week.created'), 'success') }
    weekEditorOpen.value = false
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { weekFormLoading.value = false }
}
const removeWeek = async w => { try { await store.deleteWeekTemplate(w.id); toast(t('planning.week.deleted'), 'success') } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } }
const captureWeek = async () => {
  if (!weekCaptureName.value) { toast(t('validation.required'), 'error'); return }
  try { await store.captureWeek({ name: weekCaptureName.value, target_date: weekDateIso.value }); toast(t('planning.week.captured'), 'success'); weekCaptureName.value = '' } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
}

// Application
const weekApplyOpen = ref(false)
const weekApplyTarget = ref(null)
const applyTargetDate = ref('')
const applyPreview = ref(null)
const applyAssignments = ref({})
const applyResult = ref(null)
const applyLoading = ref(false)
const openWeekApply = async w => {
  weekApplyTarget.value = w; applyTargetDate.value = weekDateIso.value; applyPreview.value = null; applyAssignments.value = {}; applyResult.value = null
  repeatMode.value = false; repeatPreviewData.value = null; repeatResult.value = null; repeatAssignMap.value = {}; repeatHorizon.value = '4'
  weekApplyOpen.value = true
  await Promise.all([store.fetchTemplates({ all: true }), employeesStore.fetchEmployees?.({ perPage: 200, status: 'active' })])
}
const runWeekPreview = async () => {
  if (!applyTargetDate.value) return
  applyLoading.value = true
  try { applyPreview.value = await store.previewWeekTemplate(weekApplyTarget.value.id, applyTargetDate.value); applyAssignments.value = {}; applyResult.value = null }
  catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { applyLoading.value = false }
}
const runWeekApply = async () => {
  applyLoading.value = true
  try {
    const assignments = []
    Object.entries(applyAssignments.value).forEach(([lineId, emps]) => { (emps || []).filter(Boolean).forEach(eid => assignments.push({ line_id: Number(lineId), employee_id: eid })) })
    applyResult.value = await store.applyWeekTemplate(weekApplyTarget.value.id, { target_date: applyTargetDate.value, assignments })
    toast(t('planning.week.applied', { n: applyResult.value.created_count }), 'success')
    await fetchWeekData()
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { applyLoading.value = false }
}
const weekStatusColor = s => ({ applicable: 'success', blocked: 'error', to_confirm: 'warning', unfilled: 'warning' }[s] || 'default')

// M4 (ADR-727) — Répétition multi-semaines
const repeatMode = ref(false)
const repeatHorizon = ref('4')
const repeatPreviewData = ref(null)
const repeatResult = ref(null)
const repeatAssignMap = ref({}) // `${weekIndex}:${lineId}` -> [employee_id]
const horizonItems = computed(() => [
  { title: '1 ' + t('planning.week.weeksN'), value: '1' },
  { title: '2 ' + t('planning.week.weeksN'), value: '2' },
  { title: '4 ' + t('planning.week.weeksN'), value: '4' },
  { title: '8 ' + t('planning.week.weeksN'), value: '8' },
  { title: t('planning.week.eom'), value: 'eom' },
])
const repeatAssignments = () => {
  const out = []
  Object.entries(repeatAssignMap.value).forEach(([k, emps]) => {
    const [wi, lid] = k.split(':')
    ;(emps || []).filter(Boolean).forEach(eid => out.push({ week_index: Number(wi), line_id: Number(lid), employee_id: eid }))
  })

  return out
}
const runRepeatPreview = async () => {
  applyLoading.value = true
  try {
    repeatPreviewData.value = await store.repeatPreviewWeekTemplate(weekApplyTarget.value.id, { first_week_date: applyTargetDate.value, horizon: repeatHorizon.value, assignments: repeatAssignments() })
    repeatResult.value = null
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { applyLoading.value = false }
}
const runRepeatApply = async () => {
  applyLoading.value = true
  try {
    repeatResult.value = await store.repeatApplyWeekTemplate(weekApplyTarget.value.id, { first_week_date: applyTargetDate.value, horizon: repeatHorizon.value, assignments: repeatAssignments() })
    toast(t('planning.week.applied', { n: repeatResult.value.created_count }), 'success')
    await fetchWeekData()
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { applyLoading.value = false }
}

// M5 (ADR-728) — Import des presets métier JobDomain
const importOpen = ref(false)
const importPreviewData = ref(null)
const importSelected = ref([])
const importResult = ref(null)
const importLoading = ref(false)
const openImport = async () => {
  importOpen.value = true; importResult.value = null; importSelected.value = []; importLoading.value = true
  try { importPreviewData.value = await store.fetchImportPreview() } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { importLoading.value = false }
}
const importItems = computed(() => {
  const p = importPreviewData.value
  if (!p || !p.has_presets) return []
  return [
    ...(p.schedule_templates || []).map(i => ({ ...i, type: 'schedule_template', group: 'planning.templates.newTemplate' })),
    ...(p.week_templates || []).map(i => ({ ...i, type: 'week_template', group: 'planning.week.title' })),
    ...(p.activity_presets || []).map(i => ({ ...i, type: 'activity_preset', group: 'planning.presets.title' })),
  ]
})
const toggleImportSel = key => { const i = importSelected.value.indexOf(key); if (i >= 0) importSelected.value.splice(i, 1); else importSelected.value.push(key) }
const runImport = async () => {
  importLoading.value = true
  try {
    const sel = importSelected.value.length ? importSelected.value : null
    importResult.value = await store.importPresets(sel)
    toast(t('planning.import.done', { n: (importResult.value.created || []).length }), 'success')
    await Promise.all([store.fetchTemplates({ all: true, force: true }), store.fetchActivityPresets(), store.fetchWeekTemplates(), store.fetchCoverageCategories()])
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') } finally { importLoading.value = false }
}

// M5 — favoris personnels
const toggleFav = async (type, id) => {
  try { await store.toggleFavorite(type, id) } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
}

const isTemplateEditMode = computed(() => !!editingTemplate.value)

const colorPresets = [
  '#1976D2', '#388E3C', '#F57C00', '#D32F2F',
  '#7B1FA2', '#0097A7', '#5D4037', '#455A64',
  '#E91E63', '#00BCD4', '#8BC34A', '#FF9800',
]

const resetTemplateForm = () => {
  editingTemplate.value = null
  templateFormData.value = {
    name: '',
    code: '',
    activity_type: '',
    coverage_category_id: null,
    start_time: '',
    end_time: '',
    break_duration_minutes: 0,
    color: '#1976D2',
    icon: '',
    work_location_id: null,
    department_id: null,
  }
  compositionActivities.value = []
  compositionBreaks.value = []
  showComposition.value = false
}

const openCreateTemplate = () => {
  resetTemplateForm()
  isTemplateDrawerOpen.value = true
}

const openEditTemplate = tpl => {
  editingTemplate.value = tpl
  templateFormData.value = {
    name: tpl.name || '',
    code: tpl.code || '',
    activity_type: tpl.activity_type || '',
    coverage_category_id: tpl.coverage_category_id || null,
    start_time: (tpl.start_time || '').slice(0, 5), // API renvoie HH:MM:SS → l'input time + la validation veulent HH:MM
    end_time: (tpl.end_time || '').slice(0, 5),
    break_duration_minutes: tpl.break_duration_minutes ?? 0,
    color: tpl.color || '#1976D2',
    icon: tpl.icon || '',
    work_location_id: tpl.work_location_id || null,
    department_id: tpl.department_id || null,
  }
  loadComposition(tpl)
  isTemplateDrawerOpen.value = true
}

const submitTemplate = async () => {
  templateFormLoading.value = true
  try {
    const payload = { ...templateFormData.value }
    // M1.b — composition (null = modèle horaire pur / efface une composition existante).
    payload.composition = buildComposition()
    if (isTemplateEditMode.value) {
      await store.updateTemplate(editingTemplate.value.id, payload)
      toast(t('planning.templates.updated'), 'success')
    } else {
      await store.createTemplate(payload)
      toast(t('planning.templates.created'), 'success')
    }
    isTemplateDrawerOpen.value = false
    resetTemplateForm()
    fetchAllTemplates()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    templateFormLoading.value = false
  }
}

// ── Delete template ─────────────────────────────────────────
const deleteTemplateDialog = ref(false)
const deleteTemplateTarget = ref(null)

const openDeleteTemplate = tpl => {
  deleteTemplateTarget.value = tpl
  deleteTemplateDialog.value = true
}

const confirmDeleteTemplate = async () => {
  try {
    await store.deleteTemplate(deleteTemplateTarget.value.id)
    toast(t('planning.templates.deleted'), 'success')
    deleteTemplateDialog.value = false
    deleteTemplateTarget.value = null
    fetchAllTemplates()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
    deleteTemplateDialog.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// TAB 3 — LIEUX (Work Locations)
// ══════════════════════════════════════════════════════════════
const locationsLoading = ref(false)

const locationHeaders = computed(() => [
  { title: t('planning.locations.columns.name'), key: 'name', sortable: false },
  { title: t('planning.locations.columns.type'), key: 'type', sortable: false, width: 140 },
  { title: t('planning.locations.columns.address'), key: 'address', sortable: false },
  { title: t('planning.locations.columns.timezone'), key: 'timezone', sortable: false, width: 160 },
  { title: t('planning.locations.columns.active'), key: 'is_active', sortable: false, width: 100 },
  { title: '', key: 'actions', sortable: false, width: 100 },
])

const locationTypeOptions = [
  { title: t('planning.locations.types.internal'), value: 'internal' },
  { title: t('planning.locations.types.client_site'), value: 'client_site' },
  { title: t('planning.locations.types.remote'), value: 'remote' },
  { title: t('planning.locations.types.mobile'), value: 'mobile' },
]

const locationTypeIcon = type => {
  const icons = {
    internal: 'tabler-building',
    client_site: 'tabler-briefcase',
    remote: 'tabler-home',
    mobile: 'tabler-car',
  }

  return icons[type] || 'tabler-map-pin'
}

const locationTypeColor = type => {
  const colors = {
    internal: 'primary',
    client_site: 'warning',
    remote: 'success',
    mobile: 'info',
  }

  return colors[type] || 'secondary'
}

const fetchAllLocations = async () => {
  locationsLoading.value = true
  try {
    await store.fetchLocations({ all: true, force: true })
  } finally {
    locationsLoading.value = false
  }
}

// ── Location drawer ─────────────────────────────────────────
const isLocationDrawerOpen = ref(false)
const editingLocation = ref(null)
const locationFormLoading = ref(false)
const locationFormData = ref({
  name: '',
  type: 'internal',
  client_name: '',
  client_reference: '',
  address: '',
  timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
})

const isLocationEditMode = computed(() => !!editingLocation.value)

const resetLocationForm = () => {
  editingLocation.value = null
  locationFormData.value = {
    name: '',
    type: 'internal',
    client_name: '',
    client_reference: '',
    address: '',
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
  }
}

const openCreateLocation = () => {
  resetLocationForm()
  isLocationDrawerOpen.value = true
}

const openEditLocation = loc => {
  editingLocation.value = loc
  locationFormData.value = {
    name: loc.name || '',
    type: loc.type || 'internal',
    client_name: loc.client_name || '',
    client_reference: loc.client_reference || '',
    address: loc.address || '',
    timezone: loc.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone,
    latitude: loc.latitude ?? null, // ADR-870 — zone control
    longitude: loc.longitude ?? null,
    geo_radius_m: loc.geo_radius_m ?? null,
  }
  siteQr.value = null
  isLocationDrawerOpen.value = true
}

// ADR-870 — printed site QR: scanning it clocks with a proof of place (no GPS). Regenerating invalidates the old poster.
const siteQr = ref(null)
const siteQrLoading = ref(false)
const generateSiteQr = async () => {
  siteQrLoading.value = true
  try { siteQr.value = await $api(`/workforce/locations/${editingLocation.value.id}/site-qr`, { method: 'POST' }) }
  catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { siteQrLoading.value = false }
}

const submitLocation = async () => {
  locationFormLoading.value = true
  try {
    const payload = { ...locationFormData.value }
    if (isLocationEditMode.value) {
      await store.updateLocation(editingLocation.value.id, payload)
      toast(t('planning.locations.updated'), 'success')
    } else {
      await store.createLocation(payload)
      toast(t('planning.locations.created'), 'success')
    }
    isLocationDrawerOpen.value = false
    resetLocationForm()
    fetchAllLocations()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  } finally {
    locationFormLoading.value = false
  }
}

// ── Delete location ─────────────────────────────────────────
const deleteLocationDialog = ref(false)
const deleteLocationTarget = ref(null)

const openDeleteLocation = loc => {
  deleteLocationTarget.value = loc
  deleteLocationDialog.value = true
}

const confirmDeleteLocation = async () => {
  try {
    await store.deleteLocation(deleteLocationTarget.value.id)
    toast(t('planning.locations.deleted'), 'success')
    deleteLocationDialog.value = false
    deleteLocationTarget.value = null
    fetchAllLocations()
  } catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
    deleteLocationDialog.value = false
  }
}

// ══════════════════════════════════════════════════════════════
// INIT
// ══════════════════════════════════════════════════════════════
onMounted(async () => {
  employeesStore.fetchDepartments() // W-G4A : options de filtre du calendrier
  await Promise.all([
    fetchWeekData(),
    store.fetchTemplates({ all: true }),
    store.fetchLocations({ all: true }),
    store.fetchCoverageCategories(),
    employeesStore.fetchEmployees({ perPage: 200, status: 'active' }),
  ])
})

// Lazy-load tab data on first visit
const templatesLoaded = ref(false)
const locationsLoaded = ref(false)

watch(activeTab, tab => {
  if (tab === 'templates' && !templatesLoaded.value) {
    templatesLoaded.value = true
    fetchAllTemplates()
  } else if (tab === 'locations' && !locationsLoaded.value) {
    locationsLoaded.value = true
    fetchAllLocations()
  }
})
</script>

<template>
  <div>
    <!-- ADR-779 (UX4) — en-tête commun de l'espace « Planning & temps » : vues + action principale. -->
    <TimeSpaceHeader
      active="planning"
      :subtitle="$t('planning.subtitle')"
      :bare="embedded"
    >
      <template #actions>
        <LiveIndicator
          :view="presenceView"
          class="me-2"
        />
        <!-- ADR-823 : la publication de la sélection vit dans le bandeau de la grille (plus de doublon ici) -->
      <!-- ADR-824 — actions de l'en-tête, identiques dans les quatre vues : créer (principal), préparer la semaine,
             puis « Plus » (création en lot, modèles). Le mobile garde son menu dédié dans l'en-tête. -->
          <template v-if="!smAndDown && activeTab !== 'templates'">
          <VBtn
            v-if="viewMode !== 'templates'"
            v-can="'workforce.planning_manage'"
            color="primary"
            prepend-icon="tabler-calendar-plus"
            data-test="shift-add"
            @click="openCreateShift()"
          >
            {{ $t('planning.newShift') }}
          </VBtn>
          <VBtn
            v-can="'workforce.planning_manage'"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-wand"
            data-test="prepare-week-open"
            @click="openPrepareWeek"
          >
            {{ $t('planning.prepare.open') }}
          </VBtn>
        </template>
        <!-- Mobile : les actions secondaires passent dans « Plus » (rien n'est retiré). -->
        <VBtn
          v-if="activeTab !== 'templates' && smAndDown && canEditShifts"
          variant="tonal"
          color="secondary"
          icon="tabler-dots"
          :aria-label="$t('timeSpace.more')"
          data-test="planning-more"
        >
          <VIcon icon="tabler-dots" />
          <VMenu
            activator="parent"
            location="bottom end"
          >
            <VList min-width="240">
              <VListItem
                prepend-icon="tabler-wand"
                data-test="prepare-week-open"
                :title="$t('planning.prepare.open')"
                @click="openPrepareWeek"
              />
              <VListItem
                prepend-icon="tabler-copy"
                :title="$t('planning.bulkCreate')"
                @click="isBulkDrawerOpen = true"
              />
              <VListItem
                prepend-icon="tabler-template"
                data-test="plan-view-templates"
                :title="$t('planning.modes.templates', 'Modèles')"
                @click="viewMode = 'templates'"
              />
            </VList>
          </VMenu>
        </VBtn>
        <VBtn
          v-if="activeTab === 'templates'"
          v-can="'workforce.planning_view'"
          variant="tonal"
          color="success"
          prepend-icon="tabler-sparkles"
          data-test="preset-import-open"
          class="me-2"
          @click="openImport"
        >
          {{ $t('planning.import.title') }}
        </VBtn>
        <VBtn
          v-if="activeTab === 'templates'"
          v-can="'workforce.planning_view'"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-calendar-repeat"
          data-test="week-library-open"
          class="me-2"
          @click="openWeekLibrary"
        >
          {{ $t('planning.week.title') }}
        </VBtn>
        <VBtn
          v-if="activeTab === 'templates'"
          v-can="'workforce.planning_view'"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-bookmarks"
          data-test="preset-library-open"
          class="me-2"
          @click="openPresetLibrary"
        >
          {{ $t('planning.presets.title') }}
        </VBtn>
        <VBtn
          v-if="activeTab === 'templates'"
          v-can="'workforce.planning_manage'"
          color="primary"
          prepend-icon="tabler-plus"
          data-test="template-new"
          @click="openCreateTemplate"
        >
          {{ $t('planning.templates.newTemplate') }}
        </VBtn>
      </template>
      <!-- ADR-862 — secondary actions folded with the export and the preferences in ONE « ⋯ » menu (desktop) -->
      <template
        v-if="!smAndDown && activeTab !== 'templates'"
        #more
      >
        <VListItem
          v-if="canEditShifts"
          prepend-icon="tabler-copy"
          :title="$t('planning.bulkCreate')"
          data-test="bulk-create-open"
          @click="isBulkDrawerOpen = true"
        />
        <VListItem
          prepend-icon="tabler-template"
          :active="viewMode === 'templates'"
          data-test="plan-view-templates"
          :title="$t('planning.modes.templates', 'Modèles')"
          @click="viewMode = 'templates'"
        />
      </template>
    </TimeSpaceHeader>

    <!-- M6.D — SOUS-NAVIGATION UNIQUE : 4 modes opérationnels partageant date + filtres + contexte.
         « Modèles » = entrée secondaire (gestion contextuelle). Pas de « Planning → Planning ». -->
    <div class="d-flex align-center flex-wrap gap-3 mb-5">
      <div class="d-inline-flex rounded-lg border pa-1 planning-view-switch" :class="{ 'w-100 justify-space-between': smAndDown }">
        <VBtn
          v-for="s in planningModes"
          :key="s.value"
          :variant="viewMode === s.value ? 'flat' : 'text'"
          :color="viewMode === s.value ? 'primary' : 'medium-emphasis'"
          size="small"
          class="text-none"
          :prepend-icon="s.icon"
          :data-test="s.testid"
          @click="viewMode = s.value"
        >
          {{ s.label }}
        </VBtn>
      </div>

      <!-- Navigateur de date PARTAGÉ (Jour/Postes/Mois) — la grille Semaine garde sa nav hebdo intégrée. -->
      <div
        v-if="viewMode !== 'week' && viewMode !== 'templates'"
        class="d-flex align-center gap-1"
        data-test="plan-shared-nav"
      >
        <VBtn icon variant="text" size="small" data-test="plan-nav-prev" :aria-label="$t('common.previous', 'Précédent')" @click="planningNav(-1)">
          <VIcon icon="tabler-chevron-left" />
        </VBtn>
        <span class="text-body-1 font-weight-medium text-capitalize" style="min-inline-size: 180px; text-align: center" data-test="plan-nav-label">
          {{ anchorLabel }}
        </span>
        <VBtn icon variant="text" size="small" data-test="plan-nav-next" :aria-label="$t('common.next', 'Suivant')" @click="planningNav(1)">
          <VIcon icon="tabler-chevron-right" />
        </VBtn>
        <VBtn variant="tonal" size="small" class="ms-1" data-test="plan-nav-today" @click="planningNav(0)">
          {{ $t('planning.today', "Aujourd'hui") }}
        </VBtn>
      </div>

      <VSpacer />

      <VBtn
        v-if="smAndDown && !canEditShifts"
        :variant="viewMode === 'templates' ? 'flat' : 'tonal'"
        :color="viewMode === 'templates' ? 'primary' : 'secondary'"
        size="small"
        class="text-none"
        prepend-icon="tabler-template"
        data-test="plan-view-templates"
        @click="viewMode = 'templates'"
      >
        {{ $t('planning.modes.templates', 'Modèles') }}
      </VBtn>
    </div>

    <VWindow v-model="activeTab">
      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: CALENDRIER (W-G4A : shifts + absences + conflits) -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="calendar">
        <VCard>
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
              <VCol cols="12" sm="6" md="4">
                <EmployeePicker
                  v-model="calEmployee"
                  :label="$t('leaves.columns.employee')"
                  clearable
                  density="compact"
                />
              </VCol>
              <VCol cols="12" sm="6" md="3">
                <AppSelect
                  v-model="calStatus"
                  :items="calStatusOptions"
                  :placeholder="$t('planning.fields.status')"
                  clearable
                  density="compact"
                />
              </VCol>
            </VRow>
            <!-- Légende -->
            <div class="d-flex gap-4 flex-wrap mt-1 text-caption align-center">
              <span class="d-flex align-center gap-1"><span class="legend-dot" style="background:#7367f0" />{{ $t('workforce.statuses.shift.published', 'Publié') }}</span>
              <span class="d-flex align-center gap-1"><span class="legend-dot" style="background:#a8aaae" />{{ $t('workforce.statuses.shift.draft', 'Brouillon') }}</span>
              <span class="d-flex align-center gap-1"><span class="legend-dot" style="background:#82868b" />🌴 {{ $t('planning.calendar.absence') }}</span>
              <span class="d-flex align-center gap-1"><span class="legend-dot" style="border:2px solid #ea5455;background:transparent" />{{ $t('planning.calendar.conflict') }}</span>
            </div>
          </VCardText>

          <VAlert
            v-if="calConflicts.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mx-4 mb-2"
          >
            {{ $t('planning.calendar.conflictsBanner', { count: calConflicts.length }) }}
          </VAlert>

          <VDivider />
          <VCardText>
            <!-- M6.D — mode Jour : timeline horaire (timeGridDay) ancrée sur la date partagée. -->
            <PlanningCalendar
              ref="calRef"
              :filters="calFilters"
              :first-day="weekStartDay"
              :editable="canEditShifts"
              view="timeGridDay"
              :anchor-date="anchorIso"
              @select="onSelectEvent"
              @range="onCalendarRange"
              @conflicts="calConflicts = $event"
              @move="onShiftMove"
            />
          </VCardText>
        </VCard>

        <!-- Détail shift / absence (lecture seule) -->
        <VDialog
          v-model="calDetailOpen"
          max-width="440"
        >
          <VCard v-if="calSelected">
            <VCardItem>
              <VCardTitle>{{ calSelected.employee_name }}</VCardTitle>
              <VCardSubtitle>
                {{ calSelected.kind === 'shift' ? $t('planning.calendar.shift') : calSelected.leave_type }}
              </VCardSubtitle>
              <template #append>
                <VChip
                  size="small"
                  variant="tonal"
                  :color="calSelected.has_conflict ? 'error' : (calSelected.is_published === false ? 'secondary' : 'primary')"
                >
                  {{ calSelected.kind === 'shift' ? $t('workforce.statuses.shift.' + calSelected.status, calSelected.status) : $t('workforce.statuses.leave.' + calSelected.status, calSelected.status) }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText>
              <template v-if="calSelected.kind === 'shift'">
                <div class="d-flex justify-space-between mb-1"><span class="text-medium-emphasis">{{ $t('planning.fields.start') }}</span><span>{{ fmtDateTime(calSelected.start) }}</span></div>
                <div class="d-flex justify-space-between mb-1"><span class="text-medium-emphasis">{{ $t('planning.fields.end') }}</span><span>{{ fmtDateTime(calSelected.end) }}</span></div>
                <div v-if="calSelected.location" class="d-flex justify-space-between mb-1"><span class="text-medium-emphasis">{{ $t('planning.fields.location') }}</span><span>{{ calSelected.location }}</span></div>
                <div class="d-flex justify-space-between"><span class="text-medium-emphasis">{{ $t('planning.calendar.plannedMinutes') }}</span><span>{{ formatMinutes(calSelected.planned_minutes) }}</span></div>
                <VAlert v-if="calSelected.has_conflict" type="error" variant="tonal" density="compact" class="mt-3">
                  {{ $t('planning.calendar.conflictDetail') }}
                </VAlert>
              </template>
              <template v-else>
                <div class="d-flex justify-space-between mb-1"><span class="text-medium-emphasis">{{ $t('leaves.calendar.period') }}</span><span>{{ fmtTime(calSelected.start) ? calSelected.start : '' }} {{ calSelected.start }} → {{ calSelected.end }}</span></div>
              </template>
            </VCardText>
            <VCardText class="d-flex justify-end gap-3 pt-0">
              <VBtn variant="outlined" color="secondary" @click="calDetailOpen = false">
                {{ $t('common.close') }}
              </VBtn>
              <VBtn
                v-if="calSelected.kind === 'shift' && calSelected.status === 'draft' && canEditShifts"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-edit"
                data-test="cal-shift-edit"
                @click="editFromCalendar"
              >
                {{ $t('common.edit') }}
              </VBtn>
              <!-- Résolution/réaffectation : brouillons uniquement (publié figé) -->
              <VBtn
                v-if="calSelected.kind === 'shift' && calSelected.status === 'draft' && canEditShifts"
                color="primary"
                prepend-icon="tabler-user-check"
                @click="openReassign"
              >
                {{ calSelected.has_conflict ? $t('planning.ops.resolve') : $t('planning.ops.reassign') }}
              </VBtn>
            </VCardText>
          </VCard>
        </VDialog>

        <!-- Réaffectation guidée (suggestions de disponibilité) -->
        <VDialog
          v-model="reassignOpen"
          max-width="520"
        >
          <VCard>
            <VCardItem>
              <VCardTitle>{{ $t('planning.ops.reassignTitle') }}</VCardTitle>
              <VCardSubtitle>{{ $t('planning.ops.reassignHint') }}</VCardSubtitle>
            </VCardItem>
            <VCardText>
              <VRadioGroup v-model="reassignTarget">
                <VList
                  density="compact"
                  max-height="300"
                >
                  <VListItem
                    v-for="c in reassignCandidates"
                    :key="c.employee_id"
                    :disabled="c.availability === 'unavailable' || c.availability === 'busy'"
                    @click="(c.availability === 'available' || c.availability === 'to_verify') && (reassignTarget = c.employee_id)"
                  >
                    <template #prepend>
                      <VRadio
                        :value="c.employee_id"
                        :disabled="c.availability === 'unavailable' || c.availability === 'busy'"
                      />
                    </template>
                    <VListItemTitle>{{ c.employee_name }}<span v-if="c.job_role" class="text-caption text-medium-emphasis"> · {{ c.job_role }}</span></VListItemTitle>
                    <template #append>
                      <VChip
                        :color="availColor(c.availability)"
                        size="x-small"
                        variant="tonal"
                      >
                        {{ $t('planning.availability.' + c.availability) }}
                      </VChip>
                    </template>
                  </VListItem>
                </VList>
              </VRadioGroup>
            </VCardText>
            <VCardText class="d-flex justify-end gap-3 pt-0">
              <VBtn variant="outlined" color="secondary" @click="reassignOpen = false">
                {{ $t('common.cancel') }}
              </VBtn>
              <VBtn
                color="primary"
                :loading="reassignLoading"
                :disabled="!reassignTarget"
                @click="confirmReassign"
              >
                {{ $t('planning.ops.confirmReassign') }}
              </VBtn>
            </VCardText>
          </VCard>
        </VDialog>

        <!-- Confirmation de déplacement (drag-and-drop) -->
        <VDialog
          v-model="moveDialog"
          max-width="420"
          persistent
        >
          <VCard v-if="pendingMove">
            <VCardItem>
              <VCardTitle>{{ $t('planning.ops.moveTitle') }}</VCardTitle>
            </VCardItem>
            <VCardText>
              <p class="mb-2">
                {{ pendingMove.shift.employee_name }}
              </p>
              <div class="d-flex justify-space-between"><span class="text-medium-emphasis">{{ $t('planning.fields.start') }}</span><span>{{ fmtDateTime(pendingMove.start) }}</span></div>
              <div class="d-flex justify-space-between"><span class="text-medium-emphasis">{{ $t('planning.fields.end') }}</span><span>{{ fmtDateTime(pendingMove.end) }}</span></div>
            </VCardText>
            <VCardText class="d-flex justify-end gap-3 pt-0">
              <VBtn variant="outlined" color="secondary" :disabled="moveLoading" @click="cancelMove">
                {{ $t('common.cancel') }}
              </VBtn>
              <VBtn color="primary" :loading="moveLoading" @click="confirmMove">
                {{ $t('planning.ops.confirmMove') }}
              </VBtn>
            </VCardText>
          </VCard>
        </VDialog>
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: PLANNING (Weekly Grid)                            -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="planning">
        <!-- §8 — VUE JOUR MOBILE (pas de grille desktop compressée) -->
        <div v-if="smAndDown">
          <VCard>
            <VCardText class="d-flex align-center justify-space-between py-3">
              <VBtn
                icon
                variant="text"
                size="small"
                :aria-label="$t('common.previous')"
                data-test="mobile-day-prev"
                @click="mobilePrevDay"
              >
                <VIcon icon="tabler-chevron-left" />
              </VBtn>
              <div class="text-center">
                <div class="text-body-1 font-weight-medium text-capitalize">
                  {{ mobileDayLabel }}
                </div>
                <div
                  v-if="hasCoverage"
                  class="text-caption"
                >
                  <span :class="coverageSummary.under ? 'text-error' : 'text-success'">
                    {{ coverageSummary.under ? $t('planning.coverage.summaryUnder', { n: coverageSummary.under }) : $t('planning.coverage.summaryOk') }}
                  </span>
                </div>
              </div>
              <VBtn
                icon
                variant="text"
                size="small"
                :aria-label="$t('common.next')"
                data-test="mobile-day-next"
                @click="mobileNextDay"
              >
                <VIcon icon="tabler-chevron-right" />
              </VBtn>
            </VCardText>
            <VDivider />
            <!-- LOT 4C.1 — barre d'actions tactile (cibles larges, pas de dépendance au survol) -->
            <VCardText class="d-flex flex-wrap gap-2 py-2">
              <VBtn
                v-can="'workforce.planning_manage'"
                color="primary"
                variant="tonal"
                size="small"
                prepend-icon="tabler-calendar-plus"
                data-test="mobile-new-shift"
                @click="mobileCreate"
              >
                {{ $t('planning.newShift') }}
              </VBtn>
              <VBtn
                v-if="clipboard"
                v-can="'workforce.planning_manage'"
                color="primary"
                variant="outlined"
                size="small"
                prepend-icon="tabler-clipboard-check"
                data-test="mobile-paste"
                @click="openMobilePaste"
              >
                {{ $t('planning.copy.clipboard', { n: clipboard.shiftIds.length }) }}
              </VBtn>
              <VSpacer />
              <VBtn
                :aria-label="$t('l7.a11y.undo')"
                v-can="'workforce.planning_manage'"
                icon
                variant="text"
                size="small"
                :disabled="!canUndo || undoBusy"
                data-test="mobile-undo"
                @click="doUndo"
              >
                <VIcon icon="tabler-arrow-back-up" />
              </VBtn>
              <VBtn
                :aria-label="$t('l7.a11y.redo')"
                v-can="'workforce.planning_manage'"
                icon
                variant="text"
                size="small"
                :disabled="!canRedo || undoBusy"
                data-test="mobile-redo"
                @click="doRedo"
              >
                <VIcon icon="tabler-arrow-forward-up" />
              </VBtn>
            </VCardText>
            <VDivider />
            <!-- Besoins non couverts du jour -->
            <!-- ADR-779 (UX4) — résumé repliable : les besoins ne masquent plus les créneaux du jour. -->
            <VCardText v-if="mobileUncovered.length" class="py-2">
              <button
                type="button"
                class="d-flex align-center gap-2 w-100 text-start text-error text-body-2"
                data-test="mobile-uncovered-toggle"
                :aria-expanded="mobileUncoveredOpen"
                @click="mobileUncoveredOpen = !mobileUncoveredOpen"
              >
                <VIcon icon="tabler-alert-triangle" size="18" />
                <span class="flex-grow-1">{{ $t('planning.mobile.uncoveredCount', { n: mobileUncovered.length }) }}</span>
                <VIcon :icon="mobileUncoveredOpen ? 'tabler-chevron-up' : 'tabler-chevron-down'" size="18" />
              </button>
              <VExpandTransition>
                <div v-if="mobileUncoveredOpen" class="mt-2">
                  <div
                    v-for="(u, i) in mobileUncovered"
                    :key="i"
                    class="d-flex align-center gap-2 py-1 text-body-2"
                  >
                    <span class="text-truncate flex-grow-1">{{ u.label }}<span v-if="u.window" class="text-medium-emphasis"> · {{ u.window }}</span></span>
                    <VChip color="error" variant="tonal" size="x-small" label>{{ u.assigned }}/{{ u.headcount }}</VChip>
                  </div>
                </div>
              </VExpandTransition>
            </VCardText>
            <VDivider v-if="mobileUncovered.length" />
            <VCardText>
              <div
                v-if="!mobileDayRows.length && !mobileDayAbsences.length"
                class="text-center text-medium-emphasis py-6"
              >
                {{ $t('planning.mobile.noShift') }}
              </div>
              <!-- Indisponibilités du jour (projection RH) -->
              <div
                v-if="mobileDayAbsences.length"
                class="mb-3 d-flex flex-wrap gap-2"
              >
                <VChip
                  v-for="abs in mobileDayAbsences"
                  :key="abs.id"
                  :color="absenceChipColor(abs)"
                  size="small"
                  label
                  :variant="isConfirmedAbsence(abs) ? 'flat' : 'tonal'"
                >
                  <VIcon icon="tabler-plane-departure" size="13" start />
                  {{ abs.employee_name }} · {{ absenceChipLabel(abs) }}
                </VChip>
              </div>
              <div
                v-for="row in mobileDayRows"
                :key="row.employee_id"
                class="mb-3"
              >
                <div class="d-flex align-center gap-2 mb-1">
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    size="28"
                  >
                    <span class="text-xs">{{ (row.employee?.first_name?.[0] || '') + (row.employee?.last_name?.[0] || '') }}</span>
                  </VAvatar>
                  <span class="font-weight-medium">{{ row.employee?.first_name }} {{ row.employee?.last_name }}</span>
                  <span class="text-caption text-medium-emphasis text-truncate">{{ row.employee?.job_role?.title || '' }}</span>
                </div>
                <div
                  v-for="shift in row.shifts"
                  :key="shift.id"
                  class="d-flex align-center gap-1 mb-1"
                >
                  <button
                    type="button"
                    class="plan-shift__body plan-shift__body--block flex-grow-1"
                    :style="{ '--sc': shiftHex(shift) }"
                    @click="openActivityDay(shift, row)"
                  >
                    <span class="plan-shift__poste">
                      {{ shiftPoste(shift) }}
                      <span
                        v-if="shiftActivityCount(shift)"
                        class="plan-shift__badge"
                      >+{{ shiftActivityCount(shift) }}</span>
                    </span>
                    <span class="plan-shift__time">{{ formatShiftRange(shift) }} · {{ shift.status === 'published' ? $t('workforce.statuses.shift.published', 'Publié') : $t('workforce.statuses.shift.draft', 'Brouillon') }}</span>
                    <span
                      v-if="locationNameById(shift.work_location_id)"
                      class="plan-shift__time text-truncate"
                    ><VIcon icon="tabler-map-pin" size="12" /> {{ locationNameById(shift.work_location_id) }}</span>
                  </button>
                  <!-- Action sheet tactile (tap) — cible ≥ 40px -->
                  <VMenu location="bottom end">
                    <template #activator="{ props: mp }">
                      <VBtn
                        :aria-label="$t('common.actions')"
                        v-bind="mp"
                        icon
                        variant="tonal"
                        size="small"
                        class="plan-mobile-actions"
                        :data-test="`mobile-shift-menu-${shift.status}`"
                      >
                        <VIcon icon="tabler-dots-vertical" size="18" />
                      </VBtn>
                    </template>
                    <VList density="comfortable" min-width="220">
                      <VListItem prepend-icon="tabler-timeline" :title="$t('planning.activities.dayDetail')" @click="openActivityDay(shift, row)" />
                      <VListItem v-if="shift.status === 'draft'" prepend-icon="tabler-edit" :title="$t('common.edit')" @click="openEditShift(shift)" />
                      <VListItem v-if="shift.status === 'draft'" prepend-icon="tabler-arrows-move" :title="$t('planning.mobile.moveTo')" data-test="mobile-move-to" @click="openMoveTo(shift)" />
                      <VListItem prepend-icon="tabler-copy" :title="$t('planning.duplicateShift.menu')" @click="duplicateShiftAction(shift)" />
                      <VListItem prepend-icon="tabler-clipboard-plus" :title="$t('planning.copy.copyShift')" @click="copyShiftToClipboard(shift)" />
                      <VListItem v-if="shift.status === 'published' && shiftHasConfirmedAbsence(row.employee_id, mobileDayIdx)" prepend-icon="tabler-user-plus" :title="$t('planning.replacement.action')" class="text-warning" @click="openReplacement(shift)" />
                      <VListItem v-if="shift.status === 'draft'" prepend-icon="tabler-send" :title="$t('planning.publish')" @click="openPublish([shift.id])" />
                      <VListItem v-if="shift.status === 'draft'" prepend-icon="tabler-trash" :title="$t('common.delete')" class="text-error" @click="openDeleteShift(shift)" />
                      <VListItem v-if="shift.status !== 'draft'" prepend-icon="tabler-lock" :title="$t('planning.dnd.publishedLocked')" disabled />
                    </VList>
                  </VMenu>
                </div>
              </div>
            </VCardText>
          </VCard>
        </div>

        <!-- Week Navigation + Grid (desktop) -->
        <VCard v-if="!smAndDown">
          <VCardText>
            <!-- ADR-823 — barre de la grille sur UNE ligne : période + synthèse, recherche, filtres, vue,
                 annuler/rétablir, puis « Plus » (libellés explicites) pour les actions secondaires. -->
            <div class="plan-toolbar d-flex align-center flex-wrap gap-2">
              <div class="d-flex align-center">
                <VBtn icon variant="text" size="small" :aria-label="$t('common.previous', 'Précédent')" @click="prevWeek">
                  <VIcon icon="tabler-chevron-left" />
                </VBtn>
                <div class="mx-1">
                  <h5 class="plan-week-label text-subtitle-1 font-weight-bold text-capitalize mb-0">
                    {{ weekLabel }}
                  </h5>
                  <div class="text-caption text-medium-emphasis d-flex flex-wrap gap-x-3" data-test="plan-week-summary">
                    <span>{{ $t('planning.summary.shifts', { n: weekSummary.total }) }}</span>
                    <span><span class="legend-dot me-1" style="background: rgb(var(--v-theme-success));" />{{ weekSummary.published }} {{ $t('planning.stats.published') }}</span>
                    <span><span class="legend-dot me-1" style="background: rgb(var(--v-theme-warning));" />{{ weekSummary.draft }} {{ $t('planning.stats.draft') }}</span>
                    <span>{{ weekSummary.hours }} {{ $t('planning.stats.hoursPlanned') }}</span>
                  </div>
                </div>
                <VBtn icon variant="text" size="small" :aria-label="$t('common.next', 'Suivant')" @click="nextWeek">
                  <VIcon icon="tabler-chevron-right" />
                </VBtn>
                <VBtn variant="tonal" size="small" class="ms-2" @click="goToToday">
                  {{ $t('planning.today') }}
                </VBtn>
              </div>

              <VSpacer />

              <!-- Vue collaborateurs / postes -->
              <div class="d-inline-flex rounded-lg border pa-1 flex-shrink-0">
                <VBtn
                  v-for="v in [{ value: 'employees', icon: 'tabler-users', label: $t('planning.views.byEmployee') }, { value: 'posts', icon: 'tabler-briefcase', label: $t('planning.views.byPost') }]"
                  :key="v.value"
                  :variant="gridView === v.value ? 'flat' : 'text'"
                  :color="gridView === v.value ? 'primary' : 'medium-emphasis'"
                  size="small"
                  class="text-none"
                  :prepend-icon="v.icon"
                  :data-test="`view-${v.value}`"
                  @click="gridView = v.value"
                >
                  {{ v.label }}
                </VBtn>
              </div>

              <VBtn
                v-can="'workforce.planning_manage'"
                icon
                variant="text"
                size="small"
                :disabled="!canUndo || undoBusy"
                :title="canUndo ? $t('planning.undo.undoLabel', { op: lastUndoLabel }) : $t('planning.undo.nothing')"
                data-test="undo-btn"
                @click="doUndo"
              >
                <VIcon icon="tabler-arrow-back-up" />
              </VBtn>
              <VBtn
                v-can="'workforce.planning_manage'"
                icon
                variant="text"
                size="small"
                :disabled="!canRedo || undoBusy"
                :title="$t('planning.undo.redoLabel')"
                data-test="redo-btn"
                @click="doRedo"
              >
                <VIcon icon="tabler-arrow-forward-up" />
              </VBtn>

              <VBtn
                icon
                variant="tonal"
                size="small"
                color="secondary"
                :aria-label="$t('timeSpace.more')"
                data-test="grid-more"
              >
                <VIcon icon="tabler-dots-vertical" />
                <VMenu activator="parent" location="bottom end">
                  <VList min-width="280" density="compact">
                    <VListSubheader>{{ $t('planning.grid.display') }}</VListSubheader>
                    <VListItem
                      prepend-icon="tabler-users-group"
                      :active="groupBy === 'team'"
                      :title="$t('planning.grid.groupTeam')"
                      data-test="group-team"
                      @click="groupBy = 'team'"
                    />
                    <VListItem
                      prepend-icon="tabler-list"
                      :active="groupBy === 'none'"
                      :title="$t('planning.grid.groupNone')"
                      data-test="group-none"
                      @click="groupBy = 'none'"
                    />
                    <VListItem
                      :prepend-icon="density === 'compact' ? 'tabler-baseline-density-medium' : 'tabler-baseline-density-small'"
                      :title="density === 'compact' ? $t('planning.grid.comfortable') : $t('planning.grid.compact')"
                      data-test="density-toggle"
                      @click="density = density === 'compact' ? 'comfortable' : 'compact'"
                    />
                    <template v-if="canEditShifts || canManageCoverage">
                      <VDivider class="my-1" />
                      <VListSubheader>{{ $t('planning.grid.actions') }}</VListSubheader>
                      <VListItem
                        v-if="canEditShifts"
                        prepend-icon="tabler-copy"
                        :title="$t('planning.copyWeek.button')"
                        data-test="copy-prev-week"
                        @click="copyPreviousWeek"
                      />
                      <VListItem
                        v-if="canEditShifts"
                        prepend-icon="tabler-calendar-share"
                        :title="$t('planning.copy.copyWeek')"
                        data-test="copy-week"
                        @click="openCopyWeek"
                      />
                      <VListItem
                        v-if="canManageCoverage"
                        prepend-icon="tabler-target-arrow"
                        :title="$t('planning.coverage.manage')"
                        data-test="coverage-manage"
                        @click="openCoverageManager"
                      />
                    </template>
                  </VList>
                </VMenu>
              </VBtn>
            </div>

            <!-- Recherche et filtres : deuxième ligne, pleine largeur -->
            <div class="d-flex flex-wrap align-center gap-2 mt-3">
                <AppTextField
                  v-model="rowSearch"
                  :placeholder="$t('planning.grid.searchEmployee')"
                  density="compact"
                  hide-details
                  prepend-inner-icon="tabler-search"
                  clearable
                  class="plan-toolbar__search"
                  data-test="grid-search"
                />

                <!-- ADR-876 : planifiés seulement (défaut) / tous -->
                <VBtnToggle
                  :model-value="onlyScheduled ? 'scheduled' : 'all'"
                  mandatory
                  density="compact"
                  variant="outlined"
                  divided
                  data-test="plan-only-scheduled"
                  @update:model-value="v => (onlyScheduled = v === 'scheduled')"
                >
                  <VBtn value="scheduled">
                    {{ $t('planning.grid.scheduledOnly') }}
                  </VBtn>
                  <VBtn value="all">
                    {{ $t('planning.grid.everyone') }}
                  </VBtn>
                </VBtnToggle>
                <VBtn
                  v-if="hiddenUnscheduled"
                  variant="text"
                  size="small"
                  data-test="plan-show-unscheduled"
                  @click="onlyScheduled = false"
                >
                  {{ $t('planning.grid.showUnscheduled', { n: hiddenUnscheduled }) }}
                </VBtn>
<VBtn
                  variant="tonal"
                  :color="gridFilterCount ? 'primary' : 'secondary'"
                  prepend-icon="tabler-filter"
                  data-test="plan-filters-toggle"
                  :aria-expanded="gridFiltersVisible"
                  @click="gridFiltersOpen = !gridFiltersVisible"
                >
                  {{ $t('timeSpace.filters') }}
                  <VChip
                    v-if="gridFilterCount"
                    size="x-small"
                    color="primary"
                    class="ms-2"
                  >
                    {{ gridFilterCount }}
                  </VChip>
                </VBtn>

            </div>

            <!-- Presse-papiers + publication : un bandeau seulement quand il y a quelque chose à faire -->
            <div
              v-if="clipboard || allDraftShiftIds.length > 0"
              class="d-flex flex-wrap align-center gap-2 mt-3 pa-2 rounded border"
              data-test="plan-publish-bar"
            >
              <VChip
                v-if="clipboard"
                color="primary"
                size="small"
                closable
                data-test="clipboard-chip"
                @click:close="clearClipboard"
              >
                <VIcon icon="tabler-clipboard" size="14" start />
                {{ $t('planning.copy.clipboard', { n: clipboard.shiftIds.length }) }}
              </VChip>
              <template v-if="allDraftShiftIds.length > 0">
                <span class="text-body-2 text-medium-emphasis ms-1">{{ $t('planning.drafts.pending', { n: allDraftShiftIds.length }) }}</span>
                <VSpacer />
                <VBtn
                  v-can="'workforce.planning_manage'"
                  variant="text"
                  size="small"
                  :prepend-icon="selectedDraftIds.length === allDraftShiftIds.length ? 'tabler-square-check' : 'tabler-square'"
                  @click="toggleSelectAll"
                >
                  {{ $t('planning.selectAll') }}
                </VBtn>
                <VBtn
                  v-if="selectedDraftIds.length > 0"
                  v-can="'workforce.planning_publish'"
                  color="success"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-send"
                  data-test="publish-selection"
                  @click="publishSelected"
                >
                  {{ $t('planning.publishSelection', { n: selectedDraftIds.length }) }}
                </VBtn>
                <VBtn
                  v-can="'workforce.planning_publish'"
                  variant="flat"
                  color="success"
                  size="small"
                  prepend-icon="tabler-send"
                  data-test="publish-week"
                  @click="publishWeek"
                >
                  {{ $t('planning.publishWeek') }}
                </VBtn>
              </template>
            </div>

            <div
              v-if="gridFiltersVisible"
              class="d-flex flex-wrap align-center gap-3 mt-3"
              data-test="plan-filters"
            >
              <AppSelect
                v-model="gridDepartment"
                :items="departmentItems"
                :label="$t('planning.filters.department')"
                density="compact"
                clearable
                hide-details
                style="min-inline-size: 160px;"
              />
              <AppSelect
                v-model="gridLocation"
                :items="locationItems"
                :label="$t('planning.filters.location')"
                density="compact"
                clearable
                hide-details
                style="min-inline-size: 160px;"
              />
              <AppSelect
                v-model="gridActivity"
                :items="activityTypeItems"
                :label="$t('planning.filters.activity')"
                density="compact"
                clearable
                hide-details
                style="min-inline-size: 160px;"
              />
              <AppSelect
                v-model="gridStatus"
                :items="calStatusOptions"
                :label="$t('planning.filters.status')"
                density="compact"
                clearable
                hide-details
                style="min-inline-size: 150px;"
              />
              <VBtn
                v-if="hasGridFilters"
                variant="text"
                size="small"
                prepend-icon="tabler-filter-off"
                @click="clearGridFilters"
              >
                {{ $t('planning.filters.clear') }}
              </VBtn>
              <VSpacer />
              <AppSelect
                v-model="armedTemplateId"
                :items="armedTemplateItems"
                :label="$t('planning.quickAssign.arm')"
                :hint="$t('planning.quickAssign.hint')"
                persistent-hint
                density="compact"
                clearable
                prepend-inner-icon="tabler-click"
                style="min-inline-size: 220px;"
              />
            </div>
          </VCardText>

          <VDivider />

          <!-- LOT 4A — Palette de modèles (glisser vers une cellule OU clic pour « armer ») -->
          <div
            v-if="store.allTemplates.length"
            class="plan-palette px-4 py-3"
            data-test="template-palette"
          >
            <div class="d-flex align-center gap-2 mb-2">
              <VBtn
                :aria-label="paletteOpen ? $t('l7.a11y.hideTemplates') : $t('l7.a11y.showTemplates')"
                icon
                variant="text"
                size="x-small"
                :aria-expanded="paletteOpen"
                data-test="template-palette-toggle"
                @click="paletteOpen = !paletteOpen"
              >
                <VIcon :icon="paletteOpen ? 'tabler-chevron-down' : 'tabler-chevron-right'" size="18" />
              </VBtn>
              <VIcon icon="tabler-layout-grid-add" size="18" class="text-medium-emphasis" />
              <span class="font-weight-medium">{{ $t('planning.palette.title') }}</span>
              <VChip v-if="armedTemplateId" size="x-small" color="primary" label class="ms-1">
                {{ $t('planning.palette.armed') }}
              </VChip>
              <VSpacer />
              <AppTextField
                v-if="paletteOpen"
                v-model="paletteSearch"
                :placeholder="$t('planning.palette.search')"
                density="compact"
                hide-details
                prepend-inner-icon="tabler-search"
                clearable
                style="max-inline-size: 220px;"
              />
            </div>
            <div v-if="paletteOpen" class="plan-palette__strip">
              <div
                v-for="tpl in paletteTemplates"
                :key="tpl.id"
                class="plan-palette__card"
                :class="{ 'plan-palette__card--armed': armedTemplateId === tpl.id }"
                :style="{ '--tc': templateHex(tpl) }"
                data-test="palette-template"
                :data-template-id="tpl.id"
                :title="$t('planning.palette.dragHint')"
                @mousedown.prevent="beginTemplateDrag(tpl, $event)"
                @click="armedTemplateId = armedTemplateId === tpl.id ? null : tpl.id"
              >
                <div class="d-flex align-center justify-space-between">
                  <span class="plan-palette__name">{{ tpl.name }}</span>
                  <VIcon
                    :icon="isFavorite(tpl.id) ? 'tabler-star-filled' : 'tabler-star'"
                    :color="isFavorite(tpl.id) ? 'warning' : undefined"
                    size="15"
                    class="plan-palette__fav"
                    @click.stop="toggleFavorite(tpl.id)"
                  />
                </div>
                <div class="plan-palette__meta">
                  <span>{{ (tpl.start_time || '').slice(0, 5) }}–{{ (tpl.end_time || '').slice(0, 5) }}</span>
                  <span v-if="templateDuration(tpl)" class="text-medium-emphasis"> · {{ templateDuration(tpl) }}</span>
                </div>
                <div v-if="tpl.work_location_id" class="plan-palette__loc text-caption text-medium-emphasis">
                  <VIcon icon="tabler-map-pin" size="11" /> {{ locationName(tpl.work_location_id) }}
                </div>
              </div>
              <div v-if="!paletteTemplates.length" class="text-caption text-medium-emphasis py-2">
                {{ $t('planning.palette.empty') }}
              </div>
            </div>
          </div>

          <VDivider v-if="store.allTemplates.length" />

          <!-- LOT 4B.2 — Barre d'actions contextuelle de multi-sélection -->
          <div
            v-if="selectedCells.size"
            class="plan-selbar px-4 py-2 d-flex align-center flex-wrap gap-3"
            data-test="selection-bar"
          >
            <VIcon icon="tabler-checkbox" size="18" color="primary" />
            <span class="font-weight-medium" data-test="selection-count">
              {{ $t('planning.bulk.selected', { n: selectedCells.size }) }}
            </span>
            <VDivider vertical class="mx-1" />
            <AppSelect
              v-model="bulkTemplateId"
              :items="armedTemplateItems"
              :placeholder="$t('planning.bulk.pickTemplate')"
              density="compact"
              hide-details
              clearable
              style="min-inline-size: 200px;"
            />
            <VBtn
              v-can="'workforce.planning_manage'"
              color="primary"
              size="small"
              prepend-icon="tabler-layers-subtract"
              :disabled="!bulkTemplateId"
              :loading="bulkLoading"
              data-test="bulk-apply"
              @click="openBulkApply"
            >
              {{ $t('planning.bulk.apply') }}
            </VBtn>
            <VBtn
              v-if="selectedDraftShiftIds.length"
              v-can="'workforce.planning_publish'"
              color="success"
              variant="tonal"
              size="small"
              prepend-icon="tabler-send"
              data-test="bulk-publish"
              @click="publishSelectedCells"
            >
              {{ $t('planning.bulk.publishSelected', { n: selectedDraftShiftIds.length }) }}
            </VBtn>
            <VSpacer />
            <VBtn
              variant="text"
              size="small"
              prepend-icon="tabler-x"
              data-test="bulk-deselect"
              @click="clearSelection"
            >
              {{ $t('planning.bulk.deselect') }}
            </VBtn>
          </div>

          <!-- Weekly Grid Table -->
          <div class="planning-grid-wrap planning-scroll">
            <VTable
              density="compact"
              :loading="gridLoading"
              class="planning-grid"
              :class="`planning-grid--${density}`"
            >
              <thead>
              <tr class="day-header">
                <th
                  class="text-start"
                  style="min-width: 200px;"
                >
                  {{ gridView === 'posts' ? $t('planning.posts.column') : $t('planning.columns.employee') }}
                </th>
                <th
                  v-for="(date, i) in weekDates"
                  :key="date"
                  class="text-center planning-day-head"
                  :class="{
                    'planning-day-head--today': date === new Date().toISOString().slice(0, 10),
                    'planning-day-head--weekend': [0, 6].includes(new Date(date + 'T00:00:00').getDay()),
                  }"
                >
                  <div class="planning-day-head__name text-capitalize">
                    {{ dayNames[i] }}
                  </div>
                  <div class="planning-day-head__date">
                    {{ new Date(date + 'T00:00:00').getDate() }}
                  </div>
                  <div
                    class="planning-day-head__total"
                    :title="$t('planning.grid.dayTotalHint')"
                  >
                    {{ dayTotals[i]?.mins ? formatMinutes(dayTotals[i].mins) : '—' }} · {{ dayTotals[i]?.people || 0 }} <VIcon icon="tabler-user" size="11" />
                  </div>
                </th>
              </tr>
              <!-- Bandeau couverture : bascule rétractable + synthèse compacte -->
              <tr
                v-if="hasCoverage"
                class="coverage-row coverage-toggle"
              >
                <th
                  :colspan="8"
                  class="text-start"
                >
                  <div class="d-flex align-center gap-2">
                    <VBtn
                      icon
                      variant="text"
                      size="x-small"
                      data-test="cov-collapse"
                      :aria-label="$t('planning.coverage.toggle', 'Replier/déplier la couverture')"
                      @click="coverageCollapsed = !coverageCollapsed"
                    >
                      <VIcon :icon="coverageCollapsed ? 'tabler-chevron-right' : 'tabler-chevron-down'" size="16" />
                    </VBtn>
                    <span class="text-caption font-weight-medium text-uppercase">{{ $t('planning.coverage.title') }}</span>
                    <VChip
                      v-if="coverageSummary.under"
                      size="x-small"
                      color="error"
                      variant="tonal"
                    >
                      {{ $t('planning.coverage.summaryUnder', { n: coverageSummary.under }) }}
                    </VChip>
                    <VChip
                      v-if="coverageSummary.over"
                      size="x-small"
                      color="warning"
                      variant="tonal"
                    >
                      {{ $t('planning.coverage.summaryOver', { n: coverageSummary.over }) }}
                    </VChip>
                    <VChip
                      v-if="!coverageSummary.under && !coverageSummary.over"
                      size="x-small"
                      color="success"
                      variant="tonal"
                    >
                      {{ $t('planning.coverage.summaryOk') }}
                    </VChip>
                  </div>
                </th>
              </tr>
              <!-- Couverture QUALIFIÉE : une ligne par catégorie (affecté/requis, écart, édition inline) -->
              <tr
                v-for="line in coverageLines"
                v-show="!coverageCollapsed"
                :key="`cov-${line.key}`"
                class="coverage-row"
              >
                <th class="text-start">
                  <div class="d-flex align-center gap-2">
                    <span
                      v-if="line.color"
                      class="legend-dot"
                      :style="{ background: line.color }"
                    />
                    <span
                      class="text-caption font-weight-medium text-truncate"
                      style="max-inline-size: 110px;"
                      :title="line.label"
                    >{{ line.label }}</span>
                    <span
                      v-if="line.window"
                      class="text-caption text-disabled"
                    >{{ line.window }}</span>
                    <VBtn
                      v-can="'workforce.coverage_manage'"
                      icon
                      variant="text"
                      size="x-small"
                      :title="$t('planning.coverage.replicateWeekdays')"
                      @click="replicateCovLine(line)"
                    >
                      <VIcon icon="tabler-repeat" size="13" />
                    </VBtn>
                  </div>
                </th>
                <th
                  v-for="date in weekDates"
                  :key="`cov-${line.key}-${date}`"
                  class="text-center"
                >
                  <VChip
                    v-if="line.byDate[date]"
                    :color="covCellColor(line.byDate[date])"
                    size="x-small"
                    variant="tonal"
                    class="cursor-pointer"
                    :title="$t('planning.coverage.editHint')"
                    @click="openCovEdit(line.byDate[date], line, date)"
                  >
                    {{ line.byDate[date].assigned }}/{{ line.byDate[date].headcount }}
                  </VChip>
                  <VBtn
                    v-else-if="can('workforce.coverage_manage')"
                    icon
                    variant="text"
                    size="x-small"
                    class="cov-add-btn"
                    :title="$t('planning.coverage.addHere')"
                    :aria-label="$t('planning.coverage.addHere')"
                    @click="openCovEdit(null, line, date)"
                  >
                    <VIcon icon="tabler-plus" size="13" />
                  </VBtn>
                  <span
                    v-else
                    class="text-disabled text-caption"
                  >—</span>
                </th>
              </tr>
            </thead>
            <tbody v-if="gridView === 'employees'">
              <tr v-if="gridLoading && gridRows.length === 0">
                <td
                  :colspan="8"
                  class="text-center pa-8"
                >
                  <VProgressCircular
                    indeterminate
                    color="primary"
                  />
                </td>
              </tr>
              <tr v-else-if="gridRows.length === 0 && !gridLoading">
                <td
                  :colspan="8"
                  class="text-center pa-8"
                >
                  <VIcon
                    icon="tabler-calendar-event"
                    size="48"
                    color="secondary"
                    class="mb-4"
                  />
                  <h6 class="text-h6 mb-2">
                    {{ $t('planning.emptyGrid.title') }}
                  </h6>
                  <p class="text-body-1 text-medium-emphasis mb-4">
                    {{ $t('planning.emptyGrid.description') }}
                  </p>
                  <VBtn
                    v-can="'workforce.planning_manage'"
                    color="primary"
                    prepend-icon="tabler-calendar-plus"
                    @click="openCreateShift()"
                  >
                    {{ $t('planning.newShift') }}
                  </VBtn>
                </td>
              </tr>
              <template
                v-for="group in groupedRows"
                :key="group.key"
              >
                <!-- En-tête de groupe (équipe) repliable — §4 lisibilité 50-100 collaborateurs -->
                <tr
                  v-if="group.label"
                  class="plan-group-row"
                  data-test="group-header"
                  @click="toggleGroup(group.key)"
                >
                  <th
                    class="plan-group-cell"
                    :colspan="8"
                  >
                    <div class="d-flex align-center gap-2">
                      <VIcon
                        :icon="isGroupCollapsed(group.key) ? 'tabler-chevron-right' : 'tabler-chevron-down'"
                        size="16"
                      />
                      <VIcon icon="tabler-users-group" size="15" class="text-medium-emphasis" />
                      <span class="font-weight-bold text-truncate">{{ group.label }}</span>
                      <VChip size="x-small" variant="tonal" label>{{ group.count }}</VChip>
                      <span class="text-caption text-medium-emphasis">{{ groupHours(group.rows) }}</span>
                    </div>
                  </th>
                </tr>
                <tr
                  v-for="row in visibleRowsOf(group)"
                  :key="row.employee_id"
                  class="plan-emp-row"
                >
                  <!-- Employee column -->
                  <td class="plan-emp-cell">
                    <div class="d-flex align-center gap-3">
                      <VAvatar
                        size="34"
                        class="plan-emp-avatar"
                        :style="{ '--hue': deptHue(row.employee?.department_id) }"
                      >
                        <span class="text-xs font-weight-bold">
                          {{ (row.employee?.first_name?.[0] || '') + (row.employee?.last_name?.[0] || '') }}
                        </span>
                      </VAvatar>
                      <div class="d-flex flex-column" style="min-inline-size: 0;">
                        <span class="font-weight-medium text-truncate plan-emp-name">
                          {{ row.employee?.first_name }} {{ row.employee?.last_name }}
                        </span>
                        <div class="d-flex align-center gap-1 plan-emp-meta">
                          <span
                            v-if="groupBy !== 'team' && row.employee?.department_id"
                            class="text-caption text-medium-emphasis text-truncate"
                          >{{ departmentNameById(row.employee.department_id) }}</span>
                          <span
                            v-if="rowSummary(row).days"
                            class="text-caption text-disabled"
                          >{{ (groupBy !== 'team' && row.employee?.department_id) ? '· ' : '' }}{{ $t('planning.rowSummary', { hours: rowSummary(row).label, days: rowSummary(row).days }) }}</span>
                        </div>
                        <!-- ADR-882 : charge de la semaine vs contrat ; sans contrat actif, aucun créneau ne peut être créé -->
                        <div
                          v-if="rowHasActiveContract(row) && rowLoad(row).target"
                          class="plan-emp-load"
                          :class="{ 'plan-emp-load--over': rowLoad(row).over }"
                          :title="$t('planning.grid.loadHint', { planned: formatMinutes(rowLoad(row).mins), target: formatMinutes(rowLoad(row).target) })"
                        >
                          <span class="plan-emp-load__bar"><span :style="{ inlineSize: `${rowLoad(row).pct}%` }" /></span>
                          <span class="plan-emp-load__txt">{{ formatMinutes(rowLoad(row).mins) }} / {{ formatMinutes(rowLoad(row).target) }}</span>
                        </div>
                        <span
                          v-else-if="!rowHasActiveContract(row)"
                          class="plan-emp-nocontract"
                          data-test="plan-no-contract"
                          :title="$t('planning.grid.noContractHint')"
                        >{{ $t('planning.grid.noContract') }}</span>
                      </div>
                    </div>
                  </td>

                <!-- Day columns -->
                <td
                  v-for="(date, dayIdx) in weekDates"
                  :key="date"
                  class="text-center planning-cell"
                  :class="{
                    'bg-light': date === new Date().toISOString().slice(0, 10),
                    'planning-cell--weekend': [0, 6].includes(new Date(date + 'T00:00:00').getDay()),
                    'plan-cell--drop-ok': isDragTargetCell(row.employee_id, dayIdx) && dragValid,
                    'plan-cell--drop-no': isDragTargetCell(row.employee_id, dayIdx) && !dragValid,
                    'plan-cell--selected': isCellSelected(row.employee_id, date),
                  }"
                  data-droppable="1"
                  :data-emp="row.employee_id"
                  :data-date="date"
                  :data-dayidx="dayIdx"
                  :data-test="isCellSelected(row.employee_id, date) ? 'cell-selected' : 'cell'"
                  @click="onCellClick(row.employee_id, date, dayIdx, rowIndexByEmp.get(row.employee_id), $event)"
                >
                  <!-- Indisponibilité (congé/absence) — projection RH, type seul, confirmé vs en attente -->
                  <VChip
                    v-for="abs in absencesFor(row.employee_id, dayIdx)"
                    :key="abs.id"
                    :color="absenceChipColor(abs)"
                    size="x-small"
                    label
                    :variant="isConfirmedAbsence(abs) ? 'flat' : 'tonal'"
                    class="mb-1 plan-absence"
                    :title="absenceChipLabel(abs) + (row.shifts[dayIdx]?.length ? ' · ' + $t('planning.absence.conflict') : '')"
                  >
                    <VIcon
                      :icon="row.shifts[dayIdx]?.length ? 'tabler-alert-triangle' : 'tabler-plane-departure'"
                      size="12"
                      start
                    />
                    {{ absenceChipLabel(abs) }}
                  </VChip>
                  <template v-if="row.shifts[dayIdx]?.length">
                    <div
                      v-for="shift in row.shifts[dayIdx]"
                      :key="shift.id"
                      class="plan-shift"
                      :class="[`plan-shift--${shift.status}`, { 'plan-shift--dragging': drag?.shift?.id === shift.id, 'plan-shift--draggable': shift.status === 'draft' }]"
                    >
                      <VCheckbox
                        v-if="shift.status === 'draft'"
                        :model-value="selectedDraftIds.includes(shift.id)"
                        density="compact"
                        hide-details
                        class="plan-shift__check"
                        :aria-label="$t('planning.selectDraft', 'Sélectionner le brouillon')"
                        @update:model-value="toggleShiftSelection(shift.id)"
                        @click.stop
                      />
                      <button
                        type="button"
                        class="plan-shift__body plan-shift__body--block"
                        :style="{ '--sc': shiftHex(shift) }"
                        :title="(shift.status === 'draft' ? $t('planning.dnd.dragShiftHint') : $t('planning.dnd.publishedLocked')) + ' · ' + shiftPoste(shift) + ' · ' + formatShiftRange(shift)"
                        :data-test="shift.status === 'draft' ? 'draggable-shift' : 'locked-shift'"
                        @mousedown="shift.status === 'draft' ? beginShiftDrag(shift, row, $event) : null"
                        @click.stop="openActivityDay(shift, row)"
                      >
                        <VIcon
                          v-if="shift.status !== 'draft'"
                          icon="tabler-lock"
                          size="11"
                          class="plan-shift__lock"
                          :title="$t('planning.dnd.publishedLocked')"
                        />
                        <span class="plan-shift__time">
                          <VIcon
                            v-if="shiftCrossesMidnight(shift)"
                            icon="tabler-moon"
                            size="10"
                            class="plan-shift__night"
                            :title="$t('planning.night')"
                          />
                          {{ formatShiftRange(shift) }}
                          <span
                            v-if="shift.work_location_id"
                            class="plan-shift__loc"
                            :title="locationName(shift.work_location_id)"
                          ><VIcon icon="tabler-map-pin" size="9" /> {{ locationName(shift.work_location_id) }}</span>
                        </span>
                        <span class="plan-shift__poste">
                          {{ shiftPoste(shift) }}
                          <span
                            v-if="shiftActivityCount(shift)"
                            class="plan-shift__badge"
                            :title="$t('planning.activities.count', { n: shiftActivityCount(shift) })"
                          >+{{ shiftActivityCount(shift) }}</span>
                        </span>
                      </button>
                      <!-- M6.E perf : activateur léger → ouvre le MENU CONTEXTUEL PARTAGÉ (1 instance pour
                           toute la grille au lieu d'un VMenu par shift ×N). data-test et actions inchangés. -->
                      <VBtn
                        icon
                        variant="text"
                        size="x-small"
                        class="plan-shift__menu"
                        data-test="shift-menu"
                        :aria-label="$t('planning.shiftActions', 'Actions du créneau')"
                        @click.stop="openShiftMenu(shift, row, dayIdx, $event)"
                      >
                        <VIcon
                          icon="tabler-dots-vertical"
                          size="14"
                        />
                      </VBtn>
                    </div>
                  </template>
                  <template v-else>
                    <VBtn
                      v-if="clipboard"
                      v-can="'workforce.planning_manage'"
                      icon
                      variant="tonal"
                      size="x-small"
                      color="primary"
                      class="planning-add-btn"
                      :loading="copyBusy"
                      :title="$t('planning.copy.pasteHere')"
                      :aria-label="$t('planning.copy.pasteHere')"
                      data-test="paste-cell"
                      @click.stop="pasteOnCell(row.employee_id, date)"
                    >
                      <VIcon icon="tabler-clipboard-check" size="16" />
                    </VBtn>
                    <VBtn
                      v-else
                      v-can="'workforce.planning_manage'"
                      icon
                      variant="text"
                      size="x-small"
                      color="secondary"
                      class="planning-add-btn"
                      :aria-label="$t('planning.addShiftHere', 'Ajouter un créneau')"
                      @click.stop="onEmptyCell(row.employee_id, date)"
                    >
                      <VIcon
                        icon="tabler-plus"
                        size="16"
                      />
                    </VBtn>
                  </template>
                </td>
                </tr>
              </template>
            </tbody>

            <!-- Vue PAR POSTES : une ligne par catégorie, collaborateurs affectés par jour -->
            <tbody v-else>
              <tr v-if="!postRows.length">
                <td
                  :colspan="8"
                  class="text-center pa-8 text-medium-emphasis"
                >
                  {{ $t('planning.posts.empty') }}
                </td>
              </tr>
              <template
                v-for="pr in postRows"
                :key="`post-${pr.key}`"
              >
                <tr
                  class="plan-post-row"
                  :data-test="`post-row-${pr.key}`"
                >
                  <td class="plan-post-row__head">
                    <div class="d-flex align-center gap-3 py-2">
                      <VAvatar
                        size="34"
                        rounded
                        :style="{ background: `hsl(${pr.hue} 70% 92%)`, color: `hsl(${pr.hue} 55% 35%)` }"
                      >
                        <VIcon
                          icon="tabler-briefcase"
                          size="18"
                        />
                      </VAvatar>
                      <div class="min-w-0">
                        <div class="font-weight-medium text-truncate">
                          {{ pr.label }}
                        </div>
                        <div class="text-caption text-medium-emphasis">
                          {{ $t('planning.posts.summary', { n: pr.people.size, h: formatMinutes(pr.mins) }) }}
                        </div>
                      </div>
                    </div>
                  </td>
                  <td
                    v-for="(date, dayIdx) in weekDates"
                    :key="`post-${pr.key}-${date}`"
                    class="planning-cell plan-post-cell"
                    :class="{ 'bg-light': date === new Date().toISOString().slice(0, 10) }"
                  >
                    <div
                      v-if="pr.days[dayIdx]?.length"
                      class="d-flex flex-column gap-1"
                    >
                      <div class="plan-post-cell__total">
                        {{ pr.days[dayIdx].length }} · {{ formatMinutes(postDayMins(pr, dayIdx)) }}
                      </div>
                      <button
                        v-for="s in pr.days[dayIdx]"
                        :key="s.id"
                        type="button"
                        class="plan-post-card"
                        :class="{ 'plan-post-card--draft': s.status === 'draft' }"
                        :style="{ '--sc': `hsl(${pr.hue} 60% 50%)` }"
                        :title="empName(s) + ' · ' + formatShiftRange(s)"
                        :data-test="`post-shift-${s.id}`"
                        @click="openActivityDay(s, { employee: s.employee })"
                      >
                        <span class="plan-post-card__time">{{ formatShiftRange(s) }}</span>
                        <span class="plan-post-card__who">
                          <VAvatar
                            size="16"
                            :style="{ background: `hsl(${pr.hue} 70% 90%)`, color: `hsl(${pr.hue} 55% 32%)` }"
                          >
                            <span style="font-size: 8px;">{{ empInitials(s) }}</span>
                          </VAvatar>
                          <span class="plan-post-card__name">{{ empName(s) }}</span>
                        </span>
                      </button>
                    </div>
                    <span
                      v-else
                      class="plan-post-cell__empty"
                    >—</span>
                  </td>
                </tr>
              </template>
            </tbody>
            </VTable>
          </div>
        </VCard>
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- TAB: MODELES (Schedule Templates)                      -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="templates">
        <VCard>
          <VDataTableServer
            :headers="templateHeaders"
            :items="store.allTemplates"
            :items-length="store.allTemplates.length"
            :loading="templatesLoading"
            :items-per-page="-1"
            class="text-no-wrap"
            hide-default-footer
          >
            <!-- Name -->
            <template #item.name="{ item }">
              <div class="d-flex align-center gap-3 py-2">
                <VAvatar
                  :color="item.color || '#1976D2'"
                  size="32"
                  rounded
                >
                  <VIcon
                    icon="tabler-template"
                    size="18"
                    color="white"
                  />
                </VAvatar>
                <span class="font-weight-medium">{{ item.name }}</span>
              </div>
            </template>

            <!-- Hours -->
            <template #item.hours="{ item }">
              {{ formatTime(item.start_time) }} - {{ formatTime(item.end_time) }}
            </template>

            <!-- Break -->
            <template #item.break_duration_minutes="{ item }">
              <span v-if="item.break_duration_minutes">
                {{ formatMinutes(item.break_duration_minutes) }}
              </span>
              <span
                v-else
                class="text-medium-emphasis"
              >-</span>
            </template>

            <!-- Location -->
            <template #item.location="{ item }">
              <span v-if="item.location?.name || item.work_location?.name">
                {{ item.location?.name || item.work_location?.name }}
              </span>
              <span
                v-else
                class="text-medium-emphasis"
              >-</span>
            </template>

            <!-- Color -->
            <template #item.color="{ item }">
              <VAvatar
                :color="item.color || '#1976D2'"
                size="24"
                rounded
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
                  :aria-label="store.isFavorite('schedule_template', item.id) ? $t('l7.a11y.unfavorite') : $t('l7.a11y.favorite')"
                  icon
                  variant="text"
                  size="x-small"
                  :color="store.isFavorite('schedule_template', item.id) ? 'warning' : 'default'"
                  :data-test="`fav-schedule_template-${item.id}`"
                  @click.stop="toggleFav('schedule_template', item.id)"
                >
                  <VIcon
                    :icon="store.isFavorite('schedule_template', item.id) ? 'tabler-star-filled' : 'tabler-star'"
                    size="18"
                  />
                  <VTooltip
                    activator="parent"
                    :text="$t('planning.favorites.toggle')"
                    location="top"
                  />
                </VBtn>
                <VBtn
                  :aria-label="$t('common.edit')"
                  icon
                  variant="text"
                  size="x-small"
                  color="primary"
                  :data-test="`template-edit-${item.id}`"
                  @click.stop="openEditTemplate(item)"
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
                  @click.stop="openDeleteTemplate(item)"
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
                  icon="tabler-template"
                  size="48"
                  color="secondary"
                  class="mb-4"
                />
                <h6 class="text-h6 mb-2">
                  {{ $t('planning.templates.empty') }}
                </h6>
                <p class="text-body-1 text-medium-emphasis mb-4">
                  {{ $t('planning.templates.emptyDescription') }}
                </p>
                <VBtn
                  v-can="'workforce.planning_manage'"
                  color="primary"
                  prepend-icon="tabler-plus"
                  @click="openCreateTemplate"
                >
                  {{ $t('planning.templates.newTemplate') }}
                </VBtn>
              </div>
            </template>
          </VDataTableServer>
        </VCard>
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- M6.D — MODE POSTES (D3) : besoins de couverture (autorité CoverageReadModel) -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="posts">
        <PostsView
          :from-iso="weekDates[0]"
          :to-iso="weekDates[6]"
          :filters="sharedFilters"
          :first-day="effectiveFirstDay"
          :can-manage="canEditShifts"
          @go-to-day="goToDay"
          @open-coverage="openCoverageManager"
          @create="e => openCreateShift(null, e.date)"
        />
      </VWindowItem>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- M6.D — MODE MOIS : supervision mensuelle (synthèses réelles) -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <VWindowItem value="month">
        <MonthView
          :anchor-iso="anchorIso"
          :filters="sharedFilters"
          :first-day="effectiveFirstDay"
          @go-to-day="goToDay"
        />
      </VWindowItem>

    </VWindow>

    <!-- M6.E perf — MENU CONTEXTUEL DE SHIFT PARTAGÉ (1 instance) : positionné au clic, piloté par shiftMenuCtx.
         Remplace un VMenu par shift (allège massivement la grille à fort effectif). Actions/data-test inchangés. -->
    <VMenu
      v-model="shiftMenuOpen"
      :target="shiftMenuTarget"
      location="bottom end"
    >
      <VList
        v-if="shiftMenuCtx.shift"
        density="compact"
      >
        <VListItem
          prepend-icon="tabler-timeline"
          :title="$t('planning.activities.dayDetail')"
          data-test="open-day-detail"
          @click="openActivityDay(shiftMenuCtx.shift, shiftMenuCtx.row)"
        />
        <VListItem
          prepend-icon="tabler-edit"
          :title="$t('common.edit')"
          @click="openEditShift(shiftMenuCtx.shift)"
        />
        <VListItem
          prepend-icon="tabler-copy"
          :title="$t('planning.duplicateShift.menu')"
          @click="duplicateShiftAction(shiftMenuCtx.shift)"
        />
        <VListItem
          prepend-icon="tabler-clipboard-plus"
          :title="$t('planning.copy.copyShift')"
          data-test="copy-shift"
          @click="copyShiftToClipboard(shiftMenuCtx.shift)"
        />
        <VListItem
          v-if="shiftMenuCtx.row?.shifts?.[shiftMenuCtx.dayIdx]?.length > 1"
          prepend-icon="tabler-clipboard-list"
          :title="$t('planning.copy.copyDay')"
          @click="copyDayToClipboard(shiftMenuCtx.row, shiftMenuCtx.dayIdx)"
        />
        <VListItem
          v-if="shiftMenuCtx.shift.status === 'draft'"
          prepend-icon="tabler-send"
          :title="$t('planning.publish')"
          @click="openPublish([shiftMenuCtx.shift.id])"
        />
        <VListItem
          v-if="shiftMenuCtx.shift.status === 'published' && shiftHasConfirmedAbsence(shiftMenuCtx.row.employee_id, shiftMenuCtx.dayIdx)"
          prepend-icon="tabler-user-plus"
          :title="$t('planning.replacement.action')"
          data-test="find-replacement"
          class="text-warning"
          @click="openReplacement(shiftMenuCtx.shift)"
        />
        <VListItem
          v-if="shiftMenuCtx.shift.status === 'published'"
          prepend-icon="tabler-ban"
          :title="$t('common.cancel')"
          @click="openCancelShift(shiftMenuCtx.shift)"
        />
        <VListItem
          v-if="shiftMenuCtx.shift.status === 'draft'"
          prepend-icon="tabler-trash"
          :title="$t('common.delete')"
          class="text-error"
          @click="openDeleteShift(shiftMenuCtx.shift)"
        />
      </VList>
    </VMenu>

    <!-- ═══════════════════════════════════════════════════════ -->
    <!-- DRAWERS & DIALOGS                                       -->
    <!-- ═══════════════════════════════════════════════════════ -->

    <!-- Shift Create/Edit Drawer -->
    <AppDrawer
      v-model="isShiftDrawerOpen"
      :title="isShiftEditMode ? $t('planning.editShift') : $t('planning.newShift')"
    >
        <VForm @submit.prevent="submitShift">
          <VRow>
            <VCol cols="12">
              <AppAutocomplete
                v-model="shiftFormData.employee_id"
                data-test="shift-employee"
                :items="employeeItems"
                :label="$t('planning.fields.employee')"
                :rules="[v => !!v || $t('validation.required')]"
                :disabled="isShiftEditMode"
              />
            </VCol>
            <VCol cols="12">
              <AppDateTimePicker
                v-model="shiftFormData.date"
                data-test="shift-date"
                :label="$t('planning.fields.date')"
                :config="{ dateFormat: 'Y-m-d' }"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="shiftFormData.start_at"
                data-test="shift-start"
                :label="$t('planning.fields.startAt')"
                type="time"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="shiftFormData.end_at"
                data-test="shift-end"
                :label="$t('planning.fields.endAt')"
                type="time"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol
              v-if="shiftDurationLabel"
              cols="12"
              class="pt-0"
            >
              <span
                class="text-body-2 text-medium-emphasis"
                data-test="shift-duration"
              ><VIcon icon="tabler-clock" size="16" class="me-1" />{{ shiftDurationLabel }}</span>
            </VCol>
            <VCol
              v-if="locationItems.length"
              cols="12"
            >
              <AppSelect
                v-model="shiftFormData.work_location_id"
                data-test="shift-location"
                :items="locationItems"
                :label="$t('planning.fields.location')"
                clearable
              />
            </VCol>
            <!-- Options : modèle (préremplit heures et lieu) et note — repliées, jamais perdues. -->
            <VCol cols="12" class="py-0">
              <VBtn
                variant="text"
                size="small"
                class="px-0"
                data-test="shift-more"
                :prepend-icon="shiftMoreOpen || shiftFormData.schedule_template_id || shiftFormData.notes ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                @click="shiftMoreOpen = !shiftMoreOpen"
              >
                {{ $t('timeSpace.moreOptions') }}
              </VBtn>
            </VCol>
            <template v-if="shiftMoreOpen || shiftFormData.schedule_template_id || shiftFormData.notes">
              <VCol cols="12">
                <AppSelect
                  v-model="shiftFormData.schedule_template_id"
                  :items="templateItems"
                  :label="$t('planning.fields.template')"
                  clearable
                  :hint="$t('planning.fields.templateHint')"
                  persistent-hint
                />
              </VCol>
              <VCol cols="12">
                <AppTextField
                  v-model="shiftFormData.notes"
                  :label="$t('planning.fields.notes')"
                  type="textarea"
                  rows="2"
                />
              </VCol>
            </template>
            <VCol cols="12">
              <div class="app-drawer-actions">
                <VBtn
                  variant="outlined"
                  @click="isShiftDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  v-if="isShiftEditMode"
                  variant="tonal"
                  color="secondary"
                  prepend-icon="tabler-copy"
                  data-test="shift-duplicate"
                  @click="duplicateFromEdit"
                >
                  {{ $t('timeSpace.duplicate') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  data-test="shift-submit"
                  :loading="shiftFormLoading"
                >
                  {{ isShiftEditMode ? $t('common.save') : $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
    </AppDrawer>

    <!-- Bulk Create Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isBulkDrawerOpen"
      temporary
      location="end"
      :width="drawerWidth"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('planning.bulkCreate') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isBulkDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>

      <VDivider />

      <div class="pa-4">
        <VAlert
          type="info"
          variant="tonal"
          class="mb-4"
        >
          {{ $t('planning.bulkHint') }}
        </VAlert>
        <VForm @submit.prevent="submitBulk">
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="bulkFormData.schedule_template_id"
                :items="templateItems"
                :label="$t('planning.fields.template')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppAutocomplete
                v-model="bulkFormData.employee_ids"
                :items="employeeItems"
                :label="$t('planning.fields.employees')"
                :rules="[v => (v && v.length > 0) || $t('validation.required')]"
                multiple
                chips
                closable-chips
              />
            </VCol>
            <VCol cols="6">
              <AppDateTimePicker
                v-model="bulkFormData.date_from"
                :label="$t('planning.fields.dateFrom')"
                :config="{ dateFormat: 'Y-m-d' }"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="6">
              <AppDateTimePicker
                v-model="bulkFormData.date_to"
                :label="$t('planning.fields.dateTo')"
                :config="{ dateFormat: 'Y-m-d' }"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="bulkFormData.work_location_id"
                :items="locationItems"
                :label="$t('planning.fields.location')"
                clearable
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="isBulkDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  :loading="bulkFormLoading"
                >
                  {{ $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Template Create/Edit Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isTemplateDrawerOpen"
      temporary
      location="end"
      :width="drawerWidth"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ isTemplateEditMode ? $t('planning.templates.editTemplate') : $t('planning.templates.newTemplate') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isTemplateDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>

      <VDivider />

      <div class="pa-4">
        <VForm @submit.prevent="submitTemplate">
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="templateFormData.name"
                :label="$t('planning.templates.fields.name')"
                data-test="template-name"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="templateFormData.code"
                :label="$t('planning.templates.fields.code')"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="templateFormData.activity_type"
                :label="$t('planning.templates.fields.activityType')"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="templateFormData.coverage_category_id"
                :items="coverageCategoryItems"
                :label="$t('planning.coverage.fields.category')"
                :hint="$t('planning.templates.fields.categoryHint')"
                persistent-hint
                clearable
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="templateFormData.start_time"
                :label="$t('planning.templates.fields.startTime')"
                type="time"
                data-test="template-start"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="templateFormData.end_time"
                :label="$t('planning.templates.fields.endTime')"
                type="time"
                data-test="template-end"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model.number="templateFormData.break_duration_minutes"
                :label="$t('planning.templates.fields.breakDuration')"
                :hint="$t('planning.templates.fields.breakDurationHint')"
                persistent-hint
                type="number"
                min="0"
                step="5"
              />
            </VCol>

            <!-- M1.b (ADR-724) — Composition : activités & pauses positionnées (zone avancée facultative) -->
            <VCol cols="12">
              <VBtn
                variant="tonal"
                size="small"
                block
                :append-icon="showComposition ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                data-test="template-toggle-composition"
                @click="showComposition = !showComposition"
              >
                {{ $t('planning.templates.composition.title') }}
                <VChip
                  v-if="compositionActivities.length || compositionBreaks.length"
                  size="x-small"
                  class="ms-2"
                >
                  {{ compositionActivities.length }}
                </VChip>
              </VBtn>
            </VCol>
            <template v-if="showComposition">
              <VCol cols="12">
                <div class="text-caption text-medium-emphasis mb-1">
                  {{ $t('planning.templates.composition.activities') }}
                </div>
                <div
                  v-for="(a, i) in compositionActivities"
                  :key="'act' + i"
                  class="d-flex gap-1 mb-2 align-center flex-wrap"
                  data-test="template-activity-row"
                >
                  <AppTextField
                    v-model="a.label"
                    :placeholder="$t('planning.activities.fields.label')"
                    density="compact"
                    hide-details
                    style="min-inline-size: 110px; flex: 1 1 110px;"
                  />
                  <AppTextField
                    v-model="a.start"
                    type="time"
                    density="compact"
                    hide-details
                    data-test="template-activity-start"
                    style="inline-size: 120px;"
                  />
                  <AppTextField
                    v-model="a.end"
                    type="time"
                    density="compact"
                    hide-details
                    data-test="template-activity-end"
                    style="inline-size: 120px;"
                  />
                  <VBtn
                    :aria-label="$t('common.delete')"
                    :title="$t('common.delete')"
                    icon
                    variant="text"
                    size="x-small"
                    data-test="template-activity-remove"
                    @click="removeCompositionActivity(i)"
                  >
                    <VIcon icon="tabler-trash" size="16" />
                  </VBtn>
                </div>
                <div class="d-flex flex-wrap gap-1">
                  <VBtn
                    variant="text"
                    size="small"
                    prepend-icon="tabler-plus"
                    data-test="template-add-activity"
                    @click="addCompositionActivity"
                  >
                    {{ $t('planning.templates.composition.addActivity') }}
                  </VBtn>
                  <VBtn
                    variant="text"
                    size="small"
                    color="primary"
                    prepend-icon="tabler-bookmarks"
                    data-test="template-use-preset"
                    @click="openPresetPicker"
                  >
                    {{ $t('planning.presets.use') }}
                  </VBtn>
                </div>
              </VCol>
              <VCol cols="12">
                <div class="text-caption text-medium-emphasis mb-1">
                  {{ $t('planning.templates.composition.breaks') }}
                </div>
                <div
                  v-for="(b, i) in compositionBreaks"
                  :key="'brk' + i"
                  class="d-flex gap-1 mb-2 align-center flex-wrap"
                  data-test="template-break-row"
                >
                  <AppTextField
                    v-model="b.start"
                    type="time"
                    density="compact"
                    hide-details
                    data-test="template-break-start"
                    style="inline-size: 120px;"
                  />
                  <AppTextField
                    v-model="b.end"
                    type="time"
                    density="compact"
                    hide-details
                    data-test="template-break-end"
                    style="inline-size: 120px;"
                  />
                  <VBtn
                    :aria-label="$t('common.delete')"
                    :title="$t('common.delete')"
                    icon
                    variant="text"
                    size="x-small"
                    data-test="template-break-remove"
                    @click="removeCompositionBreak(i)"
                  >
                    <VIcon icon="tabler-trash" size="16" />
                  </VBtn>
                </div>
                <VBtn
                  variant="text"
                  size="small"
                  prepend-icon="tabler-plus"
                  data-test="template-add-break"
                  @click="addCompositionBreak"
                >
                  {{ $t('planning.templates.composition.addBreak') }}
                </VBtn>
              </VCol>
              <VCol v-if="compositionIssues.length" cols="12">
                <VAlert
                  v-for="(issue, i) in compositionIssues"
                  :key="'iss' + i"
                  type="warning"
                  density="compact"
                  variant="tonal"
                  class="mb-1 text-caption"
                  data-test="template-composition-issue"
                >
                  {{ issue }}
                </VAlert>
              </VCol>
              <VCol cols="12">
                <div class="rounded border pa-3" data-test="template-composition-preview">
                  <div class="text-caption font-weight-medium mb-1">
                    {{ $t('planning.templates.composition.preview') }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ (templateFormData.start_time || '').slice(0, 5) }}–{{ (templateFormData.end_time || '').slice(0, 5) }}
                    · {{ $t('planning.templates.composition.total') }}
                    {{ Math.floor(shiftDurationMin / 60) }}h{{ String(shiftDurationMin % 60).padStart(2, '0') }}
                    · {{ $t('planning.templates.composition.worked') }}
                    {{ Math.floor(compositionWorkedMin / 60) }}h{{ String(compositionWorkedMin % 60).padStart(2, '0') }}
                  </div>
                  <div v-if="!compositionActivitiesSorted.length" class="text-caption text-disabled mt-1">
                    {{ $t('planning.templates.composition.horairesOnly') }}
                  </div>
                  <ul v-else class="text-caption mt-1" style="padding-inline-start: 16px;">
                    <li v-for="(a, i) in compositionActivitiesSorted" :key="'pv' + i">
                      {{ a.start }}–{{ a.end }} — {{ a.label || $t('planning.activities.fields.label') }}
                    </li>
                  </ul>
                </div>
              </VCol>
            </template>

            <VCol cols="12">
              <div class="mb-2 text-body-2 font-weight-medium">
                {{ $t('planning.templates.fields.color') }}
              </div>
              <div class="d-flex flex-wrap gap-2">
                <VAvatar
                  v-for="c in colorPresets"
                  :key="c"
                  :color="c"
                  size="32"
                  rounded
                  class="cursor-pointer"
                  :class="{ 'border-lg border-primary': templateFormData.color === c }"
                  @click="templateFormData.color = c"
                >
                  <VIcon
                    v-if="templateFormData.color === c"
                    icon="tabler-check"
                    size="16"
                    color="white"
                  />
                </VAvatar>
              </div>
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="templateFormData.work_location_id"
                :items="locationItems"
                :label="$t('planning.templates.fields.location')"
                clearable
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="templateFormData.department_id"
                :items="departmentItems"
                :label="$t('planning.templates.fields.department')"
                :hint="$t('planning.templates.fields.departmentHint')"
                persistent-hint
                clearable
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  data-test="template-cancel"
                  @click="isTemplateDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  data-test="template-submit"
                  :loading="templateFormLoading"
                >
                  {{ isTemplateEditMode ? $t('common.save') : $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- M2 (ADR-725) — Bibliothèque de tâches types (ActivityPreset) -->
    <VNavigationDrawer
      v-model="presetLibraryOpen"
      class="wf-scroll-drawer"
      temporary
      location="end"
      :width="Math.min(420, viewportWidth || 420)"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('planning.presets.title') }}
        </h5>
        <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="presetLibraryOpen = false">
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <div v-can="'workforce.planning_manage'">
          <div class="text-body-2 font-weight-medium mb-2">
            {{ presetForm.id ? $t('planning.presets.edit') : $t('planning.presets.new') }}
          </div>
          <AppTextField
            v-model="presetForm.name"
            :label="$t('planning.presets.fields.name')"
            data-test="preset-name"
            class="mb-2"
          />
          <div class="d-flex gap-2 mb-2">
            <AppTextField
              v-model="presetForm.activity_type"
              :label="$t('planning.presets.fields.type')"
              data-test="preset-type"
            />
            <AppTextField
              v-model.number="presetForm.default_duration_minutes"
              :label="$t('planning.presets.fields.duration')"
              type="number"
              min="1"
              data-test="preset-duration"
              style="max-inline-size: 130px;"
            />
          </div>
          <AppSelect
            v-model="presetForm.coverage_category_id"
            :items="coverageCategoryItems"
            :label="$t('planning.coverage.fields.category')"
            clearable
            class="mb-2"
          />
          <div class="d-flex align-center gap-3 mb-3">
            <input v-model="presetForm.color" type="color" class="cov-color-input">
            <VSwitch
              v-model="presetForm.enabled"
              :label="$t('planning.presets.enabled')"
              density="compact"
              hide-details
              inset
            />
            <VSpacer />
            <VBtn v-if="presetForm.id" variant="text" size="small" @click="presetForm = emptyPreset()">
              {{ $t('common.cancel') }}
            </VBtn>
            <VBtn
              color="primary"
              size="small"
              :loading="presetFormLoading"
              data-test="preset-save"
              @click="savePreset"
            >
              {{ presetForm.id ? $t('common.save') : $t('common.add') }}
            </VBtn>
          </div>
          <VDivider class="mb-3" />
        </div>
        <div class="text-body-2 font-weight-medium mb-2">
          {{ $t('planning.presets.list') }}
        </div>
        <div
          v-for="p in store.activityPresets"
          :key="p.id"
          class="d-flex align-center gap-2 py-2 border-b"
          data-test="preset-row"
          :style="{ opacity: p.enabled === false ? 0.5 : 1 }"
        >
          <span class="legend-dot" :style="{ background: p.color || '#8691a8' }" />
          <div class="flex-grow-1">
            <div class="text-body-2">
              {{ p.name }}
            </div>
            <div class="text-caption text-disabled">
              {{ p.activity_type || '—' }}<span v-if="p.default_duration_minutes"> · {{ formatMinutes(p.default_duration_minutes) }}</span>
            </div>
          </div>
          <VSwitch
            :model-value="p.enabled !== false"
            density="compact"
            hide-details
            inset
            :data-test="`preset-enabled-${p.id}`"
            @update:model-value="togglePreset(p)"
          />
          <VBtn
            :aria-label="$t('common.edit')"
            v-can="'workforce.planning_manage'"
            icon
            variant="text"
            size="x-small"
            color="primary"
            :data-test="`preset-edit-${p.id}`"
            @click="editPreset(p)"
          >
            <VIcon icon="tabler-edit" size="18" />
          </VBtn>
          <VBtn
            :aria-label="$t('common.delete')"
            :title="$t('common.delete')"
            v-can="'workforce.planning_manage'"
            icon
            variant="text"
            size="x-small"
            color="error"
            :data-test="`preset-delete-${p.id}`"
            @click="removePreset(p)"
          >
            <VIcon icon="tabler-trash" size="18" />
          </VBtn>
        </div>
        <div v-if="!store.activityPresets.length" class="text-caption text-disabled">
          {{ $t('planning.presets.empty') }}
        </div>
      </div>
    </VNavigationDrawer>

    <!-- M2 — Sélecteur « Utiliser une tâche type » (chargé à la demande) -->
    <VDialog v-model="presetPickerOpen" max-width="440">
      <VCard>
        <VCardTitle class="d-flex align-center">
          {{ $t('planning.presets.use') }}
          <VSpacer />
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="presetPickerOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </VCardTitle>
        <VCardText>
          <AppTextField
            v-model="presetSearch"
            :placeholder="$t('planning.presets.search')"
            prepend-inner-icon="tabler-search"
            density="compact"
            data-test="preset-search"
            class="mb-3"
          />
          <div style="max-block-size: 320px; overflow: auto;">
            <div
              v-for="p in filteredPresets"
              :key="p.id"
              class="d-flex align-center gap-2 py-2 border-b cursor-pointer"
              :data-test="`preset-option-${p.id}`"
              @click="insertPreset(p)"
            >
              <span class="legend-dot" :style="{ background: p.color || '#8691a8' }" />
              <div class="flex-grow-1">
                <div class="text-body-2">
                  {{ p.name }}
                </div>
                <div class="text-caption text-disabled">
                  {{ p.activity_type || '—' }}<span v-if="p.default_duration_minutes"> · {{ formatMinutes(p.default_duration_minutes) }}</span>
                </div>
              </div>
              <VIcon icon="tabler-plus" size="16" />
            </div>
            <div v-if="!filteredPresets.length" class="text-caption text-disabled py-4 text-center">
              {{ $t('planning.presets.empty') }}
            </div>
          </div>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- M3 (ADR-726) — Bibliothèque de semaines types -->
    <VNavigationDrawer
      v-model="weekLibraryOpen"
      class="wf-scroll-drawer"
      temporary
      location="end"
      width="460"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('planning.week.title') }}
        </h5>
        <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="weekLibraryOpen = false">
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <div v-can="'workforce.planning_manage'" class="d-flex gap-2 mb-3">
          <VBtn color="primary" prepend-icon="tabler-plus" data-test="week-new" @click="newWeek">
            {{ $t('planning.week.new') }}
          </VBtn>
        </div>
        <div v-can="'workforce.planning_manage'" class="d-flex gap-2 mb-4">
          <AppTextField v-model="weekCaptureName" :placeholder="$t('planning.week.captureName')" density="compact" hide-details data-test="week-capture-name" />
          <VBtn variant="tonal" size="small" data-test="week-capture-btn" @click="captureWeek">
            {{ $t('planning.week.capture') }}
          </VBtn>
        </div>
        <VDivider class="mb-3" />
        <div
          v-for="w in store.weekTemplates"
          :key="w.id"
          class="d-flex align-center gap-2 py-2 border-b"
          data-test="week-row"
        >
          <div class="flex-grow-1">
            <div class="text-body-2 font-weight-medium">
              {{ w.name }}
            </div>
            <div class="text-caption text-disabled">
              {{ $t('planning.week.strat' + (w.strategy === 'needs' ? 'Needs' : w.strategy === 'mixed' ? 'Mixed' : 'Nominative')) }} · {{ (w.lines || []).length }} {{ $t('planning.week.lines') }}
            </div>
          </div>
          <VBtn size="small" color="primary" variant="tonal" :data-test="`week-apply-${w.id}`" @click="openWeekApply(w)">
            {{ $t('planning.week.apply') }}
          </VBtn>
          <VBtn :aria-label="$t('common.edit')" v-can="'workforce.planning_manage'" icon variant="text" size="x-small" color="primary" :data-test="`week-edit-${w.id}`" @click="editWeek(w)">
            <VIcon icon="tabler-edit" size="18" />
          </VBtn>
          <VBtn :aria-label="$t('common.delete')" :title="$t('common.delete')" v-can="'workforce.planning_manage'" icon variant="text" size="x-small" color="error" :data-test="`week-delete-${w.id}`" @click="removeWeek(w)">
            <VIcon icon="tabler-trash" size="18" />
          </VBtn>
        </div>
        <div v-if="!store.weekTemplates.length" class="text-caption text-disabled">
          {{ $t('planning.week.empty') }}
        </div>
      </div>
    </VNavigationDrawer>

    <!-- M3 — Éditeur de semaine type -->
    <VDialog v-model="weekEditorOpen" max-width="920" scrollable>
      <VCard>
        <VCardTitle class="d-flex align-center">
          {{ weekForm.id ? $t('planning.week.edit') : $t('planning.week.new') }}
          <VSpacer />
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="weekEditorOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </VCardTitle>
        <VCardText>
          <VRow>
            <VCol cols="12" md="6">
              <AppTextField v-model="weekForm.name" :label="$t('planning.week.fields.name')" data-test="week-name" />
            </VCol>
            <VCol cols="12" md="6">
              <AppSelect v-model="weekForm.strategy" :items="weekStrategyItems" :label="$t('planning.week.fields.strategy')" data-test="week-strategy" />
            </VCol>
          </VRow>
          <p class="text-caption text-disabled mb-2">
            {{ $t('planning.week.relativeHint') }}
          </p>
          <div
            v-for="(l, i) in weekForm.lines"
            :key="'wl' + i"
            class="d-flex gap-2 align-center mb-2 flex-wrap"
            data-test="week-line-row"
          >
            <AppSelect v-model="l.day_index" :items="weekDayItems" :label="$t('planning.week.fields.day')" density="compact" hide-details data-test="week-line-day" style="min-inline-size: 110px;" />
            <AppSelect v-model="l.schedule_template_id" :items="armedTemplateItems" :label="$t('planning.week.fields.template')" density="compact" hide-details data-test="week-line-template" style="min-inline-size: 150px;" />
            <AppSelect v-model="l.kind" :items="weekKindItems" :label="$t('planning.week.fields.kind')" density="compact" hide-details data-test="week-line-kind" style="min-inline-size: 130px;" />
            <AppSelect v-if="l.kind === 'nominative'" v-model="l.employee_id" :items="employeeItems" :label="$t('planning.week.fields.employee')" density="compact" hide-details data-test="week-line-employee" style="min-inline-size: 150px;" />
            <AppTextField v-else v-model.number="l.headcount" :label="$t('planning.week.fields.headcount')" type="number" min="1" density="compact" hide-details data-test="week-line-headcount" style="inline-size: 100px;" />
            <VBtn :aria-label="$t('common.copy')" icon variant="text" size="x-small" data-test="week-line-duplicate" @click="duplicateWeekLine(i)">
              <VIcon icon="tabler-copy" size="16" />
            </VBtn>
            <VBtn :aria-label="$t('common.delete')" :title="$t('common.delete')" icon variant="text" size="x-small" color="error" data-test="week-line-remove" @click="removeWeekLine(i)">
              <VIcon icon="tabler-trash" size="16" />
            </VBtn>
          </div>
          <VBtn variant="text" size="small" prepend-icon="tabler-plus" data-test="week-add-line" @click="addWeekLine(0)">
            {{ $t('planning.week.addLine') }}
          </VBtn>
        </VCardText>
        <VCardActions class="px-6 pb-4">
          <VSpacer />
          <VBtn variant="outlined" @click="weekEditorOpen = false">
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn color="primary" :loading="weekFormLoading" data-test="week-save" @click="saveWeek">
            {{ weekForm.id ? $t('common.save') : $t('common.create') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- M3 — Prévisualisation & application d'une semaine type -->
    <VDialog v-model="weekApplyOpen" max-width="880" scrollable>
      <VCard v-if="weekApplyTarget">
        <VCardTitle class="d-flex align-center">
          {{ $t('planning.week.apply') }} — {{ weekApplyTarget.name }}
          <VSpacer />
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="weekApplyOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </VCardTitle>
        <VCardText>
          <div class="d-flex gap-2 align-end flex-wrap mb-2">
            <AppTextField v-model="applyTargetDate" :label="$t('planning.week.targetWeek')" type="date" density="compact" hide-details data-test="week-target-date" style="max-inline-size: 190px;" />
            <AppSelect v-if="repeatMode" v-model="repeatHorizon" :items="horizonItems" :label="$t('planning.week.horizon')" density="compact" hide-details data-test="week-repeat-horizon" style="max-inline-size: 190px;" />
            <VBtn v-if="!repeatMode" color="primary" :loading="applyLoading" data-test="week-preview-btn" @click="runWeekPreview">
              {{ $t('planning.week.preview') }}
            </VBtn>
            <VBtn v-else color="primary" :loading="applyLoading" data-test="week-repeat-preview-btn" @click="runRepeatPreview">
              {{ $t('planning.week.preview') }}
            </VBtn>
          </div>
          <VBtn
            :variant="repeatMode ? 'flat' : 'outlined'"
            :color="repeatMode ? 'primary' : undefined"
            size="small"
            prepend-icon="tabler-calendar-repeat"
            class="mb-3"
            data-test="week-repeat-toggle"
            @click="repeatMode = !repeatMode"
          >
            {{ $t('planning.week.repeat') }}
          </VBtn>
          <p v-if="repeatMode" class="text-caption text-disabled mb-3">
            {{ $t('planning.week.eomHint') }}
          </p>

          <!-- M4 — Répétition multi-semaines -->
          <template v-if="repeatMode && repeatPreviewData">
            <div class="d-flex gap-2 flex-wrap mb-3" data-test="week-repeat-summary">
              <VChip size="small" color="primary" variant="tonal">
                {{ repeatPreviewData.global.weeks }} {{ $t('planning.week.weeksN') }}
              </VChip>
              <VChip size="small" color="success" variant="tonal">
                {{ repeatPreviewData.global.applicable }} {{ $t('planning.week.st.applicable') }}
              </VChip>
              <VChip v-if="repeatPreviewData.global.to_confirm" size="small" color="warning" variant="tonal">
                {{ repeatPreviewData.global.to_confirm }} {{ $t('planning.week.st.toConfirm') }}
              </VChip>
              <VChip v-if="repeatPreviewData.global.blocked" size="small" color="error" variant="tonal">
                {{ repeatPreviewData.global.blocked }} {{ $t('planning.week.st.blocked') }}
              </VChip>
            </div>
            <VExpansionPanels variant="accordion" class="mb-3">
              <VExpansionPanel
                v-for="(wk, wi) in repeatPreviewData.weeks"
                :key="'rw' + wi"
                data-test="week-repeat-week"
              >
                <VExpansionPanelTitle>
                  {{ $t('planning.week.weekN', { n: wi + 1 }) }} · {{ wk.week_start }}
                  <VSpacer />
                  <VChip size="x-small" color="success" variant="tonal" class="me-1">
                    {{ wk.summary.applicable }}
                  </VChip>
                  <VChip v-if="wk.summary.blocked" size="x-small" color="error" variant="tonal">
                    {{ wk.summary.blocked }}
                  </VChip>
                </VExpansionPanelTitle>
                <VExpansionPanelText>
                  <div
                    v-for="(n, ni) in wk.nominative"
                    :key="'rn' + ni"
                    class="d-flex align-center gap-2 py-1 text-caption border-b"
                  >
                    <span style="min-inline-size: 90px;">{{ n.date }}</span>
                    <span class="flex-grow-1">{{ (employeesStore.employees.find(e => e.id === n.employee_id) || {}).first_name || '—' }} · {{ n.template_name }}</span>
                    <VChip size="x-small" :color="weekStatusColor(n.status)" variant="tonal">
                      {{ n.status === 'applicable' ? (n.warning === 'pending_leave' ? $t('planning.week.pending') : $t('planning.week.st.applicable')) : $t('planning.week.reason.' + (n.reason || 'blocked')) }}
                    </VChip>
                  </div>
                  <div
                    v-for="(nd, ndi) in wk.needs"
                    :key="'rnd' + ndi"
                    class="py-2 border-b"
                  >
                    <div class="text-caption mb-1">
                      {{ nd.date }} · {{ nd.template_name }} · {{ $t('planning.week.toFill', { n: nd.headcount }) }}
                    </div>
                    <AppSelect
                      v-model="repeatAssignMap[wi + ':' + nd.line_id]"
                      :items="nd.candidates.map(c => ({ title: c.name, value: c.employee_id }))"
                      :label="$t('planning.week.assign')"
                      :placeholder="nd.candidates.length ? '' : $t('planning.week.noCandidate')"
                      multiple
                      chips
                      density="compact"
                      hide-details
                      :data-test="`week-repeat-assign-${wi}-${nd.line_id}`"
                    />
                  </div>
                </VExpansionPanelText>
              </VExpansionPanel>
            </VExpansionPanels>
            <div class="d-flex justify-end">
              <VBtn color="primary" :loading="applyLoading" data-test="week-repeat-apply-btn" @click="runRepeatApply">
                {{ $t('planning.week.applyDrafts') }}
              </VBtn>
            </div>
            <VAlert v-if="repeatResult" type="success" variant="tonal" class="mt-4" data-test="week-repeat-result">
              {{ $t('planning.week.result', { created: repeatResult.created_count, unfilled: repeatResult.unfilled, blocked: (repeatResult.blocked || []).length }) }}
            </VAlert>
          </template>

          <template v-if="!repeatMode && applyPreview">
            <div class="d-flex gap-2 flex-wrap mb-3" data-test="week-preview-summary">
              <VChip size="small" color="success" variant="tonal">
                {{ applyPreview.summary.applicable }} {{ $t('planning.week.st.applicable') }}
              </VChip>
              <VChip v-if="applyPreview.summary.to_confirm" size="small" color="warning" variant="tonal">
                {{ applyPreview.summary.to_confirm }} {{ $t('planning.week.st.toConfirm') }}
              </VChip>
              <VChip v-if="applyPreview.summary.blocked" size="small" color="error" variant="tonal">
                {{ applyPreview.summary.blocked }} {{ $t('planning.week.st.blocked') }}
              </VChip>
              <VChip v-if="applyPreview.overstaffing && applyPreview.overstaffing.overstaffed" size="small" color="warning" variant="tonal">
                {{ $t('planning.week.overstaffing') }}
              </VChip>
            </div>

            <div v-if="applyPreview.nominative.length" class="text-body-2 font-weight-medium mb-1">
              {{ $t('planning.week.nominative') }}
            </div>
            <div
              v-for="(n, i) in applyPreview.nominative"
              :key="'nom' + i"
              class="d-flex align-center gap-2 py-1 border-b text-caption"
              data-test="week-nominative-row"
            >
              <span style="min-inline-size: 90px;">{{ n.date }}</span>
              <span class="flex-grow-1">{{ n.employee_name || '—' }} · {{ n.template_name }}</span>
              <VChip size="x-small" :color="weekStatusColor(n.status)" variant="tonal">
                {{ n.status === 'applicable' ? (n.warning === 'pending_leave' ? $t('planning.week.pending') : $t('planning.week.st.applicable')) : $t('planning.week.reason.' + (n.reason || 'blocked')) }}
              </VChip>
            </div>

            <div v-if="applyPreview.needs.length" class="text-body-2 font-weight-medium mt-3 mb-1">
              {{ $t('planning.week.needs') }}
            </div>
            <div
              v-for="(nd, i) in applyPreview.needs"
              :key="'nd' + i"
              class="py-2 border-b"
              data-test="week-needs-row"
            >
              <div class="text-caption mb-1">
                {{ nd.date }} · {{ nd.template_name }} · {{ $t('planning.week.toFill', { n: nd.headcount }) }}
              </div>
              <AppSelect
                v-model="applyAssignments[nd.line_id]"
                :items="nd.candidates.map(c => ({ title: c.name + (c.reason === 'pending_leave' ? ' ⚠' : ''), value: c.employee_id }))"
                :label="$t('planning.week.assign')"
                :placeholder="nd.candidates.length ? '' : $t('planning.week.noCandidate')"
                multiple
                chips
                density="compact"
                hide-details
                :data-test="`week-needs-assign-${nd.line_id}`"
              />
            </div>

            <div class="d-flex justify-end mt-4">
              <VBtn color="primary" :loading="applyLoading" data-test="week-apply-btn" @click="runWeekApply">
                {{ $t('planning.week.applyDrafts') }}
              </VBtn>
            </div>
          </template>

          <VAlert v-if="applyResult" type="success" variant="tonal" class="mt-4" data-test="week-apply-result">
            {{ $t('planning.week.result', { created: applyResult.created_count, unfilled: applyResult.unfilled, blocked: (applyResult.blocked || []).length }) }}
          </VAlert>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- M6.C (ADR-731) — « Préparer ma semaine » : point d'entrée unique vers les parcours existants -->
    <VDialog v-model="prepareOpen" max-width="620" scrollable>
      <VCard>
        <VCardTitle class="d-flex align-center">
          <VIcon icon="tabler-wand" class="me-2" />
          {{ $t('planning.prepare.title') }}
          <VSpacer />
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="prepareOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </VCardTitle>
        <VCardText>
          <p class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('planning.prepare.intro') }}
          </p>
          <VProgressLinear v-if="prepareLoading" indeterminate color="primary" class="mb-3" />
          <div class="d-flex flex-column gap-2">
            <button
              v-for="opt in prepareOptions"
              :key="opt.key"
              type="button"
              class="plan-prepare-card d-flex align-center gap-3 pa-3"
              :data-test="`prepare-${opt.key}`"
              @click="prepareChoose(opt.key)"
            >
              <VAvatar :color="opt.color" variant="tonal" size="40">
                <VIcon :icon="opt.icon" />
              </VAvatar>
              <div class="flex-grow-1 text-start" style="min-inline-size: 0;">
                <div class="d-flex align-center gap-2">
                  <span class="font-weight-medium">{{ $t(opt.title) }}</span>
                  <VChip v-if="prepareRecommended === opt.key" size="x-small" color="primary" label>
                    {{ $t('planning.prepare.recommended') }}
                  </VChip>
                </div>
                <div class="text-caption text-medium-emphasis">{{ $t(opt.desc) }}</div>
              </div>
              <VIcon icon="tabler-chevron-right" class="text-disabled" />
            </button>
          </div>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- M6.C — Picker rapide de modèle depuis une cellule vide (favoris → modèles → recherche → avancé) -->
    <VMenu
      v-model="quickPickOpen"
      :target="quickPickTarget"
      :close-on-content-click="false"
      location="bottom start"
    >
      <VCard min-width="270" max-width="320" class="plan-quickpick" data-test="quickpick">
        <AppTextField
          v-model="quickPickSearch"
          :placeholder="$t('planning.quickPick.search')"
          density="compact"
          hide-details
          prepend-inner-icon="tabler-search"
          class="ma-2"
          data-test="quickpick-search"
        />
        <VList density="compact" class="py-0" max-height="320">
          <template v-if="quickPickFavorites.length && !quickPickSearch">
            <VListSubheader>{{ $t('planning.quickPick.favorites') }}</VListSubheader>
            <VListItem
              v-for="tpl in quickPickFavorites"
              :key="`f-${tpl.id}`"
              :data-test="`quickpick-template-${tpl.id}`"
              @click="quickPickApply(tpl)"
            >
              <template #prepend>
                <span class="plan-quickpick__dot" :style="{ background: templateHex(tpl) }" />
              </template>
              <VListItemTitle>{{ tpl.name }}</VListItemTitle>
              <VListItemSubtitle>{{ (tpl.start_time || '').slice(0, 5) }}–{{ (tpl.end_time || '').slice(0, 5) }}</VListItemSubtitle>
              <template #append>
                <VIcon icon="tabler-star-filled" color="warning" size="14" />
              </template>
            </VListItem>
            <VDivider />
          </template>
          <VListSubheader v-if="quickPickModels.length">{{ $t('planning.quickPick.models') }}</VListSubheader>
          <VListItem
            v-for="tpl in quickPickModels"
            :key="`m-${tpl.id}`"
            :data-test="`quickpick-template-${tpl.id}`"
            @click="quickPickApply(tpl)"
          >
            <template #prepend>
              <span class="plan-quickpick__dot" :style="{ background: templateHex(tpl) }" />
            </template>
            <VListItemTitle>{{ tpl.name }}</VListItemTitle>
            <VListItemSubtitle>{{ (tpl.start_time || '').slice(0, 5) }}–{{ (tpl.end_time || '').slice(0, 5) }}</VListItemSubtitle>
          </VListItem>
          <VListItem v-if="!quickPickFavorites.length && !quickPickModels.length">
            <VListItemTitle class="text-caption text-disabled">{{ $t('planning.quickPick.empty') }}</VListItemTitle>
          </VListItem>
          <VDivider />
          <VListItem
            v-can="'workforce.planning_manage'"
            prepend-icon="tabler-wand"
            :title="$t('planning.quickPick.prepareWeek')"
            data-test="quickpick-prepare"
            @click="openPrepareWeek"
          />
          <VListItem
            v-can="'workforce.planning_manage'"
            prepend-icon="tabler-edit"
            :title="$t('planning.quickPick.advanced')"
            data-test="quickpick-advanced"
            @click="quickPickAdvanced"
          />
        </VList>
      </VCard>
    </VMenu>

    <!-- M5 (ADR-728) — Import des modèles métier (presets JobDomain) -->
    <VDialog v-model="importOpen" max-width="720" scrollable>
      <VCard>
        <VCardTitle class="d-flex align-center">
          {{ $t('planning.import.title') }}
          <VSpacer />
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="importOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </VCardTitle>
        <VCardText>
          <div v-if="importLoading && !importPreviewData" class="text-center py-6">
            <VProgressCircular indeterminate color="primary" />
          </div>
          <template v-else-if="importPreviewData && importPreviewData.has_presets">
            <p class="text-body-2 mb-2">
              {{ $t('planning.import.intro') }}
            </p>
            <div class="d-flex gap-2 flex-wrap mb-3">
              <VChip size="small" color="success" variant="tonal">
                {{ importPreviewData.summary.new }} {{ $t('planning.import.new') }}
              </VChip>
              <VChip v-if="importPreviewData.summary.existing" size="small" variant="tonal">
                {{ importPreviewData.summary.existing }} {{ $t('planning.import.existing') }}
              </VChip>
              <VChip v-if="importPreviewData.summary.conflicts" size="small" color="warning" variant="tonal">
                {{ importPreviewData.summary.conflicts }} {{ $t('planning.import.conflicts') }}
              </VChip>
            </div>
            <p class="text-caption text-disabled mb-1">
              {{ $t('planning.import.selectHint') }}
            </p>
            <div
              v-for="it in importItems"
              :key="it.type + ':' + it.code"
              class="d-flex align-center gap-2 py-1 border-b"
              data-test="preset-import-row"
            >
              <VCheckbox
                :model-value="importSelected.includes(it.type + ':' + it.code)"
                :disabled="it.status === 'existing'"
                density="compact"
                hide-details
                @update:model-value="toggleImportSel(it.type + ':' + it.code)"
              />
              <div class="flex-grow-1">
                <span class="text-body-2">{{ it.name }}</span>
                <span class="text-caption text-disabled"> · {{ $t(it.group) }}</span>
              </div>
              <VChip size="x-small" :color="it.status === 'new' ? 'success' : it.status === 'conflict' ? 'warning' : undefined" variant="tonal">
                {{ $t('planning.import.status.' + it.status) }}
              </VChip>
            </div>
            <VAlert v-if="importResult" type="success" variant="tonal" class="mt-4" data-test="preset-import-result">
              {{ $t('planning.import.result', { created: (importResult.created || []).length, conflicts: (importResult.conflicts || []).length }) }}
            </VAlert>
          </template>
          <p v-else class="text-disabled py-4">
            {{ $t('planning.import.none') }}
          </p>
        </VCardText>
        <VCardActions v-if="importPreviewData && importPreviewData.has_presets" class="px-6 pb-4">
          <span class="text-caption text-disabled">{{ importSelected.length ? $t('planning.import.selected', { n: importSelected.length }) : $t('planning.import.allItems') }}</span>
          <VSpacer />
          <VBtn
            v-can="'workforce.planning_manage'"
            color="primary"
            :loading="importLoading"
            data-test="preset-import-apply"
            @click="runImport"
          >
            {{ $t('planning.import.import') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- LOT 4A — Ghost de drag (suit le curseur) + indicateur de validité/raison -->
    <Teleport to="body">
      <div
        v-if="drag"
        class="plan-drag-ghost"
        :class="dragValid ? 'plan-drag-ghost--ok' : 'plan-drag-ghost--no'"
        :style="{ top: dragGhost.y + 'px', left: dragGhost.x + 'px', '--gc': drag.color }"
        data-test="drag-ghost"
      >
        <VIcon v-if="dragBusy" icon="tabler-loader-2" size="14" class="plan-drag-ghost__spin" />
        <VIcon v-else :icon="dragValid ? 'tabler-check' : 'tabler-ban'" size="14" />
        <span class="plan-drag-ghost__label">{{ drag.label }}</span>
        <span v-if="dragReason" class="plan-drag-ghost__reason">{{ dragReason }}</span>
      </div>
    </Teleport>

    <!-- LOT 4C.1 — « Déplacer vers » (alternative tactile au drag, toujours disponible sur mobile) -->
    <VDialog
      v-model="moveToOpen"
      max-width="420"
    >
      <VCard v-if="moveToShift">
        <VCardTitle class="pa-4">
          {{ $t('planning.mobile.moveTo') }}
        </VCardTitle>
        <VCardText>
          <AppSelect
            v-model="moveToTarget.date"
            :items="mobileDayItems"
            :label="$t('planning.mobile.targetDay')"
            class="mb-3"
          />
          <AppSelect
            v-model="moveToTarget.employeeId"
            :items="mobileEmployeeOptions"
            :label="$t('planning.mobile.targetEmployee')"
          />
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn variant="outlined" @click="moveToOpen = false">
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn color="primary" data-test="mobile-move-confirm" @click="confirmMoveTo">
            {{ $t('planning.mobile.move') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- LOT 4C.1 — collage mobile : choix du salarié cible sur le jour affiché -->
    <VDialog
      v-model="mobilePasteOpen"
      max-width="420"
    >
      <VCard>
        <VCardTitle class="pa-4">
          {{ $t('planning.copy.pasteHere') }}
        </VCardTitle>
        <VCardText>
          <AppSelect
            v-model="mobilePasteEmp"
            :items="mobileEmployeeOptions"
            :label="$t('planning.mobile.targetEmployee')"
          />
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn variant="outlined" @click="mobilePasteOpen = false">
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn color="primary" :disabled="!mobilePasteEmp" data-test="mobile-paste-confirm" @click="confirmMobilePaste">
            {{ $t('planning.copy.pasteHere') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Copie de semaine (Lot 4B.3-A, ADR-721) : source → semaine courante, salariés, preview, confirmation -->
    <VNavigationDrawer
      v-model="copyWeekOpen"
      class="wf-scroll-drawer"
      temporary
      location="end"
      :width="460"
    >
      <div class="pa-5">
        <div class="d-flex align-center justify-space-between mb-4">
          <h5 class="text-h5">
            {{ $t('planning.copy.copyWeek') }}
          </h5>
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="copyWeekOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </div>

        <AppSelect
          v-model="copyWeekForm.fromOffset"
          :items="[{ title: $t('planning.copy.prevWeek'), value: -1 }, { title: $t('planning.copy.weekBefore2'), value: -2 }]"
          :label="$t('planning.copy.sourceWeek')"
          class="mb-3"
        />
        <AppSelect
          v-model="copyWeekForm.employeeIds"
          :items="employeeItems"
          :label="$t('planning.copy.employeesOptional')"
          multiple
          chips
          closable-chips
          clearable
          class="mb-3"
        />
        <VBtn
          color="secondary"
          variant="tonal"
          block
          class="mb-4"
          :loading="copyWeekBusy"
          data-test="copy-week-preview"
          @click="runCopyWeekPreview"
        >
          {{ $t('planning.copy.previewBtn') }}
        </VBtn>

        <template v-if="copyWeekPreviewData">
          <div class="d-flex gap-3 mb-3">
            <VChip color="success" variant="tonal" size="small">
              {{ $t('planning.bulk.applicable', { n: copyWeekPreviewData.applicable_count }) }}
            </VChip>
            <VChip v-if="copyWeekPreviewData.blocked_count" color="error" variant="tonal" size="small">
              {{ $t('planning.bulk.blocked', { n: copyWeekPreviewData.blocked_count }) }}
            </VChip>
          </div>
          <VAlert
            v-if="copyWeekPreviewData.overstaffing?.overstaffed"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-3"
          >
            {{ $t('planning.overstaffing.title') }} —
            {{ copyWeekPreviewData.overstaffing.impacts.length }}
          </VAlert>
          <VBtn
            color="primary"
            block
            :loading="copyWeekBusy"
            :disabled="!copyWeekPreviewData.applicable_count"
            data-test="copy-week-confirm"
            @click="confirmCopyWeek"
          >
            {{ $t('planning.copy.confirmWeek', { n: copyWeekPreviewData.applicable_count }) }}
          </VBtn>
        </template>
      </div>
    </VNavigationDrawer>

    <!-- Application groupée de modèle (Lot 4B.2, ADR-720) : écran UNIQUE de prévisualisation + confirmation -->
    <VDialog
      v-model="bulkDialog"
      max-width="720"
      scrollable
    >
      <VCard v-if="bulkPreview">
        <VCardTitle class="d-flex align-center gap-2 pa-4">
          <VIcon icon="tabler-layers-subtract" color="primary" />
          {{ $t('planning.bulk.previewTitle', { name: bulkPreview.template_name }) }}
        </VCardTitle>
        <VCardText style="max-block-size: 60vh;">
          <div class="d-flex gap-4 mb-3">
            <VChip color="success" variant="tonal" size="small">
              {{ $t('planning.bulk.applicable', { n: bulkPreview.applicable_count }) }}
            </VChip>
            <VChip v-if="bulkPreview.blocked_count" color="error" variant="tonal" size="small">
              {{ $t('planning.bulk.blocked', { n: bulkPreview.blocked_count }) }}
            </VChip>
          </div>

          <!-- Sureffectif cumulatif projeté sur l'ensemble du lot -->
          <VAlert
            v-if="bulkPreview.overstaffing?.overstaffed"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-3"
            data-test="bulk-overstaffing"
          >
            <div class="font-weight-medium mb-1">
              {{ $t('planning.overstaffing.title') }}
            </div>
            <div
              v-for="imp in bulkPreview.overstaffing.impacts"
              :key="imp.requirement_id + imp.window.start"
              class="text-body-2"
            >
              {{ imp.category_name || imp.label }} · {{ imp.window.start }}–{{ imp.window.end }} :
              {{ $t('planning.overstaffing.counts', { projected: imp.projected, required: imp.required }) }}
            </div>
            <AppTextField
              v-if="bulkNeedsReason"
              v-model="bulkReason"
              :label="$t('planning.overstaffing.reason')"
              type="textarea"
              rows="2"
              class="mt-2"
            />
          </VAlert>

          <VTable density="compact" class="plan-bulk-table">
            <thead>
              <tr>
                <th>{{ $t('planning.columns.employee') }}</th>
                <th>{{ $t('leaves.columns.dates') }}</th>
                <th>{{ $t('planning.filters.status') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(c, i) in bulkPreview.cells"
                :key="i"
              >
                <td>{{ bulkEmpName(c.employee_id) }}</td>
                <td>{{ new Date(c.date + 'T00:00:00').toLocaleDateString(locale) }}</td>
                <td>
                  <VChip
                    :color="c.status === 'applicable' ? 'success' : 'error'"
                    size="x-small"
                    label
                  >
                    {{ c.status === 'applicable' ? $t('planning.bulk.willCreate') : bulkBlockedLabel(c.reason) }}
                  </VChip>
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="bulkDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="bulkLoading"
            :disabled="!bulkApplicableCount || (bulkNeedsReason && !bulkReason.trim())"
            data-test="bulk-confirm"
            @click="confirmBulkApply"
          >
            {{ $t('planning.bulk.confirm', { n: bulkApplicableCount }) }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Contrôle de sureffectif (Lot 4B.1, ADR-719) : warn + confirmation serveur -->
    <VDialog
      v-model="overstaffingDialog"
      max-width="520"
    >
      <VCard v-if="overstaffingInfo">
        <VCardTitle class="d-flex align-center gap-2 pa-4">
          <VIcon icon="tabler-alert-triangle" color="warning" />
          {{ $t('planning.overstaffing.title') }}
        </VCardTitle>
        <VCardText>
          <p class="mb-3">
            {{ $t('planning.overstaffing.intro') }}
          </p>
          <VAlert
            v-for="imp in overstaffingInfo.impacts"
            :key="imp.requirement_id"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-2"
          >
            <div class="font-weight-medium">
              {{ imp.category_name || imp.label || $t('planning.coverage.anyPresence') }}
              · {{ imp.window.start }}–{{ imp.window.end }}
            </div>
            <div class="text-body-2">
              {{ $t('planning.overstaffing.counts', { projected: imp.projected, required: imp.required }) }}
            </div>
          </VAlert>
          <AppTextField
            v-if="overstaffingInfo.requires_reason"
            v-model="overstaffingReason"
            :label="$t('planning.overstaffing.reason')"
            type="textarea"
            rows="2"
            class="mt-2"
            data-test="overstaffing-reason"
          />
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="overstaffingDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="warning"
            :loading="overstaffingBusy"
            :disabled="overstaffingInfo.requires_reason && !overstaffingReason.trim()"
            data-test="overstaffing-confirm"
            @click="confirmOverstaffing"
          >
            {{ $t('planning.overstaffing.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Remplacement guidé (Lot 3 §2, ADR-717) : fenêtre non assurée + candidats scopés -->
    <VNavigationDrawer
      v-model="replacementOpen"
      class="wf-scroll-drawer"
      temporary
      location="end"
      :width="Math.min(420, viewportWidth || 420)"
    >
      <div class="pa-5">
        <div class="d-flex align-center justify-space-between mb-4">
          <h5 class="text-h5">
            {{ $t('planning.replacement.title') }}
          </h5>
          <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="replacementOpen = false">
            <VIcon icon="tabler-x" />
          </VBtn>
        </div>

        <VAlert type="warning" variant="tonal" density="compact" class="mb-4">
          {{ $t('planning.replacement.gapHint') }}
          <span v-if="replacementWindow.start" class="font-weight-medium d-block mt-1">
            {{ timeOfDay(replacementWindow.start) }}–{{ timeOfDay(replacementWindow.end) }}
          </span>
        </VAlert>

        <div v-if="replacementFetching" class="text-center py-6">
          <VProgressCircular indeterminate color="primary" />
        </div>

        <template v-else>
          <p class="text-body-2 text-medium-emphasis mb-2">
            {{ $t('planning.replacement.pickHint') }}
          </p>
          <VList v-if="replacementData.candidates.length" density="compact" class="mb-4" max-height="340" style="overflow-y:auto;">
            <VListItem
              v-for="c in replacementData.candidates"
              :key="c.employee_id"
              :active="replacementTarget === c.employee_id"
              :disabled="c.availability === 'unavailable' || c.availability === 'busy'"
              data-test="replacement-candidate"
              @click="replacementTarget = c.employee_id"
            >
              <template #prepend>
                <VIcon
                  :icon="replacementTarget === c.employee_id ? 'tabler-circle-check-filled' : 'tabler-circle'"
                  :color="replacementTarget === c.employee_id ? 'primary' : 'disabled'"
                  class="me-2"
                />
              </template>
              <VListItemTitle>{{ c.employee_name }}</VListItemTitle>
              <VListItemSubtitle v-if="c.job_role">
                {{ c.job_role }}
              </VListItemSubtitle>
              <template #append>
                <VChip :color="replacementAvailColor(c.availability)" size="x-small" label>
                  {{ $t('planning.availability.' + c.availability) }}
                </VChip>
              </template>
            </VListItem>
          </VList>
          <VAlert v-else type="info" variant="tonal" density="compact" class="mb-4">
            {{ $t('planning.replacement.noCandidate') }}
          </VAlert>

          <div class="d-flex gap-2">
            <VBtn variant="outlined" @click="replacementOpen = false">
              {{ $t('common.cancel') }}
            </VBtn>
            <VSpacer />
            <VBtn
              color="primary"
              :loading="replacementLoading"
              :disabled="!replacementTarget"
              data-test="confirm-replacement"
              @click="confirmReplacement"
            >
              {{ $t('planning.replacement.confirm') }}
            </VBtn>
          </div>
        </template>
      </div>
    </VNavigationDrawer>

    <!-- Confirmation de publication (§3) : aperçu + publication atomique -->
    <VDialog
      v-model="publishDialog"
      max-width="420"
    >
      <VCard>
        <VCardItem>
          <VCardTitle>{{ $t('planning.publishConfirmTitle') }}</VCardTitle>
        </VCardItem>
        <VCardText>
          <p class="mb-3">
            {{ $t('planning.publishConfirmText', { shifts: publishPreview.shifts, employees: publishPreview.employees }) }}
          </p>
          <VAlert
            type="info"
            variant="tonal"
            density="compact"
            class="text-caption"
          >
            {{ $t('planning.publishAtomicHint') }}
          </VAlert>
        </VCardText>
        <VCardText class="d-flex justify-end gap-2 pt-0">
          <VBtn
            variant="outlined"
            :disabled="publishLoading"
            @click="publishDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="success"
            :loading="publishLoading"
            data-test="publish-confirm"
            @click="confirmPublish"
          >
            {{ $t('planning.publish') }}
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- Édition inline d'un besoin de couverture (Lot A) -->
    <VDialog
      v-model="covEdit.open"
      max-width="340"
    >
      <VCard>
        <VCardText>
          <div class="text-body-2 font-weight-medium mb-3">
            {{ covEdit.line?.label }} <span v-if="covEdit.line?.window" class="text-disabled">· {{ covEdit.line.window }}</span>
          </div>
          <AppTextField
            v-model.number="covEdit.headcount"
            :label="$t('planning.coverage.fields.headcount')"
            type="number"
            min="1"
            autofocus
            @keyup.enter="saveCovEdit"
          />
          <div class="d-flex justify-end gap-2 mt-3">
            <VBtn variant="outlined" size="small" @click="covEdit.open = false">
              {{ $t('common.cancel') }}
            </VBtn>
            <VBtn color="primary" size="small" data-test="cov-save" @click="saveCovEdit">
              {{ $t('common.save') }}
            </VBtn>
          </div>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- Day detail — multi-activités (Smart Planning SP1b) -->
    <ActivityDay
      v-model:is-dialog-visible="activityDayOpen"
      :shift="activityDayShift"
      :employee-name="activityDayEmployee"
      @changed="fetchWeekData"
    />

    <!-- Coverage Management Drawer (besoins de personnel) — Smart Planning SP1a -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isCoverageDrawerOpen"
      temporary
      location="end"
      :width="smAndDown ? 340 : 440"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('planning.coverage.manage') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isCoverageDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <p class="text-body-2 text-medium-emphasis mb-4">
          {{ $t('planning.coverage.hint') }}
        </p>

        <!-- Catalogue de catégories de couverture (Lot A) -->
        <div class="text-body-2 font-weight-medium mb-2">
          {{ $t('planning.coverage.categories') }}
        </div>
        <div class="d-flex flex-wrap gap-2 mb-2">
          <VChip
            v-for="c in store.coverageCategories"
            :key="c.id"
            size="small"
            closable
            variant="tonal"
            @click:close="removeCategory(c)"
          >
            <span
              class="legend-dot me-2"
              :style="{ background: c.color || '#8691a8' }"
            />
            {{ c.name }} <span class="text-disabled ms-1">({{ c.code }})</span>
          </VChip>
          <span
            v-if="!store.coverageCategories.length"
            class="text-caption text-disabled"
          >{{ $t('planning.coverage.noCategory') }}</span>
        </div>
        <div class="d-flex gap-2 mb-4">
          <AppTextField
            v-model="newCategory.name"
            :placeholder="$t('planning.coverage.fields.catName')"
            density="compact"
            hide-details
          />
          <AppTextField
            v-model="newCategory.code"
            :placeholder="$t('planning.coverage.fields.catCode')"
            density="compact"
            hide-details
            style="max-inline-size: 110px;"
          />
          <input
            v-model="newCategory.color"
            type="color"
            class="cov-color-input"
            :title="$t('planning.templates.fields.color')"
          >
          <VBtn
            color="primary"
            variant="tonal"
            size="small"
            data-test="cat-add"
            @click="addCategory"
          >
            {{ $t('common.add') }}
          </VBtn>
        </div>
        <VDivider class="mb-4" />

        <!-- Existing requirements -->
        <VList
          v-if="store.coverage.length"
          class="mb-4"
          density="compact"
        >
          <VListItem
            v-for="c in store.coverage"
            :key="c.id"
            :title="coverageTitle(c)"
            :subtitle="coverageWhen(c)"
            data-test="cov-req-item"
          >
            <template #append>
              <VChip
                size="x-small"
                variant="tonal"
                class="me-2"
              >
                {{ $t(`planning.coverage.priorities.${c.priority}`) }}
              </VChip>
              <VBtn
                :aria-label="$t('common.edit')"
                icon
                variant="text"
                size="x-small"
                @click="editCoverage(c)"
              >
                <VIcon
                  icon="tabler-edit"
                  size="16"
                />
              </VBtn>
              <VBtn
                :aria-label="$t('common.delete')"
                :title="$t('common.delete')"
                icon
                variant="text"
                size="x-small"
                color="error"
                @click="removeCoverage(c)"
              >
                <VIcon
                  icon="tabler-trash"
                  size="16"
                />
              </VBtn>
            </template>
          </VListItem>
        </VList>

        <VDivider class="mb-4" />

        <!-- Create / edit form -->
        <VForm @submit.prevent="submitCoverage">
          <VRow>
            <VCol cols="12">
              <VBtnToggle
                v-model="coverageMode"
                mandatory
                density="compact"
                variant="outlined"
                divided
                class="mb-1"
              >
                <VBtn value="recurrent" size="small" data-test="cov-mode-recurrent">
                  {{ $t('planning.coverage.modeRecurrent') }}
                </VBtn>
                <VBtn value="ponctuel" size="small" data-test="cov-mode-ponctuel">
                  {{ $t('planning.coverage.modePonctuel') }}
                </VBtn>
              </VBtnToggle>
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="coverageForm.label"
                :label="$t('planning.coverage.fields.label')"
              />
            </VCol>
            <VCol cols="6">
              <AppSelect
                v-if="coverageMode === 'recurrent'"
                v-model="coverageForm.day_of_week"
                :items="weekdayItems"
                :label="$t('planning.coverage.fields.weekday')"
                data-test="cov-weekday"
              />
              <AppTextField
                v-else
                v-model="coverageForm.date"
                :label="$t('planning.coverage.fields.date')"
                type="date"
                data-test="cov-date"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model.number="coverageForm.headcount"
                :label="$t('planning.coverage.fields.headcount')"
                type="number"
                min="1"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="coverageForm.start_time"
                :label="$t('planning.coverage.fields.startTime')"
                type="time"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="coverageForm.end_time"
                :label="$t('planning.coverage.fields.endTime')"
                type="time"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="coverageForm.coverage_category_id"
                :items="coverageCategoryItems"
                :label="$t('planning.coverage.fields.category')"
                :hint="$t('planning.coverage.fields.categoryHint')"
                persistent-hint
                clearable
              />
            </VCol>
            <VCol cols="6">
              <AppSelect
                v-model="coverageForm.department_id"
                :items="departmentItems"
                :label="$t('planning.coverage.fields.department')"
                clearable
              />
            </VCol>
            <VCol cols="6">
              <AppSelect
                v-model="coverageForm.priority"
                :items="priorityItems"
                :label="$t('planning.coverage.fields.priority')"
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  v-if="editingCoverage"
                  variant="outlined"
                  @click="resetCoverageForm"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  data-test="coverage-submit"
                  :loading="coverageFormLoading"
                >
                  {{ editingCoverage ? $t('common.save') : $t('common.add') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Location Create/Edit Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isLocationDrawerOpen"
      temporary
      location="end"
      :width="drawerWidth"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ isLocationEditMode ? $t('planning.locations.editLocation') : $t('planning.locations.newLocation') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isLocationDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>

      <VDivider />

      <div class="pa-4">
        <VForm @submit.prevent="submitLocation">
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="locationFormData.name"
                :label="$t('planning.locations.fields.name')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="locationFormData.type"
                :items="locationTypeOptions"
                :label="$t('planning.locations.fields.type')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol
              v-if="locationFormData.type === 'client_site'"
              cols="12"
            >
              <AppTextField
                v-model="locationFormData.client_name"
                :label="$t('planning.locations.fields.clientName')"
              />
            </VCol>
            <VCol
              v-if="locationFormData.type === 'client_site'"
              cols="12"
            >
              <AppTextField
                v-model="locationFormData.client_reference"
                :label="$t('planning.locations.fields.clientReference')"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="locationFormData.address"
                :label="$t('planning.locations.fields.address')"
                type="textarea"
                rows="2"
              />
            </VCol>
            <!-- ADR-870 — contrôle de zone (géolocalisation proportionnée) + QR du site -->
            <template v-if="isLocationEditMode">
              <VCol cols="6">
                <AppTextField
                  v-model.number="locationFormData.latitude"
                  type="number"
                  step="0.0001"
                  :label="$t('planning.locations.fields.latitude')"
                />
              </VCol>
              <VCol cols="6">
                <AppTextField
                  v-model.number="locationFormData.longitude"
                  type="number"
                  step="0.0001"
                  :label="$t('planning.locations.fields.longitude')"
                />
              </VCol>
              <VCol cols="12">
                <AppTextField
                  v-model.number="locationFormData.geo_radius_m"
                  type="number"
                  :label="$t('planning.locations.fields.radius')"
                  :hint="$t('planning.locations.fields.radiusHint')"
                  persistent-hint
                />
              </VCol>
              <VCol cols="12">
                <VBtn
                  variant="tonal"
                  prepend-icon="tabler-qrcode"
                  :loading="siteQrLoading"
                  data-test="site-qr-generate"
                  @click="generateSiteQr"
                >
                  {{ siteQr ? $t('planning.locations.qrRegenerate') : $t('planning.locations.qrGenerate') }}
                </VBtn>
                <div
                  v-if="siteQr"
                  class="mt-3 d-flex flex-column align-center gap-2"
                  data-test="site-qr"
                >
                  <AppQrCode
                    :value="siteQr.url"
                    :size="180"
                  />
                  <span class="text-caption text-medium-emphasis text-center">{{ $t('planning.locations.qrHint') }}</span>
                </div>
              </VCol>
            </template>
            <VCol cols="12">
              <AppTextField
                v-model="locationFormData.timezone"
                :label="$t('planning.locations.fields.timezone')"
                :hint="$t('planning.locations.fields.timezoneHint')"
                persistent-hint
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="isLocationDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  :loading="locationFormLoading"
                >
                  {{ isLocationEditMode ? $t('common.save') : $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Delete Shift Dialog -->
    <VDialog
      v-model="deleteShiftDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('planning.deleteShift.title') }}
        </VCardTitle>
        <VCardText>
          {{ $t('planning.deleteShift.text') }}
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="deleteShiftDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            @click="confirmDeleteShift"
          >
            {{ $t('common.delete') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Cancel Shift Dialog -->
    <VDialog
      v-model="cancelShiftDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('planning.cancelShift.title') }}
        </VCardTitle>
        <VCardText>
          <p class="mb-4">
            {{ $t('planning.cancelShift.text') }}
          </p>
          <AppTextField
            v-model="cancelReason"
            :label="$t('planning.cancelShift.reason')"
            type="textarea"
            rows="2"
          />
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="cancelShiftDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            @click="confirmCancelShift"
          >
            {{ $t('common.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Delete Template Dialog -->
    <VDialog
      v-model="deleteTemplateDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('planning.templates.deleteTitle') }}
        </VCardTitle>
        <VCardText>
          {{ $t('planning.templates.deleteText', { name: deleteTemplateTarget?.name }) }}
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="deleteTemplateDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            @click="confirmDeleteTemplate"
          >
            {{ $t('common.delete') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Delete Location Dialog -->
    <VDialog
      v-model="deleteLocationDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('planning.locations.deleteTitle') }}
        </VCardTitle>
        <VCardText>
          {{ $t('planning.locations.deleteText', { name: deleteLocationTarget?.name }) }}
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="deleteLocationDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            @click="confirmDeleteLocation"
          >
            {{ $t('common.delete') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ADR-869 — modification concurrente : « la sienne / la mienne », jamais d'écrasement silencieux -->
    <ConflictResolver
      v-model="conflictOpen"
      :rows="conflict?.rows || []"
      :at="conflict?.updatedAt || ''"
      data-test="planning-conflict"
      @resolve="onConflictResolved"
    />
  </div>
</template>

<style lang="scss" scoped>
.legend-dot {
  display: inline-block;
  inline-size: 10px;
  block-size: 10px;
  border-radius: 50%;
}

// ── M6.C — « Préparer ma semaine » (cartes de point de départ) + picker rapide ──
.plan-prepare-card {
  inline-size: 100%;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
  background: rgb(var(--v-theme-surface));
  cursor: pointer;
  transition: border-color 0.12s ease, background 0.12s ease;

  &:hover {
    border-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.04);
  }
}
.plan-quickpick__dot {
  display: inline-block;
  inline-size: 10px;
  block-size: 10px;
  border-radius: 3px;
  margin-inline-end: 10px;
}

// ── M6.B (ADR-730) — Barre d'outils compacte du calendrier ──
.plan-toolbar {
  row-gap: 8px;
}
.plan-toolbar__search {
  // ADR-822 : le libellé « Rechercher un collaborateur » était tronqué (« Recherch »).
  flex: 0 1 240px;
  min-inline-size: 200px;
}
.plan-week-label {
  min-inline-size: 150px;
  text-align: center;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}

// ── M6.B — Grille hebdomadaire D1 : en-tête + colonne collaborateur figés, densité, groupes ──
.planning-grid-wrap {
  overflow: auto;
  max-block-size: calc(100vh - 290px);
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.planning-grid {
  // Densité : hauteur de ligne + padding pilotés par une variable (toggle compact/confortable).
  --cell-pad-y: 6px;
  --row-min-h: 56px;

  border-collapse: separate;
  border-spacing: 0;

  &.planning-grid--compact {
    --cell-pad-y: 2px;
    --row-min-h: 38px;
  }

  // En-tête des jours figé en haut.
  thead tr.day-header th {
    position: sticky;
    inset-block-start: 0;
    z-index: 3;
    background: rgb(var(--v-theme-surface));
    box-shadow: inset 0 -1px 0 rgba(var(--v-border-color), var(--v-border-opacity));
  }
  thead tr.day-header th:first-child {
    z-index: 4;
    inset-inline-start: 0;
    min-inline-size: 224px;
    text-align: start;
    font-size: 0.7rem;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: rgba(var(--v-theme-on-surface), 0.6);
  }

  // Colonne collaborateur figée (cellules du corps).
  tbody td:first-child,
  .plan-emp-col {
    position: sticky;
    inset-inline-start: 0;
    z-index: 2;
    background: rgb(var(--v-theme-surface));
    box-shadow: inset -1px 0 0 rgba(var(--v-border-color), var(--v-border-opacity));
  }
  .coverage-row th:first-child {
    position: sticky;
    inset-inline-start: 0;
    z-index: 1;
    background: rgb(var(--v-theme-surface));
  }

  // En-tête de jour : nom discret + date proéminente, pastille « aujourd'hui », teinte week-end.
  .planning-day-head {
    min-inline-size: 134px;
    padding-block: 7px 9px;
  }
  .planning-day-head__name {
    font-size: 0.68rem;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: rgba(var(--v-theme-on-surface), 0.55);
  }
  .planning-day-head__date {
    margin-block-start: 2px;
    font-size: 1.05rem;
    font-weight: 700;
    line-height: 1.25;
    font-variant-numeric: tabular-nums;
  }
  .planning-day-head--today .planning-day-head__date {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-inline-size: 26px;
    block-size: 26px;
    border-radius: 50%;
    background: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
  }
  .planning-day-head--weekend {
    background: rgba(var(--v-theme-on-surface), 0.025);
  }

  // Ligne collaborateur.
  .plan-emp-cell {
    padding-block: var(--cell-pad-y) !important;
    vertical-align: middle;
  }
  .plan-emp-name {
    font-size: 0.86rem;
    line-height: 1.25;
  }
  .plan-emp-meta { line-height: 1.1; }
  .plan-emp-row:hover td { background-color: rgba(var(--v-theme-on-surface), 0.03); }

  // En-tête de groupe (équipe) repliable.
  .plan-group-row th.plan-group-cell {
    position: sticky;
    inset-inline-start: 0;
    z-index: 2;
    padding: 6px 14px;
    cursor: pointer;
    background: rgba(var(--v-theme-primary), 0.07);
    box-shadow: inset 0 -1px 0 rgba(var(--v-border-color), var(--v-border-opacity));
    user-select: none;
  }
  .plan-group-row:hover th.plan-group-cell { background: rgba(var(--v-theme-primary), 0.12); }

  .planning-cell {
    cursor: pointer;
    vertical-align: top;
    padding: var(--cell-pad-y) 5px !important;
    min-inline-size: 134px;
    block-size: var(--row-min-h);
    border-inline-end: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.5));
    // M6.B — dégage la cellule de l'en-tête de jour figé lors du scrollIntoView (clic fiable, clavier/e2e).
    scroll-margin-block-start: 80px;

    &:hover { background-color: rgba(var(--v-theme-on-surface), 0.045); }
  }
  .planning-cell--weekend { background-color: rgba(var(--v-theme-on-surface), 0.016); }

  .coverage-row th {
    padding-block: 3px;
    border-block-end: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.5));
    white-space: nowrap;
  }
  .coverage-row.coverage-toggle th {
    background: rgba(var(--v-theme-on-surface), 0.02);
  }

  tbody tr:first-child td { scroll-margin-block-start: 60px; }

  // M6.B — le « + » (création) ne capte PAS le clic : la cellule (onCellClick) gère création ET
  // sélection (Ctrl/Shift) → plus d'interception du centre. Le bouton « coller » reste cliquable.
  .planning-add-btn { opacity: 0; transition: opacity 0.15s ease; pointer-events: none; }
  .planning-add-btn[data-test="paste-cell"] { pointer-events: auto; }
  .planning-cell:hover .planning-add-btn { opacity: 1; }

  .bg-light { background-color: rgba(var(--v-theme-primary), 0.06); }
}

// ── Pill de shift : couleur du modèle en liseré + fond teinté, lisible, états clairs ──
.plan-shift {
  position: relative;
  display: flex;
  align-items: center;
  gap: 2px;
  inline-size: 100%; // §2 : le bloc occupe toute la largeur utile de la cellule
  margin-block-end: 3px;

  &__check {
    flex: 0 0 auto;
    opacity: 0;
    margin: 0 !important;
    transform: scale(0.8);
    transition: opacity 0.12s ease;
    :deep(.v-selection-control) { min-block-size: 0; }
  }

  &:hover &__check,
  .v-selection-control--dirty &__check { opacity: 1; }

  &__body {
    flex: 1 1 auto;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 4px;
    min-inline-size: 0;
    padding: 2px 7px;
    border-radius: 6px;
    border-inline-start: 3px solid var(--sc);
    background: color-mix(in srgb, var(--sc) 14%, transparent);
    color: rgb(var(--v-theme-on-surface));
    font-size: 0.74rem;
    font-weight: 600;
    line-height: 1.3;
    cursor: pointer;
    text-align: start;
    transition: background 0.12s ease;

    &:hover { background: color-mix(in srgb, var(--sc) 24%, transparent); }
  }

  &__time {
    display: flex;
    align-items: center;
    gap: 3px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }
  &__night { opacity: 0.75; }
  &__loc {
    display: inline-flex;
    align-items: center;
    gap: 1px;
    margin-inline-start: auto;
    max-inline-size: 70px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    opacity: 0.72;
    font-size: 0.64rem;
    font-weight: 500;
  }

  // Bloc métier (Skello-like) : nom de poste d'abord, horaires ensuite.
  &__body--block {
    flex-direction: column;
    align-items: stretch;
    gap: 1px;
    padding: 3px 7px;
  }
  &__poste {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 4px;
    font-size: 0.74rem;
    font-weight: 700;
    line-height: 1.2;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    text-transform: uppercase;
    letter-spacing: 0.01em;
  }
  &__body--block &__time { font-size: 0.68rem; font-weight: 500; opacity: 0.85; }

  &__badge {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-inline-size: 16px;
    block-size: 16px;
    padding-inline: 4px;
    border-radius: 8px;
    background: var(--sc);
    color: #fff;
    font-size: 0.62rem;
    font-weight: 700;
  }

  &__menu {
    flex: 0 0 auto;
    opacity: 0;
    transition: opacity 0.12s ease;
  }

  &:hover &__menu { opacity: 0.85; }

  &--published &__body { font-weight: 700; }
  &--cancelled &__body { text-decoration: line-through; opacity: 0.55; }
}

// Chip « par postes » : collaborateur affecté à une catégorie un jour donné.
.plan-post-chip {
  display: flex;
  align-items: center;
  gap: 5px;
  inline-size: 100%;
  padding: 2px 6px;
  border-radius: 6px;
  border-inline-start: 3px solid var(--sc);
  background: color-mix(in srgb, var(--sc) 12%, transparent);
  font-size: 0.72rem;
  font-weight: 600;
  cursor: pointer;
  text-align: start;

  &:hover { background: color-mix(in srgb, var(--sc) 22%, transparent); }
  &__name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
}

.cov-color-input {
  inline-size: 38px;
  block-size: 38px;
  padding: 2px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  background: transparent;
  cursor: pointer;
}
// Bouton « + » des cellules de couverture : TOUJOURS visible (identifiable sans survol, §3).
.planning-grid .cov-add-btn { opacity: 0.5; transition: opacity 0.12s ease; }
.planning-grid .coverage-row th:hover .cov-add-btn,
.planning-grid .cov-add-btn:hover,
.planning-grid .cov-add-btn:focus-visible { opacity: 1; }

// ── LOT 4A — Palette de modèles ──
// Épinglée en haut (§2 « immédiatement accessible ») : reste atteignable pour glisser vers n'importe
// quelle ligne, même quand la grille défile.
.plan-palette {
  position: sticky;
  inset-block-start: 0;
  z-index: 6;
  background: rgb(var(--v-theme-surface));
}
.plan-palette__strip {
  // M6.B — une seule rangée scrollable horizontalement : ne mange plus l'espace vertical de la grille.
  display: flex;
  flex-wrap: nowrap;
  gap: 8px;
  overflow-x: auto;
  padding-block-end: 4px;
}
.plan-palette__card {
  position: relative;
  flex: 0 0 auto;
  inline-size: 158px;
  padding: 8px 10px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-inline-start: 3px solid var(--tc);
  border-radius: 8px;
  cursor: grab;
  user-select: none;
  background: rgb(var(--v-theme-surface));
  transition: box-shadow 0.12s ease, transform 0.06s ease;
}
.plan-palette__card:hover { box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1); }
.plan-palette__card:active { cursor: grabbing; }
.plan-palette__card--armed { box-shadow: 0 0 0 2px rgb(var(--v-theme-primary)); }
.plan-palette__name { font-weight: 600; font-size: 0.82rem; }
.plan-palette__meta { font-size: 0.78rem; font-variant-numeric: tabular-nums; }
.plan-palette__fav { cursor: pointer; }

// ── Cellules cibles pendant le drag ──
.plan-cell--drop-ok { outline: 2px dashed rgb(var(--v-theme-success)); outline-offset: -2px; background: rgba(var(--v-theme-success), 0.08) !important; }
.plan-cell--drop-no { outline: 2px dashed rgb(var(--v-theme-error)); outline-offset: -2px; background: rgba(var(--v-theme-error), 0.07) !important; }

// ── LOT 4C.1 — cibles tactiles confortables (menu d'action par shift mobile) ──
.plan-mobile-actions { min-inline-size: 40px; min-block-size: 40px; }

// ── Cellules sélectionnées (multi-sélection 4B.2) ──
.plan-cell--selected { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: -2px; background: rgba(var(--v-theme-primary), 0.10) !important; }
// M6.B — non sticky au niveau page : la grille a son propre scroll interne, donc la barre reste visible
// au-dessus de la grille sans flotter par-dessus les cellules (sinon elle intercepte les clics de sélection).
.plan-selbar {
  background: rgba(var(--v-theme-primary), 0.06);
  border-block-end: 1px solid rgba(var(--v-theme-primary), 0.25);
}

// ── Blocs shift : brouillon déplaçable / publié verrouillé ──
.plan-shift--draggable .plan-shift__body { cursor: grab; }
.plan-shift--dragging { opacity: 0.4; }
.plan-shift__lock { margin-inline-end: 2px; opacity: 0.6; }

// Pendant un drag global : curseur + pas de sélection de texte.
:global(body.plan-dragging) { cursor: grabbing !important; user-select: none !important; }

// ── Ghost suivant le curseur ──
:global(.plan-drag-ghost) {
  position: fixed;
  z-index: 3000;
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 5px 10px;
  border-radius: 7px;
  font-size: 0.78rem;
  font-weight: 600;
  color: #fff;
  pointer-events: none;
  transform: translate(10px, 10px);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25);
  border-inline-start: 4px solid var(--gc);
}
:global(.plan-drag-ghost--ok) { background: rgb(var(--v-theme-success)); }
:global(.plan-drag-ghost--no) { background: rgb(var(--v-theme-error)); }
:global(.plan-drag-ghost__reason) { font-weight: 400; opacity: 0.9; }
:global(.plan-drag-ghost__spin) { animation: plan-spin 0.8s linear infinite; }
@keyframes plan-spin { to { transform: rotate(360deg); } }

// ── ADR-882 — refonte visuelle de la grille (Leezr 5.0 / Vuetify, aucun second design system) ──
// Blocs de créneau pleins et lisibles (heure d'abord, poste ensuite), brouillon en pointillés, charge de la semaine
// par collaborateur, totaux par jour, absences en bande hachurée, colonne « aujourd'hui » marquée.
.planning-grid {
  border-collapse: separate;
  border-spacing: 0;
  td.planning-cell { vertical-align: top; padding: 6px 5px; min-block-size: 58px; }
  td.planning-cell.bg-light { background: rgba(var(--v-theme-primary), 0.05); }
  td.planning-cell--weekend { background: rgba(var(--v-theme-on-surface), 0.025); }
  td.plan-emp-cell { position: sticky; inset-inline-start: 0; z-index: 2; background: rgb(var(--v-theme-surface)); box-shadow: 1px 0 0 rgba(var(--v-border-color), var(--v-border-opacity)); padding-block: 8px; }
  tr.plan-emp-row:hover td { background-color: rgba(var(--v-theme-on-surface), 0.018); }
}
.planning-day-head__total { font-size: 0.68rem; font-weight: 500; opacity: 0.7; display: flex; justify-content: center; align-items: center; gap: 2px; margin-block-start: 4px; white-space: nowrap; inline-size: 100%; }
.plan-emp-avatar { background: hsl(var(--hue) 70% 92%) !important; color: hsl(var(--hue) 55% 35%) !important; }
.v-theme--dark .plan-emp-avatar { background: hsl(var(--hue) 35% 24%) !important; color: hsl(var(--hue) 70% 80%) !important; }
.plan-emp-load { display: flex; align-items: center; gap: 6px; margin-block-start: 3px; }
.plan-emp-load__bar { position: relative; inline-size: 64px; block-size: 4px; border-radius: 4px; background: rgba(var(--v-theme-on-surface), 0.1); overflow: hidden; }
.plan-emp-load__bar > span { position: absolute; inset-block: 0; inset-inline-start: 0; border-radius: 4px; background: rgb(var(--v-theme-success)); }
.plan-emp-load--over .plan-emp-load__bar > span { background: rgb(var(--v-theme-error)); }
.plan-emp-load__txt { font-size: 0.68rem; font-variant-numeric: tabular-nums; opacity: 0.75; }
.plan-emp-load--over .plan-emp-load__txt { color: rgb(var(--v-theme-error)); opacity: 1; }
.plan-emp-nocontract { display: inline-block; margin-block-start: 3px; padding: 0 6px; border-radius: 4px; font-size: 0.64rem; background: rgba(var(--v-theme-warning), 0.14); color: rgb(var(--v-theme-warning)); }
.plan-shift {
  &__body--block {
    padding: 5px 8px !important;
    border-radius: 8px !important;
    border-inline-start: 0 !important;
    background: color-mix(in srgb, var(--sc) 20%, rgb(var(--v-theme-surface))) !important;
    box-shadow: inset 3px 0 0 var(--sc), 0 1px 2px rgba(0, 0, 0, 0.06);
    gap: 2px !important;
    &:hover { background: color-mix(in srgb, var(--sc) 30%, rgb(var(--v-theme-surface))) !important; transform: translateY(-1px); }
  }
  &__body--block &__time { order: 0; font-size: 0.76rem; font-weight: 700; overflow: hidden; text-overflow: ellipsis; }
  &__body--block &__poste { order: 1; font-size: 0.68rem; font-weight: 500; opacity: 0.8; text-transform: none; }
  &--draft &__body--block { background: color-mix(in srgb, var(--sc) 8%, rgb(var(--v-theme-surface))) !important; box-shadow: none; border: 1.5px dashed var(--sc); }
}
.plan-absence {
  inline-size: 100%;
  justify-content: flex-start;
  background-image: repeating-linear-gradient(135deg, rgba(255, 255, 255, 0.18) 0 6px, transparent 6px 12px) !important;
}
// ADR-882 — the selection box and the menu overlay the block (they no longer steal its width; shown on hover / focus)
.plan-shift { position: relative; }
.plan-shift .plan-shift__check { position: absolute; inset-block-start: -8px; inset-inline-start: -8px; z-index: 2; }
.plan-shift .plan-shift__menu { position: absolute; inset-block-start: 1px; inset-inline-end: 1px; z-index: 2; opacity: 0; transition: opacity 0.12s ease; block-size: 22px !important; inline-size: 22px !important; }
.plan-shift:hover .plan-shift__menu, .plan-shift .plan-shift__menu:focus-visible { opacity: 1; }
.plan-shift .plan-shift__body--block { inline-size: 100%; }
// ADR-884 — vue « Par postes »
.plan-post-row__head { min-inline-size: 200px; }
.plan-post-cell { vertical-align: top; }
.plan-post-cell__total { font-size: 0.66rem; font-weight: 600; color: rgba(var(--v-theme-on-surface), 0.55); text-align: start; }
.plan-post-cell__empty { display: block; text-align: center; color: rgba(var(--v-theme-on-surface), 0.25); padding-block: 10px; }
.plan-post-card {
  display: flex; flex-direction: column; align-items: stretch; gap: 2px; inline-size: 100%; padding: 4px 7px; border-radius: 8px;
  background: color-mix(in srgb, var(--sc) 14%, rgb(var(--v-theme-surface))); border-inline-start: 3px solid var(--sc);
  text-align: start; cursor: pointer; transition: transform 0.1s ease, box-shadow 0.1s ease;
  &:hover { box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12); transform: translateY(-1px); }
  &:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 1px; }
  &--draft { background: color-mix(in srgb, var(--sc) 6%, rgb(var(--v-theme-surface))); border: 1px dashed var(--sc); border-inline-start-width: 3px; }
  &__time { font-size: 0.74rem; font-weight: 700; }
  &__who { display: flex; align-items: center; gap: 4px; min-inline-size: 0; font-size: 0.7rem; color: rgba(var(--v-theme-on-surface), 0.75); }
  &__name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
}
</style>
