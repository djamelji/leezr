<script setup>
/**
 * ADR-967.5 (DM-3) — generic display shell (/display). A device, not a user : it never holds a user session.
 *  - pairing RFC 8628 (code shown here, approved by an operator on the Platform pairing page) ;
 *  - browser_cookie mode : refresh token in an HttpOnly cookie (never readable here), access token in memory only ;
 *  - ONE active tab per browser (leader election) : the refresh token is shared by every tab (one cookie) and
 *    single use ; two tabs presenting it would look like a replay and the server would suspend the device. The
 *    leader holds a Web Lock for its whole life (released by the browser when the tab closes : another tab takes
 *    over) ; without Web Locks, a lease in localStorage renewed every 5 s, re-checked before each refresh. The other
 *    tabs stay on standby and send nothing (ChatGPT DM-3 review : multi-tab rotations, lock holder closed) ;
 *  - heartbeat at the cadence the server returns, with jitter ; exponential back-off when the network is lost.
 * It shows only what it can observe (ChatGPT DM-3 arbitration B) : a suspended or revoked device receives the same
 * refusal as an unknown one, so the shell says « re-pairing needed », never « suspended » nor « revoked ».
 * UI : blank layout + VCard (resources/ui/presets/auth : centred card) while pairing or degraded.
 * ADR-967.8 (LC-1.2) : once connected, the device goes BY ITSELF to the display page of the application it was
 * paired for (/display/<path>, same component : no reload, no « continue » button, no intermediate screen). The view
 * is DISCOVERED (@/core/devices/deviceDisplays : each module declares a device-display.js) — the shell never names an
 * application. A reload of /display/<path> resumes from the cookie ; only a definitively invalid authentication sends
 * the device back to /display (pairing). A content change made by an operator reaches the view through the config
 * version of the heartbeat. The view asks `deviceRequest(path)` : bearer, one refresh, re-pairing — all here.
 * The screen is kept on with the Screen Wake Lock API (useScreenWakeLock) only while a view is shown in the leader
 * tab ; its real state is shown discreetly and reported in the heartbeat telemetry.
 */
definePage({
  path: '/display/:application?',
  meta: {
    layout: 'blank',
    public: true,
  },
})

import AppQrCode from '@/core/components/AppQrCode.vue'
import BrandLogo from '@/components/BrandLogo.vue'
import { usePublicTheme } from '@/composables/usePublicTheme'
import { useScreenWakeLock } from '@/composables/useScreenWakeLock'
import { displayForApplication } from '@/core/devices/deviceDisplays'
import { registerDisplayServiceWorker } from '@/modules/platform-admin/devices/displayServiceWorker'

usePublicTheme() // the typography and colours chosen in Platform › Settings

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const SHELL_VERSION = 'display-shell/1.1'
const LOCK = 'leezr-device-refresh'
const LEADER = 'leezr-device-leader'
const LEASE_KEY = 'leezr-device-leader-lease'
const LEASE_MS = 15000
const tabId = (crypto.randomUUID?.() || String(Math.random())).slice(0, 36)

const state = ref('standby') // standby | starting | pairing | connected | interrupted | denied | repair | unavailable
const userCode = ref('')
const verificationUri = ref('')
const verificationUriComplete = ref('')
const expiresAt = ref(0)
const deviceName = ref('')
const lastBeatAt = ref(null)
const now = ref(Date.now())

// ── the application view (ADR-967.8) ────────────────────────────────────
const application = ref('')
const configVersion = ref(null)
const deviceConfig = ref({}) // ADR-967.11 : the effective configuration, in memory only
const view = computed(() => displayForApplication(application.value))
const live = computed(() => ['connected', 'interrupted'].includes(state.value))
const showsApp = computed(() => !!view.value && live.value)

// Mission 2 (owner) : paired and authenticated, but no application view assigned (the generic display) — a
// professional waiting screen : the brand, « waiting for content », a discreet connection state, kept awake. It waits
// for its configuration by itself and goes to the assigned application as soon as Platform changes it.
const waiting = computed(() => live.value && !view.value)

// ADR-967.12 : a screen's configuration may turn the wake lock off (`wake_lock.enabled`) — an explicit choice, never the night
const wake = useScreenWakeLock(computed(() => (showsApp.value || waiting.value) && deviceConfig.value?.wake_lock?.enabled !== false))

