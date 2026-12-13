<script setup>
/**
 * ADR-967.10 (LC-2 + LC-3) — the Platform Command Center : what a device paired for the Live Cockpit shows (and, as a
 * framed preview, the device sheet). Distinct from the Vuexy administration : forced dark theme, full screen, big
 * figures readable from afar — composed only of Vuetify / project primitives (VThemeProvider, VSheet, VChip,
 * VProgressLinear, VIcon, VBtn) and the shared value formatting (useCockpitFormat).
 *
 *  - values : ONLY the metrics granted to this device, read through the authorised API (never a value from the socket),
 *    animated from their previous to their new value (useAnimatedValues ; none with prefers-reduced-motion) ;
 *  - realtime : useCockpitLive — Reverb signal when the server offers it, polling otherwise. « LIVE » is shown only
 *    while the socket is connected AND subscribed ; otherwise « Polling · updated n s ago » ; never a false LIVE ;
 *  - five default views (overview, commercial, finance, activity, systems), only those with granted metrics, rotating
 *    every 20 s with a progress bar (paused while the page is hidden) ;
 *  - facts : an event strip, and a short animation for a celebration (a payment collected, a new company…) — never a
 *    company name, never a replay of the past (see useCockpitLive) ;
 *  - clock updated every second, device name, transport and wake lock state, connection state.
 * Mission 2 (immersive redesign) : full-screen scenes crossfading (two stacked layers, opacity / transform only), a
 * « Trends » scene drawing the real authorised series, counters rising on each scene's entry and settling EXACTLY on
 * the API value, and celebrations staged full screen through a bounded, de-duplicated, grouped queue — the rotation
 * pauses while one plays and resumes after. Animations off, night without animations or prefers-reduced-motion :
 * the same scenes, still. A remote change that turns animations off ends a staged celebration at once.
 * No fake data, no simulation control. 403 / 503 empty the screen ; a lost connection keeps the last authorised values,
 * dimmed and said « not refreshed » ; unmounting drops them.
 */
import { latencyStats, useCockpitLive } from './useCockpitLive'
import { useAnimatedValues } from './useAnimatedValues'
import { useCockpitFormat } from './useCockpitFormat'
import { isNight, withDefaults } from './cockpitSettings'
import { useCelebrationSound } from './useCelebrationSound'
import { createCelebrationQueue } from './celebrationQueue'
import { drawable, exploitable, lastVariation, scaleMetric, scalePoints, smoothPath } from './cockpitTrend'
import CockpitTrendScene from './CockpitTrendScene.vue'
import CockpitCelebrationScene from './CockpitCelebrationScene.vue'

const props = defineProps({
  request: { type: Function, required: true },
  connection: { type: String, required: true }, // connected | interrupted
  configVersion: { type: Number, default: null },

  // ADR-967.11 (DM-4) : the effective configuration served to the device (in memory) ; the operator preview passes its own
  config: { type: Object, default: () => ({}) },
  now: { type: Number, required: true },
  deviceName: { type: String, default: '' },
  wake: { type: Object, default: null }, // { state: Ref<string>, request() } — the shell's wake lock
  preview: { type: Boolean, default: false }, // framed in the Platform device sheet
})

const emit = defineEmits(['configChanged'])

const { t, te, locale } = useI18n()
const { formatValue, ago } = useCockpitFormat()

// ── settings (ADR-967.12, LC-4) : the screen's effective configuration — profile ← its own overrides ─────────────
const settings = computed(() => withDefaults(props.config))
const night = computed(() => isNight(settings.value.night, props.now))
const animate = computed(() => settings.value.animations.enabled && !(night.value && !settings.value.night.animations))
const soundWanted = computed(() => !props.preview && settings.value.sounds.enabled)
const soundAllowed = computed(() => soundWanted.value && !(night.value && !settings.value.night.sounds))
const sound = useCelebrationSound(soundWanted)
const ROTATE_MS = computed(() => settings.value.rotation.seconds * 1000)
const FAMILY_ICON = { commercial: 'tabler-building-store', finance: 'tabler-currency-euro', activity: 'tabler-users', technical: 'tabler-server' }

// the most telling figures first on the overview (only those granted are shown)
// « connected live » is NOT shown : an HTTP session or a socket is not a human presence (ChatGPT LC-2/LC-3 review) —
// the session metrics stay in the activity view under their own honest label, never on the overview
const HEADLINE = ['billing.mrr',
  'companies.active',
  'users.company_accounts',
  'billing.collected_month',
  'companies.total',
  'subscriptions.active',
  'trials.in_progress',
  'billing.arr',
  'companies.paying',
  'devices.online',
  'system.alerts_critical']

// a series (unit `series`) is drawn by the Trends scene, never squeezed into a figure tile
const isSeries = m => m.unit === 'series'
const figures = list => list.filter(m => !isSeries(m))

const VIEWS = [
  { key: 'overview', icon: 'tabler-layout-dashboard', pick: list => HEADLINE.map(k => list.find(m => m.key === k)).filter(Boolean).slice(0, 4) },
  { key: 'trends', icon: 'tabler-chart-area-line', pick: list => list.filter(m => isSeries(m) && exploitable(m)) },
  { key: 'commercial', icon: 'tabler-building-store', pick: list => figures(list).filter(m => m.family === 'commercial') },
  { key: 'finance', icon: 'tabler-currency-euro', pick: list => figures(list).filter(m => m.family === 'finance') },
  { key: 'activity', icon: 'tabler-users', pick: list => figures(list).filter(m => m.family === 'activity') },
  { key: 'systems', icon: 'tabler-server', pick: list => figures(list).filter(m => m.family === 'technical') },
]

const CELEBRATION_MS = 6500
const ENTRY_MS = 1600

// ── values ───────────────────────────────────────────────────────────────
const metrics = ref([])
const ordered = ref(false) // the operator arranged the indicators (LC-2/LC-3 layout) : his order wins on the overview
const contentState = ref('loading') // loading | ready | empty | unavailable | error
const contentAt = ref(null)
let gone = false
let loading = null

