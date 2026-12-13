<script setup>
/**
 * ADR-967.10 (LC-2 + LC-3), Mission 2 — the Platform Command Center : what a device paired for the Live Cockpit shows
 * (and, framed, the profile preview). A STRICT reproduction of the owner's mock-up
 * (docs/bmad/device-manager-live-cockpit/reference-maquette/maquette.html) on its own design system (commandCenter.css,
 * independent of Vuexy) : header (wordmark, LIVE, clock), the scene, the rotation's progress, the status line, the controls.
 * Scenes : 01 the figures by pages of four (2 × 2), 02 the graph of a real series, 03 the platform's activity (registered
 * users, sign-ins per hour), 04 / 05 the celebrations (new company, payment confirmed).
 *  - values : ONLY the metrics granted to this device, read through the authorised API (never a value from the socket) ;
 *  - realtime : useCockpitLive — Reverb signal when the server offers it, polling otherwise ; never a false LIVE ;
 *  - celebrations : a bounded, de-duplicated, grouped queue ; the rotation waits while one plays ; never a replay ;
 *  - animations : the mock-up's own, none when the settings turn them off or with prefers-reduced-motion.
 * No fake data, no simulation control. 403 / 503 empty the screen ; a lost connection keeps the last authorised values,
 * dimmed and said « not refreshed » ; unmounting drops them.
 */
import { latencyStats, useCockpitLive } from './useCockpitLive'
import { useAnimatedValues } from './useAnimatedValues'
import { useCockpitFormat } from './useCockpitFormat'
import { CELEBRATION_OF, CELEBRATION_TYPES, isNight, withDefaults } from './cockpitSettings'
import { useCelebrationSound } from './useCelebrationSound'
import { createCelebrationQueue } from './celebrationQueue'
import { drawable, exploitable, lastVariation, scaleMetric, splitCurrencies } from './cockpitTrend'
import CockpitTrendScene from './CockpitTrendScene.vue'
import CockpitCelebrationScene from './CockpitCelebrationScene.vue'
import CockpitActivityScene from './CockpitActivityScene.vue'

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

// the activity scene (mock-up scene 03) : its bars are the sign-ins per hour ; its hero the registered users ; in green the
// accounts recently active (never a certain human presence)
const ACTIVITY = { hourly: 'users.logins_hourly_24h', hero: ['users.company_accounts'], active: ['users.recently_active_accounts_5m', 'sessions.company_5m'] }

// the hourly series : 24 hours, some measured (an hour not covered is null — never drawn as a zero)
const hourlyUsable = m => Boolean(m) && m.quality !== 'unavailable' && Array.isArray(m.value?.series) && m.value.series.length >= 2
  && m.value.series.some(v => typeof v === 'number')

const activityPick = list => ({
  hero: ACTIVITY.hero.map(k => list.find(m => m.key === k)).find(Boolean) || null,
  active: ACTIVITY.active.map(k => list.find(m => m.key === k)).find(Boolean) || null,
})

// the overview : the headline figures first ; a screen granted few of them (the owner's iPhone : one) completes it with its
// other figures — never the session ones (activity family, not a presence) — so it is a page of big figures, not one
const overviewPick = list => {
  const head = HEADLINE.flatMap(k => list.filter(m => (m.baseKey || m.key) === k)) // a figure in two currencies : both

  return [...head, ...figures(list).filter(m => !head.includes(m) && m.family !== 'activity')].slice(0, 4)
}

const VIEWS = [
  { key: 'overview', pick: overviewPick },

  // the revenue collected first (the mock-up's scene 02), then the other real series
  { key: 'trends', pick: list => list.filter(m => isSeries(m) && m.key !== ACTIVITY.hourly && exploitable(m)).sort((a, b) => ((b.baseKey || b.key) === 'billing.collected_daily_30d') - ((a.baseKey || a.key) === 'billing.collected_daily_30d')) },
  { key: 'commercial', pick: list => figures(list).filter(m => m.family === 'commercial') },
  { key: 'finance', pick: list => figures(list).filter(m => m.family === 'finance') },
  { key: 'activity', pick: list => figures(list).filter(m => m.family === 'activity') },
  { key: 'systems', pick: list => figures(list).filter(m => m.family === 'technical') },
]