// the URL follows the device : its application's page once connected, /display when it must pair again
watch([view, state], () => {
  // connected (or must pair again) : the URL is the application's page, or /display when it has none (another
  // application without a page — LC-2/LC-3 fix : the old page's URL used to stay). Transitional states keep the URL.
  const settled = ['connected', 'pairing', 'denied', 'repair'].includes(state.value)
  const target = showsApp.value ? view.value.path : settled ? undefined : route.params.application
  if ((route.params.application || undefined) !== target)
    router.replace({ path: target ? `/display/${target}` : '/display' })
})

let accessToken = null // memory only
let accessExpiresAt = 0
let timer = null
let clock = null
let backoff = 5
let stopped = false
let releaseLeader = null
let leaseTimer = null
let usesLease = false

// ── leader election ──────────────────────────────────────────────────────
const readLease = () => { try { return JSON.parse(localStorage.getItem(LEASE_KEY) || 'null') } catch { return null } }
const writeLease = () => localStorage.setItem(LEASE_KEY, JSON.stringify({ id: tabId, until: Date.now() + LEASE_MS }))
const SETTLE_MS = 2000
let conflict = false
let settledAt = 0
const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('leezr-device-shell') : null

// localStorage has no compare-and-set : two tabs may both believe they hold the lease. Every lease holder announces
// itself ; on a conflict the smaller tab id wins and the other steps down. A new holder waits SETTLE_MS before its
// first refresh, so two holders hear each other before either presents the shared token (ChatGPT DM-3 review).
channel?.addEventListener('message', ({ data }) => {
  if (!usesLease || data?.type !== 'leader' || data.id === tabId)
    return
  if (readLease()?.id === tabId || settledAt) {
    if (data.id < tabId) {
      conflict = true
      stepDown()
    }
    else {
      channel.postMessage({ type: 'leader', id: tabId }) // let the other one know it lost
    }
  }
})

const announce = () => channel?.postMessage({ type: 'leader', id: tabId })

const holdsLease = () => !usesLease || (!conflict && settledAt > 0 && Date.now() - settledAt >= SETTLE_MS && readLease()?.id === tabId)

const becomeLeader = () => new Promise(resolve => {
  if (navigator.locks) {
    navigator.locks.request(LEADER, () => new Promise(_resolve => { releaseLeader = _resolve; resolve() }))

    return
  }
  usesLease = true

  const attempt = () => {
    if (stopped)
      return
    const current = readLease()
    if (current && current.until > Date.now() && current.id !== tabId)
      return setTimeout(attempt, 5000)
    writeLease()

    // two tabs may write together : the last write wins, both re-read after a random pause
    setTimeout(() => {
      if (readLease()?.id !== tabId)
        return setTimeout(attempt, 5000)
      conflict = false
      settledAt = Date.now()
      announce()
      setTimeout(() => {
        if (conflict || readLease()?.id !== tabId) // lost during the settle period : never touched the token
          return
        leaseTimer = setInterval(() => {
          if (readLease()?.id === tabId) {
            writeLease()
            announce()
          }
          else {
            stepDown() // another tab took over (this one was frozen) : never act on the shared token again
          }
        }, 5000)
        resolve()
      }, SETTLE_MS)
    }, 300 + Math.random() * 300)
  }

  attempt()
})

const stepDown = () => {
  clearTimeout(timer)
  clearInterval(leaseTimer)
  settledAt = 0
  accessToken = null
  state.value = 'standby'
  becomeLeader().then(boot)
}

const releaseLeadership = () => {
  releaseLeader?.()
  if (usesLease && readLease()?.id === tabId)
    localStorage.removeItem(LEASE_KEY)
}

const later = (fn, seconds) => {
  clearTimeout(timer)
  if (!stopped)
    timer = setTimeout(fn, Math.max(1, seconds) * 1000)
}

// jitter ±10 % : a fleet restarted together must not beat in phase
const jitter = s => s * (0.9 + Math.random() * 0.2)

// LC-2/LC-3 (owner : « no manual refresh, ever ») — a request may be caught by a suspension of the page (iPhone screen
// locked, tab in the background) and never settle : every step waits for the previous one, so ONE hung request used to
// stop the heartbeat and the application view for good. Every device request is now bounded ; a timeout is a network error.
const REQUEST_TIMEOUT_MS = 15000

