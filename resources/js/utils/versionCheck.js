/**
 * ADR-330 / ADR-341: Version check — detects new production deploys.
 *
 * Architecture:
 *   - Single source of truth: sessionStorage 'lzr:update-shown' (survives reloads)
 *   - Cooldown after reload: 30s grace period to let new assets load
 *   - Deduplication: overlay shown at most ONCE until user explicitly refreshes
 *   - visibilitychange: debounced, respects cooldown
 *
 * Two entry points:
 *   1. checkVersionOnMount() — pre-flight for login pages (ADR-260)
 *   2. startVersionPolling() — polls /api/public/version every 60s
 */

let pollingTimer = null
let visibilityListenerAdded = false

/**
 * INCIDENT 2 fix — format-tolerant build comparison.
 * Historically the client baked the FULL 40-char git SHA (VITE_APP_VERSION) while the server
 * exposes the SHORT 7-char SHA (config app.build_version) → they never compared equal → the
 * version overlay looped. Treat two builds as the SAME when one SHA is a prefix of the other
 * (short vs full), so only a GENUINELY different deploy (different 7-char prefix) is detected.
 */
export function sameBuild(a, b) {
  if (!a || !b) return true // missing info → never trigger an update overlay
  if (a === b) return true

  const x = String(a)
  const y = String(b)

  return x.startsWith(y) || y.startsWith(x)
}

// Cooldown: don't check version within 30s of page load.
// This prevents the reload loop: deploy → overlay → reload → overlay → reload...
const BOOT_TIME = Date.now()
const COOLDOWN_MS = 30_000

function isInCooldown() {
  return Date.now() - BOOT_TIME < COOLDOWN_MS
}

function wasAlreadyShown() {
  return sessionStorage.getItem('lzr:update-shown') === 'true'
}

// Mission 2 (owner's Smart TV) : a paired screen (/display…) has nobody to click « reload » — it takes the new display
// engine by itself, once per new version (it resumes from its own cookie, never a re-pairing ; HTML is never cached)
function isUnattendedDisplay() {
  return typeof location !== 'undefined' && /^\/display(?:\/|$)/.test(location.pathname)
}

function reloadDisplayOnce(serverVersion) {
  const key = 'lzr:display-reloaded-for'
  if (sessionStorage.getItem(key) === String(serverVersion))
    return // already reloaded for it : the server and the files may still be settling — never a loop
  sessionStorage.setItem(key, String(serverVersion))
  location.reload()
}

function showOverlay() {
  // Already shown this session (survives reloads) — stop everything
  if (wasAlreadyShown()) return

  if (pollingTimer) { clearInterval(pollingTimer); pollingTimer = null }

  // Mark as shown BEFORE displaying — prevents any race
  sessionStorage.setItem('lzr:update-shown', 'true')

  // Delegate to Blade's centralized overlay
  if (typeof window.__lzrShowVersionOverlay === 'function') {
    window.__lzrShowVersionOverlay()
  }
}

async function checkVersion() {
  // Don't check during cooldown (just after a reload)
  if (isInCooldown()) return

  // Already shown — no point checking
  if (wasAlreadyShown()) return

  // Overlay already visible
  if (document.getElementById('lzr-chunk-error')) return

  try {
    const res = await fetch('/api/public/version', { cache: 'no-store' })
    const data = await res.json()
    const clientVersion = window.__APP_VERSION__

    // Only compare in production (both sides have real versions, not 'dev')
    if (clientVersion && clientVersion !== 'dev'
      && data.version && data.version !== 'dev'
      && !sameBuild(data.version, clientVersion)) {
      if (isUnattendedDisplay())
        reloadDisplayOnce(data.version)
      else
        showOverlay()
    }
  }
  catch {
    // Server unreachable — transient, don't show overlay
  }
}

/**
 * Pre-flight version check for login pages (ADR-260).
 */
export function checkVersionOnMount() {
  const clientVersion = import.meta.env.VITE_APP_VERSION
  if (!clientVersion || clientVersion === '__dev__') return

  onMounted(async () => {
    if (isInCooldown() || wasAlreadyShown()) return

    try {
      const res = await fetch('/health', { method: 'HEAD', cache: 'no-store' })
      const serverVersion = res.headers.get('x-build-version')

      if (serverVersion && serverVersion !== 'dev' && !sameBuild(serverVersion, clientVersion)) {
        showOverlay()
      }
    }
    catch {}
  })
}

/**
 * Start version polling (production only — dev versions are always 'dev').
 * Polls every 60s + on visibilitychange (debounced).
 */
export function startVersionPolling() {
  if (pollingTimer) return

  pollingTimer = setInterval(checkVersion, 60_000)

  // visibilitychange: only add once (survives HMR)
  if (!visibilityListenerAdded) {
    visibilityListenerAdded = true

    let lastVisibilityCheck = 0

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState !== 'visible') return

      // Debounce: at most one check per 10s from visibility changes
      const now = Date.now()
      if (now - lastVisibilityCheck < 10_000) return
      lastVisibilityCheck = now

      checkVersion()
    })
  }
}

/**
 * Called after successful smart refresh to clear the session flag.
 * The next page load starts fresh and can detect future deploys.
 */
export function clearVersionState() {
  sessionStorage.removeItem('lzr:update-shown')
  sessionStorage.removeItem('lzr:stale')
  sessionStorage.removeItem('lzr:version-mismatch')
}
