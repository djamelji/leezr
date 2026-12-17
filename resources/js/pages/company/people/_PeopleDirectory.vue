<script setup>
// ADR-858 (Leezr 5.0 L5) — « Personnes » directory (V22). Same API as before (`GET /company/people`, facets and
// perimeter decided server-side) : synthesis tiles that filter, search, filters with counts, identity / position /
// HR status / access / file completeness / next step, and a quick view on click. A figure or a column the actor may
// not read is simply absent (the server sends null). Phones get a compact card list. Sub-component.
// ADR-864 — ONE Personnes interface : the former « Gestion RH » list (/company/people/hr) is folded in here — HR
// filters (contract, manager), matricule and hire date, multi-select + grouped actions, CSV import / export, filters in
// the URL. Every HR addition stays behind the HR facet decided by the server and the same permissions as before.
import { useDisplay } from 'vuetify'
import { prioritizedColumns } from '@/composables/useTableColumns'
import { usePeopleListStore } from '@/modules/company/people/people-list.store'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { useCan } from '@/composables/useCan'
import { useModuleStore } from '@/core/stores/module'
import { useAppToast } from '@/composables/useAppToast'
import EmployeeImportDrawer from '@/pages/company/workforce/employees/_EmployeeImportDrawer.vue'
import EmployeeBulkActionDialog from '@/pages/company/workforce/employees/_EmployeeBulkActionDialog.vue'
import PersonPreview from './_PersonPreview.vue'

const { t, te, locale } = useI18n()
const router = useRouter()
const route = useRoute()
const store = usePeopleListStore()
const employees = useEmployeesStore()
const { can } = useCan()
const moduleStore = useModuleStore()
const { toast } = useAppToast()
const { smAndDown } = useDisplay()

// ── filters live in the URL (shareable, back button, and the former HR list links keep working) ──
const URL_KEYS = { view: 'view', q: 'search', status: 'employment_status', dept: 'department', role: 'job_role', contract: 'contract_type', manager: 'manager', access: 'access_state', attention: 'attention' }
const FILTER_KEYS = ['view', 'attention', 'employment_status', 'department', 'job_role', 'contract_type', 'manager', 'access_state']
const emptyFilters = () => Object.fromEntries(FILTER_KEYS.map(k => [k, null]))
const fromQuery = k => (typeof route.query[k] === 'string' && route.query[k] !== '' ? route.query[k] : null)

const search = ref(fromQuery('q') || '')
const options = ref({ page: 1, itemsPerPage: 20, sortBy: [] })
const filters = ref({ ...emptyFilters(), view: 'in_post', ...Object.fromEntries(Object.entries(URL_KEYS).filter(([q, k]) => k !== 'search' && fromQuery(q)).map(([q, k]) => [k, fromQuery(q)])) })

// ADR-939 (ADR-937 P1-A) — four views of the same list, computed from dated facts : who works today, who arrives, who
// leaves, who has left (history kept, never deleted). One compact selector, no nested tabs.
const VIEWS = [
  { key: 'in_post', icon: 'tabler-user-check' },
  { key: 'arrivals', icon: 'tabler-user-plus' },
  { key: 'departures', icon: 'tabler-user-minus' },
  { key: 'former', icon: 'tabler-archive' },
]

const SITUATION_TONE = { arriving: 'info', active: 'success', absent: 'warning', departing: 'warning', former: 'secondary' }

const situationLabel = row => row.situation
  ? t(`people.situation.${row.situation}`, { date: row.situation_date ? new Date(`${row.situation_date}T12:00:00`).toLocaleDateString(locale.value) : '' })
  : null

function syncUrl() {
  const query = {}
  for (const [q, k] of Object.entries(URL_KEYS)) {
    const v = k === 'search' ? search.value : filters.value[k]
    if (v) query[q] = v
  }
  router.replace({ query }).catch(() => {})
}