const call = async (path, { body, bearer = false, method = null, headers: extra = {} } = {}) => {
  const headers = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Leezr-Device': '1', ...extra }
  if (bearer && accessToken)
    headers.Authorization = `Bearer ${accessToken}`

  const abort = new AbortController()
  const timeout = setTimeout(() => abort.abort(), REQUEST_TIMEOUT_MS)
  try {
    const res = await fetch(`/api/device${path}`, {
      method: method || (body === undefined && path === '/me' ? 'GET' : 'POST'),
      headers,
      credentials: 'same-origin',
      cache: 'no-store',
      signal: abort.signal,
      body: body === undefined || path === '/me' || method === 'GET' ? undefined : JSON.stringify(body),
    })

    let data = {}
    try { data = await res.json() }
    catch { /* empty body */ }

    return { status: res.status, data, etag: res.headers.get('ETag') }
  }
  finally {
    clearTimeout(timeout)
  }
}

// ── tokens ───────────────────────────────────────────────────────────────
const takeTokens = data => {
  accessToken = data.access_token
  accessExpiresAt = Date.now() + (data.expires_in - 30) * 1000
}

/** single flight across tabs ; resolves to 'ok' | 'invalid' | 'unavailable' (network errors throw) */
const refresh = async () => {
  const run = async () => {
    if (!holdsLease())
      throw new Error('not the leader')
    const r = await call('/token/refresh', { body: {} })
    if (r.status === 200) {
      takeTokens(r.data)

      return 'ok'
    }

    return r.status === 400 ? 'invalid' : 'unavailable'
  }

  return navigator.locks ? navigator.locks.request(LOCK, run) : run()
}

// ── pairing ──────────────────────────────────────────────────────────────
let deviceCode = null
let interval = 5

const declared = () => ({
  kind: 'web',
  model: (navigator.userAgentData?.brands?.find(b => !/Not.A.Brand/i.test(b.brand))?.brand || 'Browser').slice(0, 80),
  os: (navigator.userAgentData?.platform || navigator.platform || '').slice(0, 60),
  app_version: SHELL_VERSION,
  screen: `${window.screen.width}x${window.screen.height}`,
})

const startPairing = async () => {
  const r = await call('/pair/start', { body: { device: declared() } })
  if (r.status !== 200)
    return unavailable()

  deviceCode = r.data.device_code
  interval = r.data.interval || 5
  userCode.value = r.data.user_code
  verificationUri.value = r.data.verification_uri
  verificationUriComplete.value = r.data.verification_uri_complete
  expiresAt.value = Date.now() + r.data.expires_in * 1000
  state.value = 'pairing'
  later(poll, interval)
}

const poll = async () => {
  if (Date.now() >= expiresAt.value)
    return startPairing() // a fresh code ; the old one expired unused

  let r
  try { r = await call('/pair/token', { body: { device_code: deviceCode } }) }
  catch { return later(poll, interval) }

  if (r.status === 200) {
    takeTokens(r.data)
    deviceName.value = r.data.device?.name || ''
    deviceCode = null

    return connected()
  }
  const error = r.data.error
  if (error === 'authorization_pending')
    return later(poll, interval)
  if (error === 'slow_down') {
    interval += 5

    return later(poll, interval)
  }
  if (error === 'expired_token')
    return startPairing()
  if (r.status === 403)
    return unavailable()
  state.value = 'denied' // access_denied, invalid_grant : the operator refused or the request is gone
}

// ── connected : heartbeat ────────────────────────────────────────────────
// the browser as it really is (owner's Smart TV : an embedded browser is NOT Chrome desktop) — detected, not guessed
const supports = (prop, value) => {
  try {
    return typeof CSS !== 'undefined' && typeof CSS.supports === 'function' && CSS.supports(prop, value)
  }
  catch {
    return false
  }
}