const load = async () => {
  if (gone)
    return
  if (loading)
    return loading
  loading = (async () => {
    try {
      const r = await props.request('/cockpit/metrics')
      if (!r || gone)
        return
      if (r.status === 403 || r.status === 503) {
        metrics.value = []
        contentState.value = 'unavailable'
      }
      else if (r.status !== 200) {
        contentState.value = metrics.value.length ? 'ready' : 'error'
      }
      else {
        metrics.value = r.data.metrics || []
        ordered.value = !!r.data.ordered
        contentAt.value = Date.now()
        contentState.value = metrics.value.length ? 'ready' : 'empty'
      }
    }
    catch { /* network : the last authorised values stay, shown as not refreshed */ }
  })()
  try { await loading }
  finally { loading = null }
}

// many facts at once : the values are re-read at most once every 1.5 s (trailing — the last fact is always reflected)
const LOAD_SPACING_MS = 1500
let lastLoadAt = 0
let loadTimer = null

const loadSoon = () => {
  const wait = lastLoadAt + LOAD_SPACING_MS - Date.now()
  if (wait <= 0 && !loadTimer) {
    lastLoadAt = Date.now()

    return load()
  }
  if (!loadTimer) {
    loadTimer = setTimeout(() => {
      loadTimer = null
      lastLoadAt = Date.now()
      load()
    }, Math.max(0, wait))
  }
}

const { shown, moving } = useAnimatedValues(metrics, animate)

// ── realtime ─────────────────────────────────────────────────────────────
const facts = ref([]) // last facts, newest first
const celebration = ref(null) // the scene staged now : { type, count, ids, amount }
const queue = createCelebrationQueue()
let celebrationTimer = null

// one scene at a time ; the next waiting one follows, then the rotation resumes where it was
const stageNext = () => {
  clearTimeout(celebrationTimer)
  celebration.value = animate.value ? queue.next() : null
  if (!celebration.value)
    return
  if (soundAllowed.value)
    sound.play(settings.value.sounds.volume)
  celebrationTimer = setTimeout(stageNext, CELEBRATION_MS)
}

// a fact (or a staged scene) belongs on this screen only while it shows one of the indicators the fact concerns —
// the server filters the feed the same way ; here it also covers what is ALREADY on screen or waiting
const shownKeys = computed(() => new Set(metrics.value.map(m => m.key)))
const allowedHere = e => Array.isArray(e?.metrics) && e.metrics.some(k => shownKeys.value.has(k))

// a permission withdrawn (or an indicator hidden) : the strip forgets the facts it may no longer show, the waiting
// scenes are purged, and a celebration on screen that concerns them ends at once — not only the next ones
watch(shownKeys, () => {
  if (contentState.value === 'loading')
    return
  facts.value = facts.value.filter(allowedHere)
  queue.retain(allowedHere)
  if (celebration.value && !allowedHere(celebration.value))
    stageNext()
})

const endCelebrations = () => {
  clearTimeout(celebrationTimer)
  celebrationTimer = null
  while (queue.next());
  celebration.value = null
}

const live = useCockpitLive({
  storageKey: 'leezr-cockpit-celebrated',
  feed: cursor => props.request(`/cockpit/events${cursor ? `?since=${encodeURIComponent(cursor)}` : ''}`),
  authorize: async (socketId, channelName) => {
    const r = await props.request('/broadcasting/auth', { socket_id: socketId, channel_name: channelName })

    return r?.status === 200 ? r.data.auth : null
  },
  onFacts: list => {
    facts.value = [...list.reverse(), ...facts.value].slice(0, 8)

    // `celebrate` : a fact that JUST happened, never one caught up. Event animations off (or at night without them) :
    // the fact is listed, not staged — but the chime, if allowed, still says it.
    const parties = list.filter(e => e.celebrate && (contentState.value === 'loading' || allowedHere(e)))
    if (parties.length) {
      if (animate.value) {
        parties.forEach(e => queue.push(e))
        if (!celebration.value)
          stageNext()
      }
      else if (soundAllowed.value) {
        sound.play(settings.value.sounds.volume)
      }
    }
    loadSoon() // a fact : the values it affects were invalidated server-side, read them again (coalesced)
  },
  onMetricsChanged: () => loadSoon(),
  onResync: () => load(),
  onPolled: () => { if (live.state.status !== 'live') load() }, // polling : values that move without a fact refresh too
  onConfigChanged: () => emit('configChanged'), // content / application changed remotely : the shell applies it now
})

const liveStatus = computed(() => {
  if (props.connection === 'interrupted')
    return 'offline'

  return live.state.status
})

// ── views and rotation ───────────────────────────────────────────────────
const shownList = computed(() => metrics.value.map(m => shown.value[m.key] || m))
const views = computed(() => {
  const { order, hidden } = settings.value.views
  const rank = k => { const i = order.indexOf(k); return i < 0 ? 99 : i }

  return VIEWS.filter(v => !hidden.includes(v.key)).sort((a, b) => rank(a.key) - rank(b.key))
    .map(v => ({ ...v, metrics: v.key === 'overview' && ordered.value ? figures(shownList.value).slice(0, 4) : v.pick(shownList.value) })).filter(v => v.metrics.length)
})
const viewIndex = ref(0)
const viewStartedAt = ref(Date.now())
const current = computed(() => views.value[viewIndex.value % Math.max(1, views.value.length)] || null)
const rotating = computed(() => settings.value.rotation.enabled && views.value.length > 1)
const progress = computed(() => rotating.value ? Math.min(100, ((props.now - viewStartedAt.value) / ROTATE_MS.value) * 100) : 0)

const paused = ref(false)

let lastNow = null

watch(() => props.now, n => {
  const dt = lastNow === null ? 0 : n - lastNow

  lastNow = n
  if (celebration.value) { // a celebration holds the scene : the rotation waits, then resumes where it was
    viewStartedAt.value += dt

    return
  }
  if (paused.value) {
    viewStartedAt.value = n - pausedAt // frozen where it was
    
    return
  }
  if (!rotating.value || document.visibilityState !== 'visible')
    return
  if (n - viewStartedAt.value >= ROTATE_MS.value) {
    viewIndex.value = (viewIndex.value + 1) % views.value.length
    viewStartedAt.value = n
  }
})
watch(() => views.value.length, n => {
  if (viewIndex.value >= n)
    viewIndex.value = 0
})

