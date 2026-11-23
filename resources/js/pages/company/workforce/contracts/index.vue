<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
// ADR-822 — registre des contrats de travail de la société (lecture). La machine à états reste sur la
// fiche collaborateur : chaque ligne y mène (section Contrat). Périmètre = celui du lecteur (serveur).
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'
import { useDisplay } from 'vuetify'

definePage({ meta: { module: 'workforce', permission: 'workforce.view' } })

const { t, te } = useI18n()
const { smAndDown } = useDisplay() // ADR-888 — rows stacked on phones instead of a clipped table
const router = useRouter()

const rows = ref([])
const total = ref(0)
const counts = ref({})
const loading = ref(true)
const loadError = ref(false)
const page = ref(1)
const search = ref('')
const status = ref('all')
const endingSoon = ref(false)
const withAmendments = ref(false) // ADR-885
const attention = ref({})

const STATUS_COLOR = { draft: 'warning', active: 'success', suspended: 'info', terminated: 'secondary', cancelled: 'error' }
const FILTERS = ['all', 'active', 'draft', 'suspended', 'terminated', 'cancelled']
const statusLabel = st => (te(`workforce.statuses.contract.${st}`) ? t(`workforce.statuses.contract.${st}`) : st)
const countFor = f => (f === 'all' ? Object.values(counts.value).reduce((a, n) => a + n, 0) : (counts.value[f] || 0))

// ADR-885 — tuiles d'attention : chacune est un filtre (même liste, mêmes droits)
const tiles = computed(() => [
  { key: 'active', icon: 'tabler-file-check', color: 'success', value: counts.value.active || 0, label: t('contractsRegister.tiles.active'), on: status.value === 'active' && !endingSoon.value && !withAmendments.value, apply: () => { endingSoon.value = false; withAmendments.value = false; status.value = status.value === 'active' ? 'all' : 'active' } },
  { key: 'draft', icon: 'tabler-file-pencil', color: 'warning', value: counts.value.draft || 0, label: t('contractsRegister.tiles.draft'), on: status.value === 'draft', apply: () => { endingSoon.value = false; withAmendments.value = false; status.value = status.value === 'draft' ? 'all' : 'draft' } },
  { key: 'ending', icon: 'tabler-hourglass', color: 'error', value: attention.value.ending_soon || 0, label: t('contractsRegister.tiles.ending'), on: endingSoon.value, apply: () => { withAmendments.value = false; status.value = 'all'; endingSoon.value = !endingSoon.value } },
  { key: 'amendments', icon: 'tabler-file-diff', color: 'info', value: attention.value.open_amendments || 0, sub: attention.value.amendments_to_sign ? t('contractsRegister.tiles.toSign', { n: attention.value.amendments_to_sign }) : '', label: t('contractsRegister.tiles.amendments'), on: withAmendments.value, apply: () => { endingSoon.value = false; status.value = 'all'; withAmendments.value = !withAmendments.value } },
  { key: 'probation', icon: 'tabler-user-search', color: 'secondary', value: attention.value.probation || 0, label: t('contractsRegister.tiles.probation'), on: false, apply: null },
])

const headers = computed(() => [
  { title: t('contractsRegister.col.person'), key: 'employee_name', sortable: false },
  { title: t('contractsRegister.col.contract'), key: 'contract_type', sortable: false },
  { title: t('contractsRegister.col.period'), key: 'start_date', sortable: false },
  { title: t('contractsRegister.col.amendments'), key: 'open_amendments', sortable: false },
  { title: t('contractsRegister.col.status'), key: 'status', sortable: false, width: 140 },
  { title: '', key: 'open', sortable: false, align: 'end', width: 60 },
])

const load = async () => {
  loading.value = true
  loadError.value = false
  try {
    const res = await $api('/workforce/contracts', { query: { page: page.value, per_page: 20, search: search.value || undefined, status: status.value === 'all' ? undefined : status.value, ending_soon: endingSoon.value ? 1 : undefined, amendments: withAmendments.value ? 1 : undefined } })
    rows.value = res.data
    total.value = res.total
    counts.value = res.counts || {}
    attention.value = res.attention || {}
  }
  catch { loadError.value = true }
  finally { loading.value = false }
}

let timer
watch(search, () => { clearTimeout(timer); timer = setTimeout(() => { page.value = 1; load() }, 300) })
watch([status, endingSoon, withAmendments], () => { page.value = 1; load() })
watch(page, load)
onMounted(load)