const clientInfo = () => {
  const missing = [
    ['container-queries', supports('container-type', 'size')],
    ['dvh', supports('height', '100dvh')],
    ['has', (() => { try { return CSS.supports('selector(:has(a))') } catch { return false } })()],
    ['flex-gap', supports('gap', '1px')],
    ['grid', supports('display', 'grid')],
    ['min-max', supports('width', 'min(1px, 2px)')],
    ['logical-properties', supports('inset-inline-start', '0')],
    ['custom-properties', supports('--x', '0')],
    ['resize-observer', typeof ResizeObserver === 'function'],
    ['wake-lock', 'wakeLock' in navigator],
    ['fullscreen', Boolean(document.fullscreenEnabled || document.webkitFullscreenEnabled)],
    ['battery', typeof navigator.getBattery === 'function'],
  ].filter(([, ok]) => !ok).map(([k]) => k)

  return {
    ua: String(navigator.userAgent || '').slice(0, 300),
    viewport: `${Math.round(window.innerWidth)}x${Math.round(window.innerHeight)}`,
    dpr: Math.round((window.devicePixelRatio || 1) * 100) / 100,
    missing,
  }
}

const telemetry = async () => {
  const out = { app_version: SHELL_VERSION, transport: 'polling', screen: document.visibilityState === 'visible' ? 'on' : 'off' }
  if (showsApp.value)
    out.wake_lock = wake.state.value
  if (configVersion.value !== null)
    out.config_version = configVersion.value
  out.client = clientInfo()
  Object.assign(out, await batteryNow())

  return out
}

// lot 5 — the battery as the browser MEASURES it (Battery Status API, where exposed) : level and charging only, its
// BatteryManager is live — its level / charging follow the device natively, read at each heartbeat (no extra network
// request, no timer of our own). « Charging » never becomes
// « mains » — the power source is not inferred. Not exposed (Safari, Firefox, most TVs) : nothing is sent.
let battery = null

const batteryNow = async () => {
  try {
    if (!battery && navigator.getBattery)
      battery = await navigator.getBattery()
  }
  catch { /* not exposed */ }
  if (!battery || !Number.isFinite(battery.level))
    return {}

  return { battery: Math.round(battery.level * 100), charging: Boolean(battery.charging), battery_source: 'web' }
}

// ADR-967.11 (DM-4) : the configuration is read from /config with its validator, kept IN MEMORY only (never stored).
// The version reported to the heartbeat is the one actually RECEIVED : a configuration changed while the screen was
// offline is still « pending » on Platform, and is fetched at the first heartbeat after the reconnection.
let configEtag = null

const readConfig = async () => {
  const r = await call('/config', { bearer: true, method: 'GET', headers: configEtag ? { 'If-None-Match': configEtag } : {} }).catch(() => null)
  if (r?.status === 200) {
    configEtag = r.etag || null
    application.value = r.data.application || ''
    deviceConfig.value = r.data.config || {}
    configVersion.value = r.data.config_version ?? null
  }

  return r?.status ?? 0 // 0 : network — the version stays unconfirmed, the next heartbeat retries
}

const readMe = async () => {
  const me = await call('/me', { bearer: true }).catch(() => null)
  if (me?.status === 200) {
    deviceName.value = me.data.device?.name || deviceName.value

    const status = await readConfig()
    if (status !== 0 && status !== 200 && status !== 304) { // no configuration served : the application alone
      application.value = me.data.device?.application || ''
      configVersion.value = me.data.device?.config_version ?? null
    }
  }
}

const connected = async () => {
  backoff = 5
  await readMe() // the application is known BEFORE showing anything : straight to its page, no intermediate screen
  state.value = 'connected'
  beat()
}

/** GET for an application view : bearer, one refresh on 401, re-pairing when definitively refused ; null then. */
const deviceRequest = async (path, body) => { // GET, or POST with body (LC-2 : channel authorisation)
  if (!accessToken)
    return null
  const opts = body === undefined ? { bearer: true, method: 'GET' } : { bearer: true, method: 'POST', body }
  let r = await call(path, opts)
  if (r.status === 401) {
    const rr = await refresh().catch(() => 'unavailable')
    if (rr === 'invalid') {
      repair()

      return null
    }
    r = await call(path, opts)
    if (r.status === 401) {
      repair()

      return null
    }
  }

  return r
}