// The former HR list put ids in its links (?dept=3, ?role=5, ?manager=12) ; Personnes filters by name.
async function resolveLegacyIds() {
  const ids = { department: filters.value.department, job_role: filters.value.job_role, manager: filters.value.manager }
  if (!Object.values(ids).some(v => v && /^\d+$/.test(v))) return
  try {
    if (/^\d+$/.test(ids.department || '')) { await employees.fetchDepartments(); filters.value.department = employees.departments.find(d => d.id === Number(ids.department))?.name || null }
    if (/^\d+$/.test(ids.job_role || '')) { await employees.fetchJobRoles(); filters.value.job_role = employees.jobRoles.find(r => r.id === Number(ids.job_role))?.title || null }
    if (/^\d+$/.test(ids.manager || '')) { const m = await employees.fetchEmployee(Number(ids.manager)); const e = m?.employee || m

      filters.value.manager = e ? `${e.first_name} ${e.last_name}`.trim() : null }
  }
  catch { for (const k of Object.keys(ids)) if (/^\d+$/.test(filters.value[k] || '')) filters.value[k] = null }
}

let debounce = null
function reload() {
  const sb = options.value.sortBy?.[0]

  store.fetch({
    page: options.value.page, perPage: options.value.itemsPerPage,
    search: search.value, sortBy: sb?.key || 'name', sortDir: sb?.order || 'asc',
    filters: { ...filters.value },
  })
}
watch(options, () => { selected.value = []; reload() }, { deep: true })
watch(filters, () => { options.value.page = 1; selected.value = []; syncUrl(); reload() }, { deep: true })
watch(search, () => { clearTimeout(debounce); debounce = setTimeout(() => { options.value.page = 1; selected.value = []; syncUrl(); reload() }, 300) })
onMounted(async () => { await resolveLegacyIds(); reload() })
defineExpose({ reload })

// ── synthesis tiles (real figures ; a null figure is not readable by this actor → no tile) ──
const TILES = [
  { key: null, figure: 'total', icon: 'tabler-users', tone: 'primary' },
  { key: 'to_act', figure: 'to_act', icon: 'tabler-bolt', tone: 'warning' },
  { key: 'incomplete', figure: 'incomplete', icon: 'tabler-file-alert', tone: 'error' },
  { key: 'invitations', figure: 'invitations', icon: 'tabler-mail-forward', tone: 'info' },
  { key: 'preparatory', figure: 'preparatory', icon: 'tabler-user-plus', tone: 'success' },
]

const tiles = computed(() => {
  const s = store.summary
  if (!s) return []

  return TILES.filter(x => s[x.figure] !== null && s[x.figure] !== undefined && (x.key === null || s[x.figure] > 0 || filters.value.attention === x.key))
    .map(x => ({ ...x, value: s[x.figure], sub: x.key === null ? t('l5.summary.active', { n: s.active }, s.active) : t(`l5.summary.${x.key}Hint`) }))
})

// Leezr 2027 : the shared open strip (no tile frames, numbers aligned) ; tone colours the number only.
const stripItems = computed(() => tiles.value.map(x => ({
  key: x.key || 'all',
  value: x.value,
  label: t(`l5.summary.${x.key || 'all'}`),
  sub: x.sub,
  tone: x.key === 'to_act' && x.value ? 'warning' : undefined, // MF-6 : one tone at most — what waits for you
  active: filters.value.attention === x.key && x.key !== null,
  dataTest: `people-summary-${x.key || 'all'}`,
})))

// MF-6 : a chip tone read as the Leezr dot (filled = fine, ring = to do, red = blocked, grey ring = neutral)
const dotOf = tone => `lz27-dot--${{ success: 'done', primary: 'done', warning: 'todo', info: 'todo', error: 'alert' }[tone] || 'off'}`

const setAttention = key => { filters.value.attention = filters.value.attention === key ? null : key }

// ── filters with counts (only the dimensions the server counted for this actor) ──
const empLabel = v => t('people.empStatus.' + v, v)
const accessLabel = v => t(`l5.access.${v}`, v)

const selects = computed(() => {
  const c = store.filterCounts || {}

  const mk = (key, label, title = v => v) => (c[key] && Object.keys(c[key]).length
    ? { key, label: t(label), items: Object.entries(c[key]).map(([v, n]) => ({ value: v, title: `${title(v)} · ${n}` })) }
    : null)

  return [
    mk('employment_status', 'l5.filters.status', empLabel),
    mk('department', 'l5.filters.team'),
    mk('job_role', 'l5.filters.position'),
    mk('contract_type', 'l5.filters.contract', v => contractType(v)), // ADR-864
    mk('manager', 'l5.filters.manager'),
    mk('access_state', 'l5.filters.access', accessLabel),
  ].filter(Boolean)
})

