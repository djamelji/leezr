<script setup>
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import BillingCancelDialog from './_BillingCancelDialog.vue'
import { useAuthStore } from '@/core/stores/auth'
import { cacheRemove } from '@/core/runtime/cache'

// ADR-845 (Leezr 4.2 M8) — « Data & end of contract » : understand the effects, get a full export of the data,
// check what is still open, cancel or undo a scheduled cancellation. Server : /company/lifecycle, /company/data-exports
// (owner only), existing Billing cancel endpoints. Nothing here deletes data.
const { t, locale } = useI18n()
const store = useCompanyBillingStore()

const life = ref(null)
const loading = ref(true)
const error = ref('')
const passwordOpen = ref(false)
const password = ref('')
const passwordError = ref('')
const requesting = ref(false)
const cancelOpen = ref(false)
const cancelling = ref(false)
const cancelPreview = ref(null)
const undoing = ref(false)
const message = ref(null)

// The outcome of an action taken lower in the page (a refused download) must be seen where it is announced :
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
let poll = null

const date = d => (d ? new Date(d).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '—')
const dateTime = d => (d ? new Date(d).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : '—')
const size = b => (b ? (b > 1048576 ? `${(b / 1048576).toFixed(1)} Mo` : `${Math.max(1, Math.round(b / 1024))} Ko`) : '')
const STATE_COLOR = { active: 'success', trial: 'info', 'pending_payment': 'warning', 'payment_overdue': 'error', 'cancellation_scheduled': 'warning', ended: 'secondary', none: 'secondary' }
const EXPORT_COLOR = { 'pending': 'info', 'running': 'info', 'ready': 'success', 'partial': 'warning', 'failed': 'error', 'expired': 'secondary', 'revoked': 'secondary', 'awaiting_approval': 'info', 'rejected': 'secondary' }
const AVAILABLE = ['ready', 'partial'] // ADR-846 : complete or partial archive, both downloadable
const missingLabel = m => t(`companyClosure.export.missing.${m.part}`) + (m.count ? ` (${m.count})` : '') + ' — ' + t(`companyClosure.export.reasons.${m.reason}`)

const auth = useAuthStore()

const load = async () => {
  try {
    life.value = await $api('/company/lifecycle')
    error.value = ''

    // ADR-847 : the suspension flag of /my-companies is cached — resync it when the server state differs
    if ((life.value.operational.state === 'suspended') !== auth.isCompanySuspended) {
      const reactivated = auth.isCompanySuspended

      cacheRemove('auth:companies')
      await auth.fetchMyCompanies()

      // menu, modules and features were never loaded while suspended : a full boot brings them back
      if (reactivated) window.location.reload()
    }
  }
  catch { error.value = t('companyClosure.loadError') }
  finally { loading.value = false }
  const busy = (life.value?.exports || []).some(e => ['pending', 'running'].includes(e.status))

  clearTimeout(poll)
  if (busy) poll = setTimeout(load, 4000) // the archive is built in the background
}

onMounted(load)
onBeforeUnmount(() => clearTimeout(poll))

const requestExport = async () => {
  requesting.value = true
  passwordError.value = ''
  try {
    await $api('/company/data-exports', { method: 'POST', body: { password: password.value } })
    passwordOpen.value = false
    password.value = ''
    message.value = { type: 'success', text: t('companyClosure.export.requested') }
    await load()
  }
  catch (e) {
    const status = e?.status || e?.response?.status

    passwordError.value = status === 429 ? t('companyClosure.export.tooMany') : (Object.values(e?.data?.errors || {}).flat()[0] || e?.data?.message || t('companyClosure.genericError'))
  }
  finally { requesting.value = false }
}

// ADR-974.4 : a multi-volume export is downloaded volume by volume (a number, or 'index').
// ADR-974.8 (P1c-5.9) : the archive never passes through JavaScript memory. A recent strong authentication (the second
// factor when it is enabled, the password otherwise) lets the page ask for a one-time ticket ; the browser then posts it
// in a native form (never in a URL) and saves the stream itself. The hidden frame only absorbs a late refusal page.
const stepUpOpen = ref(false)
const stepUpFactor = ref('password')
const stepUpSecret = ref('')
const stepUpError = ref('')
const steppingUp = ref(false)
const downloading = ref(null)
let pendingDownload = null

