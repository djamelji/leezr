<script setup>
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import BillingCancelDialog from './_BillingCancelDialog.vue'
import { useAuthStore } from '@/core/stores/auth'
import { cacheRemove } from '@/core/runtime/cache'

// ADR-845 (Leezr 4.2 M8) — « Data & end of contract » : understand the effects, check what is still open, cancel or undo
// a scheduled cancellation. Server : /company/lifecycle, existing Billing cancel endpoints. Nothing here deletes data.
// ADR-982 (P2) : the data archive is requested, followed and downloaded from Settings › Company data (linked below).
const { t, locale } = useI18n()
const store = useCompanyBillingStore()

const life = ref(null)
const loading = ref(true)
const error = ref('')
const cancelOpen = ref(false)
const cancelling = ref(false)
const cancelPreview = ref(null)
const undoing = ref(false)
const message = ref(null)

// The outcome of an action taken lower in the page (a cancellation, its undo) must be seen where it is announced :
// bring the message into view, without animation when the person asked for reduced motion.
watch(message, async value => {
  if (!value)
    return
  await nextTick()
  document.querySelector('[data-test="closure-message"]')?.scrollIntoView({
    block: 'center',
    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
  })
})

const date = d => (d ? new Date(d).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '—')
const STATE_COLOR = { active: 'success', trial: 'info', 'pending_payment': 'warning', 'payment_overdue': 'error', 'cancellation_scheduled': 'warning', ended: 'secondary', none: 'secondary' }

const auth = useAuthStore()

const load = async () => {
  try {
    life.value = await $api('/company/lifecycle')
    error.value = ''

    // ADR-847 : the suspension flag of /my-companies is cached — resync it when the server state differs
    // (P4-a : a recovery window that is over is the same restricted shell — never mistaken for a reactivation)
    const restricted = life.value.operational.state === 'suspended' || life.value.closure?.phase === 'closed'
    if (restricted !== auth.isCompanySuspended) {
      const reactivated = auth.isCompanySuspended

      cacheRemove('auth:companies')
      await auth.fetchMyCompanies()

      // menu, modules and features were never loaded while suspended : a full boot brings them back
      if (reactivated) window.location.reload()
    }
  }
  catch { error.value = t('companyClosure.loadError') }
  finally { loading.value = false }
}

onMounted(load)

const openCancel = async () => {
  cancelPreview.value = await $api('/billing/subscription/cancel-preview').catch(() => null)
  cancelOpen.value = true
}

const confirmCancel = async () => {
  cancelling.value = true
  try {
    await store.cancelSubscription()
    cancelOpen.value = false
    message.value = { type: 'success', text: t('companyClosure.cancel.done') }
    await load()
  }
  catch (e) { message.value = { type: 'error', text: e?.data?.message || t('companyClosure.genericError') } }
  finally { cancelling.value = false }
}

const undoCancel = async () => {
  undoing.value = true
  try {
    life.value = { ...life.value, ...(await $api('/billing/subscription/undo-cancel', { method: 'POST' })) }
    message.value = { type: 'success', text: t('companyClosure.cancel.undone') }
    await load()
  }
  catch (e) { message.value = { type: 'error', text: e?.data?.message || t('companyClosure.genericError') } }
  finally { undoing.value = false }
}
</script>