// MF-6 : the three filters people use first stay in view ; the others open on demand (kept open when one is set)
// a person is recognised at a glance : a stable, soft hue per name (same person, same colour everywhere)
const FACE_HUES = [252, 200, 160, 28, 340, 280, 120, 12]
const faceStyle = name => {
  const h = FACE_HUES[[...(name || '?')].reduce((a, c) => (a * 31 + c.charCodeAt(0)) >>> 0, 7) % FACE_HUES.length]
  return { '--lz27-face-h': h }
}

const PRIMARY_FILTERS = 3
const moreFilters = ref(false)
const hiddenActive = computed(() => selects.value.slice(PRIMARY_FILTERS).filter(x => filters.value[x.key]).length)
const shownSelects = computed(() => (moreFilters.value || hiddenActive.value) ? selects.value : selects.value.slice(0, PRIMARY_FILTERS))
const activeFilters = computed(() => Object.entries(filters.value).filter(([k, v]) => v && !['attention', 'view'].includes(k)).length)
const clearFilters = () => { filters.value = { ...emptyFilters(), view: filters.value.view }; search.value = '' }

// ── columns by facet ──
const hasCompleteness = computed(() => (store.facets.account_details !== false && store.facets.access) || store.facets.hr) // ADR-859 : HR files too

// Leezr 2027 : prioritised columns — the person, the HR status and the next step always ; the position folds under
// the name when the table is narrow, access and file completeness go first.
const headers = computed(() => prioritizedColumns([
  { title: t('l5.col.person'), key: 'name', sortable: true },
  ...(store.facets.hr ? [{ title: t('l5.col.position'), key: 'job_role', sortable: true, priority: 2 }, { title: t('l5.col.status'), key: 'employment_status', sortable: false }] : []),
  ...(store.facets.access && store.facets.account_details !== false ? [{ title: t('l5.col.access'), key: 'account_state', sortable: false, priority: 3 }] : []),
  ...(hasCompleteness.value ? [{ title: t('l5.col.file'), key: 'completeness', sortable: false, priority: 3 }] : []),
  { title: t('l5.col.next'), key: 'next_action', sortable: false },
  { title: '', key: 'actions', sortable: false, align: 'end', width: 56 },
]))

const EMP_TONE = { active: 'success', preparatory: 'info', on_leave: 'info', suspended: 'warning', terminated: 'secondary', inactive: 'secondary' }
const ACCESS_TONE = { connected: 'success', active: 'success', invited: 'warning', pending_acceptance: 'warning', invitation_expired: 'secondary', suspended: 'error' }

const NEXT = {
  resend_invitation: { icon: 'tabler-mail-forward', tone: 'warning', tab: 'access' },
  awaiting_acceptance: { icon: 'tabler-hourglass', tone: 'info', tab: 'access' },
  finish_onboarding: { icon: 'tabler-user-plus', tone: 'primary', tab: null },
  complete_file: { icon: 'tabler-forms', tone: 'error', tab: 'personal' },
}

const initials = name => (name || '?').split(' ').map(p => p.charAt(0)).slice(0, 2).join('').toUpperCase()
const pct = c => (c && c.total ? Math.round((c.filled / c.total) * 100) : null)
const contractType = c => (te(`employees.contractTypes.${c}`) ? t(`employees.contractTypes.${c}`) : c)
const fileTo = (row, tab) => (tab ? `/company/people/${row.person_ref}/${tab}` : `/company/people/${row.person_ref}`)

// ── quick view ──
const preview = ref(false)
const current = ref(null)
const open = row => { current.value = row; preview.value = true }
const goNext = row => router.push(fileTo(row, NEXT[row.next_action]?.tab))

const pageCount = computed(() => Math.max(1, Math.ceil(store.total / options.value.itemsPerPage)))
const hireDate = d => (d ? new Date(d).toLocaleDateString(locale.value) : null)

