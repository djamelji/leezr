// M-A (2026-12-14) — the pairing code of a QR travels in the URL FRAGMENT (`/platform/live-cockpit/devices/pair#CODE`):
// a browser never sends a fragment, so the code is in no access log (web server, proxy, monitoring) nor in a Referer.
// The page reads it, then cleans the address. Older links (path segment, « ?code= ») are still understood — their
// codes expire within minutes (single use, 10 min) — but nothing new ever produces them.
// Pure functions (storage injected): unit-tested in tests/js/pairing-link.test.mjs.

export const PAIR_PATH = '/platform/live-cockpit/devices/pair'

// never under « lzr: » : that prefix is the runtime cache, purged at every teardown (hence on the way to the login)
const RETURN_KEY = 'platform_pairing_code'

/** a valid user code, or '' */
export const pairingCode = value => (typeof value === 'string' && /^[\w-]{1,20}$/.test(value) ? value : '')

/** the code a route carries: fragment first, then the former path segment */
export const codeFromRoute = route => {
  let fragment = ''
  try {
    fragment = decodeURIComponent(String(route?.hash || '').replace(/^#/, ''))
  }
  catch {
    fragment = ''
  }

  return pairingCode(fragment) || pairingCode(route?.params?.code)
}

/** the canonical address for a code: the code in the fragment only */
export const pairingTarget = code => pairingCode(code)
  ? { path: PAIR_PATH, query: {}, hash: `#${encodeURIComponent(code)}` }
  : { path: PAIR_PATH, query: {}, hash: '' }

export const pairingHref = code => {
  const target = pairingTarget(code)

  return target.path + target.hash
}

/** login interrupts the journey: the code waits in this tab's session storage, never in a URL */
export const rememberPairingCode = (code, storage = globalThis.sessionStorage) => {
  if (pairingCode(code))
    storage?.setItem(RETURN_KEY, code)
}

/** after login: where to go back (consumed once), or null */
export const takePairingReturn = (storage = globalThis.sessionStorage) => {
  const code = pairingCode(storage?.getItem(RETURN_KEY) ?? '')
  storage?.removeItem(RETURN_KEY)

  return code ? pairingHref(code) : null
}

/** a refusal page records where the person came from — never with a code in it */
export const safeFrom = to => to?.path?.startsWith(PAIR_PATH) ? PAIR_PATH : to?.fullPath
