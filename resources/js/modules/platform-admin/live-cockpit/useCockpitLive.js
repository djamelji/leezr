// ADR-967.10 (LC-2) — the realtime client of a Live Cockpit screen (device or operator preview).
//
// Transport ≠ consistency (DM-0 §10) :
//  - the facts are read through the AUTHORISED feed (`/cockpit/events?since=<opaque cursor>`) ; Reverb only carries a
//    signal (« something changed, read again »), never a value ;
//  - transport : Reverb (pusher protocol) when the SERVER offers it (no build-time key : an environment without Reverb
//    never opens a socket), otherwise polling at the interval it returns ;
//  - honest state : `live` only while the socket is connected AND the private channel subscription succeeded ;
//    `polling` otherwise (never a false LIVE) ; `offline` when the feed cannot be read.
// Facts are de-duplicated by id. No replay on connect (no cursor → the server starts at its head). A celebration is
// played only if it happened less than 15 seconds ago and after the last one this screen played (stored locally).
// Polling pauses while the page is hidden and catches up when it becomes visible again.
import { reactive } from 'vue'

// a celebration is for what JUST happened : a fact caught up after a cut or a reconnection is listed, never celebrated
// late (ChatGPT LC-2/LC-3 review)
const CELEBRATION_WINDOW_MS = 15000
const MAX_POLL_GRACE_MS = 30000
const SEEN_MAX = 500

/**
 * @param {object} o
 * @param {(cursor: string|null) => Promise<{status:number,data:object}|null>} o.feed      reads the events page
 * @param {(socketId: string, channel: string) => Promise<string|null>} o.authorize        returns the `auth` string
 * @param {(events: object[], meta: {replayed: boolean}) => void} o.onFacts
 * @param {(keys: string[]) => void} o.onMetricsChanged
 * @param {() => void} [o.onConfigChanged]
 * @param {() => void} [o.onResync]
 * @param {() => void} [o.onPolled]       after each scheduled poll (polling mode : the screen re-reads its values)
 * @param {string} o.storageKey                                                             last celebrated seq
 * @param {() => string[]} [o.channels]   operator : the private channels to join (a device gets its own from the feed)
 */