const open = item => router.push({ name: 'company-people-person-ref', params: { personRef: item.person_ref, tab: 'contract' } })
const daysLeft = d => Math.ceil((new Date(d) - new Date()) / 86400000)
</script>

<template>
  <div>
    <AppPageHeader
      :eyebrow="t('l7.family.team')"
      :title="t('contractsRegister.title')"
      :description="t('contractsRegister.subtitle')"
    >
      <template #actions>
        <VBtn
          variant="tonal"
          prepend-icon="tabler-template"
          :to="{ name: 'company-documents-tab', params: { tab: 'templates' } }"
        >
          {{ t('contractsRegister.templates') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <div
      class="reg-tiles mb-4"
      role="toolbar"
      :aria-label="t('contractsRegister.tiles.label')"
    >
      <component
        :is="k.apply ? 'button' : 'div'"
        v-for="k in tiles"
        :key="k.key"
        :type="k.apply ? 'button' : undefined"
        class="reg-tile"
        :class="{ 'reg-tile--on': k.on, 'reg-tile--static': !k.apply }"
        :aria-pressed="k.apply ? k.on : undefined"
        :data-test="`contracts-tile-${k.key}`"
        @click="k.apply && k.apply()"
      >
        <VAvatar
          :color="k.color"
          variant="tonal"
          rounded="lg"
          size="40"
        >
          <VIcon :icon="k.icon" />
        </VAvatar>
        <span class="text-start">
          <span class="d-block text-h5 font-weight-bold">{{ k.value }}<small
            v-if="k.sub"
            class="text-body-2 text-warning"
          > · {{ k.sub }}</small></span>
          <span class="d-block text-body-2 text-medium-emphasis">{{ k.label }}</span>
        </span>
      </component>
    </div>

    <VCard>
      <VCardText class="d-flex flex-wrap align-center gap-4">
        <VChipGroup
          v-model="status"
          mandatory
          selected-class="text-primary"
          data-test="contracts-filter"
        >
          <VChip
            v-for="f in FILTERS"
            :key="f"
            :value="f"
            label
            variant="tonal"
            :data-test="`contracts-filter-${f}`"
          >
            {{ f === 'all' ? t('contractsRegister.all') : statusLabel(f) }} · {{ countFor(f) }}
          </VChip>
        </VChipGroup>
        <VSpacer />
        <AppTextField
          v-model="search"
          :placeholder="t('contractsRegister.search')"
          prepend-inner-icon="tabler-search"
          clearable
          style="max-inline-size: 260px;"
          data-test="contracts-search"
        />
      </VCardText>
      <VDivider />

      <VAlert
        v-if="loadError"
        type="error"
        variant="tonal"
        class="ma-4"
      >
        {{ t('contractsRegister.loadError') }}
      </VAlert>

      <!-- ADR-888 — phone: one compact line per contract (the table needs ~900 px) -->
      <template v-else-if="smAndDown">
        <VList
          lines="two"
          class="py-0"
          data-test="contracts-mobile-list"
        >
          <VListItem
            v-for="item in rows"
            :key="item.id"
            @click="open(item)"
          >
            <template #prepend>
              <VAvatar
                size="34"
                color="primary"
                variant="tonal"
              >
                {{ item.employee_name.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase() }}
              </VAvatar>
            </template>
            <VListItemTitle class="font-weight-medium">
              {{ item.employee_name }}
            </VListItemTitle>
            <VListItemSubtitle>
              {{ (item.contract_type || '').toUpperCase() }} · {{ t('contractsRegister.hours', { h: Number(item.weekly_hours || 0).toLocaleString() }) }} · {{ formatDate(item.start_date) }}
            </VListItemSubtitle>
            <div class="d-flex flex-wrap gap-1 mt-1">
              <VChip
                :color="STATUS_COLOR[item.status] || 'secondary'"
                size="x-small"
                label
              >
                {{ statusLabel(item.status) }}
              </VChip>
              <VChip
                v-if="item.open_amendments"
                size="x-small"
                label
                :color="item.amendments_to_sign ? 'warning' : 'info'"
              >
                {{ item.amendments_to_sign ? t('contractsRegister.amendToSign', { n: item.amendments_to_sign }) : t('contractsRegister.amendOpen', { n: item.open_amendments }) }}
              </VChip>
            </div>
          </VListItem>
        </VList>
        <div class="d-flex justify-center py-3">
          <VPagination
            v-model="page"
            :length="Math.max(1, Math.ceil(total / 20))"
            density="compact"
            :total-visible="5"
          />
        </div>
      </template>
      <VDataTableServer
        v-else
        v-model:page="page"
        :headers="headers"
        :items="rows"
        :items-length="total"
        :items-per-page="20"
        :loading="loading"
        hover
        class="text-no-wrap"
        data-test="contracts-table"
        @click:row="(_, { item }) => open(item)"
      >
        <template #item.employee_name="{ item }">
          <div class="d-flex align-center gap-3 py-2">
            <VAvatar
              size="34"
              color="primary"
              variant="tonal"
            >
              {{ item.employee_name.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase() }}
            </VAvatar>
            <div>
              <div class="text-body-1 font-weight-medium text-high-emphasis">
                {{ item.employee_name }}
              </div>
              <div
                v-if="item.employee_status === 'terminated'"
                class="text-caption text-disabled"
              >
                {{ t('contractsRegister.leftCompany') }}
              </div>
              <div
                v-else-if="item.job_role"
                class="text-caption text-medium-emphasis"
              >
                {{ item.job_role }}
              </div>
            </div>
          </div>
        </template>
        <template #item.contract_type="{ item }">
          <div class="font-weight-medium">
            {{ (item.contract_type || '').toUpperCase() }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ t('contractsRegister.hours', { h: Number(item.weekly_hours || 0).toLocaleString() }) }}
          </div>
        </template>
        <template #item.start_date="{ item }">
          <div>{{ formatDate(item.start_date) }} → {{ item.end_date ? formatDate(item.end_date) : t('contractsRegister.noEnd') }}</div>
          <div
            v-if="item.end_date && item.status === 'active' && daysLeft(item.end_date) >= 0 && daysLeft(item.end_date) <= 60"
            class="text-caption text-warning"
          >
            {{ t('contractsRegister.endsIn', { n: daysLeft(item.end_date) }) }}
          </div>
          <div
            v-else-if="item.probation_end_date && item.status === 'active' && daysLeft(item.probation_end_date) >= 0"
            class="text-caption text-info"
          >
            {{ t('contractsRegister.probation', { date: formatDate(item.probation_end_date) }) }}
          </div>
        </template>
        <template #item.open_amendments="{ item }">
          <span
            v-if="!item.open_amendments"
            class="text-disabled"
          >—</span>
          <div v-else>
            <VChip
              size="small"
              label
              :color="item.amendments_to_sign ? 'warning' : 'info'"
              variant="tonal"
            >
              {{ item.amendments_to_sign ? t('contractsRegister.amendToSign', { n: item.amendments_to_sign }) : t('contractsRegister.amendOpen', { n: item.open_amendments }) }}
            </VChip>
            <div
              v-if="item.next_amendment_on"
              class="text-caption text-medium-emphasis"
            >
              {{ t('contractsRegister.amendNext', { date: formatDate(item.next_amendment_on) }) }}
            </div>
          </div>
        </template>
        <template #item.status="{ item }">
          <VChip
            :color="STATUS_COLOR[item.status] || 'secondary'"
            size="small"
            label
          >
            {{ statusLabel(item.status) }}
          </VChip>
        </template>
        <template #item.open>
          <VIcon
            icon="tabler-chevron-right"
            class="text-disabled"
          />
        </template>
        <template #no-data>
          <div class="text-center py-8">
            <VIcon
              icon="tabler-file-off"
              size="40"
              class="text-disabled mb-2"
            />
            <div class="text-body-1">
              {{ t('contractsRegister.empty') }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ t('contractsRegister.emptyHint') }}
            </div>
          </div>
        </template>
      </VDataTableServer>
    </VCard>
  </div>
</template>

<style scoped>
.reg-tiles { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); }
@media (max-width: 599px) { .reg-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; } .reg-tile { padding: 10px 12px; gap: 8px; } }
.reg-tile { display: flex; align-items: center; gap: 12px; padding: 14px 16px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 12px; background: rgb(var(--v-theme-surface)); color: inherit; cursor: pointer; transition: border-color .15s, box-shadow .15s; }
.reg-tile:hover, .reg-tile:focus-visible { border-color: rgb(var(--v-theme-primary)); outline: none; }
.reg-tile--on { border-color: rgb(var(--v-theme-primary)); box-shadow: 0 0 0 2px rgba(var(--v-theme-primary), .2); }
.reg-tile--static { cursor: default; }
.reg-tile--static:hover { border-color: rgba(var(--v-border-color), var(--v-border-opacity)); }
</style>