// ── ADR-864 : HR tools (same rights as the former HR list ; the server refuses anyway) ──
const hr = computed(() => !!store.facets.hr && moduleStore.isActive('workforce')) // module off → no HR tool, as before
const canBulk = computed(() => hr.value && can('workforce.manage'))
const canExport = computed(() => hr.value && can('workforce.export'))
const canImport = computed(() => hr.value && can('workforce.import'))
const selected = ref([]) // person_refs of the visible page ; only rows with an HR record are selectable
const selectedEmployeeIds = computed(() => store.rows.filter(r => selected.value.includes(r.person_ref) && r.employee_id).map(r => r.employee_id))
const bulkOpen = ref(false)
const bulkAction = ref('set_department')
const openBulk = a => { bulkAction.value = a; bulkOpen.value = true }
const onBulkDone = () => { selected.value = []; reload() }
const importOpen = ref(false)
const onImported = () => { toast(t('employees.import.done'), 'success'); reload() }

// Export = the HR records matching the HR filters (status, team, position, contract, manager, search) ; the export
// endpoint applies the actor's HR perimeter itself. Name filters → ids from a matching visible row.
const exporting = ref(false)
async function exportCsv() {
  exporting.value = true
  try {
    const idOf = (key, idKey) => (filters.value[key] ? store.rows.find(r => r[key] === filters.value[key])?.[idKey] : undefined)

    const blob = await employees.exportEmployees({
      search: search.value || undefined,
      status: filters.value.employment_status && filters.value.employment_status !== 'preparatory' ? filters.value.employment_status : undefined,
      contractType: filters.value.contract_type || undefined,
      departmentId: idOf('department', 'department_id'),
      jobRoleId: idOf('job_role', 'job_role_id'),
      managerId: idOf('manager', 'manager_id'),
    })

    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = 'collaborateurs.csv'
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 10000)
  }
  catch {
    toast(t('common.error'), 'error')
  }
  finally {
    exporting.value = false
  }
}
</script>

