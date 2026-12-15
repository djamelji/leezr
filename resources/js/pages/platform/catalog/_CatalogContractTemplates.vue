<script setup>
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
// W-CONTRACT-3B (ADR-650) — catalogue PLATFORM des modèles de contrat : liste filtrable, cycle de
// vie (brouillon/publié/archivé), éditeur Tiptap partagé avec la Company (_ContractEditor), aperçu
// PDF fidèle, et GOUVERNANCE JURIDIQUE distincte de la publication technique.
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import ContractEditor from '@/pages/company/workforce/contract/_ContractEditor.vue'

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
const variables = ref([])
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
  variables.value = (await $platformApi('/contract-templates/variables').catch(() => ({ data: [] }))).data ?? []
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

// ── Édition (Tiptap + aperçu PDF) ──
const editOpen = ref(false)
const editTpl = ref(null)
const editForm = ref({ name: '', body_html: '', contract_type: '', market_key: '', jurisdiction: '' })
const editSaving = ref(false)
const editorRef = ref()
const openEdit = async tpl => {
  const full = await $platformApi(`/contract-templates/${tpl.id}`)
  editTpl.value = full
  editForm.value = { name: full.name, body_html: full.body_html || '', contract_type: full.contract_type || '', market_key: full.market_key || '', jurisdiction: full.jurisdiction || '' }
  editOpen.value = true
}
const insertVar = key => editorRef.value?.insertAtCursor(`{{ ${key} }}`)
const variablesByCategory = computed(() => {
  const g = {}
  for (const v of variables.value) (g[(v.key || '').split('.')[0] || 'autre'] ||= []).push(v)

  return g
})
const previewing = ref(false)
const previewPdf = async () => {
  previewing.value = true
  try {
    const blob = await $platformApi('/contract-templates/preview-pdf', { method: 'POST', body: { template_id: editTpl.value.id, body_html: editForm.value.body_html }, responseType: 'blob' })
    const url = URL.createObjectURL(blob)

    window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 20000)
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { previewing.value = false }
}
const saveEdit = async () => {
  editSaving.value = true
  try {
    await $platformApi(`/contract-templates/${editTpl.value.id}`, { method: 'PUT', body: editForm.value })
    toast(t('common.saved'), 'success')
    editOpen.value = false
    await load()
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { editSaving.value = false }
}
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
    <component :is="jobdomainKey ? 'div' : 'VCard'" :class="{ 'border rounded': jobdomainKey }">
      <VCardText v-if="!jobdomainKey">
        <VRow>
          <VCol cols="12" sm="4" md="3">
            <AppTextField
              v-model="marketFilter"
              :placeholder="t('contractTpl.col.name') && 'Market'"
              clearable
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4" md="3">
            <AppTextField
              v-model="typeFilter"
              :placeholder="t('contractTpl.col.type')"
              clearable
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4" md="3">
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
      <VCardText v-if="loading" class="text-center py-8">
        <VProgressCircular indeterminate color="primary" />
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
          <div class="flex-grow-1" style="flex-basis: 0; min-inline-size: 240px;">
            <div class="font-weight-medium">
              {{ tpl.name }}
              <VChip v-if="jobdomainKey && !tpl.jobdomain_key" size="x-small" label variant="tonal" color="info" class="ms-1">{{ t('contractTpl.common') }}</VChip>
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ [tpl.contract_types?.length ? tpl.contract_types.map(x => x.toUpperCase()).join(', ') : tpl.contract_type, tpl.market_key, `v${tpl.version}`].filter(Boolean).join(' · ') }}
            </div>
            <div v-if="jobdomainKey" class="text-body-2">
              {{ (usage[tpl.id]?.roles || []).length ? t('contractTpl.serves', { list: usage[tpl.id].roles.join(', ') }) : t('contractTpl.servesNone') }}
              <span v-if="(usage[tpl.id]?.other_trades || []).length" class="text-warning"> · {{ t('contractTpl.otherTrades', { n: usage[tpl.id].other_trades.length }) }}</span>
            </div>
          </div>
          <div class="d-flex flex-wrap align-center justify-end gap-2 ms-auto">
          <VChip :color="statusColor(tpl.status)" size="small" label variant="tonal">{{ t('contractTpl.status.' + tpl.status, tpl.status) }}</VChip>
          <template v-if="indexOnly">
            <VChip size="small" label variant="tonal">{{ t('platformContract.legal.' + tpl.legal_status, tpl.legal_status) }}</VChip>
            <VBtn
              v-if="studioOf(tpl.jobdomain_key)"
              size="small"
              variant="tonal"
              append-icon="tabler-arrow-right"
              :to="`/platform/jobdomains/${studioOf(tpl.jobdomain_key).id}/roles`"
            >{{ t('contractTpl.openStudio', { trade: studioOf(tpl.jobdomain_key).label }) }}</VBtn>
            <template v-else-if="!tpl.jobdomain_key">
              <VBtn
                v-for="k in [...new Set((tpl.serves || []).map(s => s.split(':')[0]))].filter(studioOf)"
                :key="k"
                size="small"
                variant="text"
                :to="`/platform/jobdomains/${studioOf(k).id}/roles`"
              >{{ studioOf(k).label }}</VBtn>
              <span v-if="!(tpl.serves || []).length" class="text-body-2 text-medium-emphasis">{{ t('contractTpl.commonUnused') }}</span>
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
          <div v-if="!indexOnly" class="d-flex gap-1">
            <VBtn v-platform-can="'manage_jobdomains'" v-if="tpl.status === 'draft'" size="small" variant="tonal" prepend-icon="tabler-edit" @click="openEdit(tpl)">{{ t('common.edit') }}</VBtn>
            <VBtn v-platform-can="'manage_jobdomains'" v-if="tpl.status === 'draft'" size="small" color="success" variant="tonal" :loading="busyId === tpl.id" @click="onPublish(tpl)">{{ t('contractTpl.publish') }}</VBtn>
            <VBtn v-platform-can="'manage_jobdomains'" v-if="tpl.status === 'published'" size="small" variant="tonal" prepend-icon="tabler-versions" :loading="busyId === tpl.id" @click="onVersion(tpl)">{{ t('contractTpl.newVersion') }}</VBtn>
            <VBtn v-platform-can="'manage_jobdomains'" v-if="tpl.status !== 'archived'" size="small" variant="text" color="error" :loading="busyId === tpl.id" @click="onArchive(tpl)">{{ t('contractTpl.archive') }}</VBtn>
          </div>
          </div>
        </div>
      </div>
      <div v-if="!loading && !items.length" class="text-center text-disabled py-8">{{ t('contractTpl.empty') }}</div>
    </component>

    <!-- Création -->
    <VDialog v-model="createOpen" max-width="480">
      <VCard>
        <VCardItem><VCardTitle>{{ t('platformContract.create') }}</VCardTitle></VCardItem>
        <VCardText>
          <AppTextField v-model="createForm.name" :label="t('contractTpl.col.name')" class="mb-3" />
          <VRadioGroup v-if="jobdomainKey" v-model="createForm.scope" inline class="mb-2">
            <VRadio value="trade" :label="t('contractTpl.scope.trade')" />
            <VRadio value="common" :label="t('contractTpl.scope.common')" />
          </VRadioGroup>
          <AppTextField v-model="createForm.contract_type" :label="t('contractTpl.col.type')" class="mb-3" />
          <AppTextField v-model="createForm.market_key" label="Market" class="mb-3" />
          <AppTextField v-model="createForm.jurisdiction" :label="t('platformContract.jurisdiction')" />
        </VCardText>
        <VCardText class="d-flex justify-end gap-3 pt-0">
          <VBtn variant="outlined" color="secondary" @click="createOpen = false">{{ t('common.cancel') }}</VBtn>
          <VBtn v-platform-can="'manage_jobdomains'" color="primary" :loading="creating" :disabled="!createForm.name" @click="createTpl">{{ t('common.create') }}</VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <!-- Éditeur (partagé avec la Company) -->
    <VNavigationDrawer v-model="editOpen" temporary location="end" width="640">
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">{{ t('contractTpl.editTitle') }}</h5>
        <VBtn :aria-label="$t('common.close')" icon variant="text" size="small" @click="editOpen = false"><VIcon icon="tabler-x" /></VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <AppTextField v-model="editForm.name" :label="t('contractTpl.col.name')" class="mb-3" />
        <VRow class="mb-1">
          <VCol cols="6"><AppTextField v-model="editForm.contract_type" :label="t('contractTpl.col.type')" density="compact" /></VCol>
          <VCol cols="6"><AppTextField v-model="editForm.market_key" label="Market" density="compact" /></VCol>
        </VRow>
        <div class="text-caption text-medium-emphasis mb-1">{{ t('contractTpl.variables') }}</div>
        <div class="mb-3" style="max-block-size: 140px; overflow-y: auto;">
          <div v-for="(vars, cat) in variablesByCategory" :key="cat" class="mb-1">
            <span class="text-caption font-weight-medium me-1">{{ t('contractVars.' + cat, cat) }}:</span>
            <VChip v-for="v in vars" :key="v.key" size="x-small" variant="outlined" class="cursor-pointer me-1 mb-1" @click="insertVar(v.key)">{{ v.label || v.key }}</VChip>
          </div>
        </div>
        <div class="text-caption text-medium-emphasis mb-1">{{ t('contractTpl.body') }}</div>
        <ContractEditor ref="editorRef" v-model="editForm.body_html" :placeholder="t('contractTpl.body')" class="mb-3" />
        <VBtn v-platform-can="'manage_jobdomains'" variant="tonal" size="small" prepend-icon="tabler-file-type-pdf" :loading="previewing" class="mb-3" @click="previewPdf">{{ t('contractTpl.previewPdf') }}</VBtn>
        <div class="d-flex gap-3 justify-end">
          <VBtn variant="outlined" @click="editOpen = false">{{ t('common.cancel') }}</VBtn>
          <VBtn v-platform-can="'manage_jobdomains'" color="primary" :loading="editSaving" @click="saveEdit">{{ t('common.save') }}</VBtn>
        </div>
      </div>
    </VNavigationDrawer>
  </div>
</template>
