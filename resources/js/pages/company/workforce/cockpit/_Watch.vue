<script setup>
// ADR-892 — « À surveiller » : what does not need a decision now but must not be missed — dated deadlines (contract end,
// probation end, amendment taking effect), signatures waiting, documents to review, integration failures, and the AI
// assistant ONLY when a provider is really configured (no fictitious assistant). Every card leads to its own screen.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { useCan } from '@/composables/useCan'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  data: { type: Object, required: true },
  assistant: { type: Object, default: null },
})

const { t, locale } = useI18n()
const router = useRouter()
const { toast } = useAppToast()
const { can, canModule, canOpen } = useCan()

// ADR-962 (H1) — signatures live in the Documents space ; the former address only redirected there (same rights)
const SIGNATURES = { name: 'company-documents-tab', params: { tab: 'signatures' } }

const dayShort = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value), { day: 'numeric', month: 'short' }) : '')
const daysFrom = d => Math.max(0, Math.round((Date.now() - new Date(d).getTime()) / 86400000))
const KIND = { contract_end: { icon: 'tabler-file-x', tone: 'error' }, probation_end: { icon: 'tabler-user-search', tone: 'warning' }, amendment_effective: { icon: 'tabler-file-diff', tone: 'info' } }
const deadlines = computed(() => (props.data.deadlines || []).slice(0, 6))
const integrationIssues = computed(() => props.data.integrations ? (props.data.integrations.failed_runs_7d || 0) + (props.data.integrations.webhooks_failing || 0) : null)
const aiReady = computed(() => props.assistant?.state === 'ready')

const openPerson = id => router.push({ name: 'company-people-person-ref', params: { personRef: `employee-${id}`, tab: 'documents' } })

const askAssistant = async () => {
  try {
    const r = await $api('/assistant/ask', { method: 'POST', body: { question: t('hrCockpit.ai.question') } })

    toast(r.answer || t('assistant.refused'), r.answer ? 'info' : 'warning')
  }
  catch { toast(t('common.error'), 'error') }
}
</script>

<template>
  <div
    id="cockpit-watch"
    data-test="cockpit-watch"
  >
    <h6 class="text-h6 mb-3">
      {{ t('hrCockpitV2.watch.title') }}
    </h6>
    <VRow class="card-grid card-grid-xs">
      <!-- Échéances -->
      <VCol
        cols="12"
        sm="6"
      >
        <VCard
          class="lzr-card lzr-card--flat"
          data-test="cockpit-deadlines"
        >
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="warning"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-calendar-due" />
              </VAvatar>
            </template>
            <VCardTitle class="text-body-1 font-weight-medium">
              {{ t('hrCockpitV2.watch.deadlines') }}
            </VCardTitle>
            <VCardSubtitle>{{ t('hrCockpitV2.watch.deadlinesHint') }}</VCardSubtitle>
          </VCardItem>
          <VList
            v-if="deadlines.length"
            density="compact"
            class="py-0"
          >
            <VListItem
              v-for="(d, i) in deadlines"
              :key="i"
              :prepend-icon="KIND[d.kind]?.icon"
              @click="openPerson(d.employee_id)"
            >
              <VListItemTitle class="text-body-2">
                {{ d.name }}
              </VListItemTitle>
              <VListItemSubtitle>{{ t(`hrCockpitV2.watch.kind.${d.kind}`) }}</VListItemSubtitle>
              <template #append>
                <AppStatusChip
                  :tone="KIND[d.kind]?.tone || 'secondary'"
                  :label="dayShort(d.date)"
                />
              </template>
            </VListItem>
          </VList>
          <VCardText
            v-else
            class="text-body-2 text-medium-emphasis pt-0"
          >
            {{ t('hrCockpitV2.watch.noDeadline') }}
          </VCardText>
        </VCard>
      </VCol>

      <!-- Signatures & documents -->
      <VCol
        cols="12"
        sm="6"
      >
        <VCard
          class="lzr-card lzr-card--flat"
          data-test="cockpit-signatures"
        >
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="primary"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-signature" />
              </VAvatar>
            </template>
            <VCardTitle class="text-body-1 font-weight-medium">
              {{ t('hrCockpitV2.watch.paperwork') }}
            </VCardTitle>
          </VCardItem>
          <VList
            density="compact"
            class="py-0"
          >
            <VListItem
              v-if="data.signatures"
              prepend-icon="tabler-writing-sign"
              :to="canModule('workforce_signature') && can('workforce_signature.view') && canOpen(SIGNATURES) ? SIGNATURES : undefined"
            >
              <VListItemTitle class="text-body-2">
                {{ t('hrCockpitV2.watch.signatures', { n: data.signatures.pending }) }}
              </VListItemTitle>
              <VListItemSubtitle v-if="data.signatures.pending && data.signatures.oldest">
                {{ t('hrCockpitV2.watch.oldest', { n: daysFrom(data.signatures.oldest) }) }}
              </VListItemSubtitle>
            </VListItem>
            <VListItem
              prepend-icon="tabler-file-diff"
              :to="canOpen({ name: 'company-workforce-contracts' }) ? { name: 'company-workforce-contracts' } : undefined"
            >
              <VListItemTitle class="text-body-2">
                {{ t('hrCockpitV2.watch.amendments', { n: data.amendments_to_sign }) }}
              </VListItemTitle>
            </VListItem>
            <VListItem
              v-if="data.documents_to_review !== null"
              prepend-icon="tabler-file-search"
              :to="{ name: 'company-documents-tab', params: { tab: 'todo' } }"
            >
              <VListItemTitle class="text-body-2">
                {{ t('hrCockpitV2.watch.documents', { n: data.documents_to_review }) }}
              </VListItemTitle>
            </VListItem>
            <VListItem
              v-if="integrationIssues !== null"
              prepend-icon="tabler-plug-connected"
              :to="{ name: 'company-integrations' }"
              data-test="cockpit-integrations"
            >
              <VListItemTitle
                class="text-body-2"
                :class="{ 'text-error': integrationIssues }"
              >
                {{ integrationIssues ? t('hrCockpitV2.watch.integrationIssues', { n: integrationIssues }) : t('hrCockpitV2.watch.integrationsOk') }}
              </VListItemTitle>
            </VListItem>
            <VListItem prepend-icon="tabler-file-invoice">
              <VListItemTitle class="text-body-2">
                {{ t('hrCockpitV2.watch.payslips', { n: data.payslips_this_month }) }}
              </VListItemTitle>
            </VListItem>
          </VList>
        </VCard>
      </VCol>

      <!-- Assistant IA : only when a provider is really available (no fictitious assistant) -->
      <VCol
        v-if="aiReady"
        cols="12"
        sm="6"
      >
        <VCard
          class="lzr-card lzr-card--flat"
          data-test="cockpit-ai"
        >
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="info"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-sparkles" />
              </VAvatar>
            </template>
            <VCardTitle class="text-body-1 font-weight-medium">
              {{ t('hrCockpitV2.watch.ai') }}
            </VCardTitle>
            <VCardSubtitle>{{ assistant.provider?.name }}</VCardSubtitle>
            <template #append>
              <VBtn
                size="small"
                variant="tonal"
                @click="askAssistant"
              >
                {{ t('hrCockpit.ai.analyse') }}
              </VBtn>
            </template>
          </VCardItem>
        </VCard>
      </VCol>
    </VRow>
  </div>
</template>
