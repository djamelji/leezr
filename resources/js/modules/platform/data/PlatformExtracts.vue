<script setup>
import AppDialog from '@/components/app/AppDialog.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { $platformApi } from '@/utils/platformApi'

// ADR-982 (P2-b) — the one Platform view of extractions : every company (Companies › Extractions) or one company (its
// « Extractions » tab), the same table, filters and detail. Read-only metadata from the P2 contract (platform audience) :
// never the archive, never what an archive holds (no missing categories, no file names). The only actions are the existing
// ones, each under its own permission : withdraw (manage_companies), the exceptional procedure (exceptional_company_export,
// shown only when the procedure is switched on ; the approver is never the requester : checked by the server, hidden here).
const props = defineProps({ companyId: { type: [Number, String], default: null } })

const { t, te, locale } = useI18n()
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_companies'))
const canExceptional = computed(() => auth.hasPermission('exceptional_company_export'))
const scoped = computed(() => props.companyId !== null && props.companyId !== undefined)

const items = ref([])
const total = ref(0)
const options = ref({ page: 1, itemsPerPage: 20 })
const loading = ref(true)
const loadError = ref(false)
const message = ref(null)
const filters = ref({ state: null, origin: null, from: '', to: '', company: null })

const IN_PROGRESS = ['queued', 'waiting_lock', 'recovery_scheduled', 'generating']
const TONE = { 'ready': 'success', 'partial': 'warning', 'failed': 'error', 'rejected': 'error', 'awaiting_approval': 'info', 'revoked': 'secondary', 'expired': 'secondary', 'regeneration_required': 'warning' }
const UNUSABLE = { 'archive_damaged': 'damaged', 'integrity_unverifiable': 'unverifiable' }
const shown = item => (UNUSABLE[item.reason] ?? (IN_PROGRESS.includes(item.state) ? 'preparing' : item.state))
const tone = item => ({ damaged: 'error', unverifiable: 'warning' })[shown(item)] ?? TONE[item.state] ?? (IN_PROGRESS.includes(item.state) ? 'info' : 'secondary')
const stateLabel = item => t(`companyData.states.${shown(item)}`)
const dateTime = d => (d ? new Date(d).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : '—')
const size = b => (b ? (b > 1048576 ? `${(b / 1048576).toFixed(1)} ${t('companyData.units.mb')}` : `${Math.max(1, Math.round(b / 1024))} ${t('companyData.units.kb')}`) : '—')

const stateItems = computed(() => ['preparing', 'awaiting_approval', 'ready', 'expired', 'failed', 'rejected', 'revoked']
  .map(value => ({ value, title: t(`companyData.states.${value}`) })))

const originItems = computed(() => ['owner', 'member', 'platform_exceptional'].map(value => ({ value, title: t(`companyData.origins.${value}`) })))

const headers = computed(() => [
  { title: t('companyData.columns.requestedAt'), key: 'requested_at', sortable: false },
  ...(scoped.value ? [] : [{ title: t('platformExtracts.columns.company'), key: 'company', sortable: false }]),
  { title: t('companyData.columns.state'), key: 'state', sortable: false },
  { title: t('companyData.columns.expiresAt'), key: 'expires_at', sortable: false },
  { title: t('platformExtracts.columns.downloads'), key: 'downloads', sortable: false, align: 'end' },
  { title: t('companyData.columns.actions'), key: 'actions', sortable: false, align: 'end' },
])

async function load() {
  loading.value = true
  try {
    const f = filters.value
    const query = { 'page': options.value.page, 'per_page': options.value.itemsPerPage }

    if (f.state) query.state = f.state
    if (f.origin) query.origin = f.origin
    if (f.from) query.from = f.from
    if (f.to) query.to = f.to
    if (!scoped.value && f.company) query['company_id'] = f.company.id

    const res = await $platformApi(scoped.value ? `/companies/${props.companyId}/data-extracts` : '/data-extracts', { query })

    items.value = res?.data ?? []
    total.value = res?.meta?.total ?? 0
    loadError.value = false
  }
  catch (e) {
    loadError.value = e?.status !== 422
    if (e?.status === 422)
      message.value = { type: 'error', text: Object.values(e?.data?.errors || {}).flat()[0] || t('companyData.genericError') }
  }
  finally { loading.value = false }
}

