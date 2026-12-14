import { defineStore } from 'pinia'
import { $api } from '@/utils/api'

export const useDsnStore = defineStore('workforceDsn', {
  state: () => ({
    _declarations: [],
    _totalDeclarations: 0,
    _currentDeclaration: null,
    _currentValidation: null,
    _currentHistory: [],
    _currentChain: [],
    _currentReturns: null,
    _statistics: null,
    _capability: null,
    _loading: false,
  }),

  getters: {
    declarations: state => state._declarations,
    totalDeclarations: state => state._totalDeclarations,
    currentDeclaration: state => state._currentDeclaration,
    currentValidation: state => state._currentValidation,
    currentHistory: state => state._currentHistory,
    currentChain: state => state._currentChain,
    currentReturns: state => state._currentReturns,
    statistics: state => state._statistics,
    capability: state => state._capability,
    loading: state => state._loading,
  },

  actions: {
    // Honest gateway capability (ADR-681) — mode: disabled|simulation|file|sandbox|production.
    async fetchCapability() {
      try {
        this._capability = await $api('/workforce/dsn/capability')
      } catch {
        this._capability = { mode: 'disabled', real_transmission: false }
      }
    },

    // ── Declarations ─────────────────────────────────────────
    async fetchDeclarations({ status, periodMonth, perPage, page } = {}) {
      this._loading = true
      try {
        const params = new URLSearchParams()

        if (status) params.set('status', status)
        if (periodMonth) params.set('period_month', periodMonth)
        if (perPage) params.set('per_page', perPage)
        if (page) params.set('page', page)

        const qs = params.toString()
        const data = await $api(`/workforce/dsn${qs ? `?${qs}` : ''}`)

        this._declarations = data.data ?? []
        this._totalDeclarations = data.total ?? 0

        return data
      } finally {
        this._loading = false
      }
    },

    async fetchDeclaration(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/dsn/${id}`)

        // GET /workforce/dsn/{id} answers { declaration, validation_summary, audit_history } : the page reads the declaration
        // (same as pollDeclaration) — validation and history have their own calls
        this._currentDeclaration = data?.declaration ?? null

        // ADR-981 : every declaration of the same payroll run, oldest first (current and replaced ones)
        this._currentChain = data?.chain ?? []

        // M-D.2 : the organisation's answers and the decisions taken (append-only), and whether an outcome is to establish
        this._currentReturns = data?.returns ?? null

        return data
      } finally {
        this._loading = false
      }
    },

    // ── Statistics ───────────────────────────────────────────
    async fetchStatistics() {
      this._loading = true
      try {
        const data = await $api('/workforce/dsn/statistics')

        this._statistics = data

        return data
      } finally {
        this._loading = false
      }
    },

    // ── Export & Submit ──────────────────────────────────────
    async exportDsn(payrollRunId) {
      this._loading = true
      try {
        const data = await $api('/workforce/dsn/export', {
          method: 'POST',
          body: { payroll_run_id: payrollRunId },
        })

        this._declarations.unshift(data)
        this._totalDeclarations++

        return data
      } finally {
        this._loading = false
      }
    },

    async submitDeclaration(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/dsn/${id}/submit`, {
          method: 'POST',
        })

        const idx = this._declarations.findIndex(d => d.id === id)
        if (idx !== -1) this._declarations[idx] = data
        if (this._currentDeclaration?.id === id) this._currentDeclaration = data

        return data
      } finally {
        this._loading = false
      }
    },

    async pollDeclaration(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/dsn/${id}/poll`, {
          method: 'POST',
        })

        if (data.declaration) {
          const idx = this._declarations.findIndex(d => d.id === id)
          if (idx !== -1) this._declarations[idx] = data.declaration
          if (this._currentDeclaration?.id === id) this._currentDeclaration = data.declaration
        }

        return data
      } finally {
        this._loading = false
      }
    },

    // M-D.2 — establish the outcome of an uncertain transmission : decision + proof + explanation (final, audited)
    async resolveOutcome(id, { decision, note, reference, proof }) {
      const body = new FormData()

      body.append('decision', decision)
      body.append('note', note)
      if (reference)
        body.append('reference', reference)

      body.append('proof', proof)

      const data = await $api(`/workforce/dsn/${id}/resolve`, { method: 'POST', body })

      this._currentReturns = data?.returns ?? this._currentReturns

      return data
    },

    // ── Validation & History ────────────────────────────────
    async fetchValidation(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/dsn/${id}/validation`)

        this._currentValidation = data

        return data
      } finally {
        this._loading = false
      }
    },

    async fetchHistory(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/dsn/${id}/history`)

        this._currentHistory = data

        return data
      } finally {
        this._loading = false
      }
    },

    // ── Reset ────────────────────────────────────────────────
    clearCurrentDeclaration() {
      this._currentDeclaration = null
      this._currentValidation = null
      this._currentHistory = []
      this._currentChain = []
      this._currentReturns = null
    },
  },
})
