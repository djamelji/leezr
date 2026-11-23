// ADR-892 (Lot 2) — data of the HR cockpit (« Vue RH »), separated from its presentation.
// Sources : `GET /workforce/cockpit` (people of the day, deadlines, signatures, filters) and `GET /workforce/requests`
// (the SAME inbox as « Demandes & validations » — the cockpit never recounts requests itself). Refresh : the live bus
// (polling today, Reverb later — same events), plus one reload a minute while the tab is visible (lateness depends on
// the clock). Filters (team, site) are kept per viewer in a cookie.
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { $api } from '@/utils/api'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
import { useCookie } from '@core/composable/useCookie'
import { wallDate } from '@/modules/company/workforce/planningVisuals'

const STATE_ORDER = { late: 0, anomaly: 1, present: 2, break: 3, upcoming: 4, unplanned: 5, done: 6, absent: 7 }

export function useHrCockpit() {
  const data = ref(null)
  const inbox = ref([])
  const inboxError = ref(false)
  const assistant = ref(null)
  const loading = ref(true)
  const refreshing = ref(false)
  const failed = ref(null) // null | { pending, message }
  const filters = useCookie('hrCockpitFilters', { default: () => ({ department_id: null, location_id: null }) })
  const focus = ref(null) // expected | present | late | absent | anomalies
  const now = ref(Date.now())
  let inflight = null

  async function load() {
    if (inflight) return inflight
    refreshing.value = true
    inflight = (async () => {
      try {
        const query = Object.fromEntries(Object.entries(filters.value || {}).filter(([, v]) => v))
        const [c, r] = await Promise.all([
          $api('/workforce/cockpit', { query }),
          $api('/workforce/requests').then(x => { inboxError.value = false; return x }).catch(() => { inboxError.value = true; return null }),
        ])
        data.value = c
        if (r) inbox.value = r.items || []
        failed.value = null
        now.value = Date.now()
      }
      catch (e) { // ADR-889 — an upgrade in progress is said as such, not « an error occurred »
        const body = e?.data || e?.response?._data || {}
        failed.value = { pending: body.code === 'schema_pending', message: body.code === 'schema_pending' ? body.message : null }
      }
      finally {
        loading.value = false
        refreshing.value = false
        inflight = null
      }
    })()

    return inflight
  }

  async function loadAssistant() {
    try { assistant.value = await $api('/assistant/status') }
    catch { assistant.value = null }
  }

  // Live bus : the events that change what the cockpit shows (same prefixes as before, one debounced reload)
  useLiveRefresh(['time.', 'leave', 'shift', 'request.', 'expense.', 'shift_swap', 'contract.amendment', 'employee.'], () => load(), { delay: 400 })
  const tick = setInterval(() => {
    now.value = Date.now()
    if (typeof document === 'undefined' || document.visibilityState === 'visible') load()
  }, 60_000)
  onBeforeUnmount(() => clearInterval(tick))
  watch(filters, () => { loading.value = true; load() }, { deep: true })

  // ── people of the day : ONE row per person, merging shifts, presence, lateness, absence and anomalies ──
  const rows = computed(() => {
    const d = data.value
    if (!d) return []
    const byId = new Map()
    const row = (p) => {
      if (!byId.has(p.employee_id)) byId.set(p.employee_id, { employee_id: p.employee_id, name: p.name, shifts: [], present: null, late: null, absent: null, anomaly: null, anomalies: [] })

      return byId.get(p.employee_id)
    }
    for (const s of d.today || []) row(s).shifts.push(s)
    for (const p of d.present || []) row(p).present = p
    for (const l of d.late || []) row(l).late = l
    for (const a of d.absent || []) row(a).absent = a
    for (const a of d.anomalies || []) { const r = row(a); r.anomalies.push(a); if (!r.anomaly || String(a.since) < String(r.anomaly.since)) r.anomaly = a } // oldest first
    const nowTs = now.value

    return [...byId.values()].map(r => {
      const planned = r.shifts.length > 0
      const finished = planned && r.shifts.every(s => wallDate(s.end).getTime() < nowTs)
      const state = r.absent ? 'absent'
        : r.late ? 'late'
          : r.anomaly ? 'anomaly'
            : r.present ? (r.present.on_break ? 'break' : (planned ? 'present' : 'unplanned'))
              : finished ? 'done' : 'upcoming'

      return { ...r, planned, state }
    }).sort((a, b) => (STATE_ORDER[a.state] - STATE_ORDER[b.state]) || String(a.shifts[0]?.start || '~').localeCompare(String(b.shifts[0]?.start || '~')) || String(a.name).localeCompare(String(b.name)))
  })

  const visibleRows = computed(() => {
    const f = focus.value
    if (!f) return rows.value
    if (f === 'expected') return rows.value.filter(r => r.planned)
    if (f === 'present') return rows.value.filter(r => r.present)
    if (f === 'late') return rows.value.filter(r => r.late)
    if (f === 'absent') return rows.value.filter(r => r.absent)
    if (f === 'anomalies') return rows.value.filter(r => r.anomaly)

    return rows.value
  })

  // counts : straight from the server lists (no estimate), inbox = the requests page count
  const counts = computed(() => {
    const d = data.value || {}

    return {
      expected: d.expected ?? 0,
      present: (d.present || []).length,
      late: (d.late || []).length,
      absent: (d.absent || []).length,
      anomalies: (d.anomalies || []).length,
      inbox: inbox.value.length,
      headcount: d.headcount ?? 0,
    }
  })

  return { data, inbox, inboxError, assistant, loading, refreshing, failed, filters, focus, now, rows, visibleRows, counts, load, loadAssistant }
}
