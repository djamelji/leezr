<script setup>
import AppDialog from '@/components/app/AppDialog.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'
import { useCatalogText } from '@/composables/useCatalogText'
import { useCompanyPermissionContext } from '@/composables/useCompanyPermissionContext'
import { useAuthStore } from '@/core/stores/auth'
import { useExtractDownload } from '@/modules/company/data/useExtractDownload'
import { $api } from '@/utils/api'

// ADR-982 (P2-a) — « Company data » : one page to request an extraction, follow requests, read a request's detail and
// download an archive delivered to oneself. Server : the P2 contract (GET /company/data-extracts[/{id}], version 1), its
// additive actions (POST /company/data-extracts, …/{id}/revoke) and the existing native download. Who sees what is
// decided by the server alone (owner, data_extract.request, data_extract.supervise, exceptional recipient) : the page is
// not guarded by a permission, a person with nothing to see is told so. Nothing here deletes data.
// no « structure » surface : an exceptional recipient is often an operational member (ADR-846) — the server decides
definePage({ meta: { navActiveLink: 'company-settings' } })

const { t, te, locale } = useI18n()
const { can } = useCompanyPermissionContext()
const auth = useAuthStore()

// ADR-846 : suspended, the owner only ; P4-a : once the recovery window is over, no new extraction (the archives requested stay)
const canRequest = computed(() => can('data_extract.request') && !auth.isContractClosed && (!auth.isCompanySuspended || auth.isOwner))

const items = ref([])
const meta = ref({ 'page': 1, 'per_page': 20, 'total': 0 })
const options = ref({ page: 1, itemsPerPage: 20 })
const loading = ref(true)
const loadError = ref(false)
const message = ref(null)
let poll = null

const IN_PROGRESS = ['queued', 'waiting_lock', 'recovery_scheduled', 'generating']
const TONE = { ready: 'success', partial: 'warning', failed: 'error', rejected: 'error', 'awaiting_approval': 'info', revoked: 'secondary', expired: 'secondary', 'regeneration_required': 'warning' }

// what the person can do with it : a prepared archive that is damaged or no longer verifiable is not « ready » (the
// contract keeps the lifecycle state and says why nothing can be downloaded in reason)
const UNUSABLE = { 'archive_damaged': 'damaged', 'integrity_unverifiable': 'unverifiable' }

// ADR-982 : the server's answer for THIS person — an archive to be redone (built before today's rules) or no longer
// theirs to receive (their permissions changed) is said so, never left « ready » without a download
const PERSONAL = { 'regeneration_required': 'regeneration_required', 'exposure_withdrawn': 'not_for_you' }
const personal = item => (item.access?.result === 'refused' ? PERSONAL[item.access.reason] : undefined)
const shown = item => (UNUSABLE[item.reason] ?? personal(item) ?? (IN_PROGRESS.includes(item.state) ? 'preparing' : item.state))
const tone = item => ({ damaged: 'error', unverifiable: 'warning', 'regeneration_required': 'warning', 'not_for_you': 'secondary' })[shown(item)] ?? TONE[item.state] ?? (IN_PROGRESS.includes(item.state) ? 'info' : 'secondary')
const reasonOf = item => item.reason ?? personal(item) ?? null
const stateLabel = item => t(`companyData.states.${shown(item)}`)

const dateTime = d => (d ? new Date(d).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : '—')
const date = d => (d ? new Date(d).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '—')
const size = b => (b ? (b > 1048576 ? `${(b / 1048576).toFixed(1)} ${t('companyData.units.mb')}` : `${Math.max(1, Math.round(b / 1024))} ${t('companyData.units.kb')}`) : '—')

const headers = computed(() => [
  { title: t('companyData.columns.requestedAt'), key: 'requested_at', sortable: false },
  { title: t('companyData.columns.requestedBy'), key: 'requested_by', sortable: false },
  { title: t('companyData.columns.state'), key: 'state', sortable: false },
  { title: t('companyData.columns.expiresAt'), key: 'expires_at', sortable: false },
  { title: t('companyData.columns.actions'), key: 'actions', sortable: false, align: 'end' },
])

