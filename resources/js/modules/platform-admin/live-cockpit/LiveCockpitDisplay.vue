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
 * No fake data, no simulation control. 403 / 503 empty the screen ; a lost connection keeps the last authorised values,
 * dimmed and said « not refreshed » ; unmounting drops them.
 */
import { latencyStats, useCockpitLive } from './useCockpitLive'
import { useAnimatedValues } from './useAnimatedValues'
import { useCockpitFormat } from './useCockpitFormat'
import { isNight, withDefaults } from './cockpitSettings'
import { useCelebrationSound } from './useCelebrationSound'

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

const VIEWS = [
  { key: 'overview', icon: 'tabler-layout-dashboard', pick: list => HEADLINE.map(k => list.find(m => m.key === k)).filter(Boolean).slice(0, 4) },
  { key: 'commercial', icon: 'tabler-building-store', pick: list => list.filter(m => m.family === 'commercial') },
  { key: 'finance', icon: 'tabler-currency-euro', pick: list => list.filter(m => m.family === 'finance') },
  { key: 'activity', icon: 'tabler-users', pick: list => list.filter(m => m.family === 'activity') },
  { key: 'systems', icon: 'tabler-server', pick: list => list.filter(m => m.family === 'technical') },
]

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
const celebration = ref(null)
let celebrationTimer = null