let pausedAt = 0

const togglePause = () => {
  paused.value = !paused.value
  pausedAt = Date.now() - viewStartedAt.value
}

const goTo = i => {
  viewIndex.value = i
  viewStartedAt.value = Date.now()
  pausedAt = 0
}

// ── scene entry : the figures rise to their real value (rAF, ease-out) ───────────────────
const entry = ref(1)
let entryFrame = null
const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

const startEntry = () => {
  if (entryFrame !== null)
    cancelAnimationFrame(entryFrame)
  entryFrame = null
  if (!animate.value || reducedMotion() || props.preview) {
    entry.value = 1

    return
  }
  const t0 = performance.now()

  const step = t => {
    const k = Math.min(1, (t - t0) / ENTRY_MS)

    entry.value = k >= 1 ? 1 : 1 - (1 - k) ** 3
    entryFrame = k < 1 ? requestAnimationFrame(step) : null
  }

  entry.value = 0
  entryFrame = requestAnimationFrame(step)
}

watch(() => current.value?.key, (k, old) => { if (k && k !== old) startEntry() })

// animations turned off remotely (setting, night range) : a staged scene ends at once, the counters settle
watch(animate, on => {
  if (!on) {
    endCelebrations()
    startEntry()
  }
})

// ── full screen : the Fullscreen API where the browser has it (WebKit prefix on iPad) ; none on iPhone Safari (the
// home-screen app is full screen there) nor when the installed app already is ──────────────────────────────────
const fsElement = () => document.fullscreenElement || document.webkitFullscreenElement || null

const fsAvailable = !props.preview && typeof document !== 'undefined' && Boolean(document.fullscreenEnabled || document.webkitFullscreenEnabled)
  && !window.matchMedia?.('(display-mode: fullscreen)').matches

const fullscreen = ref(false)

const onFullscreen = () => { fullscreen.value = Boolean(fsElement()) }

const toggleFullscreen = async () => {
  try {
    if (fsElement())
      await (document.exitFullscreen || document.webkitExitFullscreen).call(document)
    else
      await (document.documentElement.requestFullscreen || document.documentElement.webkitRequestFullscreen).call(document.documentElement, { navigationUI: 'hide' })
  }
  catch { /* refused by the browser (no user gesture, policy) : the screen stays as it is */ }
}

// ── orientation (Mission 2) : « auto » follows the device. Portrait / landscape : the screen locks its orientation where
// the browser allows it (Screen Orientation API, full screen — mostly Android) ; when the device still shows the other
// orientation (a wall TV mounted vertically, iOS, a desktop browser), the Command Center turns a quarter. The container
// then measures the turned size, so the layout IS the wanted one. Never in the preview (its format is chosen there).
const orientationWanted = computed(() => props.preview ? 'auto' : (settings.value.orientation?.mode || 'auto'))
const portraitQuery = typeof window !== 'undefined' ? window.matchMedia?.('(orientation: portrait)') : null
const devicePortrait = ref(Boolean(portraitQuery?.matches))
const onOrientation = () => { devicePortrait.value = Boolean(portraitQuery?.matches) }

const lockOrientation = async () => {
  const wanted = orientationWanted.value
  const api = typeof screen !== 'undefined' ? screen.orientation : null
  if (!api)
    return
  try {
    if (wanted === 'auto')
      api.unlock?.()
    else
      await api.lock(wanted)
  }
  catch { /* not allowed here (not full screen, iOS, desktop) : the quarter turn below, ONLY if explicitly chosen */ }
}

// the artificial quarter turn is never imposed (it can hurt an iPhone's safe areas and touch) : explicit choice only
const rotateAllowed = computed(() => !props.preview && settings.value.orientation?.rotate === true)
const turned = computed(() => rotateAllowed.value && orientationWanted.value !== 'auto' && (orientationWanted.value === 'portrait') !== devicePortrait.value)

watch([orientationWanted, fullscreen], lockOrientation)

const counter = computed(() => `${String((viewIndex.value % Math.max(1, views.value.length)) + 1).padStart(2, '0')} / ${String(views.value.length).padStart(2, '0')}`)

// ── presentation ─────────────────────────────────────────────────────────
const clock = computed(() => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(props.now))
const today = computed(() => new Intl.DateTimeFormat(locale.value, { weekday: 'long', day: 'numeric', month: 'long' }).format(props.now))

// a tile's trend : only from a REAL authorised series of the same quantity (MRR ↔ MRR history), last month vs the one
// before, and only when that one is > 0 (cockpitTrend.lastVariation) — never an invented arrow
const TREND_SOURCE = { 'billing.mrr': 'billing.mrr_history' }

const trendOf = m => {
  const src = TREND_SOURCE[m.key] && metrics.value.find(x => x.key === TREND_SOURCE[m.key])
  if (!src || !drawable(src))
    return null
  const values = src.value.series
  const variation = lastVariation(values)
  const points = scalePoints(values, 240, 60, 0.15)

  return {
    spark: smoothPath(points),
    variation,
    text: variation === null ? '' : `${variation >= 0 ? '↗' : '↘'} ${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1, signDisplay: 'always' }).format(variation)} %`,
  }
}

const tile = m => {
  const unavailable = m.quality === 'unavailable'
  const broken = m.error && m.value === null && m.by_currency === null

  return {
    key: m.key,
    label: t(`liveCockpit.metrics.${m.key}.label`),
    icon: FAMILY_ICON[m.family] || 'tabler-chart-line',
    value: unavailable || broken ? null : formatValue(m.unit, entry.value < 1 ? scaleMetric(m, entry.value) : m),
    hint: unavailable ? (m.reason && te(`liveCockpit.reasons.${m.reason}`) ? t(`liveCockpit.reasons.${m.reason}`) : t('liveCockpit.value.unavailable')) : broken ? t('liveCockpit.value.error') : '',
    estimated: m.quality === 'estimated',
    footer: te(`liveCockpit.period.${m.period}`) ? t(`liveCockpit.period.${m.period}`) : '',
    moving: moving.value.has(m.key),
    trend: trendOf(m),
  }
}

