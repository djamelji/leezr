import { defineStore } from 'pinia'
import { $api } from '@/utils/api'

export const useEmployeesStore = defineStore('workforceEmployees', {
  state: () => ({
    _employees: [],
    _totalEmployees: 0,
    _currentEmployee: null,
    _contracts: [],
    _conventions: [],
    _departments: [],
    _jobRoles: [],
    _summary: null,
    _loading: false,
  }),

  getters: {
    employees: state => state._employees,
    totalEmployees: state => state._totalEmployees,
    currentEmployee: state => state._currentEmployee,
    contracts: state => state._contracts,
    conventions: state => state._conventions,
    departments: state => state._departments,
    jobRoles: state => state._jobRoles,
    summary: state => state._summary,
    loading: state => state._loading,

    currentContract: state => {
      if (!state._currentEmployee) return null

      return state._currentEmployee.contracts?.find(c => c.is_current) ?? null
    },

    hasActiveContract: state => {
      if (!state._currentEmployee) return false
      const current = state._currentEmployee.contracts?.find(c => c.is_current)

      return current?.status === 'active'
    },
  },

  actions: {
    // ── Employees CRUD ─────────────────────────────────────
    // W-G2 : filtres avancés serveur (department_id/job_role_id/manager_id/contract_type).
    async fetchEmployees({ search, status, perPage, page, sortBy, sortDir, departmentId, jobRoleId, managerId, contractType } = {}) {
      this._loading = true
      try {
        const params = this._employeeQuery({ search, status, departmentId, jobRoleId, managerId, contractType })

        if (perPage) params.set('per_page', perPage)
        if (page) params.set('page', page)
        if (sortBy) params.set('sort_by', sortBy)
        if (sortDir) params.set('sort_dir', sortDir)

        const qs = params.toString()
        const data = await $api(`/workforce/employees${qs ? `?${qs}` : ''}`)

        this._employees = data.data ?? []
        this._totalEmployees = data.total ?? 0

        return data
      } finally {
        this._loading = false
      }
    },

    // Construit les query params de filtre (partagés liste/export).
    _employeeQuery({ search, status, departmentId, jobRoleId, managerId, contractType } = {}) {
      const params = new URLSearchParams()
      if (search) params.set('search', search)
      if (status) params.set('status', status)
      if (departmentId) params.set('department_id', departmentId)
      if (jobRoleId) params.set('job_role_id', jobRoleId)
      if (managerId) params.set('manager_id', managerId)
      if (contractType) params.set('contract_type', contractType)

      return params
    },

    // ── W-G2 : export CSV (respecte les filtres actifs + scope + permissions) ──
    async exportEmployees(filters = {}) {
      const qs = this._employeeQuery(filters).toString()

      return await $api(`/workforce/employees/export${qs ? `?${qs}` : ''}`, { responseType: 'blob' })
    },

    async downloadImportTemplate() {
      return await $api('/workforce/employees/import/template', { responseType: 'blob' })
    },

    // ── W-G2 : import guidé (dry-run puis application) ──
    async importPreview({ content, mapping }) {
      return await $api('/workforce/employees/import/preview', { method: 'POST', body: { content, mapping } })
    },

    async importApply({ content, mapping }) {
      return await $api('/workforce/employees/import', { method: 'POST', body: { content, mapping } })
    },

    // ── W-G2 : actions groupées (dry-run puis application) ──
    async bulkPreview({ action, employeeIds, targetId }) {
      return await $api('/workforce/employees/bulk/preview', { method: 'POST', body: { action, employee_ids: employeeIds, target_id: targetId } })
    },

    async bulkApply({ action, employeeIds, targetId }) {
      return await $api('/workforce/employees/bulk', { method: 'POST', body: { action, employee_ids: employeeIds, target_id: targetId } })
    },

    async fetchEmployee(id) {
      this._loading = true
      try {
        const data = await $api(`/workforce/employees/${id}`)

        this._currentEmployee = data

        return data
      } finally {
        this._loading = false
      }
    },

    async createEmployee(payload) {
      const data = await $api('/workforce/employees', {
        method: 'POST',
        body: payload,
      })

      this._employees.push(data)
      this._totalEmployees++

      return data
    },

    async updateEmployee(id, payload) {
      const data = await $api(`/workforce/employees/${id}`, {
        method: 'PUT',
        body: payload,
      })

      const idx = this._employees.findIndex(e => e.id === id)
      if (idx !== -1) this._employees[idx] = data
      if (this._currentEmployee?.id === id) this._currentEmployee = data

      return data
    },

    async terminateEmployee(id, { reason, termination_date, end_kind, notified_at, notice_decision }) {
      const data = await $api(`/workforce/employees/${id}/terminate`, {
        method: 'POST',
        body: { reason, termination_date, end_kind, notified_at, notice_decision }, // ADR-928
      })

      const idx = this._employees.findIndex(e => e.id === id)
      if (idx !== -1) this._employees[idx] = data
      if (this._currentEmployee?.id === id) this._currentEmployee = data

      return data
    },

    // ── Summary ────────────────────────────────────────────
    async fetchSummary() {
      const data = await $api('/workforce/employees/summary')

      this._summary = data

      return data
    },

    // ── Contracts ──────────────────────────────────────────
    async fetchContracts(employeeId) {
      const data = await $api(`/workforce/employees/${employeeId}/contracts`)

      this._contracts = data

      return data
    },

    async createContract(employeeId, payload) {
      const data = await $api(`/workforce/employees/${employeeId}/contracts`, {
        method: 'POST',
        body: payload,
      })

      this._contracts.unshift(data)
      // Refresh employee to update currentContract
      await this.fetchEmployee(employeeId)

      return data
    },

    async activateContract(employeeId, contractId) {
      const data = await $api(`/workforce/employees/${employeeId}/contracts/${contractId}/activate`, {
        method: 'POST',
      })

      const idx = this._contracts.findIndex(c => c.id === contractId)
      if (idx !== -1) this._contracts[idx] = data

      return data
    },

    // ── Conventions collectives ────────────────────────────
    async fetchConventions() {
      if (this._conventions.length > 0) return this._conventions

      const data = await $api('/workforce/conventions')

      this._conventions = data

      return data
    },

    // ── Departments ────────────────────────────────────────
    async fetchDepartments() {
      const data = await $api('/workforce/departments')

      this._departments = data

      return data
    },

    async createDepartment(payload) {
      const data = await $api('/workforce/departments', {
        method: 'POST',
        body: payload,
      })

      this._departments.push(data)

      return data
    },

    async updateDepartment(id, payload) {
      const data = await $api(`/workforce/departments/${id}`, {
        method: 'PUT',
        body: payload,
      })

      const idx = this._departments.findIndex(d => d.id === id)
      if (idx !== -1) this._departments[idx] = data

      return data
    },

    async deleteDepartment(id) {
      await $api(`/workforce/departments/${id}`, { method: 'DELETE' })
      this._departments = this._departments.filter(d => d.id !== id)
    },

    // ── Job Roles ────────────────────────────────────────
    async fetchJobRoles() {
      const raw = await $api('/workforce/job-roles')

      // ADR-817 : sans droit rémunération, le masquage serveur ajoute `compensation_hidden` à la liste
      // (sérialisée en objet) — on ne garde que les postes.
      const data = Array.isArray(raw) ? raw : Object.values(raw || {}).filter(r => r && typeof r === 'object' && r.id)

      this._jobRoles = data

      return data
    },

    async createJobRole(payload) {
      const data = await $api('/workforce/job-roles', {
        method: 'POST',
        body: payload,
      })

      this._jobRoles.push(data)

      return data
    },

    async updateJobRole(id, payload) {
      const data = await $api(`/workforce/job-roles/${id}`, {
        method: 'PUT',
        body: payload,
      })

      const idx = this._jobRoles.findIndex(r => r.id === id)
      if (idx !== -1) this._jobRoles[idx] = data

      return data
    },

    async deleteJobRole(id) {
      await $api(`/workforce/job-roles/${id}`, { method: 'DELETE' })
      this._jobRoles = this._jobRoles.filter(r => r.id !== id)
    },

    // ── W-HR-UX-3 : accès à l'espace collaborateur depuis la fiche ──
    async fetchEmployeeAccess(id) {
      return await $api(`/workforce/employees/${id}/access`)
    },
    async grantEmployeeAccess(id, payload) {
      return await $api(`/workforce/employees/${id}/access`, { method: 'POST', body: payload })
    },
    async resendEmployeeAccess(id) {
      return await $api(`/workforce/employees/${id}/access/resend`, { method: 'POST' })
    },
    // SECURITY-1 — access lifecycle.
    async suspendEmployeeAccess(id, reason) {
      return await $api(`/workforce/employees/${id}/access/suspend`, { method: 'POST', body: { reason } })
    },
    async restoreEmployeeAccess(id) {
      return await $api(`/workforce/employees/${id}/access/restore`, { method: 'POST' })
    },
    async revokeEmployeeAccess(id, reason) {
      return await $api(`/workforce/employees/${id}/access/revoke`, { method: 'POST', body: { reason } })
    },

    // ── Reset ──────────────────────────────────────────────
    clearCurrentEmployee() {
      this._currentEmployee = null
      this._contracts = []
    },
  },
})
