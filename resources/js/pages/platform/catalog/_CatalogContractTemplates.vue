<script setup>
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'

// W-CONTRACT-3B (ADR-650) — catalogue PLATFORM des modèles de contrat : liste filtrable, cycle de
// vie (brouillon/publié/archivé), rédaction dans l'éditeur documentaire Core pleine page (MF-5), aperçu
// PDF fidèle, et GOUVERNANCE JURIDIQUE distincte de la publication technique.
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'

// Sub-component — no definePage. MF-5 : the trade studio embeds it as the trade's contract library (its own models and the
// common ones, with the roles each serves and the other trades using a common one) — the canonical management place.
const props = defineProps({
  jobdomainKey: { type: String, default: null }, // in a trade's studio : that trade's models and the common ones
  usage: { type: Object, default: () => ({}) }, // template id → { roles: [labels], other_trades: [keys] }
  indexOnly: { type: Boolean, default: false }, // MF-5 : the former catalogue address — find a model, manage it in its trade's studio
})

const emit = defineEmits(['changed'])
const { t } = useI18n()


// MF-5 realtime : a template changed in another session → the list refreshes in place
useRealtimeSubscription('jobdomain.updated', () => load())

const { toast } = useAppToast()

const items = ref([])
const loading = ref(true)
const marketFilter = ref(null)
const typeFilter = ref(null)
const statusFilter = ref(null)

const statusOptions = [
  { title: t('contractTpl.status.draft'), value: 'draft' },
  { title: t('contractTpl.status.published'), value: 'published' },
  { title: t('contractTpl.status.archived'), value: 'archived' },
]

const legalOptions = [
// ADR-934.2 : « validated » is shown but never chosen here — it is the legal reviewer's decision (JobDomain › Contrats)
  { title: t('contractTpl.legal.example_unvalidated'), value: 'example_unvalidated' },
  { title: t('platformContract.legal.in_review'), value: 'in_review' },
  { title: t('platformContract.legal.validated'), value: 'validated' },
  { title: t('platformContract.legal.obsolete'), value: 'obsolete' },
]

const statusColor = s => ({ draft: 'warning', published: 'success', archived: 'secondary' }[s] || 'secondary')
const legalColor = s => ({ validated: 'success', in_review: 'info', example_unvalidated: 'warning', obsolete: 'secondary' }[s] || 'warning')

const load = async () => {
  loading.value = true
  try {
    const params = new URLSearchParams()
    if (marketFilter.value) params.set('market_key', marketFilter.value)
    if (typeFilter.value) params.set('contract_type', typeFilter.value)
    if (statusFilter.value) params.set('status', statusFilter.value)
    const res = await $platformApi(`/contract-templates${params.toString() ? `?${params}` : ''}`)

    items.value = (res.data ?? []).filter(x => !props.jobdomainKey || [props.jobdomainKey, null, undefined].includes(x.jobdomain_key))
  } finally { loading.value = false }
}

watch([marketFilter, typeFilter, statusFilter], load)

const trades = ref([])
const studioOf = key => trades.value.find(j => j.key === key)

onMounted(async () => {
  load()
  if (props.indexOnly)
    trades.value = (await $platformApi('/jobdomains').catch(() => ({ jobdomains: [] }))).jobdomains ?? []
})

const busyId = ref(null)

const act = async (fn, id, msg) => {
  busyId.value = id
  try { await fn(); toast(msg, 'success'); await load(); emit('changed') }
  catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { busyId.value = null }
}

const onPublish = tpl => act(() => $platformApi(`/contract-templates/${tpl.id}/publish`, { method: 'POST' }), tpl.id, t('contractTpl.published'))
const onArchive = tpl => act(() => $platformApi(`/contract-templates/${tpl.id}/archive`, { method: 'POST' }), tpl.id, t('contractTpl.archived'))
const onVersion = tpl => act(() => $platformApi(`/contract-templates/${tpl.id}/version`, { method: 'POST' }), tpl.id, t('contractTpl.versioned'))
const onLegalStatus = (tpl, status) => act(() => $platformApi(`/contract-templates/${tpl.id}/legal-status`, { method: 'POST', body: { legal_status: status } }), tpl.id, t('platformContract.legalUpdated'))

// ── Création ──
const createOpen = ref(false)
const createForm = ref({ name: '', contract_type: '', market_key: '', jurisdiction: '', scope: 'trade' })
const creating = ref(false)