const tiles = computed(() => (current.value?.metrics || []).map(tile))

// systems state : only what the granted metrics say (never an invented « all good »)
const systems = computed(() => {
  const crit = metrics.value.find(m => m.key === 'system.alerts_critical')
  const active = metrics.value.find(m => m.key === 'system.alerts_active')
  if (crit && typeof crit.value === 'number')
    return crit.value > 0 ? 'incident' : (active && active.value > 0 ? 'warning' : 'ok')
  if (active && typeof active.value === 'number')
    return active.value > 0 ? 'warning' : 'ok'

  return null
})

const stale = computed(() => props.connection === 'interrupted')

const factText = e => te(`liveCockpit.command.facts.${e.type}`) ? t(`liveCockpit.command.facts.${e.type}`) : t('liveCockpit.command.facts.other')

const factAmount = e => e.payload?.amount_cents && e.payload?.currency
  ? new Intl.NumberFormat(locale.value, { style: 'currency', currency: e.payload.currency }).format(e.payload.amount_cents / 100)
  : ''

// the real total next to a celebration, when this screen is granted it (never a figure it may not show)
const CELEBRATION_TOTAL = { 'company.created': 'companies.active', 'trial.converted': 'subscriptions.active', 'subscription.activated': 'subscriptions.active', 'payment.succeeded': 'billing.collected_month' }

const celebrationTotal = computed(() => {
  const key = celebration.value && CELEBRATION_TOTAL[celebration.value.type]
  const m = key && metrics.value.find(x => x.key === key)
  if (!m || m.quality === 'unavailable' || (m.value === null && !m.by_currency))
    return ''

  return `${t(`liveCockpit.metrics.${m.key}.label`)} · ${formatValue(m.unit, m)}`
})

// a scene that leaves keeps no test hook : the end-to-end checks read only the scene on screen
const unhook = el => {
  el.removeAttribute('data-test')
  el.querySelectorAll('[data-test]').forEach(n => n.removeAttribute('data-test'))
}

const FACT_TONE = { celebration: 'success', success: 'success', warning: 'warning', critical: 'error', info: 'info' }

const latency = computed(() => latencyStats(live.state.latencies))

// exposed for the end-to-end latency measurement of the recipe (read-only, no data beyond the timings)
if (!props.preview)
  window.__leezrCockpitLatency = () => ({ stats: latencyStats(live.state.latencies), samples: [...live.state.latencies], received: live.state.received, transport: live.state.transport, status: live.state.status })

const lastSync = computed(() => contentAt.value ? ago(new Date(contentAt.value).toISOString(), props.now) : '—')

// ── lifecycle ────────────────────────────────────────────────────────────
const onVisible = () => {
  if (document.visibilityState === 'visible' && props.connection === 'connected') {
    load()
    live.pull(true) // back from a suspension : catch up (never celebrated)
  }
}

watch(() => props.configVersion, (v, old) => { if (old !== undefined && v !== old) load() })
watch(() => props.connection, (v, old) => { if (v === 'connected' && old === 'interrupted') { load(); live.pull(true) } })

onMounted(async () => {
  document.addEventListener('visibilitychange', onVisible)
  document.addEventListener('fullscreenchange', onFullscreen)
  document.addEventListener('webkitfullscreenchange', onFullscreen)
  portraitQuery?.addEventListener?.('change', onOrientation)
  lockOrientation()
  await load()
  live.start()
})
onBeforeUnmount(() => {
  gone = true
  live.stop()
  endCelebrations()
  if (entryFrame !== null)
    cancelAnimationFrame(entryFrame)
  clearTimeout(loadTimer)
  document.removeEventListener('visibilitychange', onVisible)
  document.removeEventListener('fullscreenchange', onFullscreen)
  document.removeEventListener('webkitfullscreenchange', onFullscreen)
  portraitQuery?.removeEventListener?.('change', onOrientation)
  metrics.value = []
  if (window.__leezrCockpitLatency)
    delete window.__leezrCockpitLatency
})
</script>