const refusal = (status, reason) => {
  const known = {
    'regeneration_required': 'regenerationRequired',
    'exposure_withdrawn': 'exposureWithdrawn',
    'archive_damaged': 'archiveDamaged',
    'volume_unavailable': 'archiveDamaged',
    'integrity_mismatch': 'archiveDamaged',
    'too_many_downloads': 'tooManyDownloads',
    'ticket_invalid': 'ticketInvalid',
    'storage_unavailable': 'storageUnavailable',
    'volume_missing': 'volumeMissing',
    'volume_unreadable': 'volumeUnreadable',
  }

  message.value = { type: 'error', text: status === 410 || reason === 'expired' ? t('companyClosure.export.expiredLink') : known[reason] ? t(`companyClosure.export.${known[reason]}`) : t('companyClosure.genericError') }
}

const submitTicket = ticket => {
  const frameName = 'leezr-export-download'
  let frame = document.querySelector(`iframe[name="${frameName}"]`)
  if (!frame) {
    frame = document.createElement('iframe')
    frame.name = frameName
    frame.hidden = true
    frame.title = t('companyClosure.export.download')
    document.body.appendChild(frame)
  }

  // a file sent as an attachment never loads a document in the frame : a refusal does (same origin, JSON) — its reason is
  // then stated on the page instead of the « starting » message, never left silent
  frame.onload = () => {
    const doc = frame.contentDocument
    if (!doc || doc.location.href === 'about:blank')
      return
    let body = null
    try { body = JSON.parse(doc.body?.innerText || 'null') }
    catch { body = null }
    refusal(null, body?.reason ?? null)
    load()
  }

  const form = document.createElement('form')

  form.method = 'POST'
  form.action = ticket.action
  form.target = frameName
  form.hidden = true
  for (const [name, value] of [['ticket', ticket.ticket], ['_token', ticket.csrf]]) {
    const input = document.createElement('input')

    input.type = 'hidden'
    input.name = name
    input.value = value
    form.appendChild(input)
  }
  document.body.appendChild(form)
  form.submit()
  form.remove()
}

const openStepUp = async () => {
  const status = await $api('/company/data-exports/step-up').catch(() => null)

  stepUpFactor.value = status?.factor === 'totp' ? 'totp' : 'password'
  stepUpSecret.value = ''
  stepUpError.value = ''
  stepUpOpen.value = true
}

const download = async (exp, volume = null) => {
  downloading.value = `${exp.id}-${volume ?? ''}`
  try {
    const ticket = await $api(`/company/data-exports/${exp.id}/download-ticket`, {
      method: 'POST',
      body: volume === null ? {} : { volume: String(volume) },
      _silent403: true, // the page states the refusal's reason itself
    })

    submitTicket(ticket)
    message.value = { type: 'success', text: t('companyClosure.export.downloadStarted') }
    setTimeout(load, 4000) // the count follows once the server has sent the whole verified file
  }
  catch (e) {
    const status = e?.status ?? e?.response?.status
    const reason = e?.data?.reason

    if (reason === 'step_up_required') {
      pendingDownload = [exp, volume]
      await openStepUp()

      return
    }
    refusal(status, reason)
    await load()
  }
  finally { downloading.value = null }
}

