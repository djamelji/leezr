// R2.3 LEEZR ONE — Company home (cockpit) : the pure rules of what is shown, decided from the server's answers and the
// viewer's REAL rights (modules + permissions, synchronous). No figure is invented : a block without an active and
// permitted source is not rendered (CONTRATS-ACCUEIL D3 n° 4). Contract : docs/bmad/product-completion/R2-leezr-one/R2.3/FRAMING.md.

/** decisions ranked with the urgencies (a missing person, hours to decide, …) — same list as « À décider » */
export const URGENT_DECISIONS = ['presence_incident', 'payroll_hours_to_decide', 'convention_incompatible', 'time_correction']

/** one-off setup decisions / priorities : last, grouped */
export const SETUP_DECISIONS = ['absence_policy', 'access']
export const SETUP_PRIORITIES = ['documents_requirements']

/** the most rows shown before « Tout afficher » (progressive disclosure) */
export const PRIORITY_ROWS = 4

/**
 * Q1 (DECISIONS.md) — the sources of « Vos priorités » / « À traiter » : the SAME gates as the server's providers
 * (HomePriorityProvider + DecisionProvider, each only for an active module). A viewer holding none of them has no
 * source : the block is not rendered (never an empty card for a right the viewer does not have) ; a viewer holding one
 * keeps the block and its real « nothing to do » state. `null` = a Core source (no module to activate).
 */
const PRIORITY_SOURCES = [
  { permission: 'workforce.view', module: 'workforce' },
  { permission: 'workforce.timesheet_approve', module: 'workforce' },
  { permission: 'workforce.timesheet_approve_team', module: 'workforce' },
  { permission: 'workforce.expenses_approve', module: 'workforce' },
  { permission: 'workforce.time_manage', module: 'workforce' },
  { permission: 'workforce.manage', module: 'workforce' },
  { permission: 'workforce.leave_approve', module: 'workforce_leave' },
  { permission: 'workforce.leave_manage', module: 'workforce_leave' },
  { permission: 'workforce.planning_view', module: 'workforce_planning' },
  { permission: 'workforce.planning_publish', module: 'workforce_planning' },
  { permission: 'workforce.planning_publish_team', module: 'workforce_planning' },
  { permission: 'workforce.contracts', module: 'workforce_contract' },
  { permission: 'workforce.payroll_validate', module: 'workforce_payroll' },
  { permission: 'shipments.view', module: 'logistics_shipments' },
  { permission: 'documents.view', module: null },
  { permission: 'documents.manage', module: null },
  { permission: 'roles.manage', module: null },
]

/** the modules the sources above depend on (read by the composable, synchronous) */
export const PRIORITY_MODULES = [...new Set(PRIORITY_SOURCES.map(s => s.module).filter(Boolean))]

/** does the viewer hold at least one source of priorities / decisions ? (no network) */
export function hasPrioritySource({ modules = {}, can = () => false } = {}) {
  return PRIORITY_SOURCES.some(s => (s.module === null || !!modules[s.module]) && can(s.permission))
}

/**
 * « Votre journée » : the cells, in the sketch order, decided WITHOUT network (so the skeleton has the final shape).
 * @param {{ modules: Record<string, boolean>, can: (p: string) => boolean, coverageScoped?: boolean }} ctx
 * @returns {{ key: string }[]}
 */
export function dayCells({ modules = {}, can = () => false, coverageScoped = true } = {}) {
  const active = !!modules.workforce && can('workforce.view')
  const shipments = !!modules.logistics_shipments && can('shipments.view')
  const coverage = !!modules.workforce_planning && can('workforce.planning_view') && coverageScoped
  const todo = active || shipments || coverage || hasPrioritySource({ modules, can })

  return [
    active && { key: 'active' },
    shipments && { key: 'shipments' },
    todo && { key: 'todo' },
    coverage && { key: 'coverage' },
  ].filter(Boolean)
}