<template>
  <VThemeProvider
    theme="dark"
    with-background
  >
    <section
      class="command-center"
      :class="{ 'command-center--framed': preview, 'command-center--stale': stale, 'command-center--night': night, 'command-center--still': !animate, 'command-center--turned': turned }"
      :style="night ? { '--cc-night-dim': settings.night.dim / 100 } : undefined"
      data-test="cockpit-display"
      :data-live="liveStatus"
      :data-granted="metrics.map(m => m.key).join(' ')"
      :data-views="views.map(v => v.key).join(' ')"
      :data-rotation="rotating ? settings.rotation.seconds : 'off'"
      :data-night="night ? 'on' : 'off'"
      :data-animations="animate ? 'on' : 'off'"
      :data-sound="sound.state.value"
      :data-orientation="orientationWanted"
      :data-turned="turned ? 'true' : 'false'"
    >
      <!-- reference : docs/ui/references/live-cockpit-command-center-reference.png (owner, 2026-12-12) -->
      <header class="cc-top">
        <div>
          <p class="cc-wordmark">
            leezr<span class="cc-wordmark-dot">.</span>
          </p>
          <p class="cc-subtitle">
            {{ t('liveCockpit.command.brand') }}
            <span
              v-if="deviceName"
              class="cc-device"
              data-test="display-device-name"
            >· {{ deviceName }}</span>
          </p>
        </div>
        <div
          class="cc-status"
          role="status"
          aria-live="polite"
        >
          <span
            class="cc-live"
            :class="`cc-live--${liveStatus}`"
            data-test="cockpit-live"
            :data-transport="live.state.transport || 'none'"
          >
            <span
              class="cc-dot"
              aria-hidden="true"
            />
            {{ t(`liveCockpit.command.live.${liveStatus}`) }}
          </span>
          <time
            class="cc-time"
            data-test="cockpit-clock"
          >{{ clock }}</time>
          <span
            data-test="display-state"
            :data-state="connection"
            class="d-sr-only"
          >{{ t(`devices.display.state.${connection}`) }}</span>
        </div>
      </header>

      <VAlert
        v-if="stale && metrics.length"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-4"
        data-test="display-stale"
      >
        {{ t('devices.display.staleBanner') }}
      </VAlert>

      <!-- the current scene : two stacked layers crossfade (opacity / transform only, no layout shift) -->
      <main
        class="cc-body"
        :class="{ 'cc-body--celebrating': celebration }"
      >
        <div
          v-if="current"
          class="cc-stage"
        >
          <Transition
            name="cc-scene"
            @before-leave="unhook"
          >
            <div
              v-if="current.key === 'trends'"
              key="trends"
              class="cc-scene cc-trends"
              data-test="cockpit-grid"
              data-view="trends"
              data-settled="true"
            >
              <CockpitTrendScene
                v-for="m in current.metrics"
                :key="m.key"
                :metric="m"
                :animate="animate"
              />
            </div>
            <div
              v-else-if="tiles.length"
              :key="current.key"
              class="cc-scene cc-grid cockpit-grid"
              :class="[`cc-grid--n${Math.min(tiles.length, 6)}`, { 'cc-grid--overview': current.key === 'overview' }]"
              data-test="cockpit-grid"
              :data-view="current.key"
              :data-settled="entry >= 1 ? 'true' : 'false'"
            >
              <article
                v-for="(tl, i) in tiles"
                :key="tl.key"
                class="cc-tile"
                :class="{ 'cc-tile--moving': tl.moving, 'cc-tile--lead': current.key === 'overview' && i === 0 }"
                :style="{ '--i': i }"
                :data-test="`cockpit-tile-${tl.key}`"
                :aria-label="tl.label"
              >
                <div class="cc-tile-body">
                <span class="cc-label">{{ tl.label }}</span>
                <span
                  v-if="tl.value !== null"
                  class="cc-value"
                  data-test="cockpit-value"
                >{{ tl.value }}</span>
                <span
                  v-else
                  class="cc-value cc-value--none"
                >—</span>
                <span
                  v-if="tl.trend?.text"
                  class="cc-chip"
                  :class="tl.trend.variation >= 0 ? 'is-up' : 'is-down'"
                  data-test="cockpit-tile-trend"
                >{{ tl.trend.text }} <small>{{ t('liveCockpit.command.vsPrevious') }}</small></span>
                <span
                  v-if="tl.hint"
                  class="cc-foot cc-foot--muted"
                >{{ tl.hint }}</span>
                <span
                  v-else
                  class="cc-foot"
                >{{ tl.estimated ? `${t('liveCockpit.quality.estimated')} · ` : '' }}{{ tl.footer }}</span>
                </div>
                <svg
                  v-if="tl.trend"
                  class="cc-spark"
                  viewBox="0 0 240 60"
                  preserveAspectRatio="none"
                  aria-hidden="true"
                  focusable="false"
                ><path
                  :d="tl.trend.spark"
                  pathLength="1"
                /></svg>
              </article>
            </div>
          </Transition>
        </div>
        <!--
          a celebration takes the whole stage, as in the owner's mock-up : brand, LIVE, clock and footer stay ;
          no company name, no replay ; the rotation waits for it
        -->
        <Transition
          name="cc-party"
          mode="out-in"
          @before-leave="unhook"
        >
          <CockpitCelebrationScene
            v-if="celebration"
            :key="celebration.ids[0]"
            :scene="celebration"
            :total="celebrationTotal"
            :animate="animate"
          />
        </Transition>
        <VProgressLinear
          v-if="!current && contentState === 'loading'"
          indeterminate
          color="primary"
        />
        <VAlert
          v-else-if="!current && ['empty', 'unavailable', 'error'].includes(contentState)"
          :type="contentState === 'empty' ? 'info' : 'warning'"
          variant="tonal"
          :data-test="`display-content-${contentState}`"
        >
          {{ t(`devices.display.content${contentState.charAt(0).toUpperCase()}${contentState.slice(1)}`) }}
        </VAlert>
      </main>

      <!-- performance, rotation, systems, latest facts, views -->
      <footer class="cc-bottom">
        <div class="cc-section">
          <span>{{ t('liveCockpit.command.section') }}</span>
          <ol
            class="cc-facts"
            :aria-label="t('liveCockpit.command.factsLabel')"
            data-test="cockpit-facts"
          >
            <li
              v-for="e in facts.slice(0, 3)"
              :key="e.id"
              class="cc-fact"
              :class="`cc-fact--${e.priority}`"
              :data-test="`cockpit-fact-${e.type}`"
            >
              {{ factText(e) }}<template v-if="factAmount(e)">
                · {{ factAmount(e) }}
              </template>
              <span class="cc-fact-time">{{ ago(e.occurred_at, now) }}</span>
            </li>
            <li
              v-if="!facts.length"
              class="cc-fact cc-fact--empty"
            >
              {{ t('liveCockpit.command.noFacts') }}
            </li>
          </ol>
        </div>
        <VProgressLinear
          v-if="rotating"
          :model-value="progress"
          color="primary"
          bg-color="surface-variant"
          height="3"
          class="cc-progress"
          data-test="cockpit-rotation"
          :aria-label="t('liveCockpit.command.rotation')"
        />
        <div class="cc-row">
          <span
            v-if="systems"
            class="cc-systems"
            :class="`cc-systems--${systems}`"
            data-test="cockpit-systems"
          ><span
            class="cc-dot"
            aria-hidden="true"
          />{{ t(`liveCockpit.command.systems.${systems}`) }}</span>
          <span v-else />
          <span
            class="cc-counter"
            data-test="cockpit-counter"
          >{{ counter }}</span>
          <span class="cc-transport">
            <span data-test="cockpit-transport">{{ t(`liveCockpit.command.transport.${live.state.transport || 'polling'}`) }}</span>
            <span
              v-if="latency"
              data-test="cockpit-latency"
            > · {{ t('liveCockpit.command.latency', { p50: latency.p50, p95: latency.p95 }) }}</span>
            <span
              v-if="!stale"
              data-test="display-refresh"
            > · {{ t('liveCockpit.command.updated', { ago: lastSync }) }}</span>
            <span
              v-else
              data-test="display-refresh"
            > · {{ t('devices.display.notRefreshed') }}</span>
          </span>
        </div>
        <nav
          v-if="views.length"
          class="cc-actions"
          :aria-label="t('liveCockpit.command.viewsLabel')"
        >
          <VBtn
            v-if="rotating"
            variant="outlined"
            class="cc-btn"
            :prepend-icon="paused ? 'tabler-player-play' : 'tabler-player-pause'"
            data-test="cockpit-pause"
            :aria-pressed="paused ? 'true' : 'false'"
            @click="togglePause"
          >
            {{ paused ? t('liveCockpit.command.resume') : t('liveCockpit.command.pause') }}
          </VBtn>
          <VBtn
            v-for="(v, i) in views"
            :key="v.key"
            variant="outlined"
            class="cc-btn"
            :class="{ 'cc-btn--current': current?.key === v.key }"
            :aria-current="current?.key === v.key ? 'true' : undefined"
            :data-test="`cockpit-view-${v.key}`"
            @click="goTo(i)"
          >
            {{ t(`liveCockpit.command.views.${v.key}`) }}
          </VBtn>
          <VBtn
            v-if="fsAvailable"
            variant="outlined"
            class="cc-btn"
            :prepend-icon="fullscreen ? 'tabler-minimize' : 'tabler-maximize'"
            data-test="cockpit-fullscreen"
            :aria-pressed="fullscreen ? 'true' : 'false'"
            @click="toggleFullscreen"
          >
            {{ fullscreen ? t('liveCockpit.command.fullscreenExit') : t('liveCockpit.command.fullscreen') }}
          </VBtn>
          <span
            v-if="wake && wake.state.value !== 'idle'"
            class="cc-wake"
            data-test="display-wake-lock"
            :data-wake="wake.state.value"
          >
            <VIcon
              :icon="wake.state.value === 'active' ? 'tabler-bulb' : 'tabler-bulb-off'"
              size="16"
            />
            {{ t(`devices.display.wakeLock.${wake.state.value}`) }}
            <VBtn
              v-if="wake.state.value === 'denied' || wake.state.value === 'released'"
              size="x-small"
              variant="tonal"
              data-test="display-wake-retry"
              @click="wake.request()"
            >
              {{ t('devices.display.wakeLock.retry') }}
            </VBtn>
          </span>
          <!-- celebration sound : ON in the settings, but the browser needs ONE tap before any sound (autoplay) -->
          <VBtn
            v-if="sound.state.value === 'locked' && soundAllowed"
            size="small"
            variant="tonal"
            prepend-icon="tabler-volume"
            data-test="cockpit-sound-unlock"
            @click="sound.unlock()"
          >
            {{ t('liveCockpit.command.soundUnlock') }}
          </VBtn>
          <span
            v-else-if="sound.state.value === 'ready'"
            class="cc-wake"
            data-test="cockpit-sound-on"
          >
            <VIcon
              :icon="soundAllowed ? 'tabler-volume' : 'tabler-volume-off'"
              size="16"
            />
            {{ soundAllowed ? t('liveCockpit.command.soundOn') : t('liveCockpit.command.soundNight') }}
          </span>
        </nav>
      </footer>

      <!-- night range : the page is dimmed (the browser can not drive the screen's brightness) -->
      <div
        v-if="night"
        class="cc-night"
        aria-hidden="true"
        data-test="cockpit-night"
      />

    </section>
  </VThemeProvider>
</template>

<style scoped>
.cc-night {
  position: absolute;
  z-index: 3;
  background: #000;
  inset: 0;
  opacity: var(--cc-night-dim, 0.6);
  pointer-events: none;
}

.command-center--still :deep(*) {
  animation: none !important;
  transition: none !important;
}

/* the owner's reference (Mission 2 immersive) : a deep night blue with depth, glass cards, huge figures */
.command-center {
  --cc-bg: #060914;
  --cc-card: rgba(20, 27, 48, 0.72);
  --cc-line: rgba(255, 255, 255, 0.09);
  --cc-muted: rgba(226, 232, 240, 0.62);
  --cc-green: #4ade80;
  --cc-accent: rgb(var(--v-theme-primary));

  position: relative;
  display: flex;
  flex-direction: column;
  padding-block: clamp(1rem, 3.5vh, 2.75rem);
  padding-inline: clamp(1rem, 3vw, 2.75rem);

  /* edge to edge (viewport-fit=cover) : nothing under a notch or the home indicator */
  padding-block-end: max(clamp(1rem, 3.5vh, 2.75rem), env(safe-area-inset-bottom, 0px));
  padding-block-start: max(clamp(1rem, 3.5vh, 2.75rem), env(safe-area-inset-top, 0px));
  padding-inline-end: max(clamp(1rem, 3vw, 2.75rem), env(safe-area-inset-right, 0px));
  padding-inline-start: max(clamp(1rem, 3vw, 2.75rem), env(safe-area-inset-left, 0px));
  overflow: hidden;
  background:
    radial-gradient(ellipse 70% 55% at 12% -10%, rgba(var(--v-theme-primary), 0.22), transparent 70%),
    radial-gradient(ellipse 60% 50% at 100% 110%, rgba(56, 189, 248, 0.12), transparent 70%),
    linear-gradient(180deg, #0a1024 0%, var(--cc-bg) 60%);
  color: #f8fafc;
  font-variant-numeric: tabular-nums;
  container: cc / inline-size;
  isolation: isolate;
  gap: clamp(0.75rem, 2.2vh, 1.5rem);
  min-block-size: 100dvh;
}

/* a quarter turn : the box takes the viewport's swapped size, then turns about its top-left corner to fill it */
.command-center--turned {
  position: fixed;
  z-index: 1;
  overflow: auto;
  block-size: 100dvw;
  inline-size: 100dvh;
  inset-block-start: 0;
  inset-inline-start: 0;
  min-block-size: 0;
  transform: rotate(90deg) translateY(-100%);
  transform-origin: 0 0;
}

.command-center--framed {
  border: 6px solid #1e2330;
  border-radius: 28px;
  min-block-size: 34rem;
}

.cc-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
}

.cc-wordmark {
  margin: 0;
  font-size: clamp(2rem, 3.6cqi, 3.25rem);
  font-weight: 700;
  letter-spacing: 0.12em;
  line-height: 1;
}

.cc-wordmark-dot {
  color: var(--cc-accent);
}

.cc-subtitle {
  margin: 0.6rem 0 0;
  color: var(--cc-muted);
  font-size: clamp(0.75rem, 1.1cqi, 1.05rem);
  letter-spacing: 0.2em;
  text-transform: uppercase;
}

.cc-device {
  letter-spacing: 0.08em;
  text-transform: none;
}

.cc-status {
  display: flex;
  align-items: center;
  gap: clamp(0.75rem, 2cqi, 2rem);
  padding-block-start: 0.5rem;
}

.cc-live {
  display: inline-flex;
  align-items: center;
  font-size: clamp(0.85rem, 1.2cqi, 1.15rem);
  font-weight: 600;
  gap: 0.5rem;
  letter-spacing: 0.2em;
  text-transform: uppercase;
}

.cc-live--live { color: var(--cc-green); }
.cc-live--polling,
.cc-live--connecting { color: rgb(var(--v-theme-warning)); }
.cc-live--offline { color: rgb(var(--v-theme-error)); }

.cc-dot {
  display: inline-block;
  flex: none;
  border-radius: 50%;
  background: currentcolor;
  block-size: 0.7em;
  inline-size: 0.7em;
}

.cc-live--live .cc-dot {
  animation: cc-pulse 1.8s ease-in-out infinite;
}

.cc-time {
  font-size: clamp(1rem, 1.5cqi, 1.4rem);
  letter-spacing: 0.15em;
}

.cc-body {
  position: relative;
  display: flex;
  flex: 1;
  flex-direction: column;
  min-block-size: 0;
}

/* the scenes are stacked in one cell : the one leaving fades out while the next fades in — no layout jump */
.cc-stage {
  display: grid;
  flex: 1;
  grid-template: minmax(0, 1fr) / minmax(0, 1fr);
  min-block-size: min(50dvh, 22rem); /* a short screen (phone in landscape) scrolls rather than crushing the scene */
}

.cc-scene {
  grid-area: 1 / 1;
  min-block-size: 0;
}

.cc-trends {
  display: flex;
  overflow: hidden;
  flex-direction: column;
  gap: 2rem;
}

/* the grid fills the whole surface : as many rows as needed, each stretched */
.cc-grid {
  display: grid;
  gap: clamp(0.75rem, 1.4cqi, 1.25rem);
  grid-auto-rows: minmax(clamp(9rem, 22vh, 16rem), 1fr);
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 17rem), 1fr)); /* a wall of 10 : 3 columns on a tablet, 4 to 6 on a TV */
}

