import { defineStore } from 'pinia'
import { $api } from '@/utils/api'
import { cacheRemove } from '@/core/runtime/cache'

// P3 — the menu follows the person's own change at once (the realtime « modules.changed » refresh may come later, or not
// at all without a live channel). Loaded lazily : the runtime resolves this store itself.
const refreshNav = () => import('@/core/runtime/runtime').then(m => m.useRuntimeStore()._handleRealtimeInvalidation(['features:nav'])).catch(() => {})

export const useModuleStore = defineStore('module', {
  state: () => ({
    _modules: [],
    _companyPlanKey: null,
    _addonSubscriptions: [], // ADR-340
    _upcoming: [], // R2.4 (Q3) — « En préparation » : no price, no action
    _addonDeactivationTiming: 'end_of_period', // ADR-341: policy-driven
    _loaded: false,
  }),

  getters: {
    modules: state => state._modules,
    companyPlanKey: state => state._companyPlanKey,
    upcoming: state => state._upcoming,

    /** R2.4 — the billing currency the server prices in (list price, else a contracted add-on), never assumed */
    currency: state => state._modules.find(m => m.list_price?.currency)?.list_price.currency ?? state._addonSubscriptions[0]?.currency ?? null,
    activeModules: state => state._modules.filter(m => m.is_active),

    /**
     * Nav items from all active modules (for dynamic navigation).
     */
    activeNavItems: state => {
      return state._modules
        .filter(m => m.is_active)
        .flatMap(m => m.capabilities?.nav_items || [])
    },

    /**
     * Route names belonging to active modules.
     */
    activeRouteNames: state => {
      return state._modules
        .filter(m => m.is_active)
        .flatMap(m => m.capabilities?.route_names || [])
    },

    /**
     * Check if a module is active by key.
     */
    isActive: state => key => {
      return state._modules.some(m => m.key === key && m.is_active)
    },

    /** P3-b — deactivated after being used, its history readable (the server declares historical reads) */
    isHistoryReadable: state => key => {
      return state._modules.some(m => m.key === key && !m.is_active && m.history_readable)
    },

    /** ADR-340: Get addon subscription info for deactivation dialog */
    getAddonSub: state => key => {
      return state._addonSubscriptions.find(s => s.module_key === key) ?? null
    },

    /** ADR-341: Policy-driven deactivation timing */
    addonDeactivationTiming: state => state._addonDeactivationTiming,
  },

  actions: {
    async fetchModules(options = {}) {
      // Cache fast-path: hydrate from cached data without API call
      if (options.cached) {
        this._modules = options.cached
        this._loaded = true

        return options.cached
      }

      const data = await $api('/modules', { signal: options.signal })

      this._modules = data.modules
      this._companyPlanKey = data.company_plan_key ?? null
      this._addonSubscriptions = data.addon_subscriptions ?? []
      this._upcoming = data.upcoming ?? []
      this._addonDeactivationTiming = data.addon_deactivation_timing ?? 'end_of_period'
      this._loaded = true

      return data.modules
    },

    // MF-3A — quoteHash : the fingerprint of the quote accepted (required by the server when the activation costs anything)
    async enableModule(key, quoteHash = null) {
      const data = await $api(`/modules/${key}/enable`, {
        method: 'PUT',
        body: quoteHash ? { 'quote_hash': quoteHash } : undefined,
        _silent403: true, // ADR-964.5 (R16) : the page shows the refusal's reason itself (paid option = billing permission)
      })

      cacheRemove('features:modules') // ADR-804 : le catalogue en cache (SWR 5 min) ne doit pas survivre à un changement d'activation

      this._modules = data.modules

      // ADR-341: Refresh addon subscriptions after toggle
      await this.fetchModules()

      refreshNav()

      return data.modules
    },

    async disableModule(key, cascade = false, effectiveAt = null) {
      const body = { ...(cascade ? { cascade: true } : {}), ...(effectiveAt ? { 'effective_at': effectiveAt } : {}) } // ADR-821 cascade ; P3-c chosen date

      const data = await $api(`/modules/${key}/disable`, {
        method: 'PUT',
        body: Object.keys(body).length ? body : undefined,
      })

      cacheRemove('features:modules') // ADR-804 : le catalogue en cache (SWR 5 min) ne doit pas survivre à un changement d'activation

      this._modules = data.modules

      // ADR-341: Refresh addon subscriptions after toggle
      await this.fetchModules()

      refreshNav()

      return data // P3-a : the caller reads data.scheduled (a deactivation kept until the end of the paid period)
    },

    // P3-c — an activation on a chosen date (the server snapshots the price and re-checks everything then)
    async scheduleActivation(key, effectiveAt, quoteHash = null) {
      const data = await $api(`/modules/${key}/schedule-activation`, { method: 'POST', body: { 'effective_at': effectiveAt, ...(quoteHash ? { 'quote_hash': quoteHash } : {}) } })

      cacheRemove('features:modules')
      await this.fetchModules()

      return data
    },

    // P3-a — cancels the scheduled activation / deactivation of a module (its add-on is renewed again)
    async cancelLifecycle(key) {
      const data = await $api(`/modules/${key}/lifecycle/cancel`, { method: 'POST' })

      cacheRemove('features:modules')
      this._modules = data.modules
      await this.fetchModules()

      return data
    },

    async fetchModuleSettings(key) {
      return await $api(`/modules/${key}/settings`)
    },


    async fetchQuote(keys) {
      const params = keys.map(k => `keys[]=${encodeURIComponent(k)}`).join('&')

      return await $api(`/modules/quote?${params}`)
    },

    async fetchDeactivationPreview(key) {
      return await $api(`/modules/${key}/deactivation-preview`)
    },

    reset() {
      this._modules = []
      this._addonSubscriptions = []
      this._addonDeactivationTiming = 'end_of_period'
      this._loaded = false
    },
  },
})