<template>
  <div class="lz-dir lz27">
    <!-- synthesis -->
    <AppStatStrip
      v-if="tiles.length"
      class="mb-5"
      data-test="people-summary"
      selectable
      :aria-label="t('l5.summary.all')"
      :items="stripItems"
      @select="k => k === 'all' ? clearFilters() : setAttention(k)"
    />

    <VChipGroup
      v-if="store.summary?.views"
      v-model="filters.view"
      mandatory
      selected-class="text-primary"
      class="mb-3"
      data-test="people-views"
    >
      <VChip
        v-for="v in VIEWS"
        :key="v.key"
        :value="v.key"
        :prepend-icon="v.icon"
        variant="outlined"
        filter
        :data-test="`people-view-${v.key}`"
      >
        {{ t(`people.view.${v.key}`) }} · {{ store.summary.views[v.key] ?? 0 }}
      </VChip>
    </VChipGroup>

    <VCard
      variant="flat"
      class="lz-dir__card lz27-panel"
    >
      <!-- toolbar -->
      <div class="lz-toolbar">
        <AppTextField
          v-model="search"
          :placeholder="t('l5.search')"
          prepend-inner-icon="tabler-search"
          density="compact"
          clearable
          class="lz-toolbar__search"
          data-test="people-search"
        />
        <AppSelect
          v-for="s in shownSelects"
          :key="s.key"
          v-model="filters[s.key]"
          :items="s.items"
          :placeholder="s.label"
          density="compact"
          clearable
          class="lz-toolbar__select"
          :data-test="`people-filter-${s.key}`"
        />
        <VBtn
          v-if="selects.length > PRIMARY_FILTERS"
          variant="text"
          size="small"
          color="secondary"
          :append-icon="moreFilters ? 'tabler-chevron-up' : 'tabler-chevron-down'"
          data-test="people-filters-more"
          @click="moreFilters = !moreFilters"
        >
          {{ moreFilters ? t('l5.filters.less') : t('l5.filters.more') }}<span
            v-if="!moreFilters && hiddenActive"
            class="lz27-count ms-1"
          >{{ hiddenActive }}</span>
        </VBtn>
        <VBtn
          v-if="activeFilters || search || filters.attention"
          variant="text"
          size="small"
          prepend-icon="tabler-filter-off"
          data-test="people-filters-clear"
          @click="clearFilters"
        >
          {{ t('l5.filters.clear') }}
        </VBtn>
        <VSpacer />
        <!-- ADR-864 : HR tools of the former « Gestion RH » list, same rights -->
        <VBtn
          v-if="canExport || canImport"
          icon
          variant="tonal"
          color="secondary"
          size="small"
          class="ms-auto"
          :aria-label="t('l5.hrTools')"
          data-test="emp-more"
        >
          <VIcon icon="tabler-dots-vertical" />
          <VMenu
            activator="parent"
            location="bottom end"
          >
            <VList
              density="compact"
              min-width="240"
            >
              <VListItem
                v-if="canExport"
                prepend-icon="tabler-file-export"
                :disabled="exporting"
                data-test="emp-export"
                @click="exportCsv"
              >
                <VListItemTitle>{{ t('employees.export.button') }}</VListItemTitle>
              </VListItem>
              <VListItem
                v-if="canImport"
                prepend-icon="tabler-file-import"
                data-test="emp-import"
                @click="importOpen = true"
              >
                <VListItemTitle>{{ t('employees.import.button') }}</VListItemTitle>
              </VListItem>
            </VList>
          </VMenu>
        </VBtn>
      </div>

      <!-- ADR-864 : grouped actions on the selected HR records (workforce.manage, as before) -->
      <VExpandTransition>
        <div
          v-if="canBulk && selected.length"
          class="d-flex align-center gap-3 px-5 py-2 bg-primary-lighten-5 flex-wrap"
          data-test="people-bulk-bar"
        >
          <span class="font-weight-medium">{{ t('employees.bulk.selected', { count: selectedEmployeeIds.length }) }}</span>
          <VSpacer />
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-hierarchy-2"
            data-test="people-bulk-department"
            @click="openBulk('set_department')"
          >
            {{ t('employees.bulk.actions.set_department') }}
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-briefcase"
            @click="openBulk('set_job_role')"
          >
            {{ t('employees.bulk.actions.set_job_role') }}
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-user-check"
            @click="openBulk('set_manager')"
          >
            {{ t('employees.bulk.actions.set_manager') }}
          </VBtn>
          <VBtn
            size="small"
            variant="text"
            @click="selected = []"
          >
            {{ t('employees.bulk.clear') }}
          </VBtn>
        </div>
      </VExpandTransition>

      <!-- phones : compact cards -->
      <div
        v-if="smAndDown"
        class="lz-cards"
        data-test="people-cards"
      >
        <VSkeletonLoader
          v-if="store.loading && !store.rows.length"
          type="list-item-avatar-two-line@5"
        />
        <button
          v-for="row in store.rows"
          :key="row.person_ref"
          type="button"
          class="lz-pcard"
          :data-test="`people-row-${row.person_ref}`"
          @click="open(row)"
        >
          <VAvatar
            size="40"
            class="lz27-face"
            :style="faceStyle(row.name)"
          >
            <VImg
              v-if="row.avatar"
              :src="row.avatar"
            />
            <span
              v-else
              class="text-caption font-weight-bold"
            >{{ initials(row.name) }}</span>
          </VAvatar>
          <span class="lz-pcard__main">
            <span class="lz-pcard__name">{{ row.name && row.name !== row.email ? row.name : t('peopleList.nameMissing') }}</span>
            <span class="lz-pcard__sub">{{ [row.job_role, row.department].filter(Boolean).join(' · ') || row.email || '—' }}</span>
            <span class="d-flex flex-wrap gap-1 mt-1">
              <VChip
                v-if="row.situation"
                size="x-small"
                label
                variant="tonal"
                :color="SITUATION_TONE[row.situation] || 'secondary'"
                :data-test="`people-situation-${row.situation}`"
              >{{ situationLabel(row) }}</VChip>
              <VChip
                v-else-if="row.employment_status"
                size="x-small"
                label
                variant="tonal"
                :color="EMP_TONE[row.employment_status] || 'secondary'"
              >{{ t('people.empStatus.' + row.employment_status, row.employment_status) }}</VChip>
              <VChip
                v-if="row.next_action"
                size="x-small"
                label
                variant="tonal"
                :color="NEXT[row.next_action].tone"
              >{{ t(`l5.next.${row.next_action}`) }}</VChip>
            </span>
          </span>
          <VIcon
            icon="tabler-chevron-right"
            size="18"
            class="text-medium-emphasis"
          />
        </button>
        <div
          v-if="!store.loading && !store.rows.length"
          class="lz-empty"
        >
          <VIcon
            icon="tabler-users-group"
            size="36"
            class="text-disabled mb-2"
          />
          <div>{{ search || activeFilters || filters.attention ? t('l5.emptyFiltered') : t('peopleList.empty') }}</div>
        </div>
        <VPagination
          v-if="pageCount > 1"
          v-model="options.page"
          :length="pageCount"
          density="compact"
          total-visible="5"
          class="my-3"
        />
      </div>

      <!-- desktop / tablet : table -->
      <VDataTableServer
        v-else
        v-model="selected"
        v-model:options="options"
        :show-select="canBulk"
        :item-selectable="r => !!r.employee_id"
        :items-per-page="options.itemsPerPage"
        :headers="headers"
        :items="store.rows"
        :items-length="store.total"
        :loading="store.loading"
        item-value="person_ref"
        hover
        class="lz-table"
        data-test="people-table"
        @click:row="(_, { item }) => open(item)"
      >
        <!-- ADR-894.1 — the selection boxes have an accessible name (axe « label » : 21 unnamed boxes on this page) -->
        <template #header.data-table-select="{ allSelected, selectAll, someSelected }">
          <VCheckboxBtn
            :model-value="allSelected"
            :indeterminate="someSelected && !allSelected"
            :aria-label="t('peopleList.selectAll')"
            @update:model-value="selectAll(!allSelected)"
          />
        </template>
        <template #item.data-table-select="{ internalItem, isSelected, toggleSelect }">
          <VCheckboxBtn
            :model-value="isSelected(internalItem)"
            :disabled="internalItem.selectable === false"
            :aria-label="t('peopleList.selectRow', { name: internalItem.raw?.name || internalItem.raw?.display_name || '' })"
            @update:model-value="toggleSelect(internalItem)"
            @click.stop
          />
        </template>
        <template #item.name="{ item }">
          <div
            class="d-flex align-center gap-3 py-2 min-w-0"
            :data-test="`people-row-${item.person_ref}`"
          >
            <VAvatar
              size="40"
              class="lz27-face"
              :style="faceStyle(item.name)"
            >
              <VImg
                v-if="item.avatar"
                :src="item.avatar"
              />
              <span
                v-else
                class="text-caption font-weight-bold"
              >{{ initials(item.name) }}</span>
            </VAvatar>
            <div class="min-w-0">
              <button
                type="button"
                class="lz-name"
                :class="{ 'lz-name--missing': !item.name || item.name === item.email }"
                :data-test="!item.name || item.name === item.email ? 'person-name-missing' : undefined"
                @click.stop="open(item)"
              >
                {{ item.name && item.name !== item.email ? item.name : t('peopleList.nameMissing') }}
              </button>
              <div
                v-if="item.email || item.employee_number"
                class="text-caption text-medium-emphasis text-truncate"
              >
                {{ [item.email, item.employee_number && t('l5.matricule', { n: item.employee_number })].filter(Boolean).join(' · ') }}
              </div>
              <span
                v-if="store.facets.hr"
                class="lz-fold lz-fold--p2 text-caption text-high-emphasis text-truncate"
              >{{ [item.job_role || t('l5.noPosition'), item.department].filter(Boolean).join(' · ') }}</span>
            </div>
          </div>
        </template>
        <template #item.job_role="{ item }">
          <div :class="item.job_role ? 'text-body-2 text-high-emphasis' : 'text-disabled'">
            {{ item.job_role || t('l5.noPosition') }}
          </div>
          <div
            v-if="item.department"
            class="text-caption text-medium-emphasis"
          >
            {{ item.department }}
          </div>
        </template>
        <template #item.employment_status="{ item }">
          <span
            v-if="item.situation"
            class="lz27-dot"
            :class="dotOf(SITUATION_TONE[item.situation])"
            :data-test="`people-situation-${item.situation}`"
          >{{ situationLabel(item) }}</span>
          <span
            v-else-if="item.employment_status"
            class="lz27-dot"
            :class="dotOf(EMP_TONE[item.employment_status])"
          >{{ t('people.empStatus.' + item.employment_status, item.employment_status) }}</span>
          <span
            v-else
            class="text-disabled"
          >{{ t('l5.noRecord') }}</span>
          <div
            v-if="item.contract_type || item.hire_date"
            class="text-caption text-medium-emphasis mt-1"
          >
            {{ [item.contract_type && contractType(item.contract_type), item.hire_date && t('l5.since', { date: hireDate(item.hire_date) })].filter(Boolean).join(' · ') }}
          </div>
        </template>
        <template #item.account_state="{ item }">
          <div
            v-if="item.account_state"
            class="d-flex flex-column align-start gap-1"
          >
            <span
              class="lz27-dot"
              :class="dotOf(ACCESS_TONE[item.account_state])"
            >{{ t(`l5.access.${item.account_state}`, item.account_state) }}</span>
            <span class="text-caption text-medium-emphasis">{{ item.is_owner ? t('people.owner') : (item.role?.name || '') }}</span>
          </div>
          <span
            v-else
            class="text-disabled"
          >{{ t('l5.access.none') }}</span>
        </template>
        <template #item.completeness="{ item }">
          <div
            v-if="item.completeness && item.completeness.total"
            class="d-flex align-center gap-2"
            :title="t('l5.fileTitle', { filled: item.completeness.filled, total: item.completeness.total })"
          >
            <VProgressCircular
              :model-value="pct(item.completeness)"
              :color="item.completeness.complete ? (item.completeness.to_collect ? 'info' : 'success') : 'warning'"
              size="30"
              width="4"
            >
              <VIcon
                v-if="item.completeness.complete && !item.completeness.to_collect"
                icon="tabler-check"
                size="14"
                color="success"
              />
            </VProgressCircular>
            <span class="d-flex flex-column">
              <span class="text-caption">{{ item.completeness.filled }}/{{ item.completeness.total }}</span>
              <span
                v-if="item.completeness.to_collect"
                class="text-caption text-info"
                :title="t('l6.file.toCollectHint')"
              >{{ t('l6.file.toCollect', { n: item.completeness.to_collect }, item.completeness.to_collect) }}</span>
            </span>
          </div>
          <span
            v-else
            class="text-disabled"
          >—</span>
        </template>
        <template #item.next_action="{ item }">
          <VBtn
            v-if="item.next_action"
            size="small"
            variant="text"
            append-icon="tabler-chevron-right"
            class="lz-next-btn lz27-next"
            :data-test="`people-next-${item.person_ref}`"
            @click.stop="goNext(item)"
          >
            {{ t(`l5.next.${item.next_action}`) }}
          </VBtn>
          <span
            v-else-if="item.completeness?.complete"
            class="text-caption text-success d-inline-flex align-center gap-1"
          ><VIcon
            icon="tabler-circle-check"
            size="16"
          />{{ t('l5.next.none') }}</span>
          <span
            v-else
            class="text-disabled"
          >—</span>
        </template>
        <template #item.actions="{ item }">
          <IconBtn
            :aria-label="t('l5.rowMenu', { name: item.name })"
            @click.stop
          >
            <VIcon icon="tabler-dots-vertical" />
            <VMenu
              activator="parent"
              location="bottom end"
            >
              <VList density="compact">
                <VListItem
                  prepend-icon="tabler-eye"
                  :title="t('l5.preview.quick')"
                  @click="open(item)"
                />
                <VListItem
                  prepend-icon="tabler-id"
                  :title="t('l5.preview.openFile')"
                  :to="fileTo(item)"
                />
                <VListItem
                  v-if="item.next_action"
                  :prepend-icon="NEXT[item.next_action].icon"
                  :title="t(`l5.next.${item.next_action}`)"
                  @click="goNext(item)"
                />
              </VList>
            </VMenu>
          </IconBtn>
        </template>
        <template #no-data>
          <div class="lz-empty">
            <VIcon
              icon="tabler-users-group"
              size="40"
              class="text-disabled mb-2"
            />
            <div class="font-weight-medium">
              {{ search || activeFilters || filters.attention ? t('l5.emptyFiltered') : t('peopleList.empty') }}
            </div>
            <VBtn
              v-if="search || activeFilters || filters.attention"
              variant="text"
              size="small"
              class="mt-2"
              @click="clearFilters"
            >
              {{ t('l5.filters.clear') }}
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <PersonPreview
      v-model="preview"
      :row="current"
    />
    <EmployeeImportDrawer
      v-if="canImport"
      v-model="importOpen"
      @imported="onImported"
    />
    <EmployeeBulkActionDialog
      v-if="canBulk"
      v-model="bulkOpen"
      :action="bulkAction"
      :employee-ids="selectedEmployeeIds"
      @done="onBulkDone"
    />
  </div>