.cc-tile {
  position: relative;
  display: flex;
  overflow: hidden;
  container-type: size;
  flex-direction: column;
  padding-block: clamp(0.6rem, 1.3cqi, 2rem);
  padding-inline: clamp(1rem, 1.8cqi, 1.75rem);
  border: 1px solid var(--cc-line);
  border-radius: 20px;
  background:
    linear-gradient(160deg, rgba(255, 255, 255, 0.06), transparent 45%),
    var(--cc-card);
  box-shadow: 0 1.5rem 3rem -1.5rem rgba(0, 0, 0, 0.7), inset 0 1px 0 rgba(255, 255, 255, 0.06);
  transition: border-color 0.6s, box-shadow 0.6s;
}

/* the card's content : label, figure, variation, note — stacked ; on a very short card the note sits beside the figure */
.cc-tile-body {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: clamp(0.3rem, 6cqb, 1rem);
  min-block-size: 0;
}

/* the lead figure of the overview glows a little more */
.cc-tile--lead {
  border-color: rgba(var(--v-theme-primary), 0.4);
  background:
    radial-gradient(ellipse 80% 70% at 0% 0%, rgba(var(--v-theme-primary), 0.22), transparent 70%),
    var(--cc-card);
}

.cc-tile--moving {
  border-color: rgba(var(--v-theme-primary), 0.85);
  box-shadow: 0 0 2.5rem rgba(var(--v-theme-primary), 0.3);
}

