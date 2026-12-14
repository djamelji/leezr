<script setup>
import { useAppToast } from '@/composables/useAppToast'
import StatusChip from '@/core/components/StatusChip.vue'
import { useDsnStore } from '@/modules/company/workforce/dsn.store'

definePage({ meta: { module: 'workforce_payroll', moduleHistory: true, permission: 'workforce.payroll_prepare' } })

const { t, locale } = useI18n()
const { toast } = useAppToast()
const route = useRoute()
const store = useDsnStore()

const pollResult = ref(null)
const showTechnicalDetails = ref(false)
const declaration = computed(() => store.currentDeclaration)
const validation = computed(() => store.currentValidation)
const history = computed(() => store.currentHistory)

// ADR-981 — a replaced declaration stays readable, without any action ; the run's declarations, oldest first
const chain = computed(() => store.currentChain)
const isSuperseded = computed(() => !!declaration.value?.superseded_at)

// M-D.2 — the organisation's answers (late included) and the decisions taken ; the way out of an uncertain transmission
const returns = computed(() => store.currentReturns)
const resolveDialog = ref(false)
const resolveForm = ref()
const resolving = ref(false)
const resolution = ref({ decision: null, note: '', reference: '', proof: null })

const resolutionRules = {
  decision: [v => !!v || t('dsn.returns.rules.decision')],
  note: [v => (v || '').trim().length >= 10 || t('dsn.returns.rules.note')],
  proof: [v => !!(Array.isArray(v) ? v[0] : v) || t('dsn.returns.rules.proof')],
}

const returnLabel = row => {
  if (row.kind === 'resolution')
    return t(`dsn.returns.decisions.${row.decision}`)

  return t(`dsn.returns.kinds.${row.kind}`) + (row.late ? ` ${t('dsn.returns.lateSuffix')}` : '')
}

const returnColor = row => ({ cco: 'success', ban: 'error', aee: 'info', poll_timeout: 'warning', transmission_uncertain: 'warning' }[row.kind]
  ?? (row.decision === 'received' ? 'success' : 'secondary'))

const submitResolution = async () => {
  const { valid } = await resolveForm.value.validate()
  if (!valid)
    return

  resolving.value = true
  try {
    const proof = Array.isArray(resolution.value.proof) ? resolution.value.proof[0] : resolution.value.proof

    await store.resolveOutcome(declaration.value.id, { ...resolution.value, proof })
    resolveDialog.value = false
    toast(t('dsn.returns.recorded'), 'success')
  }
  catch (error) {
    toast(error?.data?.message || t('common.error'), 'error')
  }
  finally {
    resolving.value = false
  }
}

const successorId = computed(() => declaration.value?.successor?.id ?? chain.value.find(d => d.supersedes_id === declaration.value?.id)?.id ?? null)

// Honest gateway capability (ADR-681) — never present a simulated submit as real.
const capability = computed(() => store.capability)
const realTransmission = computed(() => capability.value?.real_transmission === true)
const capabilityBanner = computed(() => {
  const map = {
    disabled: { type: 'warning', text: t('dsn.capability.disabled') },
    simulation: { type: 'warning', text: t('dsn.capability.simulation') },
    file: { type: 'info', text: t('dsn.capability.file') },
    sandbox: { type: 'info', text: t('dsn.capability.sandbox') },
    production: { type: 'success', text: t('dsn.capability.production') },
  }
  return map[capability.value?.mode] ?? map.disabled
})