watch(options, load, { deep: true, immediate: true })
watch(filters, () => { options.value = { ...options.value, page: 1 } }, { deep: true })

const filterByCompany = item => { filters.value = { ...filters.value, company: item.company } }
const resetFilters = () => { filters.value = { state: null, origin: null, from: '', to: '', company: null } }
const filtered = computed(() => Object.values(filters.value).some(Boolean))

// ── detail (the audit trail of the request, metadata only) ──
const detailOpen = ref(false)
const detail = ref(null)
const detailLoading = ref(false)
const life = ref(null) // the company's exceptional procedure, read when an approval is pending

const companyOf = item => (scoped.value ? props.companyId : item.company?.id)

async function openDetail(item) {
  detailOpen.value = true
  detailLoading.value = !detail.value || detail.value.id !== item.id
  life.value = null
  try {
    const cid = companyOf(item)

    detail.value = { ...((await $platformApi(`/companies/${cid}/data-extracts/${item.id}`))?.data ?? {}), company: item.company ?? null, companyId: cid }
    if (detail.value.state === 'awaiting_approval' && canExceptional.value)
      life.value = await $platformApi(`/companies/${cid}/lifecycle`)
  }
  catch { detail.value = null; message.value = { type: 'error', text: t('companyData.genericError') } }
  finally { detailLoading.value = false }
}

const pendingRow = computed(() => (life.value?.exports ?? []).find(e => e.id === detail.value?.id) ?? null)

const canDecide = computed(() => !!(life.value?.exceptional?.execution_enabled && pendingRow.value
  && pendingRow.value.requested_by_platform_user_id !== life.value.exceptional.operator_id))

const ownRequest = computed(() => !!(pendingRow.value && life.value?.exceptional && pendingRow.value.requested_by_platform_user_id === life.value.exceptional.operator_id))
const canRevoke = computed(() => canManage.value && !!detail.value?.available)

// one download leaves several steps (asked, started, completed, or refused) : each one is named, never repeated as « download »
const refused = a => String(a.result ?? '').startsWith('refused')

const historyKey = a => {
  const action = a.action.replace('company_export.', '')

  if (action !== 'downloaded')
    return action

  return refused(a) ? 'downloadRefused' : ({ requested: 'downloadRequested', started: 'downloadStarted', completed: 'downloadCompleted' })[a.result] ?? 'downloaded'
}

const historyLabel = a => (te(`platformExtracts.history.${historyKey(a)}`) ? t(`platformExtracts.history.${historyKey(a)}`) : t('platformExtracts.history.other'))
const ACTORS = { 'user': 'user', 'platform': 'platform', 'platform_user': 'platform', 'admin': 'platform' } // the company journal's actor types
const actorLabel = a => t(`platformExtracts.actors.${ACTORS[a.actor_type] ?? 'system'}`)

// ── actions (existing endpoints only) ──
const busy = ref(null)
const confirm = ref(null) // { kind: 'approve' | 'reject' | 'revoke' }

async function act() {
  const kind = confirm.value.kind
  const cid = detail.value.companyId

  busy.value = kind
  try {
    await $platformApi(`/companies/${cid}/data-exports/${detail.value.id}/${kind}`, { method: 'POST' })
    message.value = { type: 'success', text: t(`platformExtracts.done.${kind}`) }
    confirm.value = null
    await load()
    await openDetail({ id: detail.value.id, company: detail.value.company })
  }
  catch (e) {
    message.value = { type: 'error', text: e?.data?.message || Object.values(e?.data?.errors || {}).flat()[0] || t('companyData.genericError') }
    confirm.value = null
  }
  finally { busy.value = null }
}

// ── prepare an exceptional request (one company, procedure switched on) ──
const exLife = ref(null)
const exOpen = ref(false)
const exForm = ref({ 'recipient_user_id': null, 'justification': '', 'authority_check': '' })
const exErrors = ref({})
const EX_FIELDS = ['recipient_user_id', 'justification', 'authority_check']

// an error the fields do not carry (an extraction already in progress…) is stated, never silent
const exOther = computed(() => Object.entries(exErrors.value).filter(([k]) => !EX_FIELDS.includes(k)).flatMap(([, v]) => v))
const exBusy = ref(false)