.cc-chip {
  align-self: flex-start;
  padding: 0.2em 0.7em;
  border-radius: 999px;
  font-size: clamp(0.8rem, 4.5cqi, 1.15rem);
  font-weight: 600;
}

.cc-chip small {
  font-weight: 400;
  opacity: 0.7;
}

.cc-chip.is-up { background: rgba(74, 222, 128, 0.14); color: var(--cc-green); }
.cc-chip.is-down { background: rgba(var(--v-theme-warning), 0.14); color: rgb(var(--v-theme-warning)); }

/* the tile's sparkline : the same real series, drawn at the bottom of the card */
.cc-spark {
  position: absolute;
  z-index: -1;
  block-size: 38%;
  inline-size: 100%;
  inset-block-end: 0;
  inset-inline: 0;
  opacity: 0.55;
}

.cc-spark path {
  fill: none;
  stroke: rgb(var(--v-theme-primary));
  stroke-width: 3;
  vector-effect: non-scaling-stroke;
}

.cc-label {
  color: var(--cc-muted);
  font-size: clamp(0.75rem, 1.05cqi, 1rem);
  letter-spacing: 0.18em;
  text-transform: uppercase;
}

.cc-value {
  flex: 1;
  font-size: clamp(2.5rem, 5.6cqi, 5.5rem);
  font-size: clamp(2.25rem, min(15cqi, 38cqb), 8rem); /* sized by the card : an amount stays on one line */
  font-weight: 700;
  letter-spacing: -0.02em;
  line-height: 1.05;
  overflow-wrap: anywhere;
  text-shadow: 0 0 2rem rgba(var(--v-theme-primary), 0.25);
}