// ── Workflow steps ───────────────────────────────────────────
const workflowSteps = computed(() => {
  if (!declaration.value) return []
  const status = declaration.value.status
  const isFinalRejected = status === 'rejected'
  const steps = [
    { key: 'draft', label: t('dsn.workflow.draft'), icon: 'tabler-edit', color: 'secondary' },
    { key: 'validated', label: t('dsn.workflow.validated'), icon: 'tabler-check', color: 'info' },
    { key: 'exported', label: t('dsn.workflow.exported'), icon: 'tabler-download', color: 'warning' },
    { key: 'submitted', label: t('dsn.workflow.submitted'), icon: 'tabler-send', color: 'primary' },
  ]

  // M-D.2 : no answer in the follow-up delay is not a refusal by the organisation
  if (isFinalRejected && declaration.value.gateway_status === 'poll_timeout')
    steps.push({ key: 'rejected', label: t('dsn.workflow.noAnswer'), icon: 'tabler-clock-question', color: 'warning' })
  else if (isFinalRejected)
    steps.push({ key: 'rejected', label: t('dsn.workflow.rejected'), icon: 'tabler-circle-x', color: 'error' })
  else
    steps.push({ key: 'accepted', label: t('dsn.workflow.accepted'), icon: 'tabler-circle-check', color: 'success' })

  const statusOrder = ['draft', 'validated', 'exported', 'submitted', isFinalRejected ? 'rejected' : 'accepted']
  const currentIndex = statusOrder.indexOf(status)

  return steps.map((step, i) => ({ ...step, reached: i <= currentIndex, active: i === currentIndex }))
})

