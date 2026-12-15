<script setup>
import { billingLabel } from '@/utils/billingLabels'
import EmptyState from '@/core/components/EmptyState.vue'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { formatDate } from '@/utils/datetime'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const emit = defineEmits(['switchTab'])

const { t, te } = useI18n()
const bl = (kind, value) => billingLabel(t, te, kind, value) // ADR-962.47
const { toast } = useAppToast()
const store = usePlatformPaymentsStore()

const isLoading = ref(true)
const lastRefreshed = ref(null)
const actionLoading = ref({})

const loadData = async () => {
  isLoading.value = true
  try {
    await store.fetchRecoveryStatus()
    lastRefreshed.value = new Date()
  }
  finally {
    isLoading.value = false
  }
}

const canManage = computed(() => usePlatformAuthStore().hasPermission('manage_billing'))

onMounted(async () => {
  await loadData()

  // ADR-962.44 — the dead-letter list is read with manage_billing only (server) : never a 403 on opening
  if (recovery.value?.dead_letters > 0 && canManage.value)
    await store.fetchDeadLetters()
})

const recovery = computed(() => store.recoveryStatus)

const statusIcon = status => {
  return status === 'ok' ? 'tabler-circle-check' : 'tabler-alert-triangle'
}

// ── Recovery actions ──

const handleRecoverCheckouts = async () => {
  actionLoading.value = { ...actionLoading.value, checkouts: true }
  try {
    const res = await store.recoverCheckouts()

    const s = res.stats

    toast(t('platformBilling.recovery.toastCheckouts', {
      activated: s.activated,
      expired: s.expired,
      failed: s.failed,
    }), s.failed > 0 ? 'warning' : 'success')
    await loadData()
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    actionLoading.value = { ...actionLoading.value, checkouts: false }
  }
}

const handleRecoverWebhooks = async () => {
  actionLoading.value = { ...actionLoading.value, webhooks: true }
  try {
    const res = await store.recoverWebhooks()

    const s = res.stats

    toast(t('platformBilling.recovery.toastWebhooks', {
      recovered: s.recovered,
      expired: s.expired,
      failed: s.failed,
    }), s.failed > 0 ? 'warning' : 'success')
    await loadData()
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    actionLoading.value = { ...actionLoading.value, webhooks: false }
  }
}

// ── Dead letter replay ──

const isReplayAllDialogOpen = ref(false)

// M-F work-queue template — one surface listing each kind of incident : what it is, how many, the action that treats it
const incidents = computed(() => {
  const r = recovery.value || {}

  return [
    { key: 'dead_letters', icon: 'tabler-mail-off', tone: 'error', count: r.dead_letters || 0, title: t('platformBilling.recovery.deadLetters'), desc: t('platformBilling.recovery.deadLettersDesc'), action: t('platformBilling.recovery.replayAll'), loading: actionLoading.value.replayAll, run: () => { isReplayAllDialogOpen.value = true } },
    { key: 'stuck_checkouts', icon: 'tabler-shopping-cart-off', tone: 'warning', count: r.stuck_checkouts || 0, title: t('platformBilling.recovery.stuckCheckouts'), desc: t('platformBilling.recovery.stuckCheckoutsDesc'), action: t('platformBilling.recovery.recoverCheckouts'), loading: actionLoading.value.checkouts, run: handleRecoverCheckouts },
    { key: 'overdue_confirmations', icon: 'tabler-clock-off', tone: 'warning', count: r.overdue_confirmations || 0, title: t('platformBilling.recovery.overdueConfirmations'), desc: t('platformBilling.recovery.overdueConfirmationsDesc'), action: t('platformBilling.recovery.recoverWebhooks'), loading: actionLoading.value.webhooks, run: handleRecoverWebhooks },
    { key: 'stuck_processing', icon: 'tabler-hourglass', tone: 'warning', count: r.stuck_processing_payments || 0, title: t('platformBilling.recovery.stuckProcessingDetail', { count: r.stuck_processing_payments || 0 }), testid: 'recovery-stuck-processing' },
    { key: 'overpayments', icon: 'tabler-coin', tone: 'warning', count: r.overpayments_to_review || 0, title: t('platformBilling.recovery.overpaymentDetail', { count: r.overpayments_to_review || 0 }), testid: 'recovery-overpayments' },
  ]
})
const replayItemLoading = ref({})

