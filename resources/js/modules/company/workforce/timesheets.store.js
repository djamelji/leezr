import { defineStore } from 'pinia'
import { $api } from '@/utils/api'

export const useTimesheetsStore = defineStore('workforceTimesheets', {
  state: () => ({
    _periods: [],
    _totalPeriods: 0,
    _currentPeriod: null,
    _statistics: null,
    _timeEntries: [],
    _companyEntries: [],
    _totalCompanyEntries: 0,
    _activeEntries: [],
    _anomalies: [],
    _loading: false,
  }),

  getters: {
    periods: state => state._periods,
    totalPeriods: state => state._totalPeriods,
    currentPeriod: state => state._currentPeriod,
    statistics: state => state._statistics,
    timeEntries: state => state._timeEntries,
    companyEntries: state => state._companyEntries,
    totalCompanyEntries: state => state._totalCompanyEntries,
    activeEntries: state => state._activeEntries,
    anomalies: state => state._anomalies,
    loading: state => state._loading,
  },

  actions: {
    // ── Timesheets ───────────────────────────────────────────
    async fetchTimesheets({ periodStart, periodEnd, status, perPage, page, search } = {}) {
      this._loading = true
      try {
        const params = new URLSearchParams()

        if (periodStart) params.set('period_start', periodStart)
        if (periodEnd) params.set('period_end', periodEnd)
        if (status) params.set('status', status)
        if (search) params.set('search', search) // ADR-910 R7
        if (perPage) params.set('per_page', perPage)
        if (page) params.set('page', page)

        const qs = params.toString()
        const data = await $api(`/workforce/timesheets${qs ? `?${qs}` : ''}`)

        this._periods = data.data ?? []
        this._totalPeriods = data.total ?? 0

        return data
      } finally {
        this._loading = false
      }
    },

    async fetchTimesheet(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/timesheets/${id}`)

        // ANO-013: the show endpoint wraps the period as { period, lines, anomalies }, but the
        // detail page reads status/id/lines flat off currentPeriod. Normalize to a flat period
        // (+ lines/anomalies) so the status chip and the submit/approve/lock buttons work.
        this._currentPeriod = { ...data.period, lines: data.lines ?? [], anomalies: data.anomalies ?? [], presence: data.presence ?? null } // ADR-905

        return data
      } finally {
        this._loading = false
      }
    },

    async generateTimesheet({ employeeId, periodStart, periodEnd }) {
      const data = await $api('/workforce/timesheets', {
        method: 'POST',
        body: { employee_id: employeeId, period_start: periodStart, period_end: periodEnd },
      })

      this._periods.unshift(data)
      this._totalPeriods++

      return data
    },

    async submitTimesheet(id) {
      const data = await $api(`/workforce/timesheets/${id}/submit`, {
        method: 'POST',
      })

      const idx = this._periods.findIndex(p => p.id === id)
      if (idx !== -1) this._periods[idx] = data
      if (this._currentPeriod?.id === id) this._currentPeriod = { ...this._currentPeriod, ...data }

      return data
    },

    async approveTimesheet(id, { approvalNote } = {}) {
      const data = await $api(`/workforce/timesheets/${id}/approve`, {
        method: 'POST',
        body: { approval_note: approvalNote },
      })

      const idx = this._periods.findIndex(p => p.id === id)
      if (idx !== -1) this._periods[idx] = data
      if (this._currentPeriod?.id === id) this._currentPeriod = { ...this._currentPeriod, ...data }

      return data
    },

    async rejectTimesheet(id, { rejectionReason }) {
      const data = await $api(`/workforce/timesheets/${id}/reject`, {
        method: 'POST',
        body: { rejection_reason: rejectionReason },
      })

      const idx = this._periods.findIndex(p => p.id === id)
      if (idx !== -1) this._periods[idx] = data
      if (this._currentPeriod?.id === id) this._currentPeriod = { ...this._currentPeriod, ...data }

      return data
    },

    async reopenTimesheet(id) {
      const data = await $api(`/workforce/timesheets/${id}/reopen`, {
        method: 'POST',
      })

      const idx = this._periods.findIndex(p => p.id === id)
      if (idx !== -1) this._periods[idx] = data
      if (this._currentPeriod?.id === id) this._currentPeriod = { ...this._currentPeriod, ...data }

      return data
    },

    async lockTimesheet(id) {
      const data = await $api(`/workforce/timesheets/${id}/lock`, {
        method: 'POST',
      })

      const idx = this._periods.findIndex(p => p.id === id)
      if (idx !== -1) this._periods[idx] = data
      if (this._currentPeriod?.id === id) this._currentPeriod = { ...this._currentPeriod, ...data }

      return data
    },

    async fetchStatistics({ periodStart, periodEnd }) {
      const params = new URLSearchParams()

      if (periodStart) params.set('period_start', periodStart)
      if (periodEnd) params.set('period_end', periodEnd)

      const qs = params.toString()
      const data = await $api(`/workforce/timesheets/statistics${qs ? `?${qs}` : ''}`)

      this._statistics = data

      return data
    },

    // ── Time Entries ─────────────────────────────────────────
    async fetchTimeEntries({ employeeId, from, to }) {
      this._loading = true
      try {
        const params = new URLSearchParams()

        if (employeeId) params.set('employee_id', employeeId)
        if (from) params.set('from', from)
        if (to) params.set('to', to)

        const qs = params.toString()
        const data = await $api(`/workforce/time-entries${qs ? `?${qs}` : ''}`)

        this._timeEntries = data.data ?? data

        return data
      } finally {
        this._loading = false
      }
    },

    // ── W-G5 : cockpit Pointage ──
    async fetchCockpitSummary(date) {
      return await $api(`/workforce/time-entries/cockpit/summary${date ? `?date=${date}` : ''}`)
    },
    async fetchCockpitBoard({ date, departmentId, employeeId, status } = {}) {
      const params = new URLSearchParams()
      if (date) params.set('date', date)
      if (departmentId) params.set('department_id', departmentId)
      if (employeeId) params.set('employee_id', employeeId)
      if (status) params.set('status', status)
      const qs = params.toString()

      return await $api(`/workforce/time-entries/cockpit/board${qs ? `?${qs}` : ''}`)
    },
    // E3-B/B3 — historique métier scopé d'une feuille (workflow + corrections tracées). Lecture seule.
    async fetchTimesheetHistory(id) {
      const data = await $api(`/workforce/timesheets/${id}/history`)

      return data.events ?? []
    },
    // P1a — contrôle réglementaire sur le constaté (projection de consultation). Lecture seule.
    async fetchTimesheetCompliance(id) {
      return await $api(`/workforce/timesheets/${id}/compliance`)
    },
    // Correction guidée d'un pointage (motif obligatoire, traçabilité serveur).
    async correctTimeEntry(id, { date, clockIn, clockOut, reason }) {
      return await $api(`/workforce/time-entries/${id}`, {
        method: 'PUT',
        body: { date, clock_in: clockIn, clock_out: clockOut, reason },
      })
    },

    async fetchActiveEntries() {
      const data = await $api('/workforce/time-entries/active')

      this._activeEntries = data.data ?? data

      return data
    },

    async clockIn({ employeeId, source }) {
      const data = await $api('/workforce/time-entries/clock-in', {
        method: 'POST',
        body: { employee_id: employeeId, source },
      })

      this._activeEntries.push(data)

      return data
    },

    async clockOut(id) {
      const data = await $api(`/workforce/time-entries/${id}/clock-out`, {
        method: 'POST',
      })

      const idx = this._activeEntries.findIndex(e => e.id === id)
      if (idx !== -1) this._activeEntries.splice(idx, 1)

      return data
    },

    async startBreak(id, { type }) {
      const data = await $api(`/workforce/time-entries/${id}/break/start`, {
        method: 'POST',
        body: { type },
      })

      const idx = this._activeEntries.findIndex(e => e.id === id)
      if (idx !== -1) this._activeEntries[idx] = data

      return data
    },

    async endBreak(id) {
      const data = await $api(`/workforce/time-entries/${id}/break/end`, {
        method: 'POST',
      })

      const idx = this._activeEntries.findIndex(e => e.id === id)
      if (idx !== -1) this._activeEntries[idx] = data

      return data
    },

    async createManualEntry({ employeeId, date, clockIn, clockOut, reason }) {
      const data = await $api('/workforce/time-entries', {
        method: 'POST',
        body: { employee_id: employeeId, date, clock_in: clockIn, clock_out: clockOut, reason },
      })

      this._timeEntries.push(data)

      return data
    },

    // ── Company-wide Time Entries ────────────────────────────
    async fetchCompanyEntries({ from, to, employeeId, status, perPage, page } = {}) {
      this._loading = true
      try {
        const params = new URLSearchParams()

        if (from) params.set('from', from)
        if (to) params.set('to', to)
        if (employeeId) params.set('employee_id', employeeId)
        if (status) params.set('status', status)
        if (perPage) params.set('per_page', perPage)
        if (page) params.set('page', page)

        const qs = params.toString()
        const data = await $api(`/workforce/time-entries/company${qs ? `?${qs}` : ''}`)

        this._companyEntries = data.data ?? []
        this._totalCompanyEntries = data.total ?? 0

        return data
      } finally {
        this._loading = false
      }
    },

    async updateTimeEntry(id, { date, clockIn, clockOut }) {
      const body = {}

      if (date) body.date = date
      if (clockIn) body.clock_in = clockIn
      if (clockOut) body.clock_out = clockOut

      const data = await $api(`/workforce/time-entries/${id}`, {
        method: 'PUT',
        body,
      })

      const idx = this._companyEntries.findIndex(e => e.id === id)
      if (idx !== -1) this._companyEntries[idx] = data

      return data
    },

    async deleteTimeEntry(id) {
      await $api(`/workforce/time-entries/${id}`, {
        method: 'DELETE',
      })

      this._companyEntries = this._companyEntries.filter(e => e.id !== id)
      this._totalCompanyEntries--
    },

    async fetchAnomalies({ from, to }) {
      const params = new URLSearchParams()

      if (from) params.set('from', from)
      if (to) params.set('to', to)

      const qs = params.toString()
      const data = await $api(`/workforce/time-entries/anomalies${qs ? `?${qs}` : ''}`)

      this._anomalies = data.data ?? data

      return data
    },

    // ── Reset ────────────────────────────────────────────────
    clearCurrentPeriod() {
      this._currentPeriod = null
    },
  },
})
