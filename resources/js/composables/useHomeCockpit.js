// R2.3 LEEZR ONE — the company home's data : ONLY the canonical sources (FRAMING.md §1), each loaded when its module is
// active and the viewer holds its permission (no forbidden request), each refreshed IN PLACE by its own domain events
// (useLiveRefresh, Q6 : a targeted refresh, never the whole home). No source → no request, no figure.
import { useAuthStore } from '@/core/stores/auth'
import { useDecisionsStore } from '@/core/stores/decisions'
import { useCompanySettingsStore } from '@/modules/company/settings/settings.store'
import { useCan } from '@/composables/useCan'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import { live } from '@/core/live/liveClient'
import { $api } from '@/utils/api'
import { coverageOf, dayCells, hasPrioritySource, priorityRows, showOffer, todoCount } from '@/core/home/companyHome'

/** the company's calendar day (its market's time zone), never the browser's */
const dayIn = timeZone => {
  try { return new Intl.DateTimeFormat('en-CA', { timeZone: timeZone || undefined, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date()) }
  catch { return new Intl.DateTimeFormat('en-CA').format(new Date()) }
}

const clock = () => new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit' }).format(new Date())

export function useHomeCockpit({ setupElsewhere = () => false } = {}) {
  const auth = useAuthStore()
  const decisions = useDecisionsStore()
  const settings = useCompanySettingsStore()
  const { can, canModule } = useCan()

  const modules = computed(() => ({ 'workforce': canModule('workforce'), 'logistics_shipments': canModule('logistics_shipments'), 'workforce_planning': canModule('workforce_planning') }))
  const prio = reactive({ state: 'loading', items: [], unavailable: [], sources: null })
  const cells = computed(() => dayCells({ modules: modules.value, can, sources: prio.sources }))
  const showPriorities = computed(() => hasPrioritySource({ sources: prio.sources }) !== false) // Q1 : no source → no block
  const has = key => cells.value.some(c => c.key === key)
  const timeZone = computed(() => auth.currentCompany?.market?.timezone || null)

  const cockpit = reactive({ state: 'idle', data: null })
  const coverage = reactive({ state: 'idle', today: null })
  const shipments = reactive({ state: 'idle', today: null, inTransit: null, departures: [] })
  const updatedAt = ref(null)
  const stamp = () => { updatedAt.value = clock() }

  async function loadPriorities() {
    if (prio.state !== 'ready') prio.state = 'loading'
    try {
      const data = await $api('/dashboard/priorities')

      prio.items = data.priorities ?? []
      prio.unavailable = data.unavailable ?? []
      prio.sources = Array.isArray(data.sources) ? data.sources : null
      prio.state = 'ready'
      stamp()
    }
    catch { prio.state = 'error' }
  }

  async function loadCockpit() {
    if (!has('active')) return
    if (!cockpit.data) cockpit.state = 'loading'
    try { cockpit.data = await $api('/workforce/cockpit', { query: { view: 'summary' } }); cockpit.state = 'ready'; stamp() }
    catch { cockpit.state = 'error' }
  }

  async function loadCoverage() {
    if (!has('coverage')) return
    const day = dayIn(timeZone.value)
    if (!coverage.today) coverage.state = 'loading'
    try {
      const data = await $api('/workforce/planning/coverage/summary', { query: { from: day, to: day } })

      coverage.today = coverageOf(data?.daily?.[day]) ?? { pct: null, gap: 0 }
      coverage.state = 'ready'
      stamp()
    }
    catch { coverage.state = 'error' }
  }

  async function loadShipments() {
    if (!has('shipments')) return
    if (shipments.today === null) shipments.state = 'loading'
    try {
      const r = await $api('/dashboard/widgets/data', { method: 'POST', body: { widgets: [{ key: 'shipments.today' }, { key: 'shipments.in_transit' }] } })
      // each result carries the widget's resolution ({ key, scope, data })
      const by = Object.fromEntries((r.results || []).map(x => [x.key, x.error ? { error: x.error } : (x.data?.data ?? x.data)]))
      if (!by['shipments.today'] || by['shipments.today'].error) throw new Error('shipments')
      shipments.today = by['shipments.today'].count ?? 0
      shipments.departures = by['shipments.today'].departures ?? []
      shipments.inTransit = by['shipments.in_transit']?.error ? null : (by['shipments.in_transit']?.count ?? null)
      shipments.state = 'ready'
      stamp()
    }
    catch { shipments.state = 'error' }
  }

  // the offer reads the company's seats only for whoever manages the billing (never a request otherwise)
  const canBilling = computed(() => can('billing.manage'))
  async function loadQuota() {
    if (canBilling.value && !settings.company) await settings.fetchCompany().catch(() => {})
  }

  const load = () => Promise.allSettled([loadPriorities(), loadCockpit(), loadCoverage(), loadShipments(), loadQuota(), decisions.load()])

  onMounted(() => {
    decisions.ensure(auth.currentCompanyId)
    loadPriorities()
    loadCockpit()
    loadCoverage()
    loadShipments()
    loadQuota()
  })

  // Q6 — each source refreshes on ITS events only (the decisions store follows its own)
  useLiveRefresh(['presence.', 'request.', 'leave', 'timesheet', 'document', 'contract', 'shift', 'employee.', 'role', 'shipment.'], loadPriorities, { delay: 800 })
  useLiveRefresh(['time.', 'leave', 'shift', 'employee.', 'presence.'], loadCockpit, { delay: 600 })
  useLiveRefresh(['shift', 'leave'], loadCoverage, { delay: 800 })
  useLiveRefresh(['shipment.'], loadShipments, { delay: 600 })

  const rows = computed(() => priorityRows({ priorities: prio.items, decisions: { items: decisions.items, counts: decisions.counts }, setupElsewhere: setupElsewhere() }))
  const todo = computed(() => todoCount({ decisionsTotal: decisions.total, decisionCounts: decisions.counts, priorities: prio.items, setupElsewhere: setupElsewhere() }))
  const todoState = computed(() => (prio.state === 'error' || decisions.state === 'error' ? 'error' : prio.state === 'ready' && decisions.state === 'ready' ? 'ready' : 'loading'))
  const offer = computed(() => (showOffer({ can, memberQuota: settings.company?.member_quota, suspended: auth.isCompanySuspended }) ? settings.company.member_quota : null))

  return {
    cells, showPriorities, prio, cockpit, coverage, shipments, decisions, rows, todo, todoState, offer, updatedAt, timeZone,
    liveStatus: computed(() => live.state.status),
    load, loadPriorities, loadCockpit, loadCoverage, loadShipments,
  }
}