// ── Helpers ──────────────────────────────────────────────────
function formatDate(dateStr) {
  if (!dateStr) return '\u2014'
  return new Date(dateStr).toLocaleDateString(locale.value, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function truncateHash(hash) {
  if (!hash) return '\u2014'
  return hash.length > 20 ? `${hash.substring(0, 20)}\u2026` : hash
}

// M-D.1 : the backend's real gateway statuses ; an uncertain outcome is never shown as a rejection nor an acceptance
const gwColors = { pending: 'warning', processing: 'info', success: 'success', error: 'error', timeout: 'secondary', aee_received: 'info', cco_accepted: 'success', ban_rejected: 'error', are_rejected: 'error', poll_timeout: 'warning', transmission_uncertain: 'warning', simulated_accepted: 'secondary' }
function gatewayColor(status) { return gwColors[status] || 'secondary' }

const auditIcons = { created: 'tabler-file-plus', validated: 'tabler-check', exported: 'tabler-download', submitted: 'tabler-send', polled: 'tabler-refresh', accepted: 'tabler-circle-check', rejected: 'tabler-circle-x' }
const auditColors = { created: 'secondary', validated: 'info', exported: 'warning', submitted: 'primary', polled: 'secondary', accepted: 'success', rejected: 'error' }

// ── Data loading & actions ───────────────────────────────────
async function reload() {
  await store.fetchDeclaration(route.params.id)
  await Promise.all([
    store.fetchValidation(route.params.id).catch(() => {}),
    store.fetchHistory(route.params.id).catch(() => {}),
    store.fetchCapability(),
  ])
}

async function handleSubmit() {
  try {
    await store.submitDeclaration(route.params.id)
    // Honest confirmation: simulated submit must not read as a real filing.
    toast(realTransmission.value ? t('dsn.submitted') : t('dsn.submittedSimulated'), realTransmission.value ? 'success' : 'warning')
    await reload()
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error')
  }
}

async function handlePoll() {
  try {
    const result = await store.pollDeclaration(route.params.id)
    pollResult.value = result
    toast(t('dsn.polled'), 'success')
    await reload()
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error')
  }
}

onMounted(() => reload())

// moving from one declaration of the chain to another keeps this page : reload what it shows
watch(() => route.params.id, (id, previous) => {
  if (id && id !== previous) {
    pollResult.value = null
    reload()
  }
})
onBeforeUnmount(() => store.clearCurrentDeclaration())
</script>

<template>
  <div v-if="declaration">
    <!-- A. Back button -->
    <VBtn
      variant="text"
      :to="{ name: 'company-workforce-payroll', params: { tab: 'declarations' } }"
      prepend-icon="tabler-arrow-left"
      class="mb-4"
    >
      {{ $t('dsn.backToList') }}
    </VBtn>

    <!-- Honest gateway capability banner -->
    <VAlert
      v-if="capability"
      :type="capabilityBanner.type"
      variant="tonal"
      density="comfortable"
      class="mb-4"
      border="start"
    >
      <template #prepend>
        <VIcon :icon="realTransmission ? 'tabler-cloud-check' : 'tabler-cloud-off'" />
      </template>
      <div class="text-body-2">
        <strong>{{ $t('dsn.capability.title') }}</strong> — {{ capabilityBanner.text }}
      </div>
    </VAlert>

    <!-- ADR-981 — a replaced declaration : read only, pointing to the one that replaced it -->
    <VAlert
      v-if="isSuperseded"
      type="info" variant="tonal" border="start" class="mb-4"
      data-testid="dsn-superseded-alert"
    >
      <div class="text-body-1 font-weight-medium">
        {{ $t('dsn.history.supersededTitle', { date: formatDate(declaration.superseded_at) }) }}
      </div>
      <div class="text-body-2">
        {{ $t('dsn.history.supersededDescription') }}
      </div>
      <VBtn
        v-if="successorId"
        variant="text" size="small" class="mt-2 px-0" append-icon="tabler-arrow-right"
        :to="{ name: 'company-workforce-dsn-id', params: { id: successorId } }"
      >
        {{ $t('dsn.history.openSuccessor', { id: successorId }) }}
      </VBtn>
    </VAlert>

    <!-- B. Header card -->
    <VCard class="mb-6">
      <VCardText>
        <div class="d-flex align-center justify-space-between flex-wrap gap-4">
          <div>
            <h4 class="text-h4 font-weight-bold mb-2">
              {{ $t('dsn.detail.periodLabel') }} {{ declaration.period_month }}
            </h4>
            <div class="d-flex align-center gap-3 flex-wrap">
              <StatusChip domain="dsn" :status="declaration.status">
                {{ $t(`dsn.statuses.${declaration.status}`) }}
                <template v-if="['submitted', 'accepted'].includes(declaration.status) && declaration.transmission_kind && declaration.transmission_kind !== 'production'">
                  {{ declaration.transmission_kind === 'sandbox' ? $t('dsn.capability.sandboxSuffix') : declaration.transmission_kind === 'unknown' ? $t('dsn.capability.unknownSuffix') : $t('dsn.capability.simulatedSuffix') }}
                </template>
              </StatusChip>
              <VChip
                v-if="declaration.gateway_status"
                size="small" variant="tonal" :color="gatewayColor(declaration.gateway_status)"
              >
                {{ $t(`dsn.gatewayStatuses.${declaration.gateway_status}`, declaration.gateway_status) }}
              </VChip>
            </div>
            <div v-if="declaration.payload_hash" class="mt-2">
              <VChip size="x-small" variant="text" class="text-medium-emphasis" prepend-icon="tabler-hash" @click="showTechnicalDetails = !showTechnicalDetails">
                {{ $t('dsn.detail.technicalDetails') }}
              </VChip>
              <code v-if="showTechnicalDetails" class="text-body-2 d-block mt-1">{{ truncateHash(declaration.payload_hash) }}</code>
            </div>
          </div>
          <div v-if="!isSuperseded" class="d-flex gap-2 flex-wrap">
            <VBtn
              v-if="declaration.status === 'exported'"
              v-can.write="'workforce.payroll_export'"
              color="primary" :loading="store.loading" @click="handleSubmit"
            >
              <VIcon start icon="tabler-send" />
              {{ $t('dsn.actions.submit') }}
            </VBtn>
            <VBtn
              v-if="declaration.status === 'submitted'"
              v-can.write="'workforce.payroll_export'"
              color="info" variant="outlined" :loading="store.loading" @click="handlePoll"
            >
              <VIcon start icon="tabler-refresh" />
              {{ $t('dsn.actions.poll') }}
            </VBtn>
          </div>
        </div>

        <VDivider class="my-4" />

        <VRow dense>
          <VCol v-if="declaration.generated_by_name" cols="12" sm="4">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.generatedBy') }}</div>
            <div class="text-body-1 font-weight-medium">{{ declaration.generated_by_name }}</div>
            <div v-if="declaration.created_at" class="text-body-2 text-medium-emphasis">{{ formatDate(declaration.created_at) }}</div>
          </VCol>
          <VCol v-if="declaration.exported_by_name" cols="12" sm="4">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.exportedBy') }}</div>
            <div class="text-body-1 font-weight-medium">{{ declaration.exported_by_name }}</div>
            <div v-if="declaration.exported_at" class="text-body-2 text-medium-emphasis">{{ formatDate(declaration.exported_at) }}</div>
          </VCol>
          <VCol v-if="declaration.submitted_by_name" cols="12" sm="4">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.submittedBy') }}</div>
            <div class="text-body-1 font-weight-medium">{{ declaration.submitted_by_name }}</div>
            <div v-if="declaration.submitted_at" class="text-body-2 text-medium-emphasis">{{ formatDate(declaration.submitted_at) }}</div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- C. Workflow timeline -->
    <VCard class="mb-6">
      <VCardTitle>{{ $t('dsn.detail.workflow') }}</VCardTitle>
      <VCardText>
        <div class="d-flex align-center justify-space-between">
          <template v-for="(step, i) in workflowSteps" :key="step.key">
            <div class="d-flex align-center gap-2">
              <VAvatar
                :color="step.reached ? step.color : 'grey-lighten-2'"
                :variant="step.active ? 'elevated' : 'tonal'" size="36"
              >
                <VIcon :icon="step.icon" size="20" />
              </VAvatar>
              <span :class="step.reached ? 'font-weight-bold' : 'text-medium-emphasis'" class="text-body-2">
                {{ step.label }}
              </span>
            </div>
            <VDivider v-if="i < workflowSteps.length - 1" class="mx-2" />
          </template>
        </div>
      </VCardText>
    </VCard>

    <!-- Poll result alert -->
    <VAlert
      v-if="pollResult" :type="pollResult.changed ? 'success' : 'info'"
      variant="tonal" class="mb-6" closable @click:close="pollResult = null"
    >
      {{ pollResult.changed ? $t('dsn.poll.statusChanged') : $t('dsn.poll.noChange') }}
      <span v-if="pollResult.gateway_status"> &mdash; {{ pollResult.gateway_status }}</span>
    </VAlert>

    <!-- D. Validation results card — the /validation contract : entries (severity, category, rubrique, message), error_count, warning_count -->
    <VCard v-if="validation?.entries?.length" class="mb-6" data-testid="dsn-validation-card">
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-alert-triangle" :color="validation.error_count ? 'error' : 'warning'" size="22" aria-hidden="true" />
        {{ $t('dsn.detail.validationErrors') }}
      </VCardTitle>
      <VCardText>
        <VAlert v-if="validation.error_count" type="error" variant="tonal" class="mb-2">
          {{ $t('dsn.detail.validationErrorsDescription', { count: validation.error_count }) }}
        </VAlert>
        <VAlert v-if="validation.warning_count" type="warning" variant="tonal" class="mb-4">
          {{ $t('dsn.detail.validationWarningsDescription', { count: validation.warning_count }) }}
        </VAlert>
        <VList density="compact" class="py-0" :aria-label="$t('dsn.detail.validationErrors')">
          <VListItem v-for="(entry, idx) in validation.entries" :key="idx" class="px-0" data-testid="dsn-validation-entry">
            <template #prepend>
              <VIcon
                :icon="entry.severity === 'warning' ? 'tabler-alert-circle' : 'tabler-point-filled'"
                :color="entry.severity === 'warning' ? 'warning' : 'error'" size="16" class="me-2" aria-hidden="true"
              />
            </template>
            <span class="d-sr-only">{{ $t(entry.severity === 'warning' ? 'dsn.detail.severityWarning' : 'dsn.detail.severityError') }} :</span>
            <span v-if="entry.category" class="font-weight-medium">[{{ entry.category }}]</span>
            <code v-if="entry.rubrique" class="text-body-2 mx-1">{{ entry.rubrique }}</code>
            {{ entry.message }}
          </VListItem>
        </VList>
      </VCardText>
    </VCard>

    <!-- E. Gateway tracking card -->
    <VCard
      v-if="declaration.status === 'submitted' || declaration.status === 'accepted' || declaration.status === 'rejected'"
      class="mb-6"
    >
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-cloud" size="22" />
        {{ $t('dsn.detail.gatewayTracking') }}
      </VCardTitle>
      <VCardText>
        <VRow dense>
          <VCol cols="12" sm="6" md="3">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.gatewayDriver') }}</div>
            <div class="text-body-1 font-weight-medium">{{ declaration.gateway_driver ?? '\u2014' }}</div>
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.gatewayEnvironment') }}</div>
            <div class="text-body-1 font-weight-medium">{{ declaration.gateway_environment ?? '\u2014' }}</div>
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.gatewayStatusLabel') }}</div>
            <VChip v-if="declaration.gateway_status" size="small" variant="tonal" :color="gatewayColor(declaration.gateway_status)">
              {{ $t(`dsn.gatewayStatuses.${declaration.gateway_status}`, declaration.gateway_status) }}
            </VChip>
            <span v-else class="text-medium-emphasis">&mdash;</span>
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.attemptCount') }}</div>
            <div class="text-body-1 font-weight-medium">{{ declaration.attempt_count ?? 0 }}</div>
          </VCol>
        </VRow>

        <!-- M-D.2 : no answer in the follow-up delay is not an error of the organisation -->
        <VAlert v-if="declaration.gateway_status === 'poll_timeout'" type="warning" variant="tonal" class="mt-4" data-test="dsn-no-answer">
          {{ $t('dsn.detail.noAnswerInDelay') }}
        </VAlert>
        <VAlert
          v-else-if="declaration.gateway_error_code || declaration.gateway_error_message"
          type="error" variant="tonal" class="mt-4"
        >
          <div v-if="declaration.gateway_error_code">
            <span class="font-weight-medium">{{ $t('dsn.detail.errorCode') }}:</span> {{ declaration.gateway_error_code }}
          </div>
          <div v-if="declaration.gateway_error_message">{{ declaration.gateway_error_message }}</div>
        </VAlert>

        <VRow dense class="mt-4">
          <VCol cols="12" sm="6">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.lastPolledAt') }}</div>
            <div class="text-body-1">{{ formatDate(declaration.last_polled_at) }}</div>
          </VCol>
          <VCol cols="12" sm="6">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.nextPollAt') }}</div>
            <div class="text-body-1">{{ formatDate(declaration.next_poll_at) }}</div>
          </VCol>
        </VRow>

        <VRow v-if="declaration.technical_receipt_path || declaration.business_report_path" dense class="mt-4">
          <VCol v-if="declaration.technical_receipt_path" cols="12" sm="6">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.technicalReceipt') }}</div>
            <code class="text-body-2">{{ declaration.technical_receipt_path }}</code>
          </VCol>
          <VCol v-if="declaration.business_report_path" cols="12" sm="6">
            <div class="text-body-2 text-medium-emphasis">{{ $t('dsn.detail.businessReport') }}</div>
            <code class="text-body-2">{{ declaration.business_report_path }}</code>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- ADR-981 — the declarations of this payroll run (several only after a rejection) -->
    <VCard v-if="chain.length > 1" class="mb-6" data-testid="dsn-chain-card">
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-versions" size="22" aria-hidden="true" />
        {{ $t('dsn.history.title') }}
      </VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ $t('dsn.history.description') }}
      </VCardSubtitle>
      <VCardText>
        <VList density="compact" class="py-0" :aria-label="$t('dsn.history.title')">
          <VListItem
            v-for="entry in chain" :key="entry.id"
            class="px-0" data-testid="dsn-chain-entry"
            :to="entry.id === declaration.id ? undefined : { name: 'company-workforce-dsn-id', params: { id: entry.id } }"
            :aria-current="entry.id === declaration.id ? 'page' : undefined"
          >
            <div class="d-flex align-center gap-2 flex-wrap">
              <span class="font-weight-medium">{{ $t('dsn.history.declarationNumber', { id: entry.id }) }}</span>
              <VChip v-if="entry.status === 'rejected' && entry.gateway_status === 'poll_timeout'" size="small" color="warning" variant="tonal">
                {{ $t('dsn.workflow.noAnswer') }}
              </VChip>
              <StatusChip v-else domain="dsn" :status="entry.status">
                {{ $t(`dsn.statuses.${entry.status}`) }}
              </StatusChip>
              <VChip v-if="entry.is_current" size="small" color="primary" variant="tonal">
                {{ $t('dsn.history.current') }}
              </VChip>
              <VChip v-else size="small" color="secondary" variant="tonal">
                {{ $t('dsn.history.superseded') }}
              </VChip>
              <span v-if="entry.id === declaration.id" class="text-body-2 text-medium-emphasis">{{ $t('dsn.history.thisOne') }}</span>
            </div>
            <div class="text-body-2 text-medium-emphasis mt-1">
              {{ $t('dsn.history.generatedAt', { date: formatDate(entry.generated_at || entry.created_at) }) }}
              <template v-if="entry.superseded_at"> · {{ $t('dsn.history.supersededAt', { date: formatDate(entry.superseded_at) }) }}</template>
            </div>
            <div v-if="entry.gateway_status !== 'poll_timeout' && (entry.gateway_error_code || entry.gateway_error_message)" class="text-body-2 mt-1">
              <span class="text-error font-weight-medium">{{ $t('dsn.history.rejectionReason') }} :</span>
              <code v-if="entry.gateway_error_code" class="text-body-2 mx-1">{{ entry.gateway_error_code }}</code>
              {{ entry.gateway_error_message }}
            </div>
          </VListItem>
        </VList>
      </VCardText>
    </VCard>

    <!-- M-D.2 — answers of the organisation and decisions (append-only) ; establishing an uncertain outcome -->
    <VCard v-if="returns?.rows?.length || returns?.resolvable" class="mb-6" data-test="dsn-returns-card">
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-mail-check" size="22" aria-hidden="true" />
        {{ $t('dsn.returns.title') }}
      </VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ $t('dsn.returns.description') }}
      </VCardSubtitle>
      <VCardText>
        <VAlert v-if="returns?.resolvable" type="warning" variant="tonal" class="mb-4" data-test="dsn-outcome-to-establish">
          {{ $t('dsn.returns.toEstablish') }}
          <!-- M-D.2 : no antivirus configured → no proof accepted, so no decision possible (said, never hidden) -->
          <div v-if="!returns.proof_upload_available" class="text-body-2 mt-2" data-test="dsn-proof-upload-unavailable">
            {{ $t('dsn.returns.proofUploadUnavailable') }}
          </div>
          <template #append>
            <VBtn color="warning" variant="elevated" size="small" :disabled="!returns.proof_upload_available" data-test="dsn-resolve-open" @click="resolution = { decision: null, note: '', reference: '', proof: null }; resolveDialog = true">
              {{ $t('dsn.returns.establish') }}
            </VBtn>
          </template>
        </VAlert>
        <VAlert v-else-if="returns?.established" :type="returns.established === 'received' ? 'success' : 'info'" variant="tonal" class="mb-4" data-test="dsn-outcome-established">
          {{ $t(`dsn.returns.established.${returns.established}`) }}
        </VAlert>
        <VList density="compact" class="py-0" :aria-label="$t('dsn.returns.title')">
          <VListItem v-for="row in returns?.rows ?? []" :key="row.id" class="px-0" :data-test="`dsn-return-${row.kind}`">
            <div class="d-flex align-center gap-2 flex-wrap">
              <VChip size="small" :color="returnColor(row)" variant="tonal">
                {{ returnLabel(row) }}
              </VChip>
              <span class="text-body-2 text-medium-emphasis">{{ formatDate(row.received_at) }}</span>
              <span v-if="row.actor" class="text-body-2 text-medium-emphasis">— {{ row.actor }}</span>
              <VChip v-if="row.has_proof && row.proof_status !== 'not_scanned'" size="x-small" variant="outlined" prepend-icon="tabler-paperclip">
                {{ $t('dsn.returns.proofKept') }}
              </VChip>
              <!-- M-D.2 : recorded before the antivirus analysis — kept, never the basis of the outcome -->
              <VChip v-if="row.proof_status === 'not_scanned'" size="x-small" color="warning" variant="tonal" prepend-icon="tabler-shield-question" :data-test="`dsn-proof-not-scanned-${row.id}`">
                {{ $t('dsn.returns.proofNotScanned') }}
              </VChip>
            </div>
            <div v-if="row.reference" class="text-body-2 mt-1">
              {{ $t('dsn.returns.reference') }} : <code>{{ row.reference }}</code>
            </div>
            <div v-if="row.note && ['resolution', 'ban'].includes(row.kind)" class="text-body-2 text-medium-emphasis mt-1">
              {{ row.note }}
            </div>
          </VListItem>
        </VList>
      </VCardText>
    </VCard>

    <VDialog v-model="resolveDialog" max-width="600" persistent>
      <VCard :title="$t('dsn.returns.establish')" data-test="dsn-resolve-dialog">
        <DialogCloseBtn @click="resolveDialog = false" />
        <VForm ref="resolveForm" @submit.prevent="submitResolution">
          <VCardText class="d-flex flex-column gap-4">
            <p class="text-body-2 mb-0">
              {{ $t('dsn.returns.dialogIntro') }}
            </p>
            <VRadioGroup v-model="resolution.decision" :rules="resolutionRules.decision" :label="$t('dsn.returns.decisionLabel')" data-test="dsn-resolve-decision">
              <VRadio value="received" :label="$t('dsn.returns.decisions.received')" />
              <VRadio value="not_received" :label="$t('dsn.returns.decisions.not_received')" />
            </VRadioGroup>
            <AppTextarea v-model="resolution.note" :rules="resolutionRules.note" :label="$t('dsn.returns.noteLabel')" :hint="$t('dsn.returns.noteHint')" persistent-hint rows="3" data-test="dsn-resolve-note" />
            <AppTextField v-model="resolution.reference" :label="$t('dsn.returns.referenceLabel')" :hint="$t('dsn.returns.referenceHint')" persistent-hint data-test="dsn-resolve-reference" />
            <VFileInput v-model="resolution.proof" :rules="resolutionRules.proof" :label="$t('dsn.returns.proofLabel')" accept=".pdf,.png,.jpg,.jpeg" prepend-icon="" prepend-inner-icon="tabler-paperclip" data-test="dsn-resolve-proof" />
            <VAlert type="info" variant="tonal" density="compact">
              {{ $t('dsn.returns.final') }}
            </VAlert>
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn variant="tonal" color="secondary" @click="resolveDialog = false">
              {{ $t('common.cancel') }}
            </VBtn>
            <VBtn type="submit" color="primary" variant="elevated" :loading="resolving" data-test="dsn-resolve-submit">
              {{ $t('dsn.returns.record') }}
            </VBtn>
          </VCardActions>
        </VForm>
      </VCard>
    </VDialog>

    <!-- F. Audit history card -->
    <VCard v-if="history?.length">
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon icon="tabler-history" size="22" />
        {{ $t('dsn.detail.auditHistory') }}
      </VCardTitle>
      <VCardText>
        <VTimeline density="compact" side="end" truncate-line="both">
          <VTimelineItem
            v-for="entry in history" :key="entry.id"
            :dot-color="auditColors[entry.action] || 'secondary'"
            :icon="auditIcons[entry.action] || 'tabler-point'" size="small"
          >
            <div class="d-flex align-center justify-space-between flex-wrap gap-2">
              <div>
                <span class="font-weight-medium">{{ $t(`dsn.audit.${entry.action}`, entry.action) }}</span>
                <span v-if="entry.actor_name" class="text-medium-emphasis"> &mdash; {{ entry.actor_name }}</span>
              </div>
              <span class="text-body-2 text-medium-emphasis">{{ formatDate(entry.created_at) }}</span>
            </div>
            <div v-if="entry.metadata" class="text-body-2 text-medium-emphasis mt-1">
              {{ typeof entry.metadata === 'string' ? entry.metadata : JSON.stringify(entry.metadata).substring(0, 120) }}
            </div>
          </VTimelineItem>
        </VTimeline>
      </VCardText>
    </VCard>
  </div>

  <!-- Loading state -->
  <div v-else-if="store.loading" class="d-flex justify-center align-center py-16">
    <VProgressCircular indeterminate size="48" color="primary" />
  </div>
</template>
