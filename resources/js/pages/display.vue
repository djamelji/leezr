<script setup>
/**
 * ADR-967.5 (DM-3) — generic display shell (/display). A device, not a user : it never holds a user session.
 *  - pairing RFC 8628 (code shown here, approved by an operator on /platform/devices/pair) ;
 *  - browser_cookie mode : refresh token in an HttpOnly cookie (never readable here), access token in memory only ;
 *  - ONE active tab per browser (leader election) : the refresh token is shared by every tab (one cookie) and
 *    single use ; two tabs presenting it would look like a replay and the server would suspend the device. The
 *    leader holds a Web Lock for its whole life (released by the browser when the tab closes : another tab takes
 *    over) ; without Web Locks, a lease in localStorage renewed every 5 s, re-checked before each refresh. The other
 *    tabs stay on standby and send nothing (ChatGPT DM-3 review : multi-tab rotations, lock holder closed) ;
 *  - heartbeat at the cadence the server returns, with jitter ; exponential back-off when the network is lost.
 * It shows only what it can observe (ChatGPT DM-3 arbitration B) : a suspended or revoked device receives the same
 * refusal as an unknown one, so the shell says « re-pairing needed », never « suspended » nor « revoked ».
 * UI : blank layout + VCard (resources/ui/presets/auth : centred card), no business content.
 */
definePage({
  meta: {
    layout: 'blank',
    public: true,
  },
})

import AppQrCode from '@/core/components/AppQrCode.vue'
import { usePublicTheme } from '@/composables/usePublicTheme'

usePublicTheme() // the typography and colours chosen in Platform › Settings

const { t } = useI18n()

const SHELL_VERSION = 'display-shell/1.0'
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

const call = async (path, { body, bearer = false } = {}) => {
  const headers = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Leezr-Device': '1' }
  if (bearer && accessToken)
    headers.Authorization = `Bearer ${accessToken}`

  const res = await fetch(`/api/device${path}`, {
    method: body === undefined && path === '/me' ? 'GET' : 'POST',
    headers,
    credentials: 'same-origin',
    cache: 'no-store',
    body: body === undefined || path === '/me' ? undefined : JSON.stringify(body),
  })

  let data = {}
  try { data = await res.json() }
  catch { /* empty body */ }

  return { status: res.status, data }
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
const telemetry = async () => {
  const out = { app_version: SHELL_VERSION, transport: 'polling', screen: document.visibilityState === 'visible' ? 'on' : 'off' }
  try {
    if (navigator.getBattery) {
      const b = await navigator.getBattery()

      out.battery = Math.round(b.level * 100)
      out.power = b.charging ? 'ac' : 'battery'
    }
  }
  catch { /* not exposed */ }

  return out
}

const connected = async () => {
  state.value = 'connected'
  backoff = 5
  if (!deviceName.value) {
    const me = await call('/me', { bearer: true }).catch(() => null)
    if (me?.status === 200)
      deviceName.value = me.data.device?.name || ''
  }
  beat()
}

const beat = async () => {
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
    later(beat, jitter(r.data.next_heartbeat_in || 30))
  }
  catch {
    interrupted()
  }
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

onMounted(async () => {
  window.addEventListener('online', onOnline)
  window.addEventListener('pagehide', releaseLeadership)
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
  <div class="d-flex align-center justify-center pa-6 display-shell">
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
  min-block-size: 100dvh;
}

.user-code {
  letter-spacing: 0.2em;
  font-variant-numeric: tabular-nums;
}
</style>