const createTpl = async () => {
  creating.value = true
  try {
    const { scope, ...body } = createForm.value
    const t2 = await $platformApi('/contract-templates', { method: 'POST', body: { ...body, jobdomain_key: props.jobdomainKey && scope === 'trade' ? props.jobdomainKey : null } })

    createOpen.value = false
    createForm.value = { name: '', contract_type: '', market_key: '', jurisdiction: '', scope: 'trade' }
    emit('changed')
    await load()
    openEdit(t2)
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { creating.value = false }
}

// MF-5 — a template is written in the ONE Core template screen, full page (the drawer is gone)
const router = useRouter()
const route = useRoute()


// MF-5 : duplicate to adapt → the editor opens on the copy (a new model, draft, serving nothing until associated)
const onDuplicate = async tpl => {
  busyId.value = tpl.id
  try {
    const copy = await $platformApi(`/contract-templates/${tpl.id}/duplicate`, { method: 'POST' })

    toast(t('contractTpl.duplicated'), 'success')
    router.push({ path: `/platform/contract-templates/${copy.id}`, query: { from: route.fullPath } })
  }
  catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { busyId.value = null }
}

const openEdit = tpl => router.push({ path: `/platform/contract-templates/${tpl.id}`, query: { from: route.fullPath } })
</script>

<template>
  <div>
    <!-- M-C.3 : a Catalog tab, next to the job domains (was its own menu entry) — the hub carries the page header -->
    <div class="d-flex flex-wrap align-center gap-4 mb-4">
      <p class="text-body-2 text-medium-emphasis mb-0 flex-grow-1">
        {{ jobdomainKey ? '' : t('platformContract.subtitle') }}
      </p>
      <VBtn
        v-if="!indexOnly"
        v-platform-can="'manage_jobdomains'"
        color="primary"
        prepend-icon="tabler-plus"
        @click="createOpen = true"
      >
        {{ t('platformContract.create') }}
      </VBtn>
    </div>

    <VAlert
      v-if="indexOnly"
      type="info"
      variant="tonal"
      class="mb-4"
      data-test="contract-tpl-moved"
    >
      {{ t('contractTpl.moved') }}
    </VAlert>
    <VAlert
      v-if="!jobdomainKey && !indexOnly"
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4"
    >
      {{ t('platformContract.governanceNote') }}
    </VAlert>

    <!-- in a trade's studio : the list alone (no nested card, no filter for a handful of models) -->
    <component
      :is="jobdomainKey ? 'div' : 'VCard'"
      :class="{ 'border rounded': jobdomainKey }"
    >
      <VCardText v-if="!jobdomainKey">
        <VRow>
          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <AppTextField
              v-model="marketFilter"
              :placeholder="t('contractTpl.col.name') && 'Market'"
              clearable
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <AppTextField
              v-model="typeFilter"
              :placeholder="t('contractTpl.col.type')"
              clearable
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <AppSelect
              v-model="statusFilter"
              :items="statusOptions"
              :placeholder="t('contractTpl.col.status')"
              clearable
              density="compact"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider v-if="!jobdomainKey" />
      <VCardText
        v-if="loading"
        class="text-center py-8"
      >
        <VProgressCircular
          indeterminate
          color="primary"
        />
      </VCardText>
      <!-- one row per model (no wide table) : what it is, where it serves, its state, its actions -->
      <div v-else>
        <div
          v-for="(tpl, i) in items"
          :key="tpl.id"
          class="d-flex flex-wrap align-center gap-3 px-4 py-3"
          :class="{ 'border-t': i }"
          :data-test="`contract-tpl-${tpl.id}`"
        >
          <div
            class="flex-grow-1"
            style="flex-basis: 0; min-inline-size: 240px;"
          >
            <div class="font-weight-medium">
              {{ tpl.name }}
              <VChip
                v-if="jobdomainKey && !tpl.jobdomain_key"
                size="x-small"
                label
                variant="tonal"
                color="info"
                class="ms-1"
              >
                {{ t('contractTpl.common') }}
              </VChip>
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ [tpl.contract_types?.length ? tpl.contract_types.map(x => x.toUpperCase()).join(', ') : tpl.contract_type, tpl.market_key, `v${tpl.version}`].filter(Boolean).join(' · ') }}
            </div>
            <div
              v-if="jobdomainKey"
              class="text-body-2"
            >
              {{ (usage[tpl.id]?.roles || []).length ? t('contractTpl.serves', { list: usage[tpl.id].roles.join(', ') }) : t('contractTpl.servesNone') }}
              <span
                v-if="(usage[tpl.id]?.other_trades || []).length"
                class="text-warning"
              > · {{ t('contractTpl.otherTrades', { n: usage[tpl.id].other_trades.length }) }}</span>
            </div>
          </div>
          <div class="d-flex flex-wrap align-center justify-end gap-2 ms-auto">
            <VChip
              :color="statusColor(tpl.status)"
              size="small"
              label
              variant="tonal"
            >
              {{ t('contractTpl.status.' + tpl.status, tpl.status) }}
            </VChip>
            <template v-if="indexOnly">
              <VChip
                size="small"
                label
                variant="tonal"
              >
                {{ t('platformContract.legal.' + tpl.legal_status, tpl.legal_status) }}
              </VChip>
              <VBtn
                v-if="studioOf(tpl.jobdomain_key)"
                size="small"
                variant="tonal"
                append-icon="tabler-arrow-right"
                :to="`/platform/jobdomains/${studioOf(tpl.jobdomain_key).id}/roles`"
              >
                {{ t('contractTpl.openStudio', { trade: studioOf(tpl.jobdomain_key).label }) }}
              </VBtn>
              <template v-else-if="!tpl.jobdomain_key">
                <VBtn
                  v-for="k in [...new Set((tpl.serves || []).map(s => s.split(':')[0]))].filter(studioOf)"
                  :key="k"
                  size="small"
                  variant="text"
                  :to="`/platform/jobdomains/${studioOf(k).id}/roles`"
                >
                  {{ studioOf(k).label }}
                </VBtn>
                <span
                  v-if="!(tpl.serves || []).length"
                  class="text-body-2 text-medium-emphasis"
                >{{ t('contractTpl.commonUnused') }}</span>
              </template>
            </template>
            <AppSelect
              v-else
              v-platform-can:disable="'manage_jobdomains'"
              :model-value="tpl.legal_status"
              :items="legalOptions.map(o => ({ ...o, props: { disabled: o.value === 'validated' } }))"
              density="compact"
              hide-details
              :aria-label="t('platformContract.legalCol')"
              style="inline-size: 190px;"
              @update:model-value="s => onLegalStatus(tpl, s)"
            />
            <div
              v-if="!indexOnly"
              class="d-flex gap-1"
            >
              <VBtn
                v-if="tpl.status === 'draft'"
                v-platform-can="'manage_jobdomains'"
                size="small"
                variant="tonal"
                prepend-icon="tabler-edit"
                @click="openEdit(tpl)"
              >
                {{ t('common.edit') }}
              </VBtn>
              <VBtn
                v-if="tpl.status === 'draft'"
                v-platform-can="'manage_jobdomains'"
                size="small"
                color="success"
                variant="tonal"
                :loading="busyId === tpl.id"
                @click="onPublish(tpl)"
              >
                {{ t('contractTpl.publish') }}
              </VBtn>
              <VBtn
                v-if="tpl.status === 'published'"
                v-platform-can="'manage_jobdomains'"
                size="small"
                variant="tonal"
                prepend-icon="tabler-versions"
                :loading="busyId === tpl.id"
                @click="onVersion(tpl)"
              >
                {{ t('contractTpl.newVersion') }}
              </VBtn>
              <VBtn
                v-platform-can="'manage_jobdomains'"
                size="small"
                variant="text"
                prepend-icon="tabler-copy"
                :loading="busyId === tpl.id"
                :data-test="`contract-tpl-duplicate-${tpl.id}`"
                @click="onDuplicate(tpl)"
              >
                {{ t('contractTpl.duplicate') }}
              </VBtn>
              <VBtn
                v-if="tpl.status !== 'archived'"
                v-platform-can="'manage_jobdomains'"
                size="small"
                variant="text"
                color="error"
                :loading="busyId === tpl.id"
                @click="onArchive(tpl)"
              >
                {{ t('contractTpl.archive') }}
              </VBtn>
            </div>
          </div>
        </div>
      </div>
      <div
        v-if="!loading && !items.length"
        class="text-center text-disabled py-8"
      >
        {{ t('contractTpl.empty') }}
      </div>
    </component>

    <!-- Création -->
    <VDialog
      v-model="createOpen"
      max-width="480"
    >
      <VCard>
        <VCardItem><VCardTitle>{{ t('platformContract.create') }}</VCardTitle></VCardItem>
        <VCardText>
          <AppTextField
            v-model="createForm.name"
            :label="t('contractTpl.col.name')"
            class="mb-3"
          />
          <VRadioGroup
            v-if="jobdomainKey"
            v-model="createForm.scope"
            inline
            class="mb-2"
          >
            <VRadio
              value="trade"
              :label="t('contractTpl.scope.trade')"
            />
            <VRadio
              value="common"
              :label="t('contractTpl.scope.common')"
            />
          </VRadioGroup>
          <AppTextField
            v-model="createForm.contract_type"
            :label="t('contractTpl.col.type')"
            class="mb-3"
          />
          <AppTextField
            v-model="createForm.market_key"
            label="Market"
            class="mb-3"
          />
          <AppTextField
            v-model="createForm.jurisdiction"
            :label="t('platformContract.jurisdiction')"
          />
        </VCardText>
        <VCardText class="d-flex justify-end gap-3 pt-0">
          <VBtn
            variant="outlined"
            color="secondary"
            @click="createOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            v-platform-can="'manage_jobdomains'"
            color="primary"
            :loading="creating"
            :disabled="!createForm.name"
            @click="createTpl"
          >
            {{ t('common.create') }}
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- Éditeur (partagé avec la Company) -->
  </div>
</template>