const confirmStepUp = async () => {
  steppingUp.value = true
  stepUpError.value = ''
  try {
    await $api('/company/data-exports/step-up', {
      method: 'POST',
      body: stepUpFactor.value === 'totp' ? { code: stepUpSecret.value } : { password: stepUpSecret.value },
    })
    stepUpOpen.value = false
    stepUpSecret.value = ''
    if (pendingDownload) {
      const [exp, volume] = pendingDownload

      pendingDownload = null
      await download(exp, volume)
    }
  }
  catch (e) {
    const status = e?.status ?? e?.response?.status

    stepUpError.value = status === 429 ? t('companyClosure.export.stepUpLocked') : (Object.values(e?.data?.errors || {}).flat()[0] || e?.data?.message || t('companyClosure.genericError'))
  }
  finally { steppingUp.value = false }
}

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
              <div class="text-subtitle-2 mt-3 mb-1">
                {{ t('companyClosure.effects.title') }}
              </div>
              <ul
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

        <!-- 3 : full data export -->
        <VCol cols="12">
          <VCard data-test="closure-export">
            <VCardItem>
              <VCardTitle>{{ t('companyClosure.export.title') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('companyClosure.export.hint') }}
              </VCardSubtitle>
              <!-- ADR-982 (P2) : every extraction, its detail and its download live in Settings › Company data -->
              <RouterLink
                :to="{ name: 'company-data' }"
                class="text-body-2"
                data-test="closure-export-data-link"
              >
                {{ t('companyClosure.export.allExtractions') }}
              </RouterLink>
              <template
                v-if="life.can_export"
                #append
              >
                <VBtn
                  color="primary"
                  prepend-icon="tabler-file-zip"
                  data-test="closure-export-request"
                  @click="passwordOpen = true"
                >
                  {{ t('companyClosure.export.request') }}
                </VBtn>
              </template>
            </VCardItem>
            <VCardText>
              <VAlert
                v-if="!life.can_export"
                type="info"
                variant="tonal"
                data-test="closure-export-owner-only"
              >
                {{ t('companyClosure.export.ownerOnly') }}
              </VAlert>
              <VTable
                v-if="life.exports.length"
                density="comfortable"
                :class="{ 'mt-4': !life.can_export }"
              >
                <thead>
                  <tr>
                    <th>{{ t('companyClosure.export.requestedAt') }}</th>
                    <th>{{ t('companyClosure.export.status') }}</th>
                    <th>{{ t('companyClosure.export.content') }}</th>
                    <th>{{ t('companyClosure.export.expiresAt') }}</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  <template
                    v-for="e in life.exports"
                    :key="e.id"
                  >
                    <tr :data-test="`closure-export-${e.id}`">
                      <td>
                        {{ dateTime(e.requested_at) }}<div class="text-caption text-medium-emphasis">
                          {{ e.requested_by }}
                        </div>
                      </td>
                      <td>
                        <VChip
                          size="small"
                          :color="EXPORT_COLOR[e.status]"
                          :data-test="`closure-export-status-${e.id}`"
                        >
                          {{ t(`companyClosure.export.statuses.${e.status}`) }}
                        </VChip>
                        <div
                          v-if="e.retry"
                          class="text-caption text-medium-emphasis"
                          :data-test="`closure-export-retry-${e.id}`"
                        >
                          {{ t(e.retry.state === 'running' ? 'companyClosure.export.retryRunning' : 'companyClosure.export.retryScheduled', { n: e.retry.attempt, of: e.retry.of }) }}
                        </div>
                        <div
                          v-if="e.recipient"
                          class="text-caption text-medium-emphasis"
                        >
                          {{ t('companyClosure.export.deliveredTo', { name: e.recipient }) }}
                        </div>
                      </td>
                      <td class="text-body-2">
                        {{ (e.files_total ?? e.files.length) ? t('companyClosure.export.files', { n: e.files_total ?? e.files.length }) : '—' }} <span class="text-medium-emphasis">{{ size(e.size_bytes) }}</span>
                      </td>
                      <td>{{ AVAILABLE.includes(e.status) ? dateTime(e.expires_at) : '—' }}</td>
                      <td class="text-end">
                        <!-- ADR-974.8 : an archive already known as altered is never offered again (no SHA computed to show it) -->
                        <div
                          v-if="AVAILABLE.includes(e.status) && e.integrity === 'damaged'"
                          class="text-body-2 text-error text-wrap"
                          role="status"
                          :data-test="`closure-export-damaged-${e.id}`"
                        >
                          {{ t('companyClosure.export.damagedListed') }}<template v-if="life.can_export">
                            {{ t('companyClosure.export.damagedPrepareNew') }}
                          </template>
                        </div>
                        <VMenu
                          v-else-if="AVAILABLE.includes(e.status) && e.volumes?.length"
                          location="bottom end"
                        >
                          <template #activator="{ props: menu }">
                            <VBtn
                              v-bind="menu"
                              size="small"
                              :color="e.status === 'partial' ? 'warning' : 'primary'"
                              prepend-icon="tabler-download"
                              append-icon="tabler-chevron-down"
                              :data-test="`closure-export-volumes-${e.id}`"
                            >
                              {{ t('companyClosure.export.volumes', { n: e.volumes.filter(v => v.role === 'data').length }) }}
                            </VBtn>
                          </template>
                          <VList density="compact">
                            <VListItem
                              v-for="v in e.volumes"
                              :key="v.volume"
                              :prepend-icon="v.role === 'index' ? 'tabler-list-check' : 'tabler-file-zip'"
                              :data-test="`closure-export-volume-${e.id}-${v.volume}`"
                              @click="download(e, v.volume)"
                            >
                              <VListItemTitle>{{ v.role === 'index' ? t('companyClosure.export.volumeIndex') : t('companyClosure.export.volumeN', { n: v.volume }) }}</VListItemTitle>
                              <VListItemSubtitle>{{ size(v.size_bytes) }}</VListItemSubtitle>
                            </VListItem>
                          </VList>
                        </VMenu>
                        <VBtn
                          v-else-if="AVAILABLE.includes(e.status)"
                          size="small"
                          :color="e.status === 'partial' ? 'warning' : 'primary'"
                          prepend-icon="tabler-download"
                          :loading="downloading === `${e.id}-`"
                          :data-test="`closure-export-download-${e.id}`"
                          @click="download(e)"
                        >
                          {{ e.status === 'partial' ? t('companyClosure.export.downloadPartial') : t('companyClosure.export.download') }}
                        </VBtn>
                      </td>
                    </tr>
                    <!-- ADR-974.4 : how to use a multi-volume export -->
                    <tr v-if="AVAILABLE.includes(e.status) && e.volumes?.length && e.integrity !== 'damaged'">
                      <td colspan="5">
                        <VAlert
                          type="info"
                          variant="tonal"
                          density="compact"
                          :data-test="`closure-export-volumes-hint-${e.id}`"
                        >
                          {{ t('companyClosure.export.volumesHint', { n: e.volumes.filter(v => v.role === 'data').length }) }}
                        </VAlert>
                      </td>
                    </tr>
                    <!-- ADR-846 : what is missing and why, BEFORE any download -->
                    <tr v-if="e.missing?.length && e.status !== 'expired'">
                      <td colspan="5">
                        <VAlert
                          type="warning"
                          variant="tonal"
                          density="compact"
                          :data-test="`closure-export-missing-${e.id}`"
                        >
                          <div class="font-weight-medium">
                            {{ t('companyClosure.export.partialTitle') }}
                          </div>
                          <ul class="ps-5">
                            <li
                              v-for="(m, i) in e.missing"
                              :key="i"
                            >
                              {{ missingLabel(m) }}
                            </li>
                          </ul>
                          <div class="text-caption mt-1">
                            {{ t('companyClosure.export.partialHint') }}
                          </div>
                        </VAlert>
                      </td>
                    </tr>
                  </template>
                </tbody>
              </VTable>
              <div
                v-else-if="life.can_export"
                class="text-body-2 text-medium-emphasis"
              >
                {{ t('companyClosure.export.none') }}
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <!-- password re-confirmation before a full export -->
    <VDialog
      v-model="passwordOpen"
      max-width="480"
    >
      <VCard :title="t('companyClosure.export.confirmTitle')">
        <VCardText>
          <p class="text-body-2 mb-4">
            {{ t('companyClosure.export.confirmText') }}
          </p>
          <AppTextField
            v-model="password"
            type="password"
            autocomplete="current-password"
            :label="t('companyClosure.export.password')"
            :error-messages="passwordError"
            data-test="closure-export-password"
            @keyup.enter="requestExport"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="tonal"
            color="secondary"
            @click="passwordOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="requesting"
            :disabled="!password"
            data-test="closure-export-confirm"
            @click="requestExport"
          >
            {{ t('companyClosure.export.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ADR-974.8 : recent strong authentication before downloading an archive -->
    <VDialog
      v-model="stepUpOpen"
      max-width="480"
    >
      <VCard :title="t('companyClosure.export.stepUpTitle')">
        <VCardText>
          <p class="text-body-2 mb-4">
            {{ t(stepUpFactor === 'totp' ? 'companyClosure.export.stepUpTextTotp' : 'companyClosure.export.stepUpTextPassword') }}
          </p>
          <AppTextField
            v-model="stepUpSecret"
            :type="stepUpFactor === 'totp' ? 'text' : 'password'"
            :inputmode="stepUpFactor === 'totp' ? 'numeric' : undefined"
            :autocomplete="stepUpFactor === 'totp' ? 'one-time-code' : 'current-password'"
            :label="t(stepUpFactor === 'totp' ? 'companyClosure.export.stepUpCode' : 'companyClosure.export.password')"
            :error-messages="stepUpError"
            data-test="closure-step-up-secret"
            @keyup.enter="confirmStepUp"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="tonal"
            color="secondary"
            @click="stepUpOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="steppingUp"
            :disabled="!stepUpSecret"
            data-test="closure-step-up-confirm"
            @click="confirmStepUp"
          >
            {{ t('companyClosure.export.stepUpConfirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <BillingCancelDialog
      v-model:is-visible="cancelOpen"
      :is-cancelling="cancelling"
      :cancel-preview="cancelPreview"
      @confirm="confirmCancel"
    />
  </div>
</template>
