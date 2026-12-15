// ADR-868 (Workforce 6.0 phase 2) — the client of the living core. ONE instance per company session.
//
// Transport ≠ consistency:
//   - transport: Reverb WebSocket (Echo) when the server says so, otherwise polling of /live/events;
//   - consistency: every event carries a per-company `seq`. Events are de-duplicated by id, applied in order, and a
//     gap triggers an immediate resync (`GET /live/events?since=`). A lost message only costs a delay.
// Honest state (never "live" on a mere open socket):
//   live      → socket connected, recent heartbeat/event, no pending gap
//   syncing   → (re)connecting or resyncing
//   degraded  → polling (no WebSocket): "updated X s ago"
//   offline   → no network / resync failing: data possibly stale
import { reactive } from 'vue'
import { $api } from '@/utils/api'

const state = reactive({
  status: 'syncing', // live | syncing | degraded | offline
  transport: null, // reverb | polling
  lastSeq: 0,
  lastSyncAt: null,
  presence: {}, // view key -> [{ id, name }]
})

const handlers = new Map() // type prefix -> Set(fn)
const seen = new Set()
let companyId = null
let echo = null
let pollTimer = null
let started = false
let pollMs = 15000
let resyncing = false
const wantedViews = new Set() // presence views to (re)join once the socket is ready

function emit(evt) {
  for (const [prefix, fns] of handlers) {
    if (prefix === '*' || evt.type === prefix || evt.type.startsWith(prefix + '.') || evt.type.startsWith(prefix))
      fns.forEach(fn => { try { fn(evt) } catch (e) { console.error('[live] handler', e) } })
  }
}

function accept(evt) {
  if (!evt || seen.has(evt.id)) return
  if (evt.seq > state.lastSeq + 1 && state.lastSeq > 0) {
    // gap: something was missed → resync from the last applied sequence first. ADR-869 fix: the triggering event is
    // NOT marked seen before the resync (it used to be, so the resync skipped it and it was lost); it is applied
    // afterwards if the resync did not already deliver it.
    resync().then(() => {
      if (seen.has(evt.id)) return
      seen.add(evt.id)
      if (evt.seq > state.lastSeq) state.lastSeq = evt.seq
      emit(evt)
    })

    return
  }
  seen.add(evt.id)
  if (seen.size > 2000) seen.delete(seen.values().next().value)
  if (evt.seq > state.lastSeq) state.lastSeq = evt.seq
  state.lastSyncAt = Date.now()
  emit(evt)
}

let resyncPromise = null
function resync() {
  // one resync at a time; concurrent callers wait for the running one (never a silently dropped request)
  if (resyncing && resyncPromise) return resyncPromise
  resyncPromise = doResync()

  return resyncPromise
}

async function doResync() {
  resyncing = true

  const previous = state.status
  if (state.transport === 'reverb') state.status = 'syncing'
  try {
    let more = true
    while (more) {
      const res = await $api('/live/events', { query: { since: state.lastSeq } })
      if (res.resync_required) {
        state.lastSeq = res.head
        emit({ id: `resync-${Date.now()}`, seq: res.head, type: 'live.resync_required', payload: {} })
        break
      }
      for (const e of res.events) {
        if (!seen.has(e.id)) { seen.add(e.id); emit(e) }
      }
      state.lastSeq = Math.max(state.lastSeq, res.cursor ?? res.head)
      more = !!res.more
    }
    state.lastSyncAt = Date.now()
    state.status = state.transport === 'reverb' ? (echoConnected() ? 'live' : 'syncing') : 'degraded'
  }
  catch {
    state.status = navigator.onLine === false ? 'offline' : (previous === 'live' ? 'syncing' : 'offline')
  }
  finally { resyncing = false }
}

function echoConnected() {
  return echo?.connector?.pusher?.connection?.state === 'connected'
}

function startPolling() {
  clearInterval(pollTimer)
  pollTimer = setInterval(() => { if (document.visibilityState === 'visible') resync() }, pollMs)
}

