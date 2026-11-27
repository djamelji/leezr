<script setup>
import ContractSheet from './_ContractSheet.vue'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatStrip from '@/components/app/AppStatStrip.vue'
// ADR-822 — registre des contrats de travail de la société (lecture). La machine à états reste sur la
// fiche collaborateur : chaque ligne y mène (section Contrat). Périmètre = celui du lecteur (serveur).
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'
import { useDisplay } from 'vuetify'

definePage({ meta: { module: 'workforce', permission: 'workforce.contracts' } }) // ADR-914 A (FA-06) : the register needs the contract right
const { t, te } = useI18n()
const { smAndDown } = useDisplay() // ADR-888 — rows stacked on phones instead of a clipped table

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

// ADR-885 / ADR-891 — attention strip (AppStatStrip, selectable): each cell filters the same list, same rights
const tiles = computed(() => [
  { key: 'active', icon: 'tabler-file-check', tone: 'success', toneValue: false, value: counts.value.active || 0, label: t('contractsRegister.tiles.active'), active: status.value === 'active' && !endingSoon.value && !withAmendments.value },
  { key: 'draft', icon: 'tabler-file-pencil', tone: 'warning', toneValue: false, value: counts.value.draft || 0, label: t('contractsRegister.tiles.draft'), active: status.value === 'draft' },
  { key: 'ending', icon: 'tabler-hourglass', tone: attention.value.ending_soon ? 'error' : 'muted', value: attention.value.ending_soon || 0, label: t('contractsRegister.tiles.ending'), active: endingSoon.value },
  { key: 'amendments', icon: 'tabler-file-diff', tone: 'info', toneValue: false, value: attention.value.open_amendments || 0, sub: attention.value.amendments_to_sign ? t('contractsRegister.tiles.toSign', { n: attention.value.amendments_to_sign }) : '', subTone: 'warning', label: t('contractsRegister.tiles.amendments'), active: withAmendments.value },
  { key: 'probation', icon: 'tabler-user-search', tone: 'muted', value: attention.value.probation || 0, label: t('contractsRegister.tiles.probation'), active: false },
].map(k => ({ ...k, dataTest: `contracts-tile-${k.key}` })))
function onTile(key) {
  if (key === 'active' || key === 'draft') { endingSoon.value = false; withAmendments.value = false; status.value = status.value === key ? 'all' : key }
  else if (key === 'ending') { withAmendments.value = false; status.value = 'all'; endingSoon.value = !endingSoon.value }
  else if (key === 'amendments') { endingSoon.value = false; status.value = 'all'; withAmendments.value = !withAmendments.value }
}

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

// ADR-894 — a row opens the contract sheet in place (same components as the person file) ; the file stays one click away
const sheetItem = ref(null)
const sheetOpen = ref(false)
const open = item => { sheetItem.value = item; sheetOpen.value = true }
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

    <AppStatStrip
      class="mb-4"
      selectable
      :items="tiles"
      :loading="loading && !rows.length"
      :aria-label="t('contractsRegister.tiles.label')"
      @select="onTile"
    />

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
              {{ item.contract_type ? t(`employees.contractTypes.${item.contract_type}`, item.contract_type) : '' }} · {{ t('contractsRegister.hours', { h: Number(item.weekly_hours || 0).toLocaleString() }) }} · {{ formatDate(item.start_date) }}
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
            {{ item.contract_type ? t(`employees.contractTypes.${item.contract_type}`, item.contract_type) : '' }}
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
    <ContractSheet
      v-model="sheetOpen"
      :item="sheetItem"
      @changed="load"
    />
  </div>
</template>