</template>

<style scoped>
.lz-dir__card { overflow: hidden; }
.lz-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: 1rem 1.25rem; border-block-end: 1px solid rgba(var(--v-border-color), .1); }
.lz-toolbar__search { flex: 1 1 260px; min-inline-size: min(17.5rem, 100%); max-inline-size: 360px; } /* R2.2 : the hint stays whole */
.lz-toolbar__select { flex: 0 1 11rem; min-inline-size: 150px; } /* R2.2 : search, three filters, « Plus de filtres » and the tools on one line at 1440 */
.lz-table :deep(thead th) { font-size: .75rem !important; letter-spacing: .06em; text-transform: uppercase; color: rgb(var(--v-theme-muted)) !important; }
.lz-table :deep(tbody tr) { cursor: pointer; transition: background-color .15s ease; }
.lz-name { font-weight: 600; color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); text-align: start; max-inline-size: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; display: block; }
.lz-name:hover, .lz-name:focus-visible { color: rgb(var(--v-theme-primary-on-tint)); } /* R2.1 : >= 4.5 : 1 on the hovered row */
.lz-name--missing { font-style: italic; font-weight: 500; color: rgb(var(--v-theme-muted)); }
.lz-next-btn { text-transform: none; letter-spacing: 0; }
.lz-empty { padding: 2.5rem 1rem; text-align: center; color: rgb(var(--v-theme-muted)); }
.lz-cards { display: flex; flex-direction: column; }
.lz-pcard { display: flex; align-items: center; gap: .75rem; padding: .875rem 1rem; text-align: start; border-block-end: 1px solid rgba(var(--v-border-color), .08); }
.lz-pcard:active { background: rgba(var(--v-theme-primary), .05); }
.lz-pcard__main { display: flex; flex-direction: column; flex: 1 1 auto; min-inline-size: 0; }
.lz-pcard__name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lz-pcard__sub { font-size: .8125rem; color: rgb(var(--v-theme-muted)); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@media (max-width: 599px) {
  .lz-toolbar__search, .lz-toolbar__select { flex: 1 1 100%; max-inline-size: none; }
}
.lz27-next.v-btn { color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important; font-weight: 500; letter-spacing: 0; padding-inline: 0.5rem; }
.lz27-next :deep(.v-btn__append) { opacity: 0.5; transition: transform 0.15s ease, opacity 0.15s ease; }
.lz27-next:hover :deep(.v-btn__append) { opacity: 1; transform: translateX(2px); }
@media (prefers-reduced-motion: reduce) { .lz27-next :deep(.v-btn__append) { transition: none; } }
.lz27-count { display: inline-grid; min-inline-size: 1.25rem; block-size: 1.25rem; place-items: center; border-radius: 999px; background: rgb(var(--v-theme-primary)); color: rgb(var(--v-theme-on-primary)); font-size: 0.6875rem; font-weight: 600; padding-inline: 0.25rem; }
.lz27-face { background: hsl(var(--lz27-face-h) 70% 94%); color: hsl(var(--lz27-face-h) 50% 25%); }
.lz27-face :deep(span) { color: inherit !important; }
.v-theme--dark .lz27-face { background: hsl(var(--lz27-face-h) 30% 22%); color: hsl(var(--lz27-face-h) 70% 88%); }
</style>