const beat = async () => {
  clearTimeout(timer)
  beating = true
  try {
    if (!accessToken || Date.now() >= accessExpiresAt) {
      const r = await refresh()
      if (r === 'invalid')
        return repair()
      if (r === 'unavailable')
        return unavailable()
    }
    let r = await call('/heartbeat', { body: await telemetry(), bearer: true })
    if (r.status === 401) { // access token refused : refresh once, then decide
      const rr = await refresh()
      if (rr === 'invalid')
        return repair()
      r = await call('/heartbeat', { body: await telemetry(), bearer: true })
      if (r.status === 401)
        return repair()
    }
    if (r.status === 403 || r.status >= 500)
      return unavailable()

    state.value = 'connected'
    backoff = 5
    lastBeatAt.value = Date.now()
    if (r.data.config_version !== undefined && r.data.config_version !== configVersion.value) { // content changed (ADR-967.8)
      await readMe()

      return later(beat, 2) // confirm the applied version promptly (the sheet says « pending » until then, LC-1.3)
    }
    beatInterval = r.data.next_heartbeat_in || 30
    later(beat, jitter(beatInterval))
  }
  catch {
    interrupted()
  }
  finally {
    beating = false

    // a change signalled while this heartbeat was in flight : its answer may predate the change — read it again now
    if (signalled && !stopped && ['connected', 'interrupted'].includes(state.value)) {
      signalled = false
      beat()
    }
  }
}

// a remote change signalled by the application's realtime channel (content, application, suspension) : apply it now.
// Never dropped : during a heartbeat it is kept and served right after it (else the screen waits for the next poll)
let signalled = false

const onConfigSignal = () => {
  if (!['connected', 'interrupted'].includes(state.value))
    return
  if (beating)
    signalled = true
  else
    beat()
}

// ── degraded states ──────────────────────────────────────────────────────
const interrupted = () => {
  state.value = 'interrupted'
  later(beat, backoff)
  backoff = Math.min(backoff * 2, 60)
}

const unavailable = () => {
  state.value = 'unavailable'
  later(boot, 60)
}

const repair = async () => {
  accessToken = null
  state.value = 'repair'
  await call('/token/forget', { body: {} }).catch(() => null)
}

const restartPairing = () => {
  state.value = 'starting'
  startPairing().catch(interrupted)
}

// ── wake-up watchdog (LC-2/LC-3) ─────────────────────────────────────────
// Back from a suspension (visible again, restored, focus, network back) : if the heartbeat is late, beat NOW — the
// configuration (content, application) is re-read at once, never « after the next manual refresh ».
let beatInterval = 30
let beating = false

const wakeUp = () => {
  if (stopped || document.visibilityState !== 'visible')
    return
  if (!['connected', 'interrupted'].includes(state.value))
    return
  const late = !lastBeatAt.value || Date.now() - lastBeatAt.value > (beatInterval + 5) * 1000
  if (late && !beating) {
    backoff = 5
    beat()
  }
}

const onOnline = () => {
  if (state.value === 'interrupted') {
    backoff = 5
    beat()
  }
}

// ── boot : an already paired browser resumes from its cookie ─────────────
const boot = async () => {
  state.value = 'starting'
  try {
    const r = await refresh()
    if (r === 'ok')
      return connected()
    if (r === 'unavailable')
      return unavailable()
    await startPairing()
  }
  catch {
    state.value = 'interrupted'
    later(boot, backoff)
    backoff = Math.min(backoff * 2, 60)
  }
}

// a screen is dark from edge to edge, whatever the browser does with the layout below (owner's Smart TV : the page
// behind a collapsed Command Center showed white) — the page background itself, restored when leaving /display
const pageBackground = { html: '', body: '' }

onMounted(() => {
  pageBackground.html = document.documentElement.style.backgroundColor
  pageBackground.body = document.body.style.backgroundColor
  document.documentElement.style.backgroundColor = '#080b13'
  document.body.style.backgroundColor = '#080b13'
})
onBeforeUnmount(() => {
  document.documentElement.style.backgroundColor = pageBackground.html
  document.body.style.backgroundColor = pageBackground.body
})

onMounted(async () => {
  registerDisplayServiceWorker() // ADR-967.13 : static resources only, scope /display (never awaited : /display works without it)
  window.addEventListener('online', onOnline)
  window.addEventListener('pagehide', releaseLeadership)
  document.addEventListener('visibilitychange', wakeUp)
  window.addEventListener('focus', wakeUp)

  // restored from the back/forward cache : leadership was released on pagehide, start over cleanly
  window.addEventListener('pageshow', e => { if (e.persisted) location.reload() })
  clock = setInterval(() => { now.value = Date.now() }, 1000)
  await becomeLeader() // standby until this tab is the only active one
  if (!stopped)
    boot()
})
onBeforeUnmount(() => {
  stopped = true
  clearInterval(leaseTimer)
  releaseLeadership()
  window.removeEventListener('pagehide', releaseLeadership)
  clearTimeout(timer)
  clearInterval(clock)
  window.removeEventListener('online', onOnline)
  document.removeEventListener('visibilitychange', wakeUp)
  window.removeEventListener('focus', wakeUp)
})

