/**
 * ADR-967.13 (Mission 2, LC-5) — registers /display-sw.js for /display only. The registration URL carries the build
 * (hash of the entry script) : a deployment registers a new worker, which removes the previous build's caches.
 * Silently absent where service workers are not available (insecure context, old browser) : /display works without it.
 */
export function buildVersion(doc = document) {
  const src = [...doc.querySelectorAll('script[type="module"][src]')].map(s => s.getAttribute('src')).find(s => /\/build\/assets\//.test(s))
  const m = src && src.match(/-([\w-]{6,})\.js(?:$|\?)/)

  return m ? m[1] : 'dev'
}

export async function registerDisplayServiceWorker() {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator) || !window.isSecureContext)
    return null
  try {
    return await navigator.serviceWorker.register(`/display-sw.js?v=${encodeURIComponent(buildVersion())}`, { scope: '/display', updateViaCache: 'none' })
  }
  catch {
    return null
  }
}
