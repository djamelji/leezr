import { START_LOCATION } from 'vue-router'
import { useRuntimeStore } from '@/core/runtime/runtime'
import { bootMachine } from '@/core/runtime/bootMachine'
import { useAuthStore } from '@/core/stores/auth'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { useModuleStore } from '@/core/stores/module'
import { DEPARTED_ROUTES } from '@/core/stores/nav'
import { useWorldStore } from '@/core/stores/world'
import { refusalFor, takeRestored } from '@/utils/postLoginLanding'
import { codeFromRoute, rememberPairingCode, safeFrom } from '@/modules/platform-admin/devices/pairingLink'

// ADR-847 : route names (and their children) open to a suspended company
const SUSPENDED_ROUTES = ['company-billing', 'company-support', 'company403', 'company-data'] // ADR-982 : recover one's data

export const setupGuards = router => {
  router.beforeEach(async (to, from) => {
    // MF-5 — the former Organisation › Postes tab leads to the ONE Rôles space (before the page rewrites its tab)
    if (/^\/company\/workforce\/organization\/(positions|roles)\/?$/.test(to.path))
      return { path: '/company/roles', query: to.query }

    // Version mismatch check (ADR-045e / ADR-341)
    // Instead of an immediate reload (which loops), show the overlay once.
    const mismatch = sessionStorage.getItem('lzr:version-mismatch')
    if (mismatch) {
      sessionStorage.removeItem('lzr:version-mismatch')

      // ADR-948.1 — the flag survives a page load (sessionStorage) : on the FIRST navigation the page has just
      // loaded the server's current build, so there is nothing to refresh. Aborting it left the boot screen
      // (« Mise à jour en cours… ») up forever, since the boot waits for router.isReady().
      if (from !== START_LOCATION) {
        if (typeof window.__lzrShowVersionOverlay === 'function') {
          window.__lzrShowVersionOverlay()
        }

        return false
      }
    }

    // Logistics Only — laboratoires de conception (ui-lab, dev-lab, presentation-lab) : serveur de
    // développement uniquement, jamais dans le produit construit (routes non livrées).
    if (to.meta.devOnly && !import.meta.env.DEV)
      return { path: '/' }

    const runtime = useRuntimeStore()

    // ─── Public routes ───────────────────────────────────
    if (to.meta.public) {
      // Teardown if switching from a non-public scope (prevents ready→ready)
      if (bootMachine.scope.value && bootMachine.scope.value !== 'public') {
        runtime.teardown()
      }
      await runtime.boot('public')

      return
    }

    // ─── Determine scope ─────────────────────────────────
    const scope = to.meta.platform ? 'platform' : 'company'

    // Ensure world settings are fetched (fire-and-forget, non-blocking)
    useWorldStore().fetch()

    // ─── Boot runtime (idempotent) ───────────────────────
    // ADR-160: Single awaitable boot() replaces needsBoot + whenReady.
    // - Already READY for same scope → no-op (returns immediately)
    // - Already BOOTING for same scope → awaits existing boot (dedup)
    // - Different scope → teardown + fresh boot
    // - FAILED → re-entry blocked; AppShellGate shows error
    if (bootMachine.scope.value !== scope || !bootMachine.isReady.value) {
      if (bootMachine.scope.value && bootMachine.scope.value !== scope) {
        runtime.teardown()
      }
      await runtime.boot(scope)
    }

    // ─── Platform scope ──────────────────────────────────
    if (scope === 'platform') {
      const platformAuth = usePlatformAuthStore()

      if (to.meta.unauthenticatedOnly) {
        return platformAuth.isLoggedIn ? '/platform' : undefined
      }

      if (!platformAuth.isLoggedIn) {
        // M-A : a device's QR scanned while signed out — its code waits in this tab's session storage (never a URL) and
        // the login brings the operator back to it
        rememberPairingCode(codeFromRoute(to))

        return { path: '/platform/login' }
      }

      // Module guard — block if module is disabled globally
      // ADR-801 : `/platform` is the dispatcher (fallback of every refusal) — never bounce it onto itself.
      // ADR-839 (M3, UXP-04) : an explicit page, never a silent bounce.
      if (to.meta.module && to.path !== '/platform' && platformAuth.isModuleInactive(to.meta.module))
        return { name: 'platform403', query: { reason: 'module', from: safeFrom(to) } } // never a pairing code in a query

      // ADR-801 (P0-2) — tabbed hubs declare `anyPermission` (union of their tabs' permissions), same
      // contract as the company branch. A forbidden page sends back to `/platform`, which dispatches to
      // the first accessible entry (never assumed super-admin).
      const deniedPermission = to.meta.permission && !platformAuth.hasPermission(to.meta.permission)
      const deniedAny = Array.isArray(to.meta.anyPermission) && !to.meta.anyPermission.some(p => platformAuth.hasPermission(p))
      if (deniedPermission || deniedAny)
        return to.path === '/platform' ? false : { name: 'platform403', query: { from: safeFrom(to) } }

      return
    }

    // ─── Company scope ───────────────────────────────────
    const auth = useAuthStore()

    if (to.meta.unauthenticatedOnly) {
      // ADR-357: Redirect to correct workspace
      return auth.isLoggedIn ? '/home' : undefined // ADR-818 : un seul accueil
    }

    // ADR-966.26 : the destination restored by the login — refused now, it gives way to the home (consumed here, once)
    const restored = auth.isLoggedIn ? takeRestored() : null
    const deny = refusal => refusalFor(to.fullPath, refusal, restored)

    if (!auth.isLoggedIn) {
      // ADR-357: Clean URLs — sessionStorage instead of ?redirect=
      if (to.fullPath !== '/dashboard' && to.fullPath !== '/home' && to.fullPath !== '/') {
        sessionStorage.setItem('auth_redirect', to.fullPath)
      }

      return { path: '/login' }
    }

    // ADR-818 (chantier K) : connecté mais sans AUCUNE société active (invitation pas encore acceptée,
    // accès retiré) → la page des invitations, jamais un écran vide ni des 400 en cascade.
    if (auth.companies.length === 0 && to.path !== '/invitations')
      return { path: '/invitations' }

    // ADR-357: Workspace cross-guard. Un field worker ne doit PAS accéder à la gestion →
    // /dashboard est renvoyé vers /home. L'inverse n'est PLUS forcé (ADR-751b) : un
    // administrateur (workspace 'dashboard') qui est AUSSI salarié peut consulter
    // explicitement son espace opérationnel /home (accès proposé depuis /dashboard). Le
    // landing par défaut reste piloté par le workspace (unauthenticatedOnly ci-dessus).
    if (to.path === '/dashboard' && auth.workspace === 'home') {
      return { path: '/home' }
    }

    // ADR-847 (Leezr 4.2 M8.2) — SUSPENDED company : the server serves only billing, support and data recovery. Every
    // other screen is replaced by those (no request to a refused feature, no raw 403). The server stays the authority.
    if (auth.isCompanySuspended) {
      const open = typeof to.name === 'string' && SUSPENDED_ROUTES.some(n => to.name === n || to.name.startsWith(`${n}-`))
      if (!open)
        return auth.hasPermission('billing.manage') ? { name: 'company-billing-tab', params: { tab: 'closure' } } : { name: 'company-support' }
    }

    // EMP-FIX-01 (round 3) — a departed person (access kept, ADR-940.1) : the server serves only his personal read-only
    // surface ; every other screen leads to « Mon espace » (no request to a refused feature, no raw 403)
    if (auth.isDepartedPersonal) {
      const open = typeof to.name === 'string' && DEPARTED_ROUTES.some(n => to.name === n || to.name.startsWith(`${n}-`))
      if (!open)
        return { name: 'company-my-space-tab', params: { tab: 'documents' } }
    }

    // Surface guard — structure routes require tenant hydration + management level
    if (to.meta.surface === 'structure') {
      if (!auth.currentCompany) {
        return { path: '/login' }
      }

      if (auth.roleLevel === 'operational') {
        return deny({ name: 'company403' })
      }
    }

    // Module guard — boot is already complete, modules are hydrated (not while suspended : modules are not loaded,
    // and the routes still open there — billing, support — belong to core modules)
    if (to.meta.module && !auth.isCompanySuspended && !auth.isDepartedPersonal) {
      const moduleStore = useModuleStore()

      // ADR-839 (Leezr 4.2 M3, UXC-02) — never a silent redirect : an explicit page says whether the module is
      // not activated, not in the plan or not available, and offers only the actions the user may take.
      // P3-b — an archived module's history stays readable on the pages that declare it (read-only, permission kept)
      if (!moduleStore.isActive(to.meta.module) && !(to.meta.moduleHistory && moduleStore.isHistoryReadable(to.meta.module)))
        return deny({ name: 'company-module-unavailable', query: { module: to.meta.module, from: to.fullPath } })
    }

    // Permission guard — ADR-418: router = autorité centrale RBAC
    // ADR-840 (M3.1) : a right awaiting an administrator's confirmation gets its own explanation (still refused).
    if (to.meta.permission && !auth.hasPermission(to.meta.permission)) {
      return deny(auth.isPermissionPending(to.meta.permission) ? { name: 'company403', query: { reason: 'pending', from: to.fullPath } } : { name: 'company403' })
    }

    // E2 (ADR-690): anyPermission — accessible if the user holds AT LEAST ONE key.
    // Lets an activity space open for any of its capabilities (e.g. Temps de travail
    // for planning_view OR timesheet_view). Tabs inside self-gate per fine permission.
    if (Array.isArray(to.meta.anyPermission) && !to.meta.anyPermission.some(p => auth.hasPermission(p))) {
      return deny(to.meta.anyPermission.some(p => auth.isPermissionPending(p)) ? { name: 'company403', query: { reason: 'pending', from: to.fullPath } } : { name: 'company403' })
    }
  })

  // ─── Overlay cleanup (ADR-075) ─────────────────────────
  // After each navigation, clean up stray overlay artifacts.
  // Uses el.click() instead of class removal so the Vue click handler
  // in VerticalNavLayout resets the reactive refs (isOverlayNavActive,
  // isLayoutOverlayVisible) — class-only removal gets re-added by Vue.
  // ADR-330b: Overlay cleanup after navigation.
  // NOTE: lzr-chunk-error is NOT removed here — it must persist until either:
  //   1. Post-mount cleanup (main.js) confirms Vue mounted successfully
  //   2. Smart refresh reloads the page entirely
  // Removing it in afterEach caused "blank page" because Vue partially mounts,
  // router navigates (afterEach fires), overlay disappears, but sub-components
  // still fail → user sees empty page for several seconds.
  router.afterEach((to, from) => {
    // ADR-862 — a page that does not name the browser tab must not keep the previous page's name : back to « Leezr »,
    // then the page (or its AppPageHeader) names it. Query-only changes (filters) keep the current name.
    if (to.path !== from.path) document.title = 'Leezr'

    // Layout overlay stuck in visible state — dismiss at ALL breakpoints.
    // The VerticalNav watcher already handles intentional nav close on
    // route change, so this is purely a safety net for stuck overlays.
    document.querySelectorAll('.layout-overlay.visible').forEach(el => {
      el.click()
    })
  })
}