/** « À traiter » of the day band : ONE counting rule (decisions + priorities), the setup the start-up card shows not twice */
export function todoCount({ decisionsTotal = 0, decisionCounts = {}, priorities = [], setupElsewhere = false } = {}) {
  const kept = priorities.filter(p => !(setupElsewhere && SETUP_PRIORITIES.includes(p.key)))
  const setupDecided = setupElsewhere ? SETUP_DECISIONS.reduce((n, k) => n + (decisionCounts[k] || 0), 0) : 0

  const urgent = kept.filter(p => p.severity === 'error').reduce((n, p) => n + (p.count || 0), 0)
    + URGENT_DECISIONS.reduce((n, k) => n + (decisionCounts[k] || 0), 0)

  return { total: Math.max(0, decisionsTotal - setupDecided) + kept.reduce((n, p) => n + (p.count || 0), 0), urgent }
}

const rankOf = row => row.rank

/**
 * « Vos priorités » : ONE list, urgencies → decisions → deadlines and signals → setup ; one action per row.
 * Decisions are grouped by type (count, the first two names, the oldest « since »).
 */
export function priorityRows({ priorities = [], decisions = {}, setupElsewhere = false } = {}) {
  const groups = new Map()
  for (const item of decisions.items || []) {
    const g = groups.get(item.type) || { type: item.type, count: 0, names: [], since: null }

    g.count++
    if (item.employee?.name && g.names.length < 2 && !g.names.includes(item.employee.name)) g.names.push(item.employee.name)
    if (item.since && (!g.since || item.since < g.since)) g.since = item.since
    groups.set(item.type, g)
  }

  // counts the server knows without items (more than the items page) win
  for (const [type, n] of Object.entries(decisions.counts || {})) {
    if (n > 0) groups.set(type, { ...(groups.get(type) || { type, names: [], since: null }), count: Math.max(n, groups.get(type)?.count || 0) })
  }

  const decisionRows = [...groups.values()].filter(g => g.count > 0).map(g => ({
    id: `decide-${g.type}`, type: g.type, count: g.count, names: g.names, since: g.since,
    to: { name: 'company-workforce-requests', query: { type: g.type } },
    tone: URGENT_DECISIONS.includes(g.type) ? 'error' : 'info',
    rank: URGENT_DECISIONS.includes(g.type) ? 0 : SETUP_DECISIONS.includes(g.type) ? 3 : 1,
    test: `home-decision-${g.type}`,
  })).filter(r => !(setupElsewhere && SETUP_DECISIONS.includes(r.type)))

  const prioRows = priorities.filter(p => (p.count || 0) > 0 && !(setupElsewhere && SETUP_PRIORITIES.includes(p.key))).map(p => ({
    id: p.key, key: p.key, count: p.count, to: p.to, subject: p.subject || null, detail: p.detail || null, dueAt: p.due_at || null,
    tone: p.severity === 'error' ? 'error' : p.severity === 'warning' ? 'warning' : 'info',
    rank: SETUP_PRIORITIES.includes(p.key) || p.space === 'settings' ? 3 : p.severity === 'error' ? 0 : 2,
    test: `home-priority-${p.key}`,
  }))

  return [...decisionRows, ...prioRows].map((r, i) => ({ ...r, i })).sort((a, b) => rankOf(a) - rankOf(b) || a.i - b.i)
    .map(({ i, ...r }) => r)
}

/** the « En direct » label only when the live client is really live (ADR-868) ; otherwise the age of the data */
export function liveLabel({ status, at = null } = {}) {
  if (status === 'live') return { key: 'home.cockpit.live', tone: 'success' }
  if (status === 'offline') return { key: 'home.cockpit.offline', tone: 'error' }

  return { key: 'home.cockpit.updatedAt', tone: 'muted', params: { at: at || '—' } }
}

/** share of the seats from which the offer is relevant (« votre équipe grandit ») */
export const OFFER_THRESHOLD = 0.8

