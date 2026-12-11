import { defineStore } from 'pinia'
import { $api } from '@/utils/api'

export const useCompanyBillingStore = defineStore('companyBilling', {
  state: () => ({
    _overview: null,
    _invoices: [],
    _invoicePagination: { current_page: 1, per_page: 15, total: 0, last_page: 1 },
    _invoiceDetail: null,
    _consolidatedPreview: null,
    _subscription: null,
    _savedCards: [],
    _maxPaymentMethods: 4,
    _requiresPaymentMethod: true,
    _setupIntent: null,
    _nextInvoicePreview: null,
    _planChangePreview: null,
    _outstandingInvoices: [],
    _outstandingWallet: { balance: 0, currency: 'EUR' },
    _pendingSubscription: null,
    _preSelectedInvoiceIds: [],
  }),

  getters: {
    overview: state => state._overview,
    nextInvoicePreview: state => state._nextInvoicePreview,
    planChangePreview: state => state._planChangePreview,
    invoices: state => state._invoices,
    invoicePagination: state => state._invoicePagination,
    invoiceDetail: state => state._invoiceDetail,
    consolidatedPreview: state => state._consolidatedPreview,
    subscription: state => state._subscription,
    pendingSubscription: state => state._pendingSubscription,
    savedCards: state => state._savedCards,
    maxPaymentMethods: state => state._maxPaymentMethods,
    requiresPaymentMethod: state => state._requiresPaymentMethod,
    setupIntent: state => state._setupIntent,
    outstandingInvoices: state => state._outstandingInvoices,
    outstandingWallet: state => state._outstandingWallet,
    preSelectedInvoiceIds: state => state._preSelectedInvoiceIds,
  },

  actions: {
    /** ADR-336: Set invoice IDs to pre-select on pay page, then navigate. */
    setPreSelectedInvoices(ids) {
      this._preSelectedInvoiceIds = ids
    },

    /** ADR-336: Consume pre-selected IDs (returns and clears). */
    consumePreSelectedInvoices() {
      const ids = [...this._preSelectedInvoiceIds]

      this._preSelectedInvoiceIds = []

      return ids
    },

    async fetchOverview() {
      const data = await $api('/billing/overview')

      this._overview = data
      if ('pending_subscription' in data)
        this._pendingSubscription = data.pending_subscription
    },

    async fetchInvoices({ page = 1, status, from, to } = {}) {
      const params = new URLSearchParams()

      params.set('page', page)
      if (status) params.set('status', status)
      if (from) params.set('from', from)
      if (to) params.set('to', to)

      const data = await $api(`/billing/invoices?${params}`)

      this._invoices = data.data
      this._invoicePagination = {
        current_page: data.current_page,
        per_page: data.per_page,
        total: data.total,
        last_page: data.last_page,
      }
    },

    async fetchInvoiceDetail(id) {
      const data = await $api(`/billing/invoices/${id}`)

      this._invoiceDetail = data.invoice
    },

    // ADR-632 — aperçu consolidé V2 (read-only, ne modifie aucune facture)
    async fetchConsolidatedPreview() {
      this._consolidatedPreview = await $api('/billing/consolidated-preview')

      return this._consolidatedPreview
    },

    async fetchSubscription() {
      const data = await $api('/billing/subscription')

      this._subscription = data.subscription
      if ('pending_subscription' in data)
        this._pendingSubscription = data.pending_subscription
    },

    async fetchSavedCards() {
      const data = await $api('/billing/saved-cards')

      this._savedCards = data.cards
      if (data.max_payment_methods != null)
        this._maxPaymentMethods = data.max_payment_methods
      if (data.requires_payment_method != null)
        this._requiresPaymentMethod = data.requires_payment_method
    },

    async createSetupIntent(method = 'card') {
      const data = await $api('/billing/setup-intent', { method: 'POST', body: { method } })

      this._setupIntent = data

      return data
    },

    // ADR-962.51 (F2e) — settle : { settle_outstanding, expected_outstanding_cents } only when the customer consented
    async confirmSetupIntent(paymentMethodId, settle = null) {
      const data = await $api('/billing/confirm-setup-intent', {
        method: 'POST',
        body: { payment_method_id: paymentMethodId, ...(settle || {}) },
      })

      // Add card to local list (or update if duplicate)
      if (data.card) {
        if (data.duplicate) {
          // Already exists — don't add
        }
        else if (data.replaced) {
          // same card renewed / unusable one replaced : the saved entry is updated in place
          this._savedCards = this._savedCards.map(c => c.id === data.card.id ? data.card : { ...c, is_default: false })
        }
        else {
          // Unset old defaults locally, then add
          this._savedCards = this._savedCards.map(c => ({ ...c, is_default: false }))
          this._savedCards.push(data.card)
        }
      }

      return data
    },

    async deleteSavedCard(id) {
      const deleted = this._savedCards.find(c => c.id === id)

      await $api(`/billing/saved-cards/${id}`, { method: 'DELETE' })
      this._savedCards = this._savedCards.filter(c => c.id !== id)

      // Backend promotes oldest remaining as default — mirror locally
      if (deleted?.is_default && this._savedCards.length > 0) {
        this._savedCards[0].is_default = true
      }
    },

    async setDefaultCard(id) {
      await $api(`/billing/saved-cards/${id}/default`, { method: 'PUT' })
      this._savedCards = this._savedCards.map(c => ({ ...c, is_default: c.id === id }))
    },

    async settleOutstanding(expectedCents) {
      return await $api('/billing/settle-outstanding', { method: 'POST', body: { expected_outstanding_cents: expectedCents } })
    },

    async fetchOutstanding() {
      return await $api('/billing/outstanding')
    },

    async retryInvoice(id) {
      return await $api(`/billing/invoices/${id}/retry`, { method: 'POST' })
    },

    async setDebitDay(profileId, day) {
      await $api(`/billing/saved-cards/${profileId}/debit-day`, {
        method: 'PUT',
        body: { preferred_debit_day: day },
      })
      this._savedCards = this._savedCards.map(c =>
        c.id === profileId ? { ...c, preferred_debit_day: day } : c,
      )
    },

    async fetchNextInvoicePreview() {
      const data = await $api('/billing/next-invoice-preview')

      this._nextInvoicePreview = data.preview

      return data.preview
    },

    async fetchPlanChangePreview(toPlanKey, toInterval = 'monthly') {
      const params = new URLSearchParams({ to_plan_key: toPlanKey, to_interval: toInterval })
      const data = await $api(`/billing/plan-change-preview?${params}`)

      this._planChangePreview = data.preview

      return data.preview
    },

    clearPlanChangePreview() {
      this._planChangePreview = null
    },

    async cancelScheduledPlanChange() {
      await $api('/billing/plan-change', { method: 'DELETE' })
      await this.fetchSubscription()
    },

    // ── Batch payment (ADR-257) ──
    async fetchOutstandingInvoices() {
      const data = await $api('/billing/invoices/outstanding')

      this._outstandingInvoices = data.invoices
      this._outstandingWallet = { balance: data.wallet_balance, currency: data.currency }

      return data
    },

    async createBatchPayIntent(invoiceIds, useWallet = true) {
      return await $api('/billing/invoices/pay', {
        method: 'POST',
        body: { invoice_ids: invoiceIds, use_wallet: useWallet },
      })
    },

    async confirmBatchPayment(paymentIntentId, saveCard = false) {
      return await $api('/billing/invoices/pay/confirm', {
        method: 'POST',
        body: { payment_intent_id: paymentIntentId, save_card: saveCard },
      })
    },

    async dismissPendingSubscription() {
      await $api('/billing/pending-subscription', { method: 'DELETE' })
      this._pendingSubscription = null
    },

    async cancelSubscription() {
      const idempotencyKey = `cancel-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`

      const data = await $api('/billing/subscription/cancel', {
        method: 'PUT',
        body: { idempotency_key: idempotencyKey },
      })

      // Update local subscription state
      if (data.subscription)
        this._subscription = data.subscription

      return data
    },
  },
})