const remaining = computed(() => {
  const s = Math.max(0, Math.round((expiresAt.value - now.value) / 1000))

  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
})

const sinceBeat = computed(() => lastBeatAt.value ? Math.round((now.value - lastBeatAt.value) / 1000) : null)

const stateIcon = computed(() => ({
  standby: 'tabler-copy', starting: 'tabler-loader-2', pairing: 'tabler-link', connected: 'tabler-circle-check', interrupted: 'tabler-wifi-off',
  denied: 'tabler-ban', repair: 'tabler-refresh-alert', unavailable: 'tabler-cloud-off',
}[state.value]))

const stateColor = computed(() => ({ connected: 'success', interrupted: 'warning', denied: 'error', repair: 'error', unavailable: 'secondary' }[state.value] || 'primary'))
</script>

<template>
  <!--
    An immersive application (ADR-967.10, LC-3) owns the whole screen : it shows the device name, the connection
    and the wake lock itself (same data-test hooks)
  -->
  <main
    v-if="showsApp && view.immersive"
    class="display-shell display-app display-app--immersive"
    data-test="display-app"
    :data-state="state"
  >
    <component
      :is="view.component"
      :request="deviceRequest"
      :connection="state"
      :config-version="configVersion"
      :config="deviceConfig"
      :now="now"
      :device-name="deviceName"
      :wake="wake"
      @config-changed="onConfigSignal"
    />
  </main>

  <!-- The application the device was paired for (ADR-967.8) -->
  <main
    v-else-if="showsApp"
    class="pa-4 pa-sm-6 display-shell display-app"
    data-test="display-app"
    :data-state="state"
  >
    <header class="d-flex flex-wrap align-center gap-x-4 gap-y-2 mb-4">
      <h1
        class="text-h5 me-auto"
        data-test="display-device-name"
      >
        {{ deviceName }}
      </h1>
      <span
        class="text-body-2 d-inline-flex align-center gap-1"
        :class="state === 'interrupted' ? 'text-warning' : 'text-success'"
        role="status"
        aria-live="polite"
        data-test="display-state"
        :data-state="state"
      >
        <VIcon
          :icon="state === 'interrupted' ? 'tabler-wifi-off' : 'tabler-circle-check'"
          size="18"
        />
        {{ t(`devices.display.state.${state}`) }}
      </span>
      <span
        v-if="wake.state.value !== 'idle'"
        class="text-body-2 d-inline-flex align-center gap-1"
        :class="wake.state.value === 'active' ? 'text-success' : 'text-warning'"
        data-test="display-wake-lock"
        :data-wake="wake.state.value"
      >
        <VIcon
          :icon="wake.state.value === 'active' ? 'tabler-bulb' : 'tabler-bulb-off'"
          size="18"
        />
        {{ t(`devices.display.wakeLock.${wake.state.value}`) }}
        <VBtn
          v-if="wake.state.value === 'denied' || wake.state.value === 'released'"
          size="x-small"
          variant="tonal"
          class="ms-1"
          data-test="display-wake-retry"
          @click="wake.request()"
        >
          {{ t('devices.display.wakeLock.retry') }}
        </VBtn>
      </span>
    </header>

    <component
      :is="view.component"
      :request="deviceRequest"
      :connection="state"
      :config-version="configVersion"
      :config="deviceConfig"
      :now="now"
      @config-changed="onConfigSignal"
    />
  </main>

  <VThemeProvider
    v-else-if="waiting"
    theme="dark"
    with-background
  >
    <main
      class="display-shell display-waiting"
      data-test="display-waiting"
      :data-state="state"
    >
      <div class="display-waiting-center">
        <BrandLogo
          size="display"
          class="display-waiting-logo"
        />
        <p
          class="display-waiting-title"
          data-test="display-waiting-title"
        >
          {{ t('devices.display.waitingTitle') }}
        </p>
      </div>
      <footer class="display-waiting-footer">
        <span
          class="display-waiting-status"
          role="status"
          aria-live="polite"
          data-test="display-state"
          :data-state="state"
        >
          <span
            class="display-waiting-dot"
            :class="state === 'interrupted' ? 'is-warning' : 'is-ok'"
            aria-hidden="true"
          />
          {{ t(`devices.display.waitingState.${state}`) }}
        </span>
        <span
          v-if="deviceName"
          class="display-waiting-name"
          data-test="display-device-name"
        >{{ deviceName }}</span>
      </footer>
    </main>
  </VThemeProvider>

  <div
    v-else
    class="d-flex align-center justify-center pa-6 display-shell"
  >
    <VCard
      max-width="640"
      width="100%"
      class="pa-sm-8 pa-4"
    >
      <VCardText class="text-center">
        <VAvatar
          :color="stateColor"
          variant="tonal"
          size="72"
          class="mb-4"
        >
          <VIcon
            :icon="stateIcon"
            size="40"
          />
        </VAvatar>
        <h4
          class="text-h4 mb-2"
          role="status"
          aria-live="polite"
          data-test="display-state"
          :data-state="state"
        >
          {{ t(`devices.display.state.${state}`) }}
        </h4>

        <template v-if="state === 'pairing'">
          <p class="text-body-1 mb-4">
            {{ t('devices.display.pairingHint', { uri: verificationUri }) }}
          </p>
          <AppQrCode
            v-if="verificationUriComplete"
            :value="verificationUriComplete"
            :size="200"
            class="my-2"
            data-test="display-qr"
            :aria-label="t('devices.display.qrLabel')"
            role="img"
          />
          <p class="text-body-2 mb-0">
            {{ t('devices.display.orType') }}
          </p>
          <div
            class="text-h2 font-weight-bold my-4 user-code"
            data-test="display-user-code"
          >
            {{ userCode }}
          </div>
          <p class="text-body-2 text-disabled">
            {{ t('devices.display.expiresIn', { time: remaining }) }}
          </p>
        </template>

        <template v-else-if="state === 'connected'">
          <p
            v-if="deviceName"
            class="text-h6 mb-2"
            data-test="display-device-name"
          >
            {{ deviceName }}
          </p>
          <p class="text-body-2 text-disabled">
            {{ sinceBeat === null ? t('devices.display.firstBeat') : t('devices.display.lastBeat', { seconds: sinceBeat }) }}
          </p>
        </template>

        <p
          v-else
          class="text-body-1"
        >
          {{ t(`devices.display.hint.${state}`) }}
        </p>

        <VBtn
          v-if="state === 'denied' || state === 'repair'"
          class="mt-6"
          data-test="display-repair"
          @click="restartPairing"
        >
          {{ t('devices.display.pairAgain') }}
        </VBtn>
      </VCardText>
    </VCard>
  </div>