const live = useCockpitLive({
  storageKey: 'leezr-cockpit-celebrated',
  feed: cursor => props.request(`/cockpit/events${cursor ? `?since=${encodeURIComponent(cursor)}` : ''}`),
  authorize: async (socketId, channelName) => {
    const r = await props.request('/broadcasting/auth', { socket_id: socketId, channel_name: channelName })

    return r?.status === 200 ? r.data.auth : null
  },
  onFacts: list => {
    facts.value = [...list.reverse(), ...facts.value].slice(0, 8)

    const party = list.find(e => e.celebrate) // `celebrate` : a fact that JUST happened, never one caught up
    if (party) {
      if (animate.value) { // event animations off (or at night) : the fact is listed, not staged
        celebration.value = party
        clearTimeout(celebrationTimer)
        celebrationTimer = setTimeout(() => { celebration.value = null }, 6000)
      }
      if (soundAllowed.value)
        sound.play(settings.value.sounds.volume)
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
    .map(v => ({ ...v, metrics: v.key === 'overview' && ordered.value ? shownList.value.slice(0, 4) : v.pick(shownList.value) })).filter(v => v.metrics.length)
})
const viewIndex = ref(0)
const viewStartedAt = ref(Date.now())
const current = computed(() => views.value[viewIndex.value % Math.max(1, views.value.length)] || null)
const rotating = computed(() => settings.value.rotation.enabled && views.value.length > 1)
const progress = computed(() => rotating.value ? Math.min(100, ((props.now - viewStartedAt.value) / ROTATE_MS.value) * 100) : 0)

const paused = ref(false)

watch(() => props.now, n => {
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

const counter = computed(() => `${String((viewIndex.value % Math.max(1, views.value.length)) + 1).padStart(2, '0')} / ${String(views.value.length).padStart(2, '0')}`)

// ── presentation ─────────────────────────────────────────────────────────
const clock = computed(() => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(props.now))
const today = computed(() => new Intl.DateTimeFormat(locale.value, { weekday: 'long', day: 'numeric', month: 'long' }).format(props.now))

const tile = m => {
  const unavailable = m.quality === 'unavailable'
  const broken = m.error && m.value === null && m.by_currency === null

  return {
    key: m.key,
    label: t(`liveCockpit.metrics.${m.key}.label`),
    icon: FAMILY_ICON[m.family] || 'tabler-chart-line',
    value: unavailable || broken ? null : formatValue(m.unit, m),
    hint: unavailable ? (m.reason && te(`liveCockpit.reasons.${m.reason}`) ? t(`liveCockpit.reasons.${m.reason}`) : t('liveCockpit.value.unavailable')) : broken ? t('liveCockpit.value.error') : '',
    estimated: m.quality === 'estimated',
    footer: te(`liveCockpit.period.${m.period}`) ? t(`liveCockpit.period.${m.period}`) : '',
    moving: moving.value.has(m.key),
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
  await load()
  live.start()
})
onBeforeUnmount(() => {
  gone = true
  live.stop()
  clearTimeout(celebrationTimer)
  clearTimeout(loadTimer)
  document.removeEventListener('visibilitychange', onVisible)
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
      :class="{ 'command-center--framed': preview, 'command-center--stale': stale, 'command-center--night': night, 'command-center--still': !animate }"
      :style="night ? { '--cc-night-dim': settings.night.dim / 100 } : undefined"
      data-test="cockpit-display"
      :data-live="liveStatus"
      :data-granted="metrics.map(m => m.key).join(' ')"
      :data-views="views.map(v => v.key).join(' ')"
      :data-rotation="rotating ? settings.rotation.seconds : 'off'"
      :data-night="night ? 'on' : 'off'"
      :data-animations="animate ? 'on' : 'off'"
      :data-sound="sound.state.value"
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

      <!-- figures of the current view -->
      <main class="cc-body">
        <div
          v-if="tiles.length"
          :key="current?.key"
          class="cc-grid cockpit-grid"
          :class="{ 'cc-grid--overview': current?.key === 'overview' }"
          data-test="cockpit-grid"
          :data-view="current?.key"
        >
          <article
            v-for="tl in tiles"
            :key="tl.key"
            class="cc-tile"
            :class="{ 'cc-tile--moving': tl.moving }"
            :data-test="`cockpit-tile-${tl.key}`"
            :aria-label="tl.label"
          >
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
              v-if="tl.hint"
              class="cc-foot cc-foot--muted"
            >{{ tl.hint }}</span>
            <span
              v-else
              class="cc-foot"
            >{{ tl.estimated ? `${t('liveCockpit.quality.estimated')} · ` : '' }}{{ tl.footer }}</span>
          </article>
        </div>
        <VProgressLinear
          v-else-if="contentState === 'loading'"
          indeterminate
          color="primary"
        />
        <VAlert
          v-else-if="['empty', 'unavailable', 'error'].includes(contentState)"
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

      <!-- a celebration (no company name, no replay) -->
      <Transition name="cc-party">
        <div
          v-if="celebration"
          class="cc-celebration"
          role="status"
          aria-live="assertive"
          data-test="cockpit-celebration"
          :data-type="celebration.type"
        >
          <VIcon
            icon="tabler-confetti"
            size="48"
          />
          <span class="cc-celebration-title">{{ factText(celebration) }}</span>
          <span
            v-if="factAmount(celebration)"
            class="cc-celebration-amount"
          >{{ factAmount(celebration) }}</span>
        </div>
      </Transition>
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

/* the owner's reference : near-black background, slightly lighter cards, spaced uppercase labels, huge figures */
.command-center {
  --cc-bg: #090c13;
  --cc-card: #121725;
  --cc-line: rgba(255, 255, 255, 0.09);
  --cc-muted: rgba(226, 232, 240, 0.62);
  --cc-green: #4ade80;
  --cc-accent: rgb(var(--v-theme-primary));

  position: relative;
  display: flex;
  flex-direction: column;
  padding-block: clamp(1rem, 3.5vh, 2.75rem);
  padding-inline: clamp(1rem, 3vw, 2.75rem);
  background: var(--cc-bg);
  color: #f8fafc;
  font-variant-numeric: tabular-nums;
  gap: clamp(0.75rem, 2.2vh, 1.5rem);
  min-block-size: 100dvh;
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
  font-size: clamp(2rem, 3.6vw, 3.25rem);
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
  font-size: clamp(0.75rem, 1.1vw, 1.05rem);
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
  gap: clamp(0.75rem, 2vw, 2rem);
  padding-block-start: 0.5rem;
}

.cc-live {
  display: inline-flex;
  align-items: center;
  font-size: clamp(0.85rem, 1.2vw, 1.15rem);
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
  font-size: clamp(1rem, 1.5vw, 1.4rem);
  letter-spacing: 0.15em;
}

.cc-body {
  flex: 1;
}

.cc-grid {
  display: grid;
  animation: cc-enter 0.5s ease-out;
  gap: clamp(0.75rem, 1.4vw, 1.25rem);
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 26rem), 1fr));
}

.cc-tile {
  display: flex;
  container-type: inline-size;
  flex-direction: column;
  padding-block: clamp(1rem, 2.6vh, 2rem);
  padding-inline: clamp(1rem, 1.8vw, 1.75rem);
  border: 1px solid var(--cc-line);
  border-radius: 16px;
  background: var(--cc-card);
  gap: clamp(0.5rem, 1.6vh, 1.25rem);
  min-block-size: clamp(9rem, 24vh, 16rem);
  transition: border-color 0.6s, box-shadow 0.6s;
}

.cc-tile--moving {
  border-color: rgba(var(--v-theme-primary), 0.85);
  box-shadow: 0 0 2.5rem rgba(var(--v-theme-primary), 0.3);
}

.cc-label {
  color: var(--cc-muted);
  font-size: clamp(0.75rem, 1.05vw, 1rem);
  letter-spacing: 0.18em;
  text-transform: uppercase;
}

.cc-value {
  flex: 1;
  font-size: clamp(2.5rem, 5.6vw, 5.5rem);
  font-size: clamp(2.25rem, 15cqi, 6.5rem); /* sized by the card : an amount stays on one line */
  font-weight: 700;
  letter-spacing: -0.01em;
  line-height: 1.05;
  overflow-wrap: anywhere;
}

/* the overview, as in the owner's reference : two by two, filling the screen */
@media (width >= 900px) {
  .cc-grid--overview {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.cc-value--none {
  color: var(--cc-muted);
}

.cc-foot {
  color: var(--cc-accent);
  font-size: clamp(0.85rem, 1.25vw, 1.2rem);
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
  font-size: clamp(0.75rem, 1vw, 0.95rem);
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
  animation: cc-enter 0.5s ease-out;
  color: #f8fafc;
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
  font-size: clamp(0.75rem, 1vw, 0.95rem);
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

.cc-celebration {
  position: absolute;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 2rem 3rem;
  border: 1px solid rgba(74, 222, 128, 0.55);
  border-radius: 24px;
  background: rgba(18, 23, 37, 0.96);
  box-shadow: 0 0 4rem rgba(74, 222, 128, 0.35);
  color: var(--cc-green);
  gap: 0.5rem;
  inset-block-start: 50%;
  inset-inline-start: 50%;
  text-align: center;
  transform: translate(-50%, -50%);
}

.cc-celebration-title {
  font-size: clamp(1.25rem, 2.6vw, 2.25rem);
  font-weight: 600;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.cc-celebration-amount {
  color: #f8fafc;
  font-size: clamp(2.25rem, 5.5vw, 4.5rem);
  font-weight: 700;
}

.command-center--stale .cc-tile {
  opacity: 0.6;
}

.cc-party-enter-active,
.cc-party-leave-active {
  transition: opacity 0.4s, transform 0.4s;
}

.cc-party-enter-from,
.cc-party-leave-to {
  opacity: 0;
  transform: translate(-50%, -50%) scale(0.85);
}

@keyframes cc-pulse {
  50% { opacity: 0.3; }
}

@keyframes cc-enter {
  from { opacity: 0; transform: translateY(0.5rem); }
}

/* phone : one column, the clock under the brand */
@media (width < 600px) {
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
  .cc-grid,
  .cc-fact:first-child {
    animation: none;
  }

  .cc-progress :deep(.v-progress-linear__determinate),
  .cc-tile,
  .cc-party-enter-active,
  .cc-party-leave-active {
    transition: none;
  }
}
</style>