const handleReplayAll = async () => {
  isReplayAllDialogOpen.value = false
  actionLoading.value = { ...actionLoading.value, replayAll: true }
  try {
    const res = await store.replayAllDeadLetters()

    const s = res.stats

    toast(t('platformBilling.recovery.toastReplayAll', {
      replayed: s.replayed,
      failed: s.failed,
    }), s.failed > 0 ? 'warning' : 'success')
    await loadData()
    await store.fetchDeadLetters()
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    actionLoading.value = { ...actionLoading.value, replayAll: false }
  }
}

// ADR-631g: inspect a dead-letter (full error + webhook payload) BEFORE replaying — diagnose
// the incident from the UI, no SQL on billing_webhook_dead_letters required.
const detailDialog = ref(false)
const detailItem = ref(null)

const openDeadLetterDetail = dl => {
  detailItem.value = dl
  detailDialog.value = true
}

const prettyPayload = computed(() => {
  const p = detailItem.value?.payload
  if (p == null) return '—'
  try { return JSON.stringify(p, null, 2) }
  catch { return String(p) }
})

const handleReplayOne = async dl => {
  replayItemLoading.value = { ...replayItemLoading.value, [dl.id]: true }
  try {
    const res = await store.replayDeadLetter(dl.id)

    toast(res.message, res.dead_letter?.status === 'replayed' ? 'success' : 'warning')
    await store.fetchDeadLetters(store.deadLettersPagination.current_page)
    await store.fetchRecoveryStatus()
    lastRefreshed.value = new Date()
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    delete replayItemLoading.value[dl.id]
  }
}

const deadLetterHeaders = computed(() => [
  { title: t('platformBilling.recovery.dlEventType'), key: 'event_type' },
  { title: t('platformBilling.recovery.dlError'), key: 'error_message', sortable: false },
  { title: t('platformBilling.recovery.dlFailedAt'), key: 'failed_at' },
  { title: t('platformBilling.recovery.dlAttempts'), key: 'replay_attempts', align: 'center', width: '100px' },
  { title: t('platformBilling.actions'), key: 'actions', sortable: false, align: 'center', width: '100px' },
])
</script>