const inProgress = computed(() => items.value.find(i => IN_PROGRESS.includes(i.state)) ?? null)

const schedule = () => {
  clearTimeout(poll)

  // a preparation runs in the background : follow it, but never while the page is hidden (caught up on return)
  if (items.value.some(i => IN_PROGRESS.includes(i.state)) && document.visibilityState === 'visible')
    poll = setTimeout(load, 5000)
}

async function load() {
  try {
    const res = await $api('/company/data-extracts', { query: { 'page': options.value.page, 'per_page': options.value.itemsPerPage } })

    items.value = res?.data ?? []
    meta.value = res?.meta ?? meta.value
    loadError.value = false
  }
  catch { loadError.value = true }
  finally { loading.value = false }
  schedule()
}

const onVisibility = () => { if (document.visibilityState === 'visible') load() }

onMounted(() => document.addEventListener('visibilitychange', onVisibility))
onBeforeUnmount(() => {
  clearTimeout(poll)
  document.removeEventListener('visibilitychange', onVisibility)
})
watch(options, load, { deep: true, immediate: true })

// ── the one place every outcome is said (announced by role=status / role=alert) ──
const notify = m => { message.value = m }

const dl = useExtractDownload({ onMessage: notify, onSettled: () => { load(); if (detail.value) openDetail(detail.value) } })

// ── request : complete or personalised (P2-c), then a summary, then the identity ──
const { moduleName } = useCatalogText()
const requestOpen = ref(false)
const requesting = ref(false)
const requestError = ref('')
const step = ref('choose') // choose | summary
const mode = ref('complete') // complete | custom
const choices = ref([]) // GET /company/data-extracts/options
const choicesLoading = ref(false)
const chosen = ref([])

const GROUPS = ['active', 'inactive']
const grouped = computed(() => GROUPS.map(state => ({ state, items: choices.value.filter(m => m.state === state) })).filter(g => g.items.length))
const notOffered = computed(() => choices.value.filter(m => m.state === 'never_used'))
const chosenNames = computed(() => chosen.value.map(k => moduleName(k)).sort((a, b) => a.localeCompare(b, locale.value)))

async function openRequest() {
  requestError.value = ''
  step.value = 'choose'
  mode.value = 'complete'
  chosen.value = []
  requestOpen.value = true
  choicesLoading.value = true
  try { choices.value = (await $api('/company/data-extracts/options'))?.data ?? [] }
  catch { choices.value = [] }
  finally { choicesLoading.value = false }
}

const canContinue = computed(() => mode.value === 'complete' || chosen.value.length > 0)

// P3-c — « Extraire les données » from feature management opens the SAME personalised request, that module chosen
// (only if it is offered to this person : the exposure policy decides, as always)
const route = useRoute()

onMounted(async () => {
  const key = typeof route.query.extract === 'string' ? route.query.extract : ''
  if (!key) return
  await openRequest()

  const choice = choices.value.find(m => m.key === key)

  if (choice) {
    mode.value = 'custom' // shown in the list : chosen if available to this person, otherwise marked unavailable
    chosen.value = choice.selectable ? [key] : []
  }
})

async function submitRequest() {
  requesting.value = true
  requestError.value = ''
  try {
    await $api('/company/data-extracts', { method: 'POST', _silent403: true, body: mode.value === 'custom' ? { modules: chosen.value } : {} })
    requestOpen.value = false
    notify({ type: 'success', text: t('companyData.request.recorded') })
    options.value = { ...options.value, page: 1 }
    await load()
  }
  catch (e) {
    const status = e?.status ?? e?.response?.status

    if (e?.data?.reason === 'step_up_required') {
      requestOpen.value = false
      await dl.requireStepUp(submitRequest)

      return
    }
    requestError.value = status === 429 ? t('companyData.request.tooMany') : (Object.values(e?.data?.errors || {}).flat()[0] || e?.data?.message || t('companyData.genericError'))
    requestOpen.value = true
  }
  finally { requesting.value = false }
}

