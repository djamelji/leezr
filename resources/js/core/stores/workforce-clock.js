/**
 * WorkforceClockStore — employee self-service clock widget.
 *
 * Powers the compact navbar clock-in/out widget.
 * Fetches employee profile + today's clock status from /workforce/me endpoints.
 * Only active when the current user is an employee in the current company.
 */
import { defineStore } from 'pinia'
import { $api } from '@/utils/api'
import { usePersonalSpaceStore } from '@/modules/company/me/personal-space.store'
import { registerTenantScoped } from '@/core/runtime/tenantScoped'
import { useAuthStore } from '@/core/stores/auth'

export const useWorkforceClockStore = defineStore('workforce-clock', () => {
  // State
  const employee = ref(null)
  const todayClock = ref(null)
  const day = ref(null) // ADR-896 — the day in periods (server read model)
  // ADR-779 — pointage resté ouvert un jour précédent (bloque « Commencer » côté serveur).
  const openEntry = ref(null)
  const leaveBalances = ref([])
  const leaveRightsPending = ref(null) // MF-2 (J-03) : months of a backdated contract HR still has to take over
  const breakRules = ref(null) // resolved by the backend WorkforceRuleResolver (never Vue constants)
  const loading = ref(false)
  const error = ref(null)

  // ── Single reactive clock — SERVER is the source of truth ───────────────────
  // The server owns every transition + timestamp (clock_in, break start/end, total_*
  // minutes). The frontend only derives a smooth live display from those timestamps via a
  // 1s ticker, so the counters survive refresh / navigation / reconnection (they are always
  // recomputed from clock_in, never from an in-memory JS counter). A single shared store
  // model powers both the navbar widget and the /me page — no concurrent counters.
  const now = ref(Date.now())
  let ticker = null

  function stopTicker() {
    if (ticker) { clearInterval(ticker); ticker = null }
  }

  function syncTicker(status) {
    const active = status === 'working' || status === 'on_break'
    if (active && !ticker) {
      now.value = Date.now()
      ticker = setInterval(() => { now.value = Date.now() }, 1000)
    } else if (!active) {
      stopTicker()
    }
  }

  // Computed
  const clockStatus = computed(() => {
    if (!todayClock.value) return 'not_started'

    return todayClock.value.status // idle, working, on_break, completed
  })

  const isWorking = computed(() => clockStatus.value === 'working')
  const isOnBreak = computed(() => clockStatus.value === 'on_break')
  const isCompleted = computed(() => clockStatus.value === 'completed')
  const hasStarted = computed(() => todayClock.value !== null)

  const clockInMs = computed(() => (todayClock.value?.clock_in ? new Date(todayClock.value.clock_in).getTime() : null))
  const clockOutMs = computed(() => (todayClock.value?.clock_out ? new Date(todayClock.value.clock_out).getTime() : null))

  // Start timestamp of an in-progress break (break row with no end_at), if any.
  const ongoingBreakStartMs = computed(() => {
    const b = (todayClock.value?.breaks || []).find(x => x.start_at && !x.end_at)

    return b ? new Date(b.start_at).getTime() : null
  })

  // Completed breaks (server truth, in seconds).
  const completedBreakSeconds = computed(() => (todayClock.value?.total_break_minutes || 0) * 60)

  // Live elapsed seconds of the current break (0 when not on break).
  const currentBreakSeconds = computed(() => {
    if (clockStatus.value === 'on_break' && ongoingBreakStartMs.value) {
      return Math.max(0, Math.floor((now.value - ongoingBreakStartMs.value) / 1000))
    }

    return 0
  })

  // Total break seconds today (completed + ongoing).
  // ADR-896 — breaks of the whole day : closed periods + the running period's breaks (interruptions never count)
  const breakSeconds = computed(() => {
    const closed = day.value ? (day.value.closed_break_minutes || 0) * 60 : 0
    if (todayClock.value?.status === 'completed' && day.value) return closed

    return closed + completedBreakSeconds.value + currentBreakSeconds.value
  })

  // ── Break countdown (driven by the server-resolved break rules) ─────────────
  const hasBreakTarget = computed(() => {
    const t = breakRules.value?.target_duration_minutes

    return t !== null && t !== undefined && Number(t) > 0
  })
  const breakTargetSeconds = computed(() => (hasBreakTarget.value ? Number(breakRules.value.target_duration_minutes) * 60 : null))
  const breakMinSeconds = computed(() => {
    const m = breakRules.value?.min_duration_minutes

    return m !== null && m !== undefined ? Number(m) * 60 : null
  })
  // Remaining to the target (0 once reached); null when no target configured.
  const breakRemainingSeconds = computed(() => {
    if (!hasBreakTarget.value) return null

    return Math.max(0, breakTargetSeconds.value - currentBreakSeconds.value)
  })
  // Overshoot past the target (0 before reaching it); null when no target.
  const breakOvershootSeconds = computed(() => {
    if (!hasBreakTarget.value) return null

    return Math.max(0, currentBreakSeconds.value - breakTargetSeconds.value)
  })
  const breakTargetReached = computed(() => hasBreakTarget.value && currentBreakSeconds.value >= breakTargetSeconds.value)
  // Progress 0..100 toward the target (capped at 100); null when no target.
  const breakProgress = computed(() => {
    if (!hasBreakTarget.value || breakTargetSeconds.value === 0) return null

    return Math.min(100, Math.round((currentBreakSeconds.value / breakTargetSeconds.value) * 100))
  })
  // Indicative resume time (break start + target), as a Date; null when no target or not on break.
  const breakResumeAt = computed(() => {
    if (!hasBreakTarget.value || ongoingBreakStartMs.value === null) return null

    return new Date(ongoingBreakStartMs.value + breakTargetSeconds.value * 1000)
  })
  // Can the employee resume now given the min-duration + early-resume policy?
  const earlyResumePolicy = computed(() => breakRules.value?.early_resume_policy ?? 'warn')
  const breakBelowMinimum = computed(() => breakMinSeconds.value !== null && currentBreakSeconds.value < breakMinSeconds.value)
  const canResumeNow = computed(() => {
    if (!breakBelowMinimum.value) return true

    return earlyResumePolicy.value === 'allow' || earlyResumePolicy.value === 'warn'
  })

  // Effective worked seconds. Completed → server total_worked_minutes (authoritative).
  // Working → (now − clock_in) − completed breaks. On break → frozen at break start.
  const workedSeconds = computed(() => {
    const tc = todayClock.value
    if (!tc || clockInMs.value === null) return 0
    const closed = day.value ? (day.value.closed_worked_minutes || 0) * 60 : null
    if (tc.status === 'completed') return closed ?? (tc.total_worked_minutes || 0) * 60

    const until = tc.status === 'on_break' && ongoingBreakStartMs.value ? ongoingBreakStartMs.value : now.value

    return (closed ?? 0) + Math.max(0, Math.floor((until - clockInMs.value) / 1000) - completedBreakSeconds.value)
  })

  // Total elapsed since clock-in (work + breaks), stops at clock_out when completed.
  const elapsedSeconds = computed(() => {
    if (clockInMs.value === null) return 0
    const end = clockStatus.value === 'completed' && clockOutMs.value !== null ? clockOutMs.value : now.value

    return Math.max(0, Math.floor((end - clockInMs.value) / 1000))
  })

  // Backward-compatible minute getters (navbar + pages).
  const workedMinutesToday = computed(() => Math.floor(workedSeconds.value / 60))
  const breakMinutesToday = computed(() => Math.floor(breakSeconds.value / 60))

  // Keep the ticker in sync with the live status.
  watch(clockStatus, syncTicker, { immediate: true })

  // ADR-889 — ONE request shared by every consumer (navbar clock, homes, Mon espace…) : a call while one is in flight
  // returns that same promise ; a call within 2 s of the last answer is skipped ; after a failure (other than 404) no
  // new call for 30 s unless forced (explicit refresh, live event, company switch) — no cascade of retries on errors.
  // Keyed by company : a company switch (reset) forgets everything.
  let inflight = null
  let inflightKey = null
  let lastKey = null
  let lastAt = 0
  let lastFailedAt = 0
  const companyKey = () => { try { return String(useAuthStore().currentCompanyId ?? '') } catch { return '' } }

  // Actions
  function fetchProfile({ force = false } = {}) {
    const key = companyKey()
    if (inflight && inflightKey === key) return inflight
    const now = Date.now()
    if (!force && lastKey === key && ((lastFailedAt && now - lastFailedAt < 30_000) || now - lastAt < 2_000)) return Promise.resolve()
    inflightKey = key
    inflight = loadProfile().finally(() => {
      inflight = null
      lastKey = key
      lastAt = Date.now()
    })

    return inflight
  }

  async function loadProfile() {
    // ADR-769 : le pointage n'existe que si le serveur l'annonce (module Workforce actif ET fiche
    // salarié explicitement liée). Sinon AUCUN appel à /workforce/me — plus de 403 parasite dans une
    // entreprise sans Workforce, ni de 404 pour un compte sans fiche.
    const space = usePersonalSpaceStore()

    await space.load()
    if (!space.can('time_clock')) {
      reset()

      return
    }

    loading.value = true
    error.value = null
    try {
      const data = await $api('/workforce/me')

      employee.value = data.employee
      todayClock.value = data.today_clock
      day.value = data.day ?? null
      openEntry.value = data.open_entry ?? null
      leaveBalances.value = data.leave_balances || []
      leaveRightsPending.value = data.leave_rights_pending || null
      breakRules.value = data.break_rules || null
      timePolicy.value = data.time_policy || null
      lastFailedAt = 0
    }
    catch (e) {
      if (e.response?.status === 404 || e.status === 404 || e.statusCode === 404) {
        // User is not an employee in this company — widget should hide
        employee.value = null
      }
      else {
        error.value = e.message
        lastFailedAt = Date.now()
      }
    }
    finally {
      loading.value = false
    }
  }

  async function refreshToday() {
    try {
      const data = await $api('/workforce/me/today')

      // Take the latest entry as "today's clock"
      const entries = data.entries || []
      const latest = entries.length > 0 ? entries[entries.length - 1] : null

      todayClock.value = latest
    }
    catch {
      // Silently fail — don't disturb the user
    }
  }

  // ADR-870 — the effective time policy (server) decides: A = clock buttons, B = confirm the day, C = nothing.
  const timePolicy = ref(null)
  const canClock = computed(() => !timePolicy.value || timePolicy.value.mode === 'A')
  // ADR-896 — a new period of the day : hourly mode, every period closed, nothing left open before (server says)
  const canStartPeriod = computed(() => canClock.value && !!day.value?.can_start_period && !openEntry.value)
  const periods = computed(() => day.value?.periods || [])

  // ADR-870 — channel + PUNCTUAL position, only when the policy asks for it (never a track). A refusal is accepted in
  // « conditional » mode (the punch is flagged for review); « required » is enforced by the server, which explains
  // the alternatives. The scanned site QR (?site=) is a proof of place: no position asked.
  async function clockPayload() {
    const site = new URLSearchParams(window.location.search).get('site')
    if (site) return { channel: 'qr', site }
    const standalone = window.matchMedia?.('(display-mode: standalone)').matches || window.matchMedia?.('(pointer: coarse)').matches
    const body = { channel: standalone ? 'mobile' : 'web' }
    if (timePolicy.value?.geolocation && timePolicy.value.geolocation !== 'off' && navigator.geolocation) {
      const pos = await new Promise(resolve => {
        navigator.geolocation.getCurrentPosition(
          p => resolve({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy, at: new Date(p.timestamp).toISOString() }),
          () => resolve(null),
          { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 },
        )
      })
      if (pos) body.position = pos
    }

    return body
  }

  async function clockIn() {
    const data = await $api('/workforce/me/clock-in', {
      method: 'POST',
      body: await clockPayload(),
    })

    await fetchProfile({ force: true }) // ADR-889 : after a clock action the state changed

    return data
  }

  async function clockOut() {
    const data = await $api('/workforce/me/clock-out', {
      method: 'POST',
      body: await clockPayload(),
    })

    await fetchProfile({ force: true }) // ADR-889 : after a clock action the state changed

    return data
  }

  async function startBreak() {
    const data = await $api('/workforce/me/break/start', {
      method: 'POST',
    })

    await fetchProfile({ force: true }) // ADR-889 : after a clock action the state changed

    return data
  }

  async function endBreak() {
    const data = await $api('/workforce/me/break/end', {
      method: 'POST',
    })

    await fetchProfile({ force: true }) // ADR-889 : after a clock action the state changed

    return data
  }

  // ANO-007: self-service leave request (open to any active employee via /workforce/me).
  // ADR-779 (UX4) — durée proposée par le moteur existant pour MA période (lecture seule).
  async function previewLeave({ dateFrom, dateTo }) {
    return $api('/workforce/me/leaves/deduction-preview', { method: 'POST', body: { date_from: dateFrom, date_to: dateTo } })
  }

  async function createLeave({ leaveTypeId, dateFrom, dateTo, daysCountHundredths, reason }) {
    const data = await $api('/workforce/me/leaves', {
      method: 'POST',
      body: {
        leave_type_id: leaveTypeId,
        date_from: dateFrom,
        date_to: dateTo,
        days_count_hundredths: daysCountHundredths,
        reason: reason || null,
      },
    })

    await fetchProfile({ force: true }) // ADR-889 : after a clock action the state changed

    return data
  }

  function reset() {
    inflight = null
    lastKey = null
    lastAt = 0
    lastFailedAt = 0
    stopTicker()
    employee.value = null
    todayClock.value = null
    day.value = null
    openEntry.value = null
    leaveBalances.value = []
    leaveRightsPending.value = null
    loading.value = false
    error.value = null
  }

  registerTenantScoped('workforce-clock', { reset, reload: () => fetchProfile({ force: true }) })

  return {
    // State
    employee,
    todayClock,
    day,
    periods,
    canStartPeriod,
    leaveBalances,
    leaveRightsPending,
    loading,
    error,

    // Computed
    clockStatus,
    openEntry,
    isWorking,
    isOnBreak,
    isCompleted,
    hasStarted,
    workedMinutesToday,
    breakMinutesToday,
    // Live server-truth derived counters (seconds precision)
    workedSeconds,
    breakSeconds,
    currentBreakSeconds,
    elapsedSeconds,
    clockInMs,
    ongoingBreakStartMs,
    // ADR-870 — effective time policy
    timePolicy,
    canClock,
    // Break rules + countdown (resolver-driven)
    breakRules,
    hasBreakTarget,
    breakTargetSeconds,
    breakMinSeconds,
    breakRemainingSeconds,
    breakOvershootSeconds,
    breakTargetReached,
    breakProgress,
    breakResumeAt,
    earlyResumePolicy,
    breakBelowMinimum,
    canResumeNow,

    // Actions
    fetchProfile,
    refreshToday,
    clockIn,
    clockOut,
    startBreak,
    endBreak,
    createLeave,
    previewLeave,
    reset,
  }
})
