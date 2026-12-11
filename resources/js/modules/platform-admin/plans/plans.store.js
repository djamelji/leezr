import { defineStore } from 'pinia'
import { $platformApi } from '@/utils/platformApi'

export const usePlatformPlansStore = defineStore('platformPlans', {
  state: () => ({
    _plans: [],
    _currentPlan: null,
    _planCompanies: [],
    _planCompaniesPagination: { current_page: 1, last_page: 1, total: 0 },
  }),

  getters: {
    plans: state => state._plans,
    currentPlan: state => state._currentPlan,
    planCompanies: state => state._planCompanies,
    planCompaniesPagination: state => state._planCompaniesPagination,
  },

  actions: {
    async fetchPlans() {
      this._plans = await $platformApi('/plans')
    },

    async fetchPlan(key, companiesPage = 1) {
      const data = await $platformApi(`/plans/${key}`, {
        params: { companies_page: companiesPage },
      })

      this._currentPlan = data.plan
      this._planCompanies = data.companies.data
      this._planCompaniesPagination = {
        current_page: data.companies.current_page,
        last_page: data.companies.last_page,
        total: data.companies.total,
      }

      return data
    },

    async createPlan(payload) {
      const data = await $platformApi('/plans', {
        method: 'POST',
        body: payload,
      })

      this._plans.push(data.plan)

      return data
    },

    async updatePlan(id, payload) {
      const data = await $platformApi(`/plans/${id}`, {
        method: 'PUT',
        body: payload,
      })

      const idx = this._plans.findIndex(p => p.id === id)
      if (idx !== -1)
        this._plans[idx] = data.plan

      if (this._currentPlan?.id === id)
        this._currentPlan = data.plan

      return data
    },

    // ADR-588: governance impact of (optionally) changing a plan's public price — read-only.
    async fetchPricingImpact(key, interval = 'monthly', proposedCents = null) {
      const qs = new URLSearchParams({ interval })
      if (proposedCents != null) qs.set('proposed_cents', String(proposedCents))

      return $platformApi(`/plans/${key}/pricing-impact?${qs.toString()}`)
    },

    // ADR-588: tariff migration wizard — read-only list + preview (no effect) + explicit apply.
    async fetchMigrationSubscriptions(key, interval = 'monthly') {
      const data = await $platformApi(`/plans/${key}/migration-subscriptions?interval=${interval}`)

      return data.subscriptions || []
    },

    async previewMigration(subscriptionIds, newPriceCents, timing = 'at_renewal', effectiveAt = null) {
      return $platformApi('/pricing/migration/preview', {
        method: 'POST',
        body: { subscription_ids: subscriptionIds, new_price_cents: newPriceCents, timing, effective_at: effectiveAt },
      })
    },

    // ADR-962.88 — cancel scheduled migrations before they apply (the notified companies are told).
    async cancelMigration(subscriptionIds) {
      return $platformApi('/pricing/migration/cancel', {
        method: 'POST',
        body: { subscription_ids: subscriptionIds },
      })
    },

    async applyMigration(subscriptionIds, newPriceCents, timing, effectiveAt = null, expected = null) {
      return $platformApi('/pricing/migration/apply', {
        method: 'POST',
        body: { subscription_ids: subscriptionIds, new_price_cents: newPriceCents, timing, effective_at: effectiveAt, expected },
      })
    },

    // ADR-594: tariff-review subscriptions + administrative confirmation.
    async fetchReviewSubscriptions() {
      const data = await $platformApi('/pricing/review-subscriptions')

      return data.subscriptions || []
    },

    async confirmContractedPrice(subscriptionId, priceCents, proof, expected = null) {
      return $platformApi('/pricing/confirm-price', {
        method: 'POST',
        body: { subscription_id: subscriptionId, price_cents: priceCents, proof, expected },
      })
    },

    async toggleActive(id) {
      const data = await $platformApi(`/plans/${id}/toggle-active`, {
        method: 'PUT',
      })

      const idx = this._plans.findIndex(p => p.id === id)
      if (idx !== -1)
        this._plans[idx] = data.plan

      if (this._currentPlan?.id === id)
        this._currentPlan = data.plan

      return data
    },
  },
})