const exAvailable = computed(() => scoped.value && canExceptional.value && !!exLife.value?.exceptional?.execution_enabled)

onMounted(async () => {
  if (scoped.value && canExceptional.value) {
    try { exLife.value = await $platformApi(`/companies/${props.companyId}/lifecycle`) }
    catch { exLife.value = null }
  }
})

async function requestExceptional() {
  exBusy.value = true
  exErrors.value = {}
  try {
    await $platformApi(`/companies/${props.companyId}/data-exports/exceptional`, { method: 'POST', body: exForm.value })
    exOpen.value = false
    exForm.value = { 'recipient_user_id': null, 'justification': '', 'authority_check': '' }
    message.value = { type: 'success', text: t('platformExtracts.exceptional.recorded') }
    await load()
  }
  catch (e) { exErrors.value = e?.data?.errors || { justification: [e?.data?.message || t('companyData.genericError')] } }
  finally { exBusy.value = false }
}
</script>

<template>
  <div>
    <VAlert
      v-if="message"
      :type="message.type"
      variant="tonal"
      class="mb-4"
      closable
      :role="message.type === 'error' ? 'alert' : 'status'"
      data-test="platform-extracts-message"
      @click:close="message = null"
    >
      {{ message.text }}
    </VAlert>

    <VCard>
      <VCardText class="d-flex flex-wrap align-center gap-4">
        <AppSelect
          v-model="filters.state"
          :items="stateItems"
          :label="t('platformExtracts.filters.state')"
          clearable
          style="inline-size: 13rem;"
          data-test="platform-extracts-state"
        />
        <AppSelect
          v-model="filters.origin"
          :items="originItems"
          :label="t('platformExtracts.filters.origin')"
          clearable
          style="inline-size: 13rem;"
        />
        <AppTextField
          v-model="filters.from"
          type="date"
          :label="t('platformExtracts.filters.from')"
          style="inline-size: 11rem;"
        />
        <AppTextField
          v-model="filters.to"
          type="date"
          :label="t('platformExtracts.filters.to')"
          style="inline-size: 11rem;"
        />
        <VChip
          v-if="!scoped && filters.company"
          closable
          class="align-self-end mb-1"
          :close-label="t('platformExtracts.filters.clearCompany')"
          @click:close="filters.company = null"
        >
          {{ t('platformExtracts.filters.company', { name: filters.company.name }) }}
        </VChip>
        <VSpacer />
        <VBtn
          v-if="filtered"
          variant="text"
          class="align-self-end"
          @click="resetFilters"
        >
          {{ t('platformExtracts.filters.reset') }}
        </VBtn>
        <VBtn
          v-if="exAvailable"
          variant="tonal"
          prepend-icon="tabler-shield-lock"
          class="align-self-end"
          data-test="platform-extracts-exceptional"
          @click="exOpen = true"
        >
          {{ t('platformExtracts.exceptional.action') }}
        </VBtn>
      </VCardText>

      <VDivider />

      <AppEmptyState
        v-if="loadError"
        icon="tabler-alert-circle"
        color="error"
        :title="t('companyData.loadError')"
        compact
      />
      <div
        v-else
        role="region"
        :aria-label="t('platformExtracts.tableLabel')"
        tabindex="0"
        class="platform-extracts-scroll"
      >
        <VDataTableServer
          v-model:options="options"
          :headers="headers"
          :items="items"
          :items-length="total"
          :loading="loading"
          :items-per-page-options="[10, 20, 50]"
          class="text-no-wrap"
          data-test="platform-extracts-table"
          @click:row="(_, { item }) => openDetail(item)"
        >
          <!-- the origin under the date, as on the Company page : the table fits beside the company card -->
          <template #item.requested_at="{ item }">
            <div class="font-weight-medium">
              {{ dateTime(item.requested_at) }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ t(`companyData.origins.${item.origin}`) }}
            </div>
          </template>
          <template #item.company="{ item }">
            <VBtn
              variant="text"
              size="small"
              class="px-1"
              :aria-label="t('platformExtracts.filters.byCompany', { name: item.company?.name })"
              @click.stop="filterByCompany(item)"
            >
              {{ item.company?.name || '—' }}
            </VBtn>
          </template>
          <template #item.state="{ item }">
            <AppStatusText
              :tone="tone(item)"
              :text="stateLabel(item)"
            />
          </template>
          <template #item.expires_at="{ item }">
            {{ item.available ? dateTime(item.expires_at) : '—' }}
          </template>
          <template #item.downloads="{ item }">
            {{ item.downloads.count }}
          </template>
          <template #item.actions="{ item }">
            <VBtn
              size="small"
              variant="text"
              :aria-label="t('companyData.detailOf', { date: dateTime(item.requested_at) })"
              @click.stop="openDetail(item)"
            >
              {{ t('companyData.details') }}
            </VBtn>
          </template>
          <template #no-data>
            <AppEmptyState
              icon="tabler-database-export"
              :title="t(filtered ? 'platformExtracts.empty.filtered' : 'platformExtracts.empty.title')"
              compact
            />
          </template>
        </VDataTableServer>
      </div>
    </VCard>

    <!-- detail -->
    <AppDrawer
      v-model="detailOpen"
      :title="t('companyData.detail.title')"
      :subtitle="detail ? [detail.company?.name, dateTime(detail.requested_at)].filter(Boolean).join(' · ') : ''"
      :width="480"
      data-test="platform-extracts-detail"
    >
      <div
        v-if="detailLoading"
        class="pa-6 text-center"
      >
        <VProgressCircular indeterminate />
      </div>
      <div
        v-else-if="detail"
        class="pa-6 d-flex flex-column gap-6"
      >
        <div>
          <AppStatusText
            :tone="tone(detail)"
            :text="stateLabel(detail)"
          />
          <p
            v-if="detail.reason"
            class="text-body-2 mt-2 mb-0"
          >
            {{ t(`companyData.reasons.${detail.reason}`) }}
          </p>
        </div>

        <VList
          density="compact"
          class="py-0"
        >
          <VListItem :title="t('companyData.detail.origin')">
            <template #append>
              <span class="text-body-2">{{ t(`companyData.origins.${detail.origin}`) }}</span>
            </template>
          </VListItem>
          <VListItem :title="t('companyData.detail.requestedBy')">
            <template #append>
              <span class="text-body-2">{{ detail.requested_by || '—' }}</span>
            </template>
          </VListItem>
          <VListItem
            v-if="detail.recipient"
            :title="t('companyData.detail.recipient')"
          >
            <template #append>
              <span class="text-body-2">{{ detail.recipient }}</span>
            </template>
          </VListItem>
          <VListItem :title="t('companyData.detail.generatedAt')">
            <template #append>
              <span class="text-body-2">{{ dateTime(detail.generated_at) }}</span>
            </template>
          </VListItem>
          <VListItem
            v-if="detail.available"
            :title="t('companyData.detail.expiresAt')"
          >
            <template #append>
              <span class="text-body-2">{{ dateTime(detail.expires_at) }}</span>
            </template>
          </VListItem>
          <VListItem :title="t('companyData.detail.size')">
            <template #append>
              <span class="text-body-2">{{ size(detail.size_bytes) }}</span>
            </template>
          </VListItem>
          <VListItem :title="t('companyData.detail.downloads')">
            <template #append>
              <span class="text-body-2">{{ detail.downloads.count }}</span>
            </template>
          </VListItem>
        </VList>

        <p class="text-body-2 text-medium-emphasis mb-0">
          {{ t('platformExtracts.noContent') }}
        </p>

        <div
          v-if="canDecide || ownRequest || canRevoke"
          class="d-flex flex-wrap gap-2"
        >
          <template v-if="canDecide">
            <VBtn
              color="primary"
              data-test="platform-extracts-approve"
              @click="confirm = { kind: 'approve' }"
            >
              {{ t('platformExtracts.approve.action') }}
            </VBtn>
            <VBtn
              variant="tonal"
              color="secondary"
              data-test="platform-extracts-reject"
              @click="confirm = { kind: 'reject' }"
            >
              {{ t('platformExtracts.reject.action') }}
            </VBtn>
          </template>
          <p
            v-else-if="ownRequest"
            class="text-body-2 text-medium-emphasis mb-0"
          >
            {{ t('platformExtracts.ownRequest') }}
          </p>
          <VBtn
            v-if="canRevoke"
            variant="outlined"
            color="error"
            prepend-icon="tabler-ban"
            data-test="platform-extracts-revoke"
            @click="confirm = { kind: 'revoke' }"
          >
            {{ t('companyData.revoke.action') }}
          </VBtn>
        </div>

        <div v-if="detail.history?.length">
          <h3 class="text-subtitle-1 mb-2">
            {{ t('platformExtracts.history.title') }}
          </h3>
          <VTimeline
            density="compact"
            side="end"
            truncate-line="both"
          >
            <VTimelineItem
              v-for="(a, i) in detail.history"
              :key="i"
              size="x-small"
              :dot-color="a.severity === 'critical' || refused(a) ? 'error' : 'primary'"
            >
              <div class="text-body-2">
                {{ historyLabel(a) }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ dateTime(a.at) }} · {{ actorLabel(a) }}
              </div>
            </VTimelineItem>
          </VTimeline>
        </div>
      </div>
    </AppDrawer>

    <!-- confirmation of an action -->
    <AppDialog
      :model-value="!!confirm"
      :title="confirm ? t(`platformExtracts.${confirm.kind}.title`) : ''"
      :subtitle="confirm ? t(`platformExtracts.${confirm.kind}.subtitle`) : ''"
      @update:model-value="v => { if (!v) confirm = null }"
    >
      <p
        v-if="confirm"
        class="text-body-1"
      >
        {{ t(`platformExtracts.${confirm.kind}.text`) }}
      </p>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          autofocus
          @click="confirm = null"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          v-if="confirm"
          :color="confirm.kind === 'approve' ? 'primary' : 'error'"
          :loading="!!busy"
          data-test="platform-extracts-confirm"
          @click="act"
        >
          {{ t(`platformExtracts.${confirm.kind}.confirm`) }}
        </VBtn>
      </template>
    </AppDialog>

    <!-- exceptional request (the existing ADR-846 procedure : a second operator approves) -->
    <AppDialog
      v-model="exOpen"
      :title="t('platformExtracts.exceptional.title')"
      :subtitle="t('platformExtracts.exceptional.subtitle')"
    >
      <div class="d-flex flex-column gap-4">
        <VAlert
          v-if="exOther.length"
          type="error"
          variant="tonal"
          role="alert"
          data-test="platform-extracts-exceptional-error"
        >
          {{ exOther.join(' ') }}
        </VAlert>
        <AppSelect
          v-model="exForm.recipient_user_id"
          :items="(exLife?.exceptional?.recipients || []).map(r => ({ value: r.id, title: `${r.name} · ${r.email}${r.owner ? ` (${t('platformExtracts.exceptional.owner')})` : ''}` }))"
          :label="t('platformLifecycle.exceptional.recipient')"
          :error-messages="exErrors.recipient_user_id"
          data-test="platform-extracts-exceptional-recipient"
        />
        <AppTextarea
          v-model="exForm.justification"
          data-test="platform-extracts-exceptional-justification"
          :label="t('platformLifecycle.exceptional.justification')"
          :hint="t('platformLifecycle.exceptional.justificationHint', { n: exLife?.exceptional?.min_justification_chars })"
          persistent-hint
          rows="3"
          :error-messages="exErrors.justification"
        />
        <AppTextarea
          v-model="exForm.authority_check"
          data-test="platform-extracts-exceptional-authority"
          :label="t('platformLifecycle.exceptional.authority')"
          :hint="t('platformLifecycle.exceptional.authorityHint')"
          persistent-hint
          rows="2"
          :error-messages="exErrors.authority_check"
        />
      </div>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          autofocus
          @click="exOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :loading="exBusy"
          data-test="platform-extracts-exceptional-submit"
          @click="requestExceptional"
        >
          {{ t('platformLifecycle.exceptional.submit') }}
        </VBtn>
      </template>
    </AppDialog>
  </div>
</template>

<style scoped>
.platform-extracts-scroll {
  overflow-x: auto;
}

.platform-extracts-scroll :deep(.v-table__wrapper) {
  overflow: visible;
}
</style>
