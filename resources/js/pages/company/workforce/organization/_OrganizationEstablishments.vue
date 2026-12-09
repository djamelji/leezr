<script setup>
import AppEmptyState from '@/components/app/AppEmptyState.vue'
// C1 (ADR-907, D07 / D51–D54) — établissements de l'entreprise : entité légale, identifiant légal (format propre au
// Market, texte libre), subdivision du Market (règles et jours fériés régionaux) et fuseau horaire. Un fuseau hors des
// fuseaux admis par le Market est accepté mais signalé. Archivage, jamais de suppression. Même stock UI que les lieux
// (VDataTable + AppDrawer).
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'

const { t } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const canManage = computed(() => can('workforce.manage'))

const data = ref({ establishments: [], market: null, subdivisions: [], conventions: [] })
const loading = ref(false)
const load = async () => {
  loading.value = true
  try { data.value = await $api('/workforce/establishments') }
  finally { loading.value = false }
}
onMounted(load)

const subdivisionName = k => data.value.subdivisions.find(s => s.key === k)?.name || k
const headers = computed(() => [
  { title: t('establishments.name'), key: 'name', sortable: false },
  { title: t('establishments.subdivision'), key: 'subdivision_key', sortable: false },
  { title: t('establishments.timezone'), key: 'timezone', sortable: false },
  { title: t('establishments.locations'), key: 'locations', sortable: false, width: 90 },
  ...(canManage.value ? [{ title: '', key: 'actions', sortable: false, width: 110 }] : []),
])
const zones = computed(() => [...new Set([...(data.value.market?.admitted_timezones || []), ...(typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [])])])

