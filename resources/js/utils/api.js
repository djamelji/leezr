import { ofetch } from 'ofetch'
import { getI18n } from '@/plugins/i18n'
import { useAppToast } from '@/composables/useAppToast'
import { getXsrfToken, refreshCsrf } from '@/utils/csrf'
import { safeRedirect } from '@/utils/safeRedirect'
import { sameBuild } from '@/utils/versionCheck'

let suspendedNoticeShown = false // ADR-847 : one suspension notice per page load
let departureEndedShown = false // EMP-FIX-01 : one « access ended » notice per page load

function getCurrentCompanyId() {
  return useCookie('currentCompanyId').value
}

export const $api = ofetch.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api',
  credentials: 'include',
  headers: {
    Accept: 'application/json',
  },
  async onRequest({ options }) {
    const xsrfToken = getXsrfToken()
    if (xsrfToken) {
      options.headers = options.headers || {}
      if (options.headers instanceof Headers) {
        options.headers.set('X-XSRF-TOKEN', xsrfToken)
      }
      else {
        options.headers['X-XSRF-TOKEN'] = xsrfToken
      }
    }

    const companyId = getCurrentCompanyId()
    if (companyId) {
      options.headers = options.headers || {}
      if (options.headers instanceof Headers) {
        options.headers.set('X-Company-Id', String(companyId))
      }
      else {
        options.headers['X-Company-Id'] = String(companyId)
      }
    }

    // ADR-775 : the ACTIVE interface language (the previous lookup read a cookie name that is never
    // written, so the server always answered in English — field labels, catalogues).
    const locale = getI18n().global.locale.value
    if (locale) {
      options.headers = options.headers || {}
      if (options.headers instanceof Headers) {
        options.headers.set('X-Locale', locale)
      }
      else {
        options.headers['X-Locale'] = locale
      }
    }
  },
  onResponse({ response }) {
    // Session TTL resync — dispatch to governance composable (zero coupling)
    const ttl = response.headers.get('x-session-ttl')
    if (ttl && typeof window !== 'undefined') {
      window.dispatchEvent(new CustomEvent('lzr:session-ttl', {
        detail: { ttl: parseInt(ttl, 10) },
      }))
    }

    // Build version mismatch detection (ADR-341: deduped, respects overlay state)
    const serverVersion = response.headers.get('x-build-version')
    if (!serverVersion || serverVersion === 'dev') return

    const clientVersion = import.meta.env.VITE_APP_VERSION
    if (!clientVersion || clientVersion === '__dev__') return

    // INCIDENT 2: format-tolerant compare (short vs full SHA) to avoid a permanent false mismatch.
    if (!sameBuild(serverVersion, clientVersion) && !sessionStorage.getItem('lzr:update-shown')) {
      sessionStorage.setItem('lzr:version-mismatch', serverVersion)
    }
  },
  async onResponseError({ request, response, options }) {
    const status = response.status
    const { toast } = useAppToast()

    // 401 Unauthenticated — purge + broadcast + show expired dialog
    if (status === 401) {
      if (options._authCheck) return

      // Broadcast session-expired to all tabs
      const { postBroadcast } = await import('@/core/runtime/broadcast')
      postBroadcast('session-expired')

      useCookie('userData').value = null
      useCookie('currentCompanyId').value = null

      try {
        const { useRuntimeStore } = await import('@/core/runtime/runtime')
        useRuntimeStore().teardown()
      } catch {}

      // ADR-830 : back to THIS screen after re-login — same mechanism as the router guard (ADR-357,
      // sessionStorage `auth_redirect`, validated by safeRedirect at login).
      rememberReturnPath()

      // Show expired dialog instead of hard redirect (ADR-358b)
      const { useSessionExpired } = await import('@/composables/useSessionExpired')
      useSessionExpired().trigger('/login')

      return
    }

    // 419 CSRF token mismatch — refresh token and retry once
    if (status === 419 && !options._retried) {
      await refreshCsrf()
      options._retried = true

      // Clear stale XSRF token — onRequest will inject the fresh one
      if (options.headers instanceof Headers) {
        options.headers.delete('X-XSRF-TOKEN')
      }
      else if (options.headers) {
        delete options.headers['X-XSRF-TOKEN']
      }

      return $api(request, options)
    }

    // 403 Forbidden
    if (status === 403) {
      // ADR-847 (M8.2) : a suspended company gets ONE translated explanation, never the raw server sentence —
      // and the suspension flag is refreshed so the menu and routes switch to the suspended mode.
      // P4-a : the recovery window after the end of the contract is over — the same switch, its own words
      if (['company_suspended', 'contract_closed'].includes(response._data?.code)) {
        if (!suspendedNoticeShown) {
          suspendedNoticeShown = true
          toast(getI18n().global.t(response._data.code === 'contract_closed' ? 'contractClosed.toast' : 'companySuspended.toast'), 'warning')
        }
        Promise.all([import('@/core/runtime/cache'), import('@/core/stores/auth')])
          .then(async ([{ cacheRemove }, { useAuthStore }]) => {
            cacheRemove('auth:companies')

            const auth = useAuthStore()

            await auth.fetchMyCompanies()

            // P4 : the switch can happen while a refused screen is open (the window closed during the session) —
            // leave it for the screen that says where the company stands, never an empty business page
            const open = ['/company/billing', '/company/support', '/company/data'].some(p => window.location.pathname.startsWith(p))
            if (auth.isCompanySuspended && !open)
              window.location.assign(auth.hasPermission('billing.manage') ? '/company/billing/closure' : '/company/support')
          })
          .catch(() => {})

        return
      }
      // EMP-FIX-01 (round 3) — a departed person's shell never calls outside his personal surface ; a refusal left there
      // is handled silently (no raw toast). The end of his access is said once, in his language, and the shell reloads.
      if (response._data?.reason === 'departure_personal_only')
        return
      if (response._data?.reason === 'departure') {
        if (!departureEndedShown) {
          departureEndedShown = true
          toast(getI18n().global.t('departure.accessEnded'), 'warning')
          import('@/core/runtime/cache').then(({ cacheRemove }) => cacheRemove('auth:companies')).catch(() => {})
        }

        return
      }
      if (!options._silent403)
        toast(response._data?.message || 'Unauthorized action.', 'error')

      return
    }

    // 402 Payment Required — restricted access (expired trial / terminated subscription).
    // Business operations are paused; reads + billing stay available. Surface the reason.
    if (status === 402) {
      if (!options._silent402)
        toast(response._data?.message || 'Your subscription has expired.', 'warning')

      return
    }

    // 500+ Server errors — prefer backend message when available
    if (status >= 500) {
      toast(response._data?.message || 'An unexpected error occurred. Please try again.', 'error')
    }
  },
})

/** ADR-830 — remember the current company screen for the post-login redirect (never the entry pages). */
export function rememberReturnPath() {
  if (typeof window === 'undefined') return
  const path = window.location.pathname + window.location.search
  if (['/', '/home', '/dashboard', '/login'].includes(window.location.pathname) || window.location.pathname.startsWith('/platform')) return
  try { sessionStorage.setItem('auth_redirect', path) }
  catch { /* storage unavailable : default landing */ }
}