async function startReverb(cfg, userId, permissions) {
  const [{ default: Echo }, { default: Pusher }] = await Promise.all([import('laravel-echo'), import('pusher-js')])

  window.Pusher = Pusher
  echo = new Echo({
    broadcaster: 'reverb',
    key: cfg.reverb.key,
    wsHost: cfg.reverb.host,
    wsPort: cfg.reverb.port,
    wssPort: cfg.reverb.port,
    forceTLS: cfg.reverb.scheme === 'https',
    enabledTransports: ['ws', 'wss'],
    authorizer: channel => ({
      authorize: (socketId, callback) => {
        $api('/broadcasting/auth', { method: 'POST', body: { socket_id: socketId, channel_name: channel.name } })
          .then(data => callback(null, data)).catch(err => callback(err, null))
      },
    }),
  })

  const listen = name => echo.private(name).listen('.live', accept)

  listen(`company.${companyId}`)
  listen(`user.${userId}`)
  // ADR-884 — the server lists the permission channels that exist (a few), not every permission held (~60 auth calls)
  for (const p of (Array.isArray(cfg.permission_channels) ? cfg.permission_channels : permissions) || []) listen(`company.${companyId}.p.${p.replace(/[.:]/g, '_')}`)

  if (typeof window !== 'undefined' && window.__leezrLive) {
    window.__leezrLive.raw = []
    echo.connector.pusher.bind_global((name, data) => window.__leezrLive.raw.push({ name, data, at: Date.now() }))
    window.__leezrLive.disconnect = () => echo.connector.pusher.disconnect()
    window.__leezrLive.connect = () => echo.connector.pusher.connect()
    window.__leezrLive.channels = () => Object.entries(echo.connector.pusher.channels.channels).map(([n, c]) => ({ n, subscribed: c.subscribed }))
  }
  wantedViews.forEach(v => joinNow(v))

  const conn = echo.connector.pusher.connection

  conn.bind('state_change', ({ current }) => {
    if (current === 'connected') { state.status = 'syncing'; resync() } // reconnect → catch up missed events
    else if (current === 'unavailable' || current === 'failed') { state.status = 'degraded'; startPolling() }
    else if (current === 'connecting') state.status = 'syncing'
    // never « live » on a closed socket: data may be stale until the next connection + resync
    else if (current === 'disconnected') state.status = navigator.onLine === false ? 'offline' : 'syncing'
  })
}

function joinNow(view) {
  if (!echo || !companyId) return
  echo.join(`company.${companyId}.view.${view}`)
    .here(users => { state.presence[view] = users.filter(u => u.id !== currentUserId) })
    .joining(u => { if (u.id !== currentUserId) state.presence[view] = [...(state.presence[view] || []).filter(x => x.id !== u.id), u] })
    .leaving(u => { state.presence[view] = (state.presence[view] || []).filter(x => x.id !== u.id) })
}

let currentUserId = null
let lastCfg = null
const onOnline = () => resync()
const onOffline = () => { state.status = 'offline' }

export const live = {
  state,

  // ADR-889 — returns the server config (or null) so the runtime knows whether the SSE stream exists at all.
  async start({ company, userId, permissions = [] }) {
    if (started && companyId === company) return lastCfg
    this.stop()
    started = true
    companyId = company
    currentUserId = userId
    window.addEventListener('online', onOnline)
    window.addEventListener('offline', onOffline)
    try {
      const cfg = await $api('/live/config')

      lastCfg = cfg
      pollMs = cfg.poll_interval_ms || 15000
      state.lastSeq = cfg.head || 0
      state.lastSyncAt = Date.now()
      if (cfg.transport === 'reverb') {
        state.transport = 'reverb'
        state.status = 'syncing'
        await startReverb(cfg, userId, permissions)
      }
      else if (cfg.transport === 'unavailable') {
        // schema not migrated yet: honest « degraded », no polling of an endpoint that cannot answer
        state.transport = 'none'
        state.status = 'degraded'
      }
      else {
        state.transport = 'polling'
        state.status = 'degraded'
        startPolling()
      }

      return cfg
    }
    catch {
      state.status = 'degraded'
      lastCfg = null

      return null
    }
  },

  /**
   * MF-5 — a right was LOST while connected : a permission channel stays subscribed until re-authorised, so the
   * connection is rebuilt and every private channel is authorised again by the server (handlers are kept).
   */
  async reauthorize({ userId, permissions = [] }) {
    if (!started || !companyId) return null
    const company = companyId

    this.stop()

    return this.start({ company, userId, permissions })
  },

  stop() {
    clearInterval(pollTimer)
    window.removeEventListener('online', onOnline)
    window.removeEventListener('offline', onOffline)
    lastCfg = null
    try { echo?.disconnect() } catch { /* noop */ }
    echo = null
    started = false
  },

  /** Subscribe to events whose type starts with `prefix` ('shift', 'leave.approved', '*'). Returns an unsubscribe. */
  on(prefix, fn) {
    if (!handlers.has(prefix)) handlers.set(prefix, new Set())
    handlers.get(prefix).add(fn)

    return () => handlers.get(prefix)?.delete(fn)
  },

  /** Join a presence view (e.g. 'planning-2026-11-23'). Works before the socket is ready. Returns a leave function. */
  join(view) {
    wantedViews.add(view)
    joinNow(view)

    return () => {
      wantedViews.delete(view)
      try { echo?.leave(`company.${companyId}.view.${view}`) } catch { /* noop */ }
      delete state.presence[view]
    }
  },

  resync,

  /** Irreversible actions (publish, validate) are allowed only when the view is really synchronised. */
  canCommit() {
    return state.status === 'live' || state.status === 'degraded'
  },
}

// Recipe-only observation hook (E2E two-browser proof): enabled by a localStorage flag, never by default.
try {
  if (typeof window !== 'undefined' && window.localStorage?.getItem('leezr-e2e-live') === '1') {
    window.__leezrLive = { state, events: [], on: live.on }
    live.on('*', e => window.__leezrLive.events.push({ ...e, receivedAt: Date.now() }))
  }
}
catch { /* storage unavailable */ }