</template>

<style scoped>
.display-shell {
  min-block-size: 100vh;
  min-block-size: 100dvh;
}

/* Mission 2 — the waiting screen of the generic display : dark, centred brand, nothing technical */
.display-waiting {
  display: grid;
  grid-template-rows: 1fr auto;
  padding: clamp(1.5rem, 4vmin, 3rem);
  background: radial-gradient(ellipse at 50% 40%, rgba(var(--v-theme-primary), 0.14), transparent 60%), rgb(var(--v-theme-background));
  color: rgb(var(--v-theme-on-background));
  cursor: none;
}

.display-waiting-center {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: clamp(1rem, 3vmin, 2rem);
  text-align: center;
}

.display-waiting-title {
  margin: 0;
  font-size: clamp(1rem, 2.6vmin, 1.5rem);
  letter-spacing: 0.3em;
  text-transform: uppercase;
  opacity: 0.6;
}

.display-waiting-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  font-size: 0.875rem;
  opacity: 0.55;
}

.display-waiting-status {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
}

.display-waiting-dot {
  inline-size: 0.5rem;
  block-size: 0.5rem;
  border-radius: 50%;
}

.display-waiting-dot.is-ok {
  background: rgb(var(--v-theme-success));
}

.display-waiting-dot.is-warning {
  background: rgb(var(--v-theme-warning));
}

@media (prefers-reduced-motion: no-preference) {
  .display-waiting-logo {
    animation: display-waiting-breathe 6s ease-in-out infinite;
  }
}

@keyframes display-waiting-breathe {
  50% { opacity: 0.75; }
}

.user-code {
  letter-spacing: 0.2em;
  font-variant-numeric: tabular-nums;
}
</style>