// ── detail ──
const detailOpen = ref(false)
const detail = ref(null)
const detailLoading = ref(false)

async function openDetail(item) {
  detailOpen.value = true
  detailLoading.value = !detail.value || detail.value.id !== item.id
  try { detail.value = (await $api(`/company/data-extracts/${item.id}`))?.data ?? null }
  catch { detail.value = null; notify({ type: 'error', text: t('companyData.genericError') }) }
  finally { detailLoading.value = false }
}

// a business name, never a path : the categories the closure tab already names, a neutral word otherwise
const missingLabel = m => (te(`companyClosure.export.missing.${m.part}`) ? t(`companyClosure.export.missing.${m.part}`) : t('companyData.detail.otherData'))
  + (m.count ? ` (${m.count})` : '')

const dataVolumes = computed(() => (detail.value?.volumes ?? []).filter(v => v.role === 'data'))
const multiVolume = computed(() => (detail.value?.volumes ?? []).length > 1)

// ── withdrawal (owner, supervisor) ──
const revokeTarget = ref(null)
const revoking = ref(false)

async function confirmRevoke() {
  revoking.value = true
  try {
    await $api(`/company/data-extracts/${revokeTarget.value.id}/revoke`, { method: 'POST' })
    notify({ type: 'success', text: t('companyData.revoke.done') })
    revokeTarget.value = null
    await load()
    if (detail.value)
      await openDetail(detail.value)
  }
  catch (e) { notify({ type: 'error', text: e?.data?.message || t('companyData.genericError') }) }
  finally { revoking.value = false }
}
</script>