/**
 * « Leezr vous accompagne » (Q2) : only a REAL offer for an ELIGIBLE company — the viewer manages the billing, the plan
 * has a real member limit (a larger plan exists : only the limited plan has one) and the team is close to it.
 */
export function showOffer({ can = () => false, memberQuota = null, suspended = false } = {}) {
  if (suspended || !can('billing.manage')) return false
  const limit = memberQuota?.limit
  const current = memberQuota?.current ?? 0
  if (limit === null || limit === undefined || !(limit > 0)) return false

  return current / limit >= OFFER_THRESHOLD
}

const hhmm = v => (String(v || '').match(/(\d{2}:\d{2})/) || [])[1] || null
const PRESENT = new Set(['present', 'done', 'on_break', 'completed', 'open_punch'])
const LATE = new Set(['late', 'not_arrived', 'presumed_absence'])

/**
 * « Activité de l'entreprise » : the day's milestones derived from the cockpit payload already loaded (no request) and,
 * when Shipments is active, the day's departures by hour.
 *   start    : people expected at that time (present / late among them)
 *   handover : a time where shifts end and others start (« Relève »)
 *   end      : the last end of the day (« Retours »)
 *   now      : the company's wall clock
 *   departures : the first departures of the day (shipments)
 */
export function timelineMilestones({ today = [], nowWall = null, departures = [] } = {}) {
  const starts = new Map()
  const ends = new Map()
  for (const s of today) {
    if (s.state === 'absent') continue
    const a = hhmm(s.start)
    const b = hhmm(s.end)
    if (a) {
      const g = starts.get(a) || { expected: 0, present: 0, late: 0 }

      g.expected++
      if (PRESENT.has(s.state) || PRESENT.has(s.presence)) g.present++
      else if (LATE.has(s.state) || LATE.has(s.presence)) g.late++
      starts.set(a, g)
    }
    if (b) ends.set(b, (ends.get(b) || 0) + 1)
  }
  const out = []
  const firstDeparture = departures.filter(d => d.count > 0).sort((x, y) => (x.at < y.at ? -1 : 1))[0]
  if (firstDeparture) out.push({ kind: 'departures', at: hhmm(firstDeparture.at), count: departures.reduce((n, d) => n + (d.count || 0), 0) })
  for (const [at, g] of starts) out.push({ kind: ends.has(at) ? 'handover' : 'start', at, ...g, ending: ends.get(at) || 0 })
  const lastEnd = [...ends.keys()].filter(at => !starts.has(at)).sort().pop()
  if (lastEnd) out.push({ kind: 'end', at: lastEnd, ending: ends.get(lastEnd) })
  const now = hhmm(nowWall)
  if (now) out.push({ kind: 'now', at: now })

  return out.sort((x, y) => (x.at < y.at ? -1 : x.at > y.at ? 1 : (x.kind === 'now' ? 1 : -1)))
}

/** keep the timeline readable : the first start, « now », the last end, then the biggest moments, at most `max` */
export function compactTimeline(milestones, max = 6) {
  if (milestones.length <= max) return milestones
  const must = new Set()
  const firstStart = milestones.find(m => m.kind === 'start' || m.kind === 'handover')
  for (const m of [milestones.find(m => m.kind === 'departures'), firstStart, milestones.find(m => m.kind === 'now'), milestones.find(m => m.kind === 'end')]) if (m) must.add(m)
  const rest = milestones.filter(m => !must.has(m)).sort((a, b) => (b.expected || b.ending || 0) - (a.expected || a.ending || 0))
  for (const m of rest) { if (must.size >= max) break; must.add(m) }

  return milestones.filter(m => must.has(m))
}

/** coverage of a day from the coverage summary (`daily[date]`) : null when nothing is declared */
export function coverageOf(daily) {
  if (!daily || !(daily.needed > 0)) return null

  return { pct: Math.round(Math.min(1, daily.assigned / daily.needed) * 100), gap: Math.max(0, daily.gap || 0) }
}
