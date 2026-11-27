/**
 * ADR-912 (U1) — « À décider » : THE client copy of the single read-model `GET /decisions` (DecisionInboxBuilder).
 * The menu badge, the home block and the inbox page read this store — one request, one number, same filters.
 * Refreshed on the domain events of what it lists (live client, no new engine) and after each decision.
 * Same single-flight pattern as the Platform messaging badge (ADR-610).
 */
import { defineStore } from 'pinia'
import { $api } from '@/utils/api'
import { live } from '@/core/live/liveClient'

const EVENTS = ['presence.', 'expense.', 'request.', 'time.day', 'leave', 'timesheet', 'shift_swap', 'contract.amendment', 'document', 'role', 'live.resync_required']

export const useDecisionsStore = defineStore('decisions', {
  state: () => ({
    items: [],
    counts: {},
    total: 0,
    unavailable: [],
    state: 'idle', // idle | loading | ready | error
    error: null,
    _companyId: null,
    _inFlight: false,
    _pending: false,
    _offs: [],
    _timer: null,
  }),

  getters: {
    /** 0 → no badge, 1..99 → "N", 100+ → "99+" (native Vuexy badgeContent) */
    badgeContent: s => (s.total > 0 ? (s.total > 99 ? '99+' : String(s.total)) : undefined),
    partial: s => s.unavailable.length > 0,
  },

  actions: {
    async load() {
      if (this._inFlight) {
        this._pending = true

        return
      }
      this._inFlight = true
      if (this.state !== 'ready') this.state = 'loading'
      try {
        do {
          this._pending = false
          try {
            const data = await $api('/decisions')

            this.items = data.items || []
            this.counts = data.counts || {}
            this.total = data.total || 0
            this.unavailable = data.unavailable || []
            this.state = 'ready'
            this.error = null
          }
          catch (e) {
            this.state = 'error'
            this.error = e?.data?.message || e?.response?._data?.message || null
          }
        } while (this._pending)
      }
      finally {
        this._inFlight = false
      }
    },

    /** Start (once per company) : first load + live refresh. Idempotent. */
    ensure(companyId) {
      if (this._companyId !== companyId) {
        this.stop()
        this.$patch({ items: [], counts: {}, total: 0, unavailable: [], state: 'idle' })
        this._companyId = companyId
        this._offs = EVENTS.map(p => live.on(p, () => this.refreshSoon()))
        this.load()
      }
      else if (this.state === 'idle' || this.state === 'error') {
        this.load()
      }
    },

    refreshSoon() {
      clearTimeout(this._timer)
      this._timer = setTimeout(() => this.load(), 300)
    },

    /** A decision taken here : the row leaves at once, the server count follows. */
    removeLocally(item) {
      this.items = this.items.filter(x => !(x.type === item.type && x.id === item.id))
      this.refreshSoon()
    },

    stop() {
      this._offs.forEach(off => off())
      this._offs = []
      clearTimeout(this._timer)
      this._companyId = null
    },
  },
})