<template>
  <div>
    <AppPageHeader
      :title="t('companyData.title')"
      :description="t('companyData.description')"
      :eyebrow="t('companyData.eyebrow')"
    >
      <template #actions>
        <VBtn
          v-if="canRequest"
          prepend-icon="tabler-database-export"
          data-test="company-data-request"
          :disabled="!!inProgress"
          @click="openRequest"
        >
          {{ t('companyData.request.action') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <VAlert
      v-if="message"
      :type="message.type"
      variant="tonal"
      class="mb-4"
      closable
      :role="message.type === 'error' ? 'alert' : 'status'"
      data-test="company-data-message"
      @click:close="message = null"
    >
      {{ message.text }}
    </VAlert>

    <VAlert
      v-if="inProgress"
      type="info"
      variant="tonal"
      class="mb-4"
      role="status"
      data-test="company-data-in-progress"
    >
      {{ t('companyData.inProgress', { date: dateTime(inProgress.requested_at) }) }}
    </VAlert>

    <VCard>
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
        :aria-label="t('companyData.tableLabel')"
        tabindex="0"
        class="company-data-scroll"
      >
        <VDataTableServer
          v-model:options="options"
          :headers="headers"
          :items="items"
          :items-length="meta.total"
          :loading="loading"
          :items-per-page-options="[10, 20, 50]"
          class="text-no-wrap"
          data-test="company-data-table"
          @click:row="(_, { item }) => openDetail(item)"
        >
          <template #item.requested_at="{ item }">
            <span class="font-weight-medium">{{ dateTime(item.requested_at) }}</span>
            <div
              v-if="item.origin === 'platform_exceptional'"
              class="text-caption text-medium-emphasis"
            >
              {{ t('companyData.origins.platform_exceptional') }}
            </div>
          </template>
          <template #item.requested_by="{ item }">
            {{ item.origin === 'platform_exceptional' ? (item.recipient || '—') : (item.requested_by || '—') }}
          </template>
          <template #item.state="{ item }">
            <AppStatusText
              :tone="tone(item)"
              :text="stateLabel(item)"
            />
          </template>
          <template #item.expires_at="{ item }">
            {{ item.available ? date(item.expires_at) : '—' }}
          </template>
          <template #item.actions="{ item }">
            <div class="d-flex justify-end gap-1">
              <VBtn
                v-if="item.actions.includes('download') && item.volumes.length <= 1"
                size="small"
                variant="tonal"
                prepend-icon="tabler-download"
                :loading="dl.downloading.value === `${item.id}-`"
                :data-test="`company-data-download-${item.id}`"
                @click.stop="dl.download(item)"
              >
                {{ t('companyData.download') }}
              </VBtn>
              <VBtn
                size="small"
                variant="text"
                :aria-label="t('companyData.detailOf', { date: dateTime(item.requested_at) })"
                @click.stop="openDetail(item)"
              >
                {{ t('companyData.details') }}
              </VBtn>
            </div>
          </template>
          <template #no-data>
            <AppEmptyState
              icon="tabler-database-export"
              :title="t(canRequest ? 'companyData.empty.title' : 'companyData.empty.titleNoRight')"
              :text="t(canRequest ? 'companyData.empty.text' : 'companyData.empty.textNoRight')"
              compact
            />
          </template>
        </VDataTableServer>
      </div>
    </VCard>

    <!-- request -->
    <AppDialog
      v-model="requestOpen"
      :title="t('companyData.request.title')"
      :subtitle="t(step === 'choose' ? 'companyData.request.subtitle' : 'companyData.request.summaryTitle')"
    >
      <template v-if="step === 'choose'">
        <p class="text-body-1 mb-4">
          {{ t(auth.isOwner ? 'companyData.request.scopeOwner' : 'companyData.request.scopeMember') }}
        </p>
        <VRadioGroup
          v-model="mode"
          :aria-label="t('companyData.request.modeLabel')"
          class="mb-2"
        >
          <VRadio
            value="complete"
            :label="t('companyData.request.complete')"
            data-test="company-data-mode-complete"
          />
          <VRadio
            value="custom"
            :label="t('companyData.request.custom')"
            data-test="company-data-mode-custom"
          />
        </VRadioGroup>

        <div
          v-if="mode === 'custom'"
          class="ps-2"
          data-test="company-data-modules"
        >
          <div
            v-if="choicesLoading"
            class="text-center py-4"
          >
            <VProgressCircular indeterminate />
          </div>
          <template v-else>
            <fieldset
              v-for="g in grouped"
              :key="g.state"
              class="border-0 pa-0 mb-3"
            >
              <legend class="text-subtitle-2 mb-1">
                {{ t(`companyData.request.groups.${g.state}`) }}
              </legend>
              <VCheckbox
                v-for="m in g.items"
                :key="m.key"
                v-model="chosen"
                :value="m.key"
                :disabled="!m.selectable"
                density="compact"
                hide-details
                :data-test="`company-data-module-${m.key}`"
              >
                <template #label>
                  <span>{{ moduleName(m.key) }}</span>
                  <span
                    v-if="!m.selectable"
                    class="text-caption text-medium-emphasis ms-2"
                  >{{ t('companyData.request.unavailable') }}</span>
                </template>
              </VCheckbox>
            </fieldset>
            <p
              v-if="notOffered.length"
              class="text-caption text-medium-emphasis mb-0"
            >
              {{ t('companyData.request.neverUsed', { modules: notOffered.map(m => moduleName(m.key)).join(', ') }) }}
            </p>
          </template>
        </div>
      </template>

      <template v-else>
        <p class="text-body-1 mb-2">
          {{ mode === 'complete' ? t('companyData.request.summaryComplete') : t('companyData.request.summaryCustom', { modules: chosenNames.join(', ') }) }}
        </p>
        <ul class="text-body-2 text-medium-emphasis mb-3 ps-4">
          <li>{{ t(auth.isOwner ? 'companyData.request.summaryRightsOwner' : 'companyData.request.summaryRightsMember') }}</li>
          <li>{{ t('companyData.request.howReady') }}</li>
          <li>{{ t('companyData.request.howKept') }}</li>
          <li>{{ t('companyData.request.howIdentity') }}</li>
        </ul>
      </template>

      <VAlert
        v-if="requestError"
        type="error"
        variant="tonal"
        role="alert"
        data-test="company-data-request-error"
      >
        {{ requestError }}
      </VAlert>
      <template #actions>
        <VBtn
          v-if="step === 'summary'"
          variant="text"
          @click="step = 'choose'"
        >
          {{ t('companyData.request.back') }}
        </VBtn>
        <VBtn
          variant="tonal"
          color="secondary"
          autofocus
          @click="requestOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          v-if="step === 'choose'"
          :disabled="!canContinue"
          data-test="company-data-request-next"
          @click="step = 'summary'"
        >
          {{ t('companyData.request.next') }}
        </VBtn>
        <VBtn
          v-else
          :loading="requesting"
          data-test="company-data-request-confirm"
          @click="submitRequest"
        >
          {{ t('companyData.request.confirm') }}
        </VBtn>
      </template>
    </AppDialog>

    <!-- identity confirmation (download, request) -->
    <AppDialog
      v-model="dl.stepUpOpen.value"
      :title="t('companyData.stepUp.title')"
      :subtitle="t(dl.stepUpFactor.value === 'totp' ? 'companyData.stepUp.totp' : 'companyData.stepUp.password')"
    >
      <form
        id="company-data-step-up"
        @submit.prevent="dl.confirmStepUp"
      >
        <AppTextField
          v-if="dl.stepUpFactor.value === 'totp'"
          v-model="dl.stepUpSecret.value"
          data-test="company-data-step-up-secret"
          :label="t('companyData.stepUp.codeLabel')"
          inputmode="numeric"
          autocomplete="one-time-code"
          autofocus
          :error-messages="dl.stepUpError.value ? [dl.stepUpError.value] : []"
          @keydown.enter.exact.prevent="dl.confirmStepUp"
        />
        <AppTextField
          v-else
          v-model="dl.stepUpSecret.value"
          data-test="company-data-step-up-secret"
          type="password"
          :label="t('companyData.stepUp.passwordLabel')"
          autocomplete="current-password"
          autofocus
          :error-messages="dl.stepUpError.value ? [dl.stepUpError.value] : []"
          @keydown.enter.exact.prevent="dl.confirmStepUp"
        />
      </form>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          @click="dl.stepUpOpen.value = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          type="submit"
          form="company-data-step-up"
          :loading="dl.steppingUp.value"
          :disabled="!dl.stepUpSecret.value"
          data-test="company-data-step-up-confirm"
        >
          {{ t('companyData.stepUp.confirm') }}
        </VBtn>
      </template>
    </AppDialog>

    <!-- withdrawal -->
    <AppDialog
      :model-value="!!revokeTarget"
      :title="t('companyData.revoke.title')"
      :subtitle="t('companyData.revoke.subtitle')"
      @update:model-value="v => { if (!v) revokeTarget = null }"
    >
      <p class="text-body-1">
        {{ t('companyData.revoke.text') }}
      </p>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          autofocus
          @click="revokeTarget = null"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          :loading="revoking"
          data-test="company-data-revoke-confirm"
          @click="confirmRevoke"
        >
          {{ t('companyData.revoke.confirm') }}
        </VBtn>
      </template>
    </AppDialog>

    <!-- detail -->
    <AppDrawer
      v-model="detailOpen"
      :title="t('companyData.detail.title')"
      :subtitle="detail ? dateTime(detail.requested_at) : ''"
      :width="480"
      data-test="company-data-detail"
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
        <AppStatusText
          :tone="tone(detail)"
          :text="stateLabel(detail)"
        />
        <p
          v-if="reasonOf(detail)"
          class="text-body-2 mb-0"
          data-test="company-data-detail-reason"
        >
          {{ t(`companyData.reasons.${reasonOf(detail)}`) }}
        </p>

        <VList
          density="compact"
          class="py-0"
        >
          <VListItem :title="t('companyData.detail.origin')">
            <template #append>
              <span class="text-body-2">{{ t(`companyData.origins.${detail.origin}`) }}</span>
            </template>
          </VListItem>
          <VListItem :title="t('companyData.detail.content')">
            <template #append>
              <span class="text-body-2 text-end">{{ detail.selection?.modules?.length ? t('companyData.detail.contentCustom', { modules: detail.selection.modules.map(k => moduleName(k)).sort((a, b) => a.localeCompare(b, locale)).join(', ') }) : t('companyData.detail.contentComplete') }}</span>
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

        <div v-if="!detail.datasets.restricted && detail.datasets.missing.length">
          <h3 class="text-subtitle-1 mb-2">
            {{ t('companyData.detail.missingTitle') }}
          </h3>
          <ul class="text-body-2 ps-4">
            <li
              v-for="m in detail.datasets.missing"
              :key="m.part"
            >
              {{ missingLabel(m) }}
            </li>
          </ul>
        </div>
        <p
          v-else-if="detail.datasets.restricted"
          class="text-body-2 text-medium-emphasis mb-0"
        >
          {{ t('companyData.detail.restricted') }}
        </p>

        <div v-if="detail.actions.includes('download')">
          <h3 class="text-subtitle-1 mb-2">
            {{ t('companyData.detail.downloadTitle') }}
          </h3>
          <p class="text-body-2 text-medium-emphasis">
            {{ t(multiVolume ? 'companyData.detail.downloadMulti' : 'companyData.detail.downloadOne') }}
          </p>
          <div class="d-flex flex-wrap gap-2">
            <template v-if="multiVolume">
              <VBtn
                v-for="v in dataVolumes"
                :key="v.volume"
                variant="tonal"
                size="small"
                prepend-icon="tabler-download"
                :loading="dl.downloading.value === `${detail.id}-${v.volume}`"
                :data-test="`company-data-volume-${v.volume}`"
                @click="dl.download(detail, v.volume)"
              >
                {{ t('companyData.detail.volume', { n: v.volume, size: size(v.size_bytes) }) }}
              </VBtn>
              <VBtn
                variant="text"
                size="small"
                prepend-icon="tabler-list-check"
                :loading="dl.downloading.value === `${detail.id}-index`"
                data-test="company-data-volume-index"
                @click="dl.download(detail, 'index')"
              >
                {{ t('companyData.detail.index') }}
              </VBtn>
            </template>
            <VBtn
              v-else
              prepend-icon="tabler-download"
              :loading="dl.downloading.value === `${detail.id}-`"
              data-test="company-data-detail-download"
              @click="dl.download(detail)"
            >
              {{ t('companyData.download') }}
            </VBtn>
          </div>
          <p class="text-caption text-medium-emphasis mt-2 mb-0">
            {{ t('companyData.detail.downloadNote') }}
          </p>
        </div>

        <VBtn
          v-if="detail.actions.includes('revoke')"
          variant="outlined"
          color="error"
          prepend-icon="tabler-ban"
          data-test="company-data-revoke"
          @click="revokeTarget = detail"
        >
          {{ t('companyData.revoke.action') }}
        </VBtn>

        <VExpansionPanels
          v-if="detail.volumes.length"
          variant="accordion"
        >
          <VExpansionPanel :title="t('companyData.detail.technical')">
            <VExpansionPanelText>
              <p class="text-body-2 text-medium-emphasis">
                {{ t('companyData.detail.technicalHint') }}
              </p>
              <dl class="text-caption">
                <template
                  v-for="v in detail.volumes"
                  :key="v.volume"
                >
                  <dt class="font-weight-medium">
                    {{ v.role === 'index' ? t('companyData.detail.index') : t('companyData.detail.volume', { n: v.volume, size: size(v.size_bytes) }) }}
                  </dt>
                  <dd class="mb-2 text-break">
                    SHA-256 {{ v.sha256 }}
                  </dd>
                </template>
              </dl>
            </VExpansionPanelText>
          </VExpansionPanel>
        </VExpansionPanels>
      </div>
    </AppDrawer>
  </div>
</template>

<style scoped>
/* the labelled, focusable region is the one that scrolls on a narrow screen (keyboard users scroll it with the arrows) */
.company-data-scroll {
  overflow-x: auto;
}

.company-data-scroll :deep(.v-table__wrapper) {
  overflow: visible;
}
</style>