export function useCockpitLive(o) {
  const state = reactive({
    status: 'connecting', // connecting | live | polling | offline
    transport: null, // reverb | polling
    lastSyncAt: null,
    latencies: [], // ms, from the business commit to the moment the fact reached this screen (last 200)
    received: 0, // facts accepted since the start (the latency window above is capped)
  })

  let cursor = null
  let pusher = null
  let subscribed = false
  const pendingSubs = new Set()
  let pollTimer = null
  let pollMs = 15000
  let fallbackMs = 15000
  let stopped = false
  let pulling = null
  let pullAgain = false
  let pullAgainCatchup = false
  let everConnected = false
  const seen = new Set()

  const lastCelebrated = () => Number(localStorage.getItem(o.storageKey) || 0)

  // owner's TV (polling, its own clock) : the age of a fact is measured on the SERVER's clock, and a polling screen —
  // which reads facts up to one interval late — keeps a window as long as that interval more (it celebrated by luck)
  let serverOffset = 0

  const celebrate = (e, catchup) => {
    if (catchup || e.priority !== 'celebration') // a fact recovered by a resynchronisation is never celebrated
      return false

    // in polling a fact can wait one interval before it is read — allowed for, but bounded : a long interval must
    // never turn an old fact into a celebration presented as current
    const windowMs = state.status === 'live' ? CELEBRATION_WINDOW_MS : CELEBRATION_WINDOW_MS + Math.min(fallbackMs, MAX_POLL_GRACE_MS)
    const fresh = Date.now() + serverOffset - Date.parse(e.occurred_at) < windowMs
    if (!fresh || e.seq <= lastCelebrated())
      return false
    localStorage.setItem(o.storageKey, String(e.seq))

    return true
  }

  const accept = (events, catchup) => {
    const fresh = []
    for (const e of events) {
      if (seen.has(e.id))
        continue
      seen.add(e.id)
      state.received++
      if (seen.size > SEEN_MAX)
        seen.delete(seen.values().next().value)
      const latency = Date.now() - Date.parse(e.occurred_at)
      if (Number.isFinite(latency) && latency >= 0 && latency < 3600000) {
        state.latencies.push(latency)
        if (state.latencies.length > 200)
          state.latencies.shift()
      }
      fresh.push({ ...e, celebrate: celebrate(e, catchup) })
    }
    if (fresh.length)
      o.onFacts(fresh, { replayed: catchup })
  }

  const honest = () => {
    if (state.transport === 'reverb' && pusher?.connection?.state === 'connected' && subscribed)
      state.status = 'live'
    else if (state.status !== 'offline')
      state.status = 'polling'
  }

  // a surge of facts must not turn into a surge of reads (the device has a per-minute quota) : feed reads are spaced
  // by at least PULL_SPACING_MS — every fact is still read, in batches ; latency stays well under a second
  const PULL_SPACING_MS = 400
  let lastPullAt = 0
  let spacedTimer = null
  let spacedCatchup = false

  const spacedPull = (catchup = false) => {
    spacedCatchup = spacedCatchup || catchup

    const wait = lastPullAt + PULL_SPACING_MS - Date.now()
    if (wait <= 0 && !spacedTimer) {
      const c = spacedCatchup

      spacedCatchup = false

      return pull(c)
    }
    if (!spacedTimer) {
      spacedTimer = setTimeout(() => {
        spacedTimer = null

        const c = spacedCatchup

        spacedCatchup = false
        pull(c)
      }, Math.max(0, wait))
    }
  }

  /**
   * Read the feed until caught up. One pull at a time ; a signal during a pull schedules one more.
   * `catchup` : a resynchronisation (reconnection, network back, screen visible again, from an offline state, or a
   * backlog over several pages) — its facts are listed, NEVER celebrated, however recent (ChatGPT LC-2/LC-3 review).
   */
  const pull = async (catchup = false) => {
    if (pulling) {
      pullAgain = true
      pullAgainCatchup = pullAgainCatchup || catchup

      return pulling
    }
    let resync = catchup || state.status === 'offline' || state.status === 'connecting'
    lastPullAt = Date.now()
    pulling = (async () => {
      try {
        let more = true
        while (more && !stopped) {
          const r = await o.feed(cursor)
          if (!r || stopped)
            return
          if (r.status === 429) { // over quota : NOT a disconnection — read again shortly (the facts wait in the feed)
            pullAgain = true

            return
          }
          if (r.status !== 200) {
            state.status = 'offline'

            return
          }
          const d = r.data
          const serverNow = Date.parse(d.server_time)
          if (Number.isFinite(serverNow))
            serverOffset = serverNow - Date.now()
          if (d.resync_required) {
            cursor = d.cursor
            o.onResync?.()
            break
          }
          if (d.has_more)
            resync = true // a backlog : the screen was behind, this is a catch-up
          if (cursor !== null)
            accept(d.events || [], resync)
          cursor = d.cursor
          more = !!d.has_more
          configure(d)
        }
        state.lastSyncAt = Date.now()
        if (state.status === 'offline' || state.status === 'connecting')
          state.status = 'polling'
        honest()
      }
      catch {
        state.status = 'offline'
      }
    })()
    try {
      await pulling
    }
    finally {
      pulling = null
      if (pullAgain && !stopped) {
        const again = pullAgainCatchup

        pullAgain = false
        pullAgainCatchup = false
        spacedPull(again)
      }
    }
  }

  const schedule = () => {
    clearTimeout(pollTimer)
    if (stopped)
      return
    const every = state.status === 'live' ? pollMs : fallbackMs // reconciliation when live, fallback otherwise

    pollTimer = setTimeout(async () => {
      if (document.visibilityState === 'visible') {
        await pull()
        o.onPolled?.()
      }
      schedule()
    }, every)
  }

  let configured = false

  const configure = d => {
    pollMs = d.poll_interval_ms || pollMs
    fallbackMs = d.fallback_poll_interval_ms || d.poll_interval_ms || fallbackMs
    if (configured)
      return
    configured = true

    const names = d.channel ? [d.channel] : (o.channels?.() || [])

    state.transport = d.transport === 'reverb' && d.realtime && names.length ? 'reverb' : 'polling'
    if (state.transport === 'reverb')
      connect(d.realtime, names).catch(() => { state.transport = 'polling'; honest() })
  }

  const connect = async (rt, names) => {
    const { default: Pusher } = await import('pusher-js')
    if (stopped)
      return
    pusher = new Pusher(rt.key, {
      wsHost: rt.host,
      wsPort: rt.port,
      wssPort: rt.port,
      forceTLS: rt.scheme === 'https',
      enabledTransports: ['ws', 'wss'],
      disableStats: true,
      cluster: '',
      channelAuthorization: {
        customHandler: async ({ socketId, channelName: name }, callback) => {
          try {
            const auth = await o.authorize(socketId, name)

            auth ? callback(null, { auth }) : callback(new Error('refused'), null)
          }
          catch (e) { callback(e, null) }
        },
      },
    })
    pusher.connection.bind('state_change', ({ current }) => {
      if (current !== 'connected') {
        subscribed = false
        names.forEach(n => pendingSubs.add(n)) // pusher re-subscribes on reconnection
      }
      honest()
      schedule()
    })
    pusher.connection.bind('connected', () => { // (re)connected : catch up what the socket missed — never celebrated
      pull(everConnected)
      everConnected = true
    })

    // live only once EVERY channel is subscribed (a refused one = polling, said so)
    for (const name of names) {
      pendingSubs.add(name)

      const channel = pusher.subscribe(name)

      // subscribe, then resync : what was signalled BEFORE the subscription held (data : the event journal ; a
      // configuration change : read it again once) is never lost — else the screen waits for its next poll
      channel.bind('pusher:subscription_succeeded', () => {
        pendingSubs.delete(name)
        subscribed = pendingSubs.size === 0
        honest()
        pull(true)
        if (subscribed)
          o.onConfigChanged?.()
      })
      channel.bind('pusher:subscription_error', () => { subscribed = false; honest() })
      channel.bind('events.available', () => spacedPull())
      channel.bind('metrics.changed', data => o.onMetricsChanged(Array.isArray(data?.metrics) ? data.metrics : []))
      channel.bind('config.changed', () => o.onConfigChanged?.())
    }
  }

  const onVisible = () => {
    if (document.visibilityState === 'visible')
      pull(true)
  }

  const start = async () => {
    stopped = false
    document.addEventListener('visibilitychange', onVisible)
    await pull() // no cursor : the head, nothing replayed
    schedule()
  }

  const stop = () => {
    stopped = true
    clearTimeout(pollTimer)
    clearTimeout(spacedTimer)
    document.removeEventListener('visibilitychange', onVisible)
    try { pusher?.disconnect() }
    catch { /* already closed */ }
    pusher = null
    subscribed = false
  }

  return { state, start, stop, pull }
}

/** p50 / p95 / p99 / max of a list of latencies (ms). */
export function latencyStats(list) {
  if (!list.length)
    return null
  const s = [...list].sort((a, b) => a - b)
  const at = q => s[Math.min(s.length - 1, Math.ceil(q * s.length) - 1)]

  return { n: s.length, p50: at(0.5), p95: at(0.95), p99: at(0.99), max: s[s.length - 1] }
}
