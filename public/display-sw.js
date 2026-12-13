/*
 * ADR-967.13 (Mission 2, LC-5) — the /display service worker. Scope : /display only (never Platform, never the
 * companies' space). It caches NOTHING sensitive :
 *   - hashed build files (/build/assets/*, immutable by name) : cache-first, for a fast and resilient restart ;
 *   - one static offline page (/display-offline.html) : no data, no identity, no token.
 * Never cached : the API (/api/*), the HTML of /display (network only), anything with credentials of another origin.
 * The last values live in the page's memory only (with their freshness) ; after a restart without network, the screen
 * says « unavailable » instead of showing old figures.
 * Version : the registration URL carries the build (`?v=<entry hash>`) — a deployment registers a new worker, which
 * drops the caches of the previous builds when it activates (clean shell update).
 */
const VERSION = new URL(self.location.href).searchParams.get('v') || 'dev'
const ASSETS = `leezr-display-assets-${VERSION}`
const SHELL = `leezr-display-shell-${VERSION}`
const OFFLINE = '/display-offline.html'

self.addEventListener('install', event => {
  event.waitUntil(caches.open(SHELL).then(c => c.add(new Request(OFFLINE, { cache: 'reload' }))).then(() => self.skipWaiting()))
})

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    for (const key of await caches.keys()) {
      if (key.startsWith('leezr-display-') && key !== ASSETS && key !== SHELL)
        await caches.delete(key)
    }
    await self.clients.claim()
  })())
})

const isBuildAsset = url => url.origin === self.location.origin && url.pathname.startsWith('/build/assets/')

self.addEventListener('fetch', event => {
  const { request } = event
  if (request.method !== 'GET')
    return
  const url = new URL(request.url)

  // a navigation inside /display : always the network (the shell is never cached) ; unreachable → the static page
  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(async () => (await caches.match(OFFLINE, { cacheName: SHELL })) || Response.error()))

    return
  }

  // immutable build files only
  if (isBuildAsset(url)) {
    event.respondWith((async () => {
      const cache = await caches.open(ASSETS)
      const hit = await cache.match(request)
      if (hit)
        return hit
      const response = await fetch(request)
      if (response.ok && response.type === 'basic')
        cache.put(request, response.clone())

      return response
    })())
  }

  // everything else (API, broadcasting, images of other origins…) : not intercepted, never cached
})