const CELEBRATION_MS = computed(() => (settings.value.celebrations?.seconds || 6) * 1000) // the profile's duration
const ENTRY_MS = 1100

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
        celebrated.value = new Set(r.data.celebrations || [])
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
  celebrationTimer = setTimeout(stageNext, CELEBRATION_MS.value)
}

// a fact (or a staged scene) belongs on this screen only while it shows one of the indicators the fact concerns —
// the server filters the feed the same way ; here it also covers what is ALREADY on screen or waiting
const shownKeys = computed(() => new Set(metrics.value.map(m => m.key)))

// a celebration this screen may RECEIVE (its own capability) passes whatever the indicators shown (owner / ChatGPT)
const celebrated = ref(new Set())

// a preview's sample scene (fictitious, never a real fact) is not subject to a screen's grant
const isDemo = e => props.preview && (e?.ids?.[0] ?? e?.id ?? '').startsWith('demo-')

const allowedHere = e => isDemo(e) || (e?.priority === 'celebration' && celebrated.value.has(e.type))
  || (Array.isArray(e?.metrics) && e.metrics.some(k => shownKeys.value.has(k)))

// a permission withdrawn (or an indicator hidden) : the strip forgets the facts it may no longer show, the waiting
// scenes are purged, and a celebration on screen that concerns them ends at once — not only the next ones
watch([shownKeys, celebrated], () => {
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

// the profile decides which received events are STAGED (presentation) ; receiving them stays the screen's capability
const staged = e => {
  const kind = CELEBRATION_OF[e?.type]

  return !kind || (settings.value.celebrations?.types || CELEBRATION_TYPES).includes(kind)
}

// previews only (profile editor) : a celebration of this kind with fictitious content, never a real fact
const demoCelebration = kind => {
  if (!props.preview)
    return
  const type = Object.keys(CELEBRATION_OF).find(k => CELEBRATION_OF[k] === kind)

  queue.push({ id: `demo-${kind}-${Date.now()}`, type, priority: 'celebration', metrics: [], occurred_at: new Date().toISOString(),
    payload: kind === 'payment_succeeded' ? { amount_cents: 4900, currency: 'EUR' } : {}, details: { company: t('liveCockpit.profiles.celebrations.demoCompany') } })
  if (!celebration.value)
    stageNext()
}

defineExpose({ demoCelebration })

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
    const parties = list.filter(e => e.celebrate && staged(e) && (contentState.value === 'loading' || allowedHere(e)))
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

// ── scenes and rotation ──────────────────────────────────────────────────
// Each view gives one or more scenes, as in the owner's mock-up : the figures by pages of FOUR (its 2 × 2 grid — more
// indicators never squeeze the composition, they get another page), a scene per real series (the graph), the activity
// scene when its hourly series is granted. The operator's order / hidden views (LC-4) still apply.
// multi-currency (owner, option A) : one figure / one graph per currency, the profile's currencies only, never summed
const shownList = computed(() => splitCurrencies(metrics.value.map(m => shown.value[m.key] || m), settings.value.currencies?.selected || []))
const byKey = computed(() => new Map(shownList.value.map(m => [m.key, m])))
const PAGE = 4

const pages = (view, list) => {
  const out = []
  for (let i = 0; i < list.length; i += PAGE)
    out.push({ key: `${view}:${i / PAGE}`, view, kind: 'tiles', metrics: list.slice(i, i + PAGE) })

  return out
}

const overviewShown = computed(() => settings.value.views.hidden.includes('overview') ? []
  : (ordered.value ? figures(shownList.value).slice(0, 4) : overviewPick(shownList.value)))

const views = computed(() => {
  const { order, hidden } = settings.value.views
  const rank = k => (order.includes(k) ? order.indexOf(k) : 99)

  return VIEWS.filter(v => !hidden.includes(v.key)).sort((a, b) => rank(a.key) - rank(b.key))
    .map(v => {
      const list = v.key === 'overview' && ordered.value ? figures(shownList.value).slice(0, 4) : v.pick(shownList.value)
      let scenes

      if (v.key === 'trends')
        scenes = list.map(m => ({ key: `trends:${m.key}`, view: 'trends', kind: 'graph', metrics: [m] }))
      else if (v.key === 'activity') {
        const hourly = byKey.value.get(ACTIVITY.hourly)
        const lead = activityPick(shownList.value)

        scenes = hourlyUsable(hourly)
          ? [
            { key: 'activity:scene', view: 'activity', kind: 'activity', metrics: [hourly, lead.hero, lead.active].filter(Boolean) },
            ...pages('activity', list.filter(m => m !== lead.hero && m !== lead.active)),
          ]
          : pages('activity', list)
      }
      else if (v.key === 'overview')
        scenes = pages('overview', list.slice(0, PAGE))

      // a thematic view that would only repeat the overview's figures is not shown (the same figure twice in a rotation)
      else if (overviewShown.value.length && list.every(m => overviewShown.value.includes(m)))
        scenes = []
      else
        scenes = pages(v.key, list)

      return { ...v, scenes }
    })
    .filter(v => v.scenes.length)
})

const scenes = computed(() => views.value.flatMap(v => v.scenes))
const sceneIndex = ref(0)
const sceneStartedAt = ref(Date.now())
const cycle = ref(0) // a new scene (or a restart) : the progress bar starts again
const current = computed(() => scenes.value[sceneIndex.value % Math.max(1, scenes.value.length)] || null)
const rotating = computed(() => settings.value.rotation.enabled && scenes.value.length > 1)

const paused = ref(false)

let lastNow = null
let pausedAt = 0

const advance = i => {
  sceneIndex.value = i
  sceneStartedAt.value = Date.now()
  cycle.value++
}

watch(() => props.now, n => {
  const dt = lastNow === null ? 0 : n - lastNow

  lastNow = n
  if (celebration.value) { // a celebration holds the screen : the rotation waits, then resumes where it was
    sceneStartedAt.value += dt

    return
  }
  if (paused.value) {
    sceneStartedAt.value = n - pausedAt // frozen where it was

    return
  }
  if (!rotating.value || document.visibilityState !== 'visible')
    return
  if (n - sceneStartedAt.value >= ROTATE_MS.value)
    advance((sceneIndex.value + 1) % scenes.value.length)
})
watch(() => scenes.value.length, n => {
  if (sceneIndex.value >= n)
    advance(0)
})

const togglePause = () => {
  paused.value = !paused.value
  pausedAt = Date.now() - sceneStartedAt.value
}

const goTo = view => {
  const i = scenes.value.findIndex(s => s.view === view)
  if (i >= 0) {
    advance(i)
    pausedAt = 0
  }
}

// ── scene entry : the money figures rise to their real value, as the mock-up's count() (94 % → 100 %, 1.1 s) ──────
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

// Mission 2 (owner, 3rd review) : a screen to be watched, not operated — the controls stay hidden and appear on a touch,
// a mouse move or the keyboard, then hide again by themselves ; a keyboard focus inside keeps them shown (CSS :focus-visible)
const controlsShown = ref(false)
let controlsTimer = null

const reveal = () => {
  if (props.preview)
    return
  controlsShown.value = true
  clearTimeout(controlsTimer)
  controlsTimer = setTimeout(() => { controlsShown.value = false }, 4000)
}

onBeforeUnmount(() => clearTimeout(controlsTimer))

// what needs ONE touch is said discreetly in the status line (the sound the browser holds back, the screen's wake lock)
const tapHint = computed(() => {
  if (props.preview)
    return ''
  if (sound.state.value === 'locked' && soundAllowed.value)
    return t('liveCockpit.command.tapHint.sound')
  if (props.wake && ['denied', 'released'].includes(props.wake.state.value))
    return t('liveCockpit.command.tapHint.wake')

  return ''
})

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

// ── the box (owner's Smart TV, 2026-12-13 : a thin band at the top, the rest white) — the TV's embedded browser knows
// neither container queries (cqi / cqb, @container) nor dvh, so the unit and the portrait layout can not come from
// CSS alone. The component MEASURES its own box (every browser) : the mock-up's pixel (--u, in px), the box width
// (--cc-w) and portrait / landscape (a class). Modern CSS only refines it (@supports).
const root = ref(null)
const box = ref({ w: 0, h: 0 })
let sizer = null

const measure = () => {
  const el = root.value
  if (!el)
    return
  const w = el.clientWidth || window.innerWidth || 0
  const h = el.clientHeight || window.innerHeight || 0
  if (w !== box.value.w || h !== box.value.h)
    box.value = { w, h }
}

const portrait = computed(() => box.value.h > box.value.w)

// landscape : the mock-up's 768 × 457 box fitted to the screen ; portrait : the same values on a 360 × 700 base
const unit = computed(() => {
  const { w, h } = box.value
  if (!w || !h)
    return null

  return portrait.value ? Math.min(w / 360, h / 700) : Math.min(w / 768, h / 457)
})

const boxStyle = computed(() => unit.value === null ? {} : { '--u': `${unit.value.toFixed(4)}px`, '--cc-w': `${box.value.w}px` })

onMounted(() => {
  measure()
  if (typeof ResizeObserver === 'function' && root.value) {
    sizer = new ResizeObserver(measure)
    sizer.observe(root.value)
  }
  window.addEventListener('resize', measure)
  window.addEventListener('orientationchange', measure)
})
onBeforeUnmount(() => {
  sizer?.disconnect()
  window.removeEventListener('resize', measure)
  window.removeEventListener('orientationchange', measure)
})

const counter = computed(() => `${String((sceneIndex.value % Math.max(1, scenes.value.length)) + 1).padStart(2, '0')} / ${String(scenes.value.length).padStart(2, '0')}`)

// ── presentation ─────────────────────────────────────────────────────────
const clock = computed(() => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(props.now))

// a tile's trend : only from a REAL authorised series of the same quantity (MRR ↔ MRR history), last month vs the one
// before, and only when that one is > 0 (cockpitTrend.lastVariation) — never an invented arrow
const TREND_SOURCE = { 'billing.mrr': 'billing.mrr_history' }

const trendOf = m => {
  const base = m.baseKey || m.key
  const src = TREND_SOURCE[base] && metrics.value.find(x => x.key === TREND_SOURCE[base])

  // a figure in one currency is compared only with a series in that same currency
  if (!src || !drawable(src) || (m.currency && src.value?.currency !== m.currency))
    return null
  const variation = lastVariation(src.value.series)
  if (variation === null)
    return null

  return {
    // a change that rounds to 0 % is neither a rise nor a fall (found on DEV : « ↗ 0 % » in green)
    flat: Math.abs(variation) < 0.05,
    up: variation >= 0,
    text: `${Math.abs(variation) < 0.05 ? '→' : variation >= 0 ? '↗' : '↘'} ${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }).format(Math.abs(variation))} % ${t('liveCockpit.command.vsPrevious')}`,
  }
}

// money as the mock-up writes it : whole amounts without « ,00 » (8 750 €), cents only when there are some ; each
// currency on its own, never summed
const money = (cents, currency) => new Intl.NumberFormat(locale.value, { style: 'currency', currency, minimumFractionDigits: cents % 100 === 0 ? 0 : 2 }).format(cents / 100)

const display = (unit, v) => {
  if (unit === 'money' && v && v.quality !== 'unavailable' && v.by_currency && Object.keys(v.by_currency).length)
    return Object.entries(v.by_currency).map(([c, n]) => money(Math.round(n), c)).join(' · ')

  return formatValue(unit, v)
}

// the money figures rise from 94 % of their value on the scene's entry, the others are shown as they are (mock-up)
const entering = m => {
  if (m.unit !== 'money' || entry.value >= 1)
    return m
  const r = scaleMetric(m, 0.94 + 0.06 * entry.value)

  // while rising, whole euros (no cents flickering) ; the settled figure is the exact API value
  return r.by_currency ? { ...r, by_currency: Object.fromEntries(Object.entries(r.by_currency).map(([c, n]) => [c, Math.round(n / 100) * 100])) } : r // eslint-disable-line camelcase
}

// a breakdown (companies by status) : each figure in the mock-up's number style, its status written small beside it
const tile = m => {
  const unavailable = m.quality === 'unavailable'
  const broken = m.error && m.value === null && m.by_currency === null
  const trend = unavailable || broken ? null : trendOf(m)

  // what HAPPENED today, by kind of event (created, activated, suspended…) — a zero or an unreadable source says nothing
  const moved = m.today && typeof m.today === 'object' ? m.today : null

  const today = !unavailable && !broken && moved && Number.isInteger(moved.count) && moved.count > 0
    ? t(`liveCockpit.value.today.${moved.kind}`, { n: `+${new Intl.NumberFormat(locale.value).format(moved.count)}` }, moved.count) : ''

  return {
    key: m.key,
    label: m.currency ? `${t(`liveCockpit.metrics.${m.baseKey}.label`)} · ${m.currency}` : t(`liveCockpit.metrics.${m.key}.label`),
    value: unavailable || broken ? null : display(m.unit, entering(m)),
    parts: unavailable || broken || m.unit !== 'breakdown' ? null
      : Object.entries(m.value || {}).map(([k, n]) => ({ key: k, n: new Intl.NumberFormat(locale.value).format(n), label: te(`liveCockpit.companyStatus.${k}`) ? t(`liveCockpit.companyStatus.${k}`) : k })),
    today,
    note: unavailable ? (m.reason && te(`liveCockpit.reasons.${m.reason}`) ? t(`liveCockpit.reasons.${m.reason}`) : t('liveCockpit.value.unavailable'))
      : broken ? t('liveCockpit.value.error')
        : trend ? trend.text
          : [m.quality === 'estimated' ? t('liveCockpit.quality.estimated') : '', m.period !== 'instant' && te(`liveCockpit.period.${m.period}`) ? t(`liveCockpit.period.${m.period}`) : ''].filter(Boolean).join(' · '),
    tone: unavailable || broken ? 'muted' : trend && !trend.flat ? (trend.up ? 'green' : 'red') : 'purple',
    trend: Boolean(trend),
    moving: moving.value.has(m.baseKey || m.key),
  }
}

const tiles = computed(() => current.value?.kind === 'tiles' ? current.value.metrics.map(tile) : [])

const sceneLabel = computed(() => {
  const v = current.value?.view
  if (!v)
    return ''

  // « temps réel » only while the realtime connection really is up (LC-2 : polling is never presented as live)
  const name = v === 'overview' ? t('liveCockpit.command.overviewTitle') : t(`liveCockpit.command.views.${v}`)

  return live.state.status === 'live' ? t('liveCockpit.command.sceneLabel', { view: name }) : name
})

// the activity scene : registered users (the hero), connections per hour (the bars), recently active accounts (5 min)
const activity = computed(() => {
  if (current.value?.kind !== 'activity')
    return null
  const hourly = byKey.value.get(ACTIVITY.hourly)
  const { hero, active } = activityPick(shownList.value)

  return {
    hourly,
    hero: hero && hero.quality !== 'unavailable' && typeof hero.value === 'number' ? hero : null,
    active: active && active.quality !== 'unavailable' && typeof active.value === 'number' ? active : null,
  }
})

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

// the real total under a celebration (the mock-up's « N entreprises sur Leezr »), only one this screen is granted
const celebrationTotal = computed(() => {
  const type = celebration.value?.type
  if (!type)
    return ''
  const real = key => metrics.value.find(x => x.key === key && x.quality !== 'unavailable' && (x.value !== null || x.by_currency)) || null

  if (type === 'company.created') {
    const total = real('companies.total')
    if (total && typeof total.value === 'number')
      return t('liveCockpit.celebrate.companiesTotal', { n: new Intl.NumberFormat(locale.value).format(total.value) })
    const active = real('companies.active')

    return active ? `${t('liveCockpit.metrics.companies.active.label')} · ${display(active.unit, active)}` : ''
  }
  if (type === 'payment.succeeded') {
    const month = real('billing.collected_month')

    return month ? t('liveCockpit.celebrate.collectedTotal', { amount: display(month.unit, month) }) : ''
  }
  const subs = real('subscriptions.active')

  return subs ? `${t('liveCockpit.metrics.subscriptions.active.label')} · ${display(subs.unit, subs)}` : ''
})

// a scene that leaves keeps no test hook : the end-to-end checks read only the scene on screen
const unhook = el => {
  el.removeAttribute('data-test')
  el.querySelectorAll('[data-test]').forEach(n => n.removeAttribute('data-test'))
}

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

// the screen's configuration changed (capabilities included) : the identifying details of the celebrations are
// forgotten at once — waiting scenes stripped, a scene naming a customer ends ; the next facts bring what is granted NOW
watch(() => props.configVersion, (v, old) => {
  if (old === undefined || v === old)
    return
  queue.forgetDetails()
  if (celebration.value?.details)
    stageNext()
  load()
})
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
    <!-- reference : docs/bmad/device-manager-live-cockpit/reference-maquette/maquette.html (owner, 2026-12-12) -->
    <section
      ref="root"
      class="command-center"
      :class="{ 'command-center--stale': stale, 'command-center--night': night, 'command-center--still': !animate, 'command-center--turned': turned, 'command-center--controls': controlsShown, 'command-center--portrait': portrait }"
      @pointermove="reveal"
      @pointerdown="reveal"
      @keydown="reveal"
      @focusin="reveal"
      :style="{ '--cc-rotate': `${settings.rotation.seconds}s`, ...(night ? { '--cc-night-dim': settings.night.dim / 100 } : {}), ...boxStyle }"
      :data-box="`${box.w}x${box.h}`"
      data-test="cockpit-display"
      :data-live="liveStatus"
      :data-granted="metrics.map(m => m.key).join(' ')"
      :data-views="views.map(v => v.key).join(' ')"
      :data-scenes="scenes.length"
      :data-current-view="current?.view || ''"
      :data-rotation="rotating ? settings.rotation.seconds : 'off'"
      :data-night="night ? 'on' : 'off'"
      :data-animations="animate ? 'on' : 'off'"
      :data-sound="sound.state.value"
      :data-orientation="orientationWanted"
      :data-turned="turned ? 'true' : 'false'"
    >
      <div class="cc-shell">
        <header class="header">
          <div>
            <div class="logo">
              leezr<span class="purple">.</span>
            </div>
            <div class="muted">
              {{ t('liveCockpit.command.brand') }}<span
                v-if="deviceName"
                class="sr-only"
                data-test="display-device-name"
              > · {{ deviceName }}</span>
            </div>
          </div>
          <div
            class="live"
            :class="`live--${liveStatus}`"
            role="status"
            aria-live="polite"
            data-test="cockpit-live"
            :data-transport="live.state.transport || 'none'"
          >
            <span
              class="dot"
              aria-hidden="true"
            /> {{ t(`liveCockpit.command.live.${liveStatus}`) }} <time
              class="live-time"
              data-test="cockpit-clock"
            >{{ clock }}</time>
            <span
              data-test="display-state"
              :data-state="connection"
              class="sr-only"
            >{{ t(`devices.display.state.${connection}`) }}</span>
          </div>
        </header>

        <!-- the scene on screen : the mock-up's lcSlide on entry, the previous one leaves at once -->
        <main
          class="screen"
          :class="{ 'screen--celebrating': celebration }"
        >
          <Transition
            name="cc-slide"
            @before-leave="unhook"
          >
            <CockpitCelebrationScene
              v-if="celebration"
              :key="`party-${celebration.ids[0]}`"
              :scene="celebration"
              :total="celebrationTotal"
              :animate="animate"
            />
            <div
              v-else-if="current?.kind === 'graph'"
              :key="current.key"
              class="scene cc-scene"
              data-test="cockpit-grid"
              data-view="trends"
              data-settled="true"
            >
              <CockpitTrendScene
                :metric="current.metrics[0]"
                :animate="animate"
              />
            </div>
            <div
              v-else-if="activity"
              :key="current.key"
              class="scene cc-scene"
              data-test="cockpit-grid"
              data-view="activity"
              data-settled="true"
            >
              <CockpitActivityScene
                :hourly="activity.hourly"
                :hero="activity.hero"
                :active="activity.active"
                :animate="animate"
              />
            </div>
            <div
              v-else-if="tiles.length"
              :key="current.key"
              class="scene cc-scene cockpit-grid"
              data-test="cockpit-grid"
              :data-view="current.view"
              :data-scene="current.key"
              :data-settled="entry >= 1 ? 'true' : 'false'"
            >
              <div
                class="tiles"
                :class="`tiles--${Math.min(tiles.length, 4)}`"
                :data-composition="Math.min(tiles.length, 4)"
              >
                <article
                  v-for="tl in tiles"
                  :key="tl.key"
                  class="tile cc-tile"
                  :class="{ 'cc-tile--moving': tl.moving }"
                  :data-test="`cockpit-tile-${tl.key}`"
                  :aria-label="tl.label"
                >
                  <div class="muted cc-label">
                    {{ tl.label }}
                  </div>
                  <div
                    v-if="tl.parts && tl.parts.length"
                    class="num cc-value cc-parts"
                    data-test="cockpit-value"
                  >
                    <span
                      v-for="p in tl.parts"
                      :key="p.key"
                      class="cc-part"
                    >{{ p.n }}<span class="muted cc-part-label">{{ p.label }}</span></span>
                  </div>
                  <div
                    v-else-if="tl.value !== null"
                    class="num cc-value"
                    :style="{ '--chars': String(tl.value).length }"
                    data-test="cockpit-value"
                  >
                    {{ tl.value }}
                  </div>
                  <div
                    v-else
                    class="num cc-value cc-value--none"
                  >
                    —
                  </div>
                  <div
                    v-if="tl.today"
                    class="small cc-foot green"
                    data-test="cockpit-tile-today"
                  >
                    {{ tl.today }}
                  </div>
                  <div
                    v-if="tl.note"
                    class="small cc-foot"
                    :class="tl.tone"
                    :data-test="tl.trend ? 'cockpit-tile-trend' : undefined"
                  >
                    {{ tl.note }}
                  </div>
                </article>
              </div>
              <div class="muted scene-label">
                {{ sceneLabel }}
              </div>
            </div>
            <div
              v-else-if="contentState === 'loading'"
              key="loading"
              class="scene event muted"
              data-test="display-content-loading"
            >
              {{ t('devices.display.contentLoading') }}
            </div>
            <div
              v-else-if="['empty', 'unavailable', 'error'].includes(contentState)"
              :key="contentState"
              class="scene event muted"
              :data-test="`display-content-${contentState}`"
            >
              {{ t(`devices.display.content${contentState.charAt(0).toUpperCase()}${contentState.slice(1)}`) }}
            </div>
          </Transition>
        </main>

        <!-- the rotation's progress, the status line, the controls — as in the mock-up -->
        <div
          class="progress"
          :class="{ 'progress--idle': !rotating, 'progress--held': paused || celebration }"
          role="progressbar"
          :aria-label="t('liveCockpit.command.rotation')"
          data-test="cockpit-rotation"
        >
          <i :key="cycle" />
        </div>
        <div class="status">
          <span
            v-if="systems"
            :class="{ green: systems === 'ok', red: systems === 'incident' }"
            :style="{ textTransform: 'uppercase', ...(systems === 'warning' ? { color: '#ffcc70' } : {}) }"
            data-test="cockpit-systems"
          >● {{ t(`liveCockpit.command.systems.${systems}`) }}</span>
          <span v-else />
          <span data-test="cockpit-counter">{{ counter }}</span>
          <span>
            <span
              v-if="stale"
              class="red"
              data-test="display-stale"
            >{{ t('devices.display.notRefreshed') }}</span>
            <span
              v-else
              data-test="cockpit-transport"
            >{{ t(`liveCockpit.command.transport.${live.state.transport || 'polling'}`) }}</span>
            <span
              v-if="tapHint"
              class="cc-tap-hint"
              data-test="cockpit-tap-hint"
            > · {{ tapHint }}</span>
            <span class="sr-only">
              <span
                v-if="latency"
                data-test="cockpit-latency"
              > · {{ t('liveCockpit.command.latency', { p50: latency.p50, p95: latency.p95 }) }}</span>
              <span data-test="display-refresh"> · {{ stale ? t('devices.display.notRefreshed') : t('liveCockpit.command.updated', { ago: lastSync }) }}</span>
            </span>
          </span>
        </div>
        <nav
          v-if="views.length && !preview"
          class="controls"
          :aria-label="t('liveCockpit.command.viewsLabel')"
        >
          <button
            v-if="rotating"
            type="button"
            data-test="cockpit-pause"
            :aria-pressed="paused ? 'true' : 'false'"
            @click="togglePause"
          >
            {{ paused ? `▶ ${t('liveCockpit.command.resume')}` : `Ⅱ ${t('liveCockpit.command.pause')}` }}
          </button>
          <button
            v-for="v in views"
            :key="v.key"
            type="button"
            :aria-current="current?.view === v.key ? 'true' : undefined"
            :data-test="`cockpit-view-${v.key}`"
            @click="goTo(v.key)"
          >
            {{ t(`liveCockpit.command.views.${v.key}`) }}
          </button>
          <button
            v-if="fsAvailable"
            type="button"
            data-test="cockpit-fullscreen"
            :aria-pressed="fullscreen ? 'true' : 'false'"
            @click="toggleFullscreen"
          >
            {{ fullscreen ? t('liveCockpit.command.fullscreenExit') : t('liveCockpit.command.fullscreen') }}
          </button>
          <!-- celebration sound : ON in the settings, but the browser needs ONE tap before any sound (autoplay) -->
          <button
            v-if="sound.state.value === 'locked' && soundAllowed"
            type="button"
            data-test="cockpit-sound-unlock"
            @click="sound.unlock()"
          >
            {{ t('liveCockpit.command.soundUnlock') }}
          </button>
          <button
            v-if="wake && (wake.state.value === 'denied' || wake.state.value === 'released')"
            type="button"
            data-test="display-wake-retry"
            @click="wake.request()"
          >
            {{ t('devices.display.wakeLock.retry') }}
          </button>
        </nav>

        <!-- for assistive technologies (and the checks) : the latest facts, the wake lock and sound states -->
        <div class="sr-only">
          <ol
            :aria-label="t('liveCockpit.command.factsLabel')"
            data-test="cockpit-facts"
          >
            <li
              v-for="e in facts.slice(0, 3)"
              :key="e.id"
              :data-test="`cockpit-fact-${e.type}`"
            >
              {{ factText(e) }}<template v-if="factAmount(e)">
                · {{ factAmount(e) }}
              </template> · {{ ago(e.occurred_at, now) }}
            </li>
          </ol>
          <span
            v-if="wake && wake.state.value !== 'idle'"
            data-test="display-wake-lock"
            :data-wake="wake.state.value"
          >{{ t(`devices.display.wakeLock.${wake.state.value}`) }}</span>
          <span
            v-if="sound.state.value === 'ready'"
            data-test="cockpit-sound-on"
          >{{ soundAllowed ? t('liveCockpit.command.soundOn') : t('liveCockpit.command.soundNight') }}</span>
        </div>

        <!-- night range : the page is dimmed (the browser can not drive the screen's brightness) -->
        <div
          v-if="night"
          class="cc-night"
          aria-hidden="true"
          data-test="cockpit-night"
        />
      </div>
    </section>
  </VThemeProvider>
</template>

<style src="./commandCenter.css"></style>

<style scoped>
.cc-night {
  position: absolute;
  z-index: 3;
  background: #000;
  top: 0; /* Chromium < 87 (owner's webOS TV) */
  right: 0; /* Chromium < 87 (owner's webOS TV) */
  bottom: 0; /* Chromium < 87 (owner's webOS TV) */
  left: 0; /* Chromium < 87 (owner's webOS TV) */
  inset: 0;
  opacity: var(--cc-night-dim, 0.6);
  pointer-events: none;
}

/* a quarter turn : the box takes the viewport's swapped size, then turns about its top-left corner to fill it */
.command-center--turned {
  position: fixed;
  z-index: 1;
  block-size: 100vw;
  block-size: 100dvw;
  inline-size: 100vh;
  inline-size: 100dvh;
  inset-block-start: 0;
  inset-inline-start: 0;
  transform: rotate(90deg) translateY(-100%);
  transform-origin: 0 0;
}

/* a lost connection : the last authorised values stay, dimmed, said « not refreshed » */
.command-center--stale .scene {
  opacity: 0.55;
}
</style>