<template>
  <div data-test="company-closure">
    <VSkeletonLoader
      v-if="loading"
      type="card"
    />
    <VAlert
      v-else-if="error"
      type="error"
      variant="tonal"
    >
      {{ error }}
    </VAlert>
    <template v-else-if="life">
      <VAlert
        v-if="message"
        :type="message.type"
        variant="tonal"
        closable
        class="mb-4"
        data-test="closure-message"
        @click:close="message = null"
      >
        {{ message.text }}
      </VAlert>

      <!-- P4 (D-P4-1, D-P4-4) : the contract has ended — the recovery deadline, the days left, the final extraction -->
      <VAlert
        v-if="life.closure?.phase === 'recovery'"
        type="warning"
        variant="tonal"
        class="mb-4"
        :title="t('companyClosure.window.recoveryTitle', { date: date(life.closure.recovery_until) })"
        data-test="closure-window-recovery"
      >
        <p class="mb-3">
          {{ t('companyClosure.window.recoveryText', { ended: date(life.closure.ended_at), date: date(life.closure.recovery_until), days: life.closure.days_left }) }}
        </p>
        <VBtn
          v-if="life.can_export"
          color="warning"
          prepend-icon="tabler-database-export"
          :to="{ name: 'company-data' }"
          data-test="closure-final-extract"
        >
          {{ t('companyClosure.window.finalExtract') }}
        </VBtn>
      </VAlert>
      <VAlert
        v-else-if="life.closure?.phase === 'closed'"
        type="info"
        variant="tonal"
        class="mb-4"
        :title="t('companyClosure.window.closedTitle')"
        data-test="closure-window-closed"
      >
        <p class="mb-3">
          {{ t('companyClosure.window.closedText', { date: date(life.closure.recovery_until) }) }}
        </p>
        <VBtn
          color="primary"
          prepend-icon="tabler-refresh"
          :to="{ name: 'company-billing-tab', params: { tab: 'plan' } }"
          data-test="closure-subscribe-again"
        >
          {{ t('companyClosure.window.subscribeAgain') }}
        </VBtn>
      </VAlert>

      <VAlert
        v-if="life.operational.state === 'suspended'"
        type="warning"
        variant="tonal"
        class="mb-4"
        data-test="closure-suspended"
      >
        {{ t('companyClosure.suspended') }}
      </VAlert>

      <VRow>
        <!-- 1–2 : subscription, effects and dates -->
        <VCol
          cols="12"
          md="6"
        >
          <VCard class="h-100">
            <VCardItem>
              <VCardTitle>{{ t('companyClosure.subscription.title') }}</VCardTitle>
            </VCardItem>
            <VCardText>
              <VChip
                :color="STATE_COLOR[life.commercial.state]"
                label
                class="mb-3"
                data-test="closure-state"
              >
                {{ t(`companyClosure.states.${life.commercial.state}`) }}
              </VChip>
              <VList density="compact">
                <VListItem
                  :title="t('companyClosure.subscription.plan')"
                  :subtitle="life.commercial.plan ? `${life.commercial.plan_name ?? life.commercial.plan} · ${t(`companyClosure.interval.${life.commercial.interval}`)}` : '—'"
                />
                <VListItem
                  :title="life.commercial.state === 'cancellation_scheduled' ? t('companyClosure.subscription.endsOn') : t('companyClosure.subscription.periodEnd')"
                  :subtitle="date(life.commercial.period_end)"
                />
                <VListItem
                  v-if="life.commercial.trial_ends_at"
                  :title="t('companyClosure.subscription.trialEnds')"
                  :subtitle="date(life.commercial.trial_ends_at)"
                />
              </VList>
              <!-- « if you cancel » : only while the contract still runs (P4 : once ended, the window card above says what applies) -->
              <div
                v-if="!life.closure"
                class="text-subtitle-2 mt-3 mb-1"
              >
                {{ t('companyClosure.effects.title') }}
              </div>
              <ul
                v-if="!life.closure"
                class="text-body-2 ps-5"
                data-test="closure-effects"
              >
                <li>{{ t('companyClosure.effects.date', { date: date(life.commercial.period_end) }) }}</li>
                <li>{{ t('companyClosure.effects.access') }}</li>
                <li>{{ t('companyClosure.effects.data') }}</li>
                <li>{{ life.data.retention_policy ? t('companyClosure.effects.retentionDefined') : t('companyClosure.effects.retentionUndefined') }}</li>
              </ul>
            </VCardText>
            <VCardActions class="flex-wrap gap-2 px-6 pb-5">
              <VBtn
                v-if="life.commercial.can_cancel"
                color="error"
                variant="tonal"
                prepend-icon="tabler-calendar-x"
                data-test="closure-cancel"
                @click="openCancel"
              >
                {{ t('companyClosure.cancel.button') }}
              </VBtn>
              <VBtn
                v-if="life.commercial.can_undo_cancel"
                color="primary"
                prepend-icon="tabler-arrow-back-up"
                :loading="undoing"
                data-test="closure-undo-cancel"
                @click="undoCancel"
              >
                {{ t('companyClosure.cancel.undo') }}
              </VBtn>
            </VCardActions>
          </VCard>
        </VCol>

        <!-- 4 : what is still open -->
        <VCol
          cols="12"
          md="6"
        >
          <VCard class="h-100">
            <VCardItem>
              <VCardTitle>{{ t('companyClosure.obligations.title') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('companyClosure.obligations.hint') }}
              </VCardSubtitle>
            </VCardItem>
            <VCardText data-test="closure-obligations">
              <VList density="compact">
                <VListItem
                  :prepend-icon="life.obligations.unpaid_invoices ? 'tabler-alert-triangle' : 'tabler-circle-check'"
                  :base-color="life.obligations.unpaid_invoices ? 'warning' : 'success'"
                  :title="life.obligations.unpaid_invoices ? t('companyClosure.obligations.unpaid', { n: life.obligations.unpaid_invoices, amount: formatMoney(life.obligations.unpaid_amount_cents) }) : t('companyClosure.obligations.noUnpaid')"
                  :to="life.obligations.unpaid_invoices ? { name: 'company-billing-tab', params: { tab: 'invoices' } } : undefined"
                />
                <VListItem
                  :prepend-icon="life.obligations.payroll_runs_open ? 'tabler-alert-triangle' : 'tabler-circle-check'"
                  :base-color="life.obligations.payroll_runs_open ? 'warning' : 'success'"
                  :title="life.obligations.payroll_runs_open ? t('companyClosure.obligations.payroll', { n: life.obligations.payroll_runs_open }) : t('companyClosure.obligations.noPayroll')"
                />
                <VListItem
                  prepend-icon="tabler-file-zip"
                  :base-color="life.data.latest_export?.status === 'ready' ? 'success' : 'warning'"
                >
                  <!-- a full sentence : wrapped, never cut -->
                  <VListItemTitle class="text-wrap">
                    {{ life.data.latest_export?.status === 'ready' ? t('companyClosure.obligations.exportReady') : life.data.latest_export?.status === 'partial' ? t('companyClosure.obligations.exportPartial') : t('companyClosure.obligations.exportAdvised') }}
                  </VListItemTitle>
                </VListItem>
              </VList>
            </VCardText>
          </VCard>
        </VCol>

        <!-- 3 : the data — ADR-982 (P2) : requesting, following and downloading an archive live in Settings › Company data -->
        <VCol cols="12">
          <VCard data-test="closure-export">
            <VCardItem>
              <VCardTitle>{{ t('companyClosure.export.title') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('companyClosure.export.hint') }}
              </VCardSubtitle>
              <template #append>
                <VBtn
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-database-export"
                  :to="{ name: 'company-data' }"
                  data-test="closure-export-data-link"
                >
                  {{ t('companyClosure.export.allExtractions') }}
                </VBtn>
              </template>
            </VCardItem>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <BillingCancelDialog
      v-model:is-visible="cancelOpen"
      :is-cancelling="cancelling"
      :cancel-preview="cancelPreview"
      @confirm="confirmCancel"
    />
  </div>
</template>
