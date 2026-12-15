import { setupLayouts } from 'virtual:meta-layouts'
import { createRouter, createWebHistory } from 'vue-router/auto'
import { redirects, routes } from './additional-routes'
import { PAIR_PATH } from '@/modules/platform-admin/devices/pairingLink'
import { setupGuards } from './guards'

function recursiveLayouts(route) {
  if (route.children) {
    for (let i = 0; i < route.children.length; i++)
      route.children[i] = recursiveLayouts(route.children[i])
    
    return route
  }
  
  return setupLayouts([route])[0]
}

const router = createRouter({
  history: createWebHistory('/'),
  scrollBehavior(to) {
    if (to.hash && !to.path.startsWith(PAIR_PATH)) // M-A : on the pairing page the fragment is a code, not an anchor
      return { el: to.hash, behavior: 'smooth', top: 60 }
    
    return { top: 0 }
  },
  extendRoutes: pages => [
    ...redirects,
    ...[
      ...pages,
      ...routes,
    ].map(route => recursiveLayouts(route)),
  ],
})

setupGuards(router)

// ADR-046 F3 + ADR-330b + ADR-342: Catch chunk load failures during navigation.
router.onError((error, to) => {
  const msg = String(error?.message || '')
  if (msg.includes('Loading chunk') || msg.includes('ChunkLoadError') || msg.includes('Failed to fetch dynamically imported module')) {
    // ADR-342: Dev mode — full page navigation to target route.
    // Vuetify virtual SASS module 404s can't be fixed by router.push retry
    // (vite-plugin-vuetify doesn't re-serve failed virtual modules).
    // A full page load forces Vite to rebuild its module graph.
    // Boot screen (outside #app) provides smooth transition — no flash.
    if (import.meta.env.DEV && to) {
      console.warn('[lzr:nav] Chunk error — full navigation to', to.fullPath)
      location.href = to.fullPath

      return
    }

    // Production: report + show overlay
    try {
      const payload = JSON.stringify({
        type: 'chunk_load_failure',
        message: msg.slice(0, 2000),
        url: window.location.href,
        timestamp: new Date().toISOString(),
        build_version: window.__APP_VERSION__ || null,
      })

      if (navigator.sendBeacon) {
        navigator.sendBeacon('/api/runtime-error', new Blob([payload], { type: 'application/json' }))
      }
    }
    catch {
      // Fire-and-forget
    }

    if (typeof window.__lzrShowVersionOverlay === 'function') {
      window.__lzrShowVersionOverlay()
    }
    else {
      location.replace(location.pathname)
    }
  }
})

export { router }
export default function (app) {
  app.use(router)

  // MF-5 — rights changed while a page is open (role, individual exception, temporary access ending ; whether learnt
  // by a live event, the polling fallback or a reload) : the page on screen re-passes the guards, so a page that became
  // forbidden is left at once instead of keeping data loaded before — the server already refuses its requests.
  router.isReady().then(async () => {
    const { watch } = await import('vue')
    const { useAuthStore } = await import('@/core/stores/auth')
    const auth = useAuthStore()
    watch(() => `${auth.currentCompany?.id}|${(auth.permissions || []).join(',')}`, async (now, before) => {
      if (now === before)
        return
      const [cNow, pNow] = now.split('|')
      const [cBefore, pBefore] = (before || '|').split('|')
      // a right lost in the same company : the live channels it authorised are re-authorised (no event of it any more)
      if (before && cNow === cBefore && pBefore.split(',').some(k => k && !pNow.split(',').includes(k))) {
        const { live } = await import('@/core/live/liveClient')
        live.reauthorize({ userId: auth.user?.id, permissions: auth.permissions || [] }).catch(() => {})
      }
      const route = router.currentRoute.value
      if (!route?.path?.startsWith('/company') || route.meta?.public)
        return
      router.replace({ path: route.fullPath, force: true })
    })
  })
}