/* the overview, as in the owner's reference : two by two, filling the screen */
@container cc (width >= 900px) {
  .cc-grid--overview {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

/* a wall screen never scrolls : however many indicators a view holds, its rows share the stage (each card then
   scales its own content to its size — container query units) ; a narrow screen (phone) keeps scrolling cards */
@container cc (width >= 600px) {
  .cc-grid {
    block-size: 100%;
    grid-auto-rows: minmax(0, 1fr);
  }
}

/* a short card (many indicators on one view) : everything it says stays — label, figure, variation, period and the
   « Estimé » mark — only smaller ; just the decorative sparkline steps aside */
@container (block-size < 170px) {
  .cc-tile-body > * {
    flex-shrink: 0;
  }

  .cc-value {
    flex: 0 0 auto;
    font-size: clamp(1.25rem, min(14cqi, 34cqb), 2.5rem);
  }

  .cc-chip {
    font-size: 0.75rem;
  }

  .cc-foot {
    font-size: clamp(0.7rem, 11cqb, 0.85rem);
    line-height: 1.25; /* a longer note (« Non mesuré : … ») wraps, never cut */
  }

  .cc-spark {
    display: none;
  }
}

@container (block-size < 140px) {
  .cc-tile-body {
    flex-flow: row wrap;
    align-content: center;
    align-items: baseline;
    column-gap: 0.75rem;
    row-gap: 0.15rem;
  }

  .cc-label {
    flex-basis: 100%;
  }

  .cc-foot {
    flex: 1 1 7rem;
  }
}

@container (block-size < 110px) {
  .cc-label {
    font-size: 0.7rem;
    letter-spacing: 0.1em;
  }

  .cc-chip small {
    display: none; /* « vs mois précédent » : the arrow and the % stay */
  }
}

.cc-value--none {
  color: var(--cc-muted);
}

.cc-foot {
  color: var(--cc-accent);
  font-size: clamp(0.85rem, 1.25cqi, 1.2rem);
}


.cc-foot--muted {
  color: var(--cc-muted);
}

.cc-bottom {
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
}

.cc-section {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  color: var(--cc-muted);
  font-size: clamp(0.75rem, 1cqi, 0.95rem);
  gap: 0.5rem 1.5rem;
  letter-spacing: 0.2em;
  text-transform: uppercase;
}

.cc-facts {
  display: flex;
  overflow: hidden;
  padding: 0;
  margin: 0;
  gap: 1.5rem;
  letter-spacing: 0.04em;
  list-style: none;
  min-inline-size: 0;
  text-transform: none;
}

.cc-fact {
  white-space: nowrap;
}

.cc-fact:first-child:not(.cc-fact--empty) {
  color: #f8fafc;
}

@media (prefers-reduced-motion: no-preference) {
  .cc-fact:first-child:not(.cc-fact--empty) {
    animation: cc-enter 0.5s ease-out;
  }
}

.cc-fact--celebration,
.cc-fact--success { color: var(--cc-green); }
.cc-fact--warning { color: rgb(var(--v-theme-warning)); }
.cc-fact--critical { color: rgb(var(--v-theme-error)); }

.cc-fact-time {
  margin-inline-start: 0.5rem;
  color: var(--cc-muted);
}

.cc-progress :deep(.v-progress-linear__determinate) {
  transition: width 1s linear;
}

.cc-row {
  display: grid;
  align-items: center;
  color: var(--cc-muted);
  font-size: clamp(0.75rem, 1cqi, 0.95rem);
  gap: 1rem;
  grid-template-columns: 1fr auto 1fr;
}

.cc-systems {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.cc-systems--ok { color: var(--cc-green); }
.cc-systems--warning { color: rgb(var(--v-theme-warning)); }
.cc-systems--incident { color: rgb(var(--v-theme-error)); }

.cc-counter {
  letter-spacing: 0.12em;
}

.cc-transport {
  text-align: end;
}

.cc-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
}

.cc-btn {
  border-color: var(--cc-line);
  background: var(--cc-card);
  color: #e2e8f0;
  letter-spacing: 0.02em;
  text-transform: none;
}

.cc-btn--current {
  border-color: rgba(var(--v-theme-primary), 0.9);
  color: #fff;
}

.cc-wake {
  display: inline-flex;
  align-items: center;
  margin-inline-start: auto;
  color: var(--cc-muted);
  font-size: 0.8rem;
  gap: 0.35rem;
}


.command-center--stale .cc-tile {
  opacity: 0.6;
}

/* scenes and celebrations : opacity and transform only, and only when motion is welcome */
@media (prefers-reduced-motion: no-preference) {
  .cc-scene-enter-active,
  .cc-scene-leave-active {
    transition: opacity 0.9s ease, transform 0.9s cubic-bezier(0.2, 0.8, 0.2, 1);
  }

  .cc-scene-enter-from {
    opacity: 0;
    transform: translateY(1.5rem) scale(0.985);
  }

  .cc-scene-leave-to {
    opacity: 0;
    transform: scale(1.015);
  }

  .cc-scene-enter-active .cc-tile {
    animation: cc-enter 0.8s calc(var(--i, 0) * 90ms) cubic-bezier(0.2, 0.8, 0.2, 1) both;
  }

  .cc-party-enter-active,
  .cc-party-leave-active {
    transition: opacity 0.6s ease, transform 0.6s ease;
  }

  .cc-party-enter-from,
  .cc-party-leave-to {
    opacity: 0;
    transform: scale(1.04);
  }
}

.cc-scene-leave-active {
  pointer-events: none;
}

/* while a celebration holds the stage, the scene underneath steps back (opacity only ; faded only when motion is welcome) */
.cc-body--celebrating .cc-stage {
  opacity: 0;
}

@media (prefers-reduced-motion: no-preference) {
  .cc-stage {
    transition: opacity 0.5s;
  }
}

@keyframes cc-pulse {
  50% { opacity: 0.3; }
}

@keyframes cc-enter {
  from { opacity: 0; transform: translateY(1rem); }
}

/* phone : one column, the clock under the brand */
@container cc (width < 600px) {
  .cc-top {
    flex-direction: column;
  }

  .cc-row {
    grid-template-columns: 1fr auto;
  }

  .cc-transport {
    grid-column: 1 / -1;
    text-align: start;
  }
}

@media (prefers-reduced-motion: reduce) {
  .cc-live--live .cc-dot,
  .cc-fact:first-child {
    animation: none;
  }

  .cc-progress :deep(.v-progress-linear__determinate),
  .cc-tile {
    transition: none;
  }
}
</style>