<template>
  <div>

    <div class="d-flex align-center justify-end gap-2 mb-4">
      <span
        v-if="lastRefreshed"
        class="text-body-2 text-disabled"
      >
        {{ t('platformBilling.recovery.lastCheckedAt', { time: lastRefreshed.toLocaleTimeString() }) }}
      </span>
      <VBtn
        variant="tonal"
        prepend-icon="tabler-refresh"
        :loading="isLoading"
        @click="loadData"
      >
        {{ t('common.refresh') }}
      </VBtn>
    </div>

    <VSkeletonLoader
      v-if="isLoading"
      type="card, card"
    />

    <template v-else-if="recovery">
      <!-- M-F work queue : every kind of incident on one surface, the action beside it -->
      <VCard data-testid="recovery-queue">
        <div class="d-flex align-center gap-3 pa-4">
          <VIcon
            :icon="statusIcon(recovery.status)"
            :color="recovery.status === 'ok' ? 'success' : 'warning'"
          />
          <span class="text-body-1 font-weight-medium">
            {{ recovery.status === 'ok' ? t('platformBilling.recovery.allOk') : t('platformBilling.recovery.anomaliesDetected', { count: recovery.anomalies }) }}
          </span>
        </div>
        <VDivider />
        <div
          v-for="(i, n) in incidents"
          :key="i.key"
        >
          <VDivider v-if="n > 0" />
          <div
            class="d-flex align-center gap-4 px-4 py-3"
            :class="{ 'opacity-60': i.count === 0 }"
            :data-testid="i.count > 0 ? i.testid : undefined"
          >
            <VAvatar
              :color="i.count > 0 ? i.tone : 'success'"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                :icon="i.icon"
                size="20"
              />
            </VAvatar>
            <div
              class="flex-grow-1"
              style="min-inline-size: 0;"
            >
              <div class="font-weight-medium">
                {{ i.title }}
              </div>
              <div
                v-if="i.desc"
                class="text-body-2 text-medium-emphasis"
              >
                {{ i.desc }}
              </div>
            </div>
            <span
              class="text-h5 font-weight-semibold"
              style="min-inline-size: 3ch; text-align: end;"
            >{{ i.count }}</span>
            <div
              class="d-none d-sm-block"
              style="min-inline-size: 170px; text-align: end;"
            >
              <VBtn
                v-if="i.action"
                v-platform-can="'manage_billing'"
                size="small"
                variant="tonal"
                :color="i.count > 0 ? i.tone : 'secondary'"
                :loading="i.loading"
                :disabled="i.count === 0"
                @click="i.run"
              >
                {{ i.action }}
              </VBtn>
            </div>
          </div>
        </div>
      </VCard>

      <!-- Dead Letters Table -->
      <VCard
        v-if="recovery.dead_letters > 0 && canManage"
        class="mt-6"
      >
        <VCardTitle>
          <VIcon
            icon="tabler-mail-off"
            class="me-2"
          />
          {{ t('platformBilling.recovery.deadLettersTable') }}
        </VCardTitle>
        <VCardText class="pa-0">
          <VSkeletonLoader
            v-if="store.deadLettersLoading && store.deadLetters.length === 0"
            type="table"
          />

          <EmptyState
            v-else-if="store.deadLetters.length === 0"
            icon="tabler-mood-happy"
            :title="t('platformBilling.recovery.noDeadLetters')"
          />

          <VDataTable
            v-else
            :headers="deadLetterHeaders"
            :items="store.deadLetters"
            :loading="store.deadLettersLoading"
            :items-per-page="store.deadLettersPagination.per_page"
            hide-default-footer
          >
            <template #item.event_type="{ item }">
              <VChip
                size="small"
                variant="tonal"
                color="secondary"
              >
                {{ item.event_type }}
              </VChip>
            </template>

            <template #item.error_message="{ item }">
              <span
                class="text-body-2 text-truncate d-inline-block"
                style="max-inline-size: 300px;"
                :title="item.error_message"
              >
                {{ item.error_message || '—' }}
              </span>
            </template>

            <template #item.failed_at="{ item }">
              {{ formatDate(item.failed_at) }}
            </template>

            <template #item.replay_attempts="{ item }">
              <VChip
                size="small"
                :color="item.replay_attempts >= 2 ? 'error' : 'warning'"
                variant="tonal"
              >
                {{ item.replay_attempts }}/3
              </VChip>
            </template>

            <template #item.actions="{ item }">
              <div class="d-flex gap-1 justify-center">
                <VBtn
                  size="x-small"
                  variant="text"
                  icon="tabler-eye"
                  :aria-label="t('platformBilling.recovery.dlInspect')"
                  data-test="dl-inspect"
                  @click="openDeadLetterDetail(item)"
                >
                  <VIcon icon="tabler-eye" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    {{ t('platformBilling.recovery.dlInspect') }}
                  </VTooltip>
                </VBtn>
                <VBtn
                  v-platform-can="'manage_billing'"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                  icon="tabler-player-play"
                  :aria-label="t('platformBilling.recovery.dlReplay')"
                  :loading="replayItemLoading[item.id]"
                  :disabled="!!replayItemLoading[item.id]"
                  @click="handleReplayOne(item)"
                >
                  <VIcon icon="tabler-player-play" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    {{ t('platformBilling.recovery.dlReplay') }}
                  </VTooltip>
                </VBtn>
              </div>
            </template>

            <template #bottom>
              <VDivider />
              <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
                <span class="text-body-2 text-disabled">
                  {{ t('platformBilling.recovery.deadLetterCount', { count: store.deadLettersPagination.total }) }}
                </span>
                <VPagination
                  v-if="store.deadLettersPagination.last_page > 1"
                  :model-value="store.deadLettersPagination.current_page"
                  :length="store.deadLettersPagination.last_page"
                  :total-visible="5"
                  @update:model-value="page => store.fetchDeadLetters(page)"
                />
              </div>
            </template>
          </VDataTable>
        </VCardText>
      </VCard>

      <!-- Job Heartbeats -->
      <VCard class="mt-6">
        <VCardTitle>
          <VIcon
            icon="tabler-heartbeat"
            class="me-2"
          />
          {{ t('platformBilling.recovery.heartbeats') }}
        </VCardTitle>
        <VCardText>
          <div
            v-if="!recovery.heartbeats?.length"
            class="text-center pa-6"
          >
            <VIcon
              icon="tabler-heartbeat"
              size="40"
              color="disabled"
              class="mb-3"
            />
            <p class="text-body-1 text-disabled mb-1">
              {{ t('platformBilling.recovery.noHeartbeats') }}
            </p>
            <p class="text-body-2 text-disabled mb-0">
              {{ t('platformBilling.recovery.heartbeatsExplain') }}
            </p>
          </div>

          <VList v-else>
            <VListItem
              v-for="hb in recovery.heartbeats"
              :key="hb.job_key"
            >
              <template #prepend>
                <VAvatar
                  :color="['ok', 'dispatched'].includes(hb.last_status) ? 'success' : (hb.last_status ? 'error' : 'info')"
                  variant="tonal"
                  size="40"
                  class="me-3"
                >
                  <VIcon :icon="['ok', 'dispatched'].includes(hb.last_status) ? 'tabler-circle-check' : (hb.last_status ? 'tabler-circle-x' : 'tabler-loader')" />
                </VAvatar>
              </template>

              <VListItemTitle class="font-weight-medium">
                {{ bl('job', hb.job_key) }}
              </VListItemTitle>
              <VListItemSubtitle>
                {{ t('platformBilling.recovery.lastRun') }}: {{ formatDate(hb.last_finished_at) }}
              </VListItemSubtitle>

              <template #append>
                <VChip
                  :color="['ok', 'dispatched'].includes(hb.last_status) ? 'success' : (hb.last_status ? 'error' : 'info')"
                  size="small"
                >
                  {{ bl('jobStatus', hb.last_status || 'running') }}
                </VChip>
              </template>
            </VListItem>
          </VList>
        </VCardText>
      </VCard>

      <!-- Additional Counters -->
      <VCard class="mt-6">
        <VCardTitle>
          <VIcon
            icon="tabler-chart-dots-3"
            class="me-2"
          />
          {{ t('platformBilling.recovery.additionalCounters') }}
        </VCardTitle>
        <VCardText>
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <div class="d-flex gap-x-4 align-center">
                <VAvatar
                  :color="recovery.overdue_invoices > 0 ? 'error' : 'success'"
                  variant="tonal"
                  size="40"
                  rounded
                >
                  <VIcon icon="tabler-file-invoice" />
                </VAvatar>
                <div>
                  <h5 class="text-h5">
                    {{ recovery.overdue_invoices }}
                  </h5>
                  <div class="text-body-2 text-disabled">
                    {{ t('platformBilling.recovery.overdueInvoices') }}
                  </div>
                  <VBtn
                    v-if="recovery.overdue_invoices > 0"
                    size="small"
                    variant="tonal"
                    color="error"
                    class="mt-2"
                    @click="emit('switchTab', 'dunning')"
                  >
                    {{ t('platformBilling.recovery.viewDunning') }}
                  </VBtn>
                </div>
              </div>
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <div class="d-flex gap-x-4 align-center">
                <VAvatar
                  :color="recovery.past_due_subscriptions > 0 ? 'error' : 'success'"
                  variant="tonal"
                  size="40"
                  rounded
                >
                  <VIcon icon="tabler-alert-triangle" />
                </VAvatar>
                <div>
                  <h5 class="text-h5">
                    {{ recovery.past_due_subscriptions }}
                  </h5>
                  <div class="text-body-2 text-disabled">
                    {{ t('platformBilling.recovery.pastDueSubs') }}
                  </div>
                  <VBtn
                    v-if="recovery.past_due_subscriptions > 0"
                    size="small"
                    variant="tonal"
                    color="warning"
                    class="mt-2"
                    @click="emit('switchTab', 'subscriptions')"
                  >
                    {{ t('platformBilling.subscriptions.viewInvoices') }}
                  </VBtn>
                </div>
              </div>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>
    </template>

    <!-- Replay All Confirmation Dialog -->
    <VDialog
      v-model="isReplayAllDialogOpen"
      max-width="460"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-5">
          {{ t('platformBilling.recovery.replayAllTitle') }}
        </VCardTitle>
        <VCardText>
          {{ t('platformBilling.recovery.replayAllConfirm', { count: recovery?.dead_letters || 0 }) }}
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="isReplayAllDialogOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            variant="elevated"
            prepend-icon="tabler-player-play"
            :loading="actionLoading.replayAll"
            @click="handleReplayAll"
          >
            {{ t('platformBilling.recovery.replayAll') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ADR-631g: dead-letter inspection (full error + webhook payload) -->
    <VDialog
      v-model="detailDialog"
      max-width="720"
      data-test="dl-detail-dialog"
    >
      <VCard v-if="detailItem">
        <VCardItem>
          <VCardTitle class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-search"
              size="20"
            />
            {{ t('platformBilling.recovery.dlDetailTitle') }}
          </VCardTitle>
        </VCardItem>
        <VDivider />
        <VCardText>
          <VRow class="mb-2">
            <VCol
              cols="12"
              sm="6"
            >
              <div class="text-caption text-medium-emphasis">
                {{ t('platformBilling.recovery.dlEventType') }}
              </div>
              <div class="font-weight-medium">
                {{ detailItem.event_type }}
              </div>
            </VCol>
            <VCol
              cols="12"
              sm="6"
            >
              <div class="text-caption text-medium-emphasis">
                {{ t('platformBilling.recovery.dlEventId') }}
              </div>
              <div class="font-weight-medium">
                <code>{{ detailItem.event_id || '—' }}</code>
              </div>
            </VCol>
            <VCol
              cols="12"
              sm="6"
            >
              <div class="text-caption text-medium-emphasis">
                {{ t('platformBilling.recovery.dlFailedAt') }}
              </div>
              <div class="font-weight-medium">
                {{ formatDate(detailItem.failed_at) }}
              </div>
            </VCol>
            <VCol
              cols="12"
              sm="6"
            >
              <div class="text-caption text-medium-emphasis">
                {{ t('platformBilling.recovery.dlAttempts') }}
              </div>
              <div class="font-weight-medium">
                {{ detailItem.replay_attempts }}/3
              </div>
            </VCol>
          </VRow>

          <div class="text-caption text-medium-emphasis mb-1">
            {{ t('platformBilling.recovery.dlError') }}
          </div>
          <VAlert
            type="error"
            variant="tonal"
            density="compact"
            class="mb-4"
            data-test="dl-detail-error"
          >
            {{ detailItem.error_message || '—' }}
          </VAlert>

          <div class="text-caption text-medium-emphasis mb-1">
            {{ t('platformBilling.recovery.dlPayload') }}
          </div>
          <pre
            class="pa-3 rounded text-caption overflow-auto"
            style="background: rgb(var(--v-theme-surface)); max-block-size: 320px;"
            data-test="dl-detail-payload"
          >{{ prettyPayload }}</pre>
        </VCardText>
        <VDivider />
        <VCardActions class="justify-end">
          <VBtn
            variant="text"
            @click="detailDialog = false"
          >
            {{ t('common.close') }}
          </VBtn>
          <VBtn
            v-platform-can="'manage_billing'"
            color="primary"
            variant="elevated"
            prepend-icon="tabler-player-play"
            :loading="replayItemLoading[detailItem.id]"
            :disabled="!!replayItemLoading[detailItem.id]"
            @click="() => { const it = detailItem; detailDialog = false; handleReplayOne(it) }"
          >
            {{ t('platformBilling.recovery.dlReplay') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