const drawer = ref(false)
const editingId = ref(null)
const form = ref({})
// ADR-918 — the sub-sector within the establishment's own convention (only when its validated provisions depend on one)
const scopeOptions = ref([])
watch(() => form.value.convention_collective_id, async id => {
  scopeOptions.value = id ? await $api('/workforce/convention-setup', { query: { convention_id: id } }).then(r => r.scope_options || []).catch(() => []) : []
  if (!scopeOptions.value.some(o => o.slug === form.value.convention_scope)) form.value.convention_scope = null
})
const saving = ref(false)
const openCreate = () => { editingId.value = null; form.value = { name: '', legal_identifier: '', subdivision_key: null, timezone: null, address: '', is_primary: !data.value.establishments.length, convention_collective_id: null, activity_label: '', convention_justification: '', convention_scope: null }; drawer.value = true }
const openEdit = e => { editingId.value = e.id; form.value = { name: e.name, legal_identifier: e.legal_identifier || '', subdivision_key: e.subdivision_key, timezone: e.timezone, address: e.address || '', is_primary: e.is_primary, convention_collective_id: e.convention_collective_id ?? null, activity_label: e.activity_label || '', convention_justification: e.convention_justification || '', convention_scope: e.convention_scope ?? null }; drawer.value = true }
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
// ADR-962.20 (C-024 P5) — the ONE establishment form, opened from elsewhere (a contract, the file's work frame) :
// `?create=1&return=<internal path>` ; after saving (or cancelling), back to that page with the new establishment.
const route = useRoute()
const router = useRouter()
const returnTo = computed(() => {
  const r = String(route.query.return || '')

  // an internal company page only, even when edited by hand : no other host, no scheme, no backslash, no climbing
  return /^\/company\/[\w\-./?=&%]*$/.test(r) && !r.includes('//') && !r.includes('..') ? r : null
})
const goBack = id => {
  const [path, qs] = returnTo.value.split('?')
  const query = Object.fromEntries(new URLSearchParams(qs || ''))
  if (id) { query.establishment = String(id); sessionStorage.setItem('leezr.created-establishment', String(id)) }
  router.push({ path, query })
}
onMounted(async () => {
  if (route.query.create !== '1' || !canManage.value) return
  await load()
  openCreate()
})
watch(drawer, open => { if (!open && returnTo.value && route.query.create === '1' && !saving.value) goBack(null) })
// ADR-954.6 (moved here from the person file) — no establishment yet : the head office address, said once for the team
const headOfficeBusy = ref(false)
async function fromHeadOffice() {
  headOfficeBusy.value = true
  try {
    const res = await $api('/workforce/establishments/from-head-office', { method: 'POST' })
    toast(t('c2.headOffice.created'), 'success')
    if (returnTo.value) return goBack(res?.establishment?.id)
    drawer.value = false
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
  finally { headOfficeBusy.value = false }
}

async function submit() {
  saving.value = true
  try {
    const res = await $api(editingId.value ? `/workforce/establishments/${editingId.value}` : '/workforce/establishments', { method: editingId.value ? 'PUT' : 'POST', body: form.value })
    toast(t(editingId.value ? 'establishments.updated' : 'establishments.created'), 'success')
    for (const w of res.warnings || []) toast(w, 'warning')
    if (returnTo.value && !editingId.value) return goBack(res?.establishment?.id)
    drawer.value = false
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
  finally { saving.value = false }
}
async function toggleArchive(e) {
  try { await $api(`/workforce/establishments/${e.id}/archive`, { method: 'POST', body: { archived: !e.archived_at } }); await load() }
  catch (err) { toast(errText(err), 'error') }
}
</script>

<template>
  <div data-test="org-establishments">
    <VAlert
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4"
    >
      {{ t('establishments.intro') }}
    </VAlert>
    <div class="d-flex justify-end mb-3">
      <VBtn
        v-if="canManage"
        color="primary"
        prepend-icon="tabler-plus"
        data-test="org-est-create"
        @click="openCreate"
      >
        {{ t('establishments.add') }}
      </VBtn>
    </div>
    <VCard>
      <VDataTable
        :headers="headers"
        :items="data.establishments"
        :loading="loading"
        class="text-no-wrap"
      >
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-2">
            <span class="font-weight-medium">{{ item.name }}</span>
            <VChip
              v-if="item.is_primary"
              size="x-small"
              color="primary"
            >
              {{ t('establishments.primary') }}
            </VChip>
            <VChip
              v-if="item.archived_at"
              size="x-small"
            >
              {{ t('establishments.archived') }}
            </VChip>
          </div>
          <div
            v-if="item.legal_identifier"
            class="text-caption text-medium-emphasis"
          >
            {{ item.legal_identifier }}
          </div>
        </template>
        <template #item.subdivision_key="{ item }">
          {{ item.subdivision_key ? subdivisionName(item.subdivision_key) : t('establishments.noSubdivision') }}
        </template>
        <template #item.timezone="{ item }">
          {{ item.timezone || data.market?.timezone || '—' }}
        </template>
        <template #item.actions="{ item }">
          <IconBtn
            :aria-label="t('common.edit')"
            @click="openEdit(item)"
          >
            <VIcon icon="tabler-edit" />
          </IconBtn>
          <IconBtn
            :aria-label="item.archived_at ? t('establishments.restore') : t('establishments.archive')"
            @click="toggleArchive(item)"
          >
            <VIcon :icon="item.archived_at ? 'tabler-archive-off' : 'tabler-archive'" />
          </IconBtn>
        </template>
        <template #no-data>
          <AppEmptyState
            compact
            :title="t('establishments.empty')"
          />
        </template>
      </VDataTable>
    </VCard>

    <AppDrawer
      v-model="drawer"
      :title="editingId ? t('establishments.edit') : t('establishments.add')"
    >
      <VForm @submit.prevent="submit">
        <!-- the first establishment : the head office address may be enough (one click, said for the whole team) -->
        <VAlert
          v-if="!editingId && !data.establishments.length && !loading"
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
          data-test="org-est-head-office"
        >
          <div class="text-body-2 mb-2">
            {{ t('c2.headOffice.question') }}
          </div>
          <VBtn
            size="small"
            :loading="headOfficeBusy"
            data-test="org-est-head-office-yes"
            @click="fromHeadOffice"
          >
            {{ t('c2.headOffice.yes') }}
          </VBtn>
        </VAlert>
        <AppTextField
          v-model="form.name"
          :label="t('establishments.name')"
          class="mb-3"
          data-test="org-est-name"
        />
        <AppTextField
          v-model="form.legal_identifier"
          :label="t('establishments.legalId')"
          :hint="t('establishments.legalIdHint')"
          persistent-hint
          class="mb-3"
        />
        <AppSelect
          v-model="form.subdivision_key"
          :items="data.subdivisions.map(s => ({ title: s.name, value: s.key }))"
          clearable
          :label="t('establishments.subdivision')"
          :placeholder="t('establishments.noSubdivision')"
          :disabled="!data.subdivisions.length"
          class="mb-3"
          data-test="org-est-subdivision"
        />
        <AppAutocomplete
          v-model="form.timezone"
          :items="zones"
          clearable
          :label="t('establishments.timezone')"
          :hint="t('establishments.timezoneHint', { zone: data.market?.timezone || '—' })"
          persistent-hint
          class="mb-3"
          data-test="org-est-timezone"
        />
        <AppTextField
          v-model="form.address"
          :label="t('establishments.address')"
          class="mb-3"
        />
        <!-- C2.1 — a convention of its own only for a real distinct activity, justified (never deduced from the trade) -->
        <AppSelect
          v-model="form.convention_collective_id"
          :items="[{ value: null, title: t('c21.estConventionCompany') }, ...(data.conventions || []).map(c => ({ value: c.id, title: `${c.short_name} (IDCC ${c.idcc})` }))]"
          :label="t('c21.estConvention')"
          :hint="t('c21.estConventionHint')"
          persistent-hint
          class="mb-3"
          data-test="org-est-convention"
        />
        <AppSelect
          v-if="form.convention_collective_id && scopeOptions.length"
          v-model="form.convention_scope"
          :items="[{ value: null, title: t('c21.estScopeUnknown') }, ...scopeOptions.map(o => ({ value: o.slug, title: o.label.charAt(0).toUpperCase() + o.label.slice(1) }))]"
          :label="t('c21.estScope')"
          class="mb-4"
          data-test="org-est-scope"
        />
        <template v-if="form.convention_collective_id">
          <AppTextField
            v-model="form.activity_label"
            :label="t('c21.estActivity')"
            class="mb-3"
            data-test="org-est-activity"
          />
          <AppTextarea
            v-model="form.convention_justification"
            rows="2"
            :label="t('c21.estJustification')"
            class="mb-3"
            data-test="org-est-justification"
          />
        </template>
        <VSwitch
          v-model="form.is_primary"
          :label="t('establishments.primary')"
          color="primary"
          class="mb-3"
        />
        <div class="app-drawer-actions">
          <VBtn
            variant="outlined"
            @click="drawer = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            type="submit"
            color="primary"
            :loading="saving"
            :disabled="!form.name"
            data-test="org-est-submit"
          >
            {{ t('common.save') }}
          </VBtn>
        </div>
      </VForm>
    </AppDrawer>
  </div>
</template>
