<script setup>
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import OrganizationPresetCard from './_OrganizationPresetCard.vue'
import OrganizationLocations from './_OrganizationLocations.vue'
import OrganizationEstablishments from './_OrganizationEstablishments.vue'
import AppMoneyField from '@/components/AppMoneyField.vue'
import AppConfirmDialog from '@/components/AppConfirmDialog.vue'

// E2 : l'espace « Organisation » se lit via /workforce/departments & /workforce/organization/*
// (gardés par workforce.view) ; les actions de structure restent gardées par workforce.manage
// dans la page. Aligner le guard sur la permission de LECTURE évite un menu mort.
definePage({ meta: { module: 'workforce', permission: 'workforce.view', anyPermission: ['workforce.admin', 'workforce.manage', 'settings.manage', 'workforce_contract.view', 'workforce_signature.admin'] } }) // ADR-914 A (DP-4) = WorkforceSettingsAccess

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can, canModule, canOpen } = useCan()

// P2-C: work locations tab (moved from Planning). Visible when planning module active + viewer.
const canLocations = computed(() => canModule('workforce_planning') && can('workforce.planning_view'))
const route = useRoute()
const router = useRouter()
const store = useEmployeesStore()

// ── Suppression avec confirmation (W-G1) ─────────────────
// Nom de l'élément + conséquence + remontée lisible de l'erreur serveur (ex. 422 département
// avec collaborateurs). Le backend reste la source de vérité (DeleteDepartmentUseCase).
const deleteDialog = ref(false)
const deleteLoading = ref(false)
const deleteError = ref('')
const deleteTarget = ref(null) // { kind: 'dept'|'role', id, name, consequence }

const askDelete = (kind, item) => {
  deleteError.value = ''
  deleteTarget.value = {
    kind,
    id: item.id,
    name: kind === 'dept' ? item.name : item.title,
    consequence: kind === 'dept'
      ? t('organization.departments.deleteConsequence')
      : t('organization.roles.deleteConsequence'),
  }
  deleteDialog.value = true
}

const confirmDelete = async () => {
  if (!deleteTarget.value) return
  deleteLoading.value = true
  deleteError.value = ''
  try {
    if (deleteTarget.value.kind === 'dept') {
      await store.deleteDepartment(deleteTarget.value.id)
      toast(t('organization.departments.deleted'), 'success')
    } else {
      await store.deleteJobRole(deleteTarget.value.id)
      toast(t('organization.roles.deleted'), 'success')
    }
    deleteDialog.value = false
  } catch (error) {
    // Garde-fou backend (422) : on affiche le message métier dans le dialogue, sans fermer.
    deleteError.value = (error.data?.message || error.response?._data?.message) || t('common.error')
  } finally {
    deleteLoading.value = false
  }
}

const currentTab = computed({
  // ADR-817 : « positions » est l'adresse lisible de l'onglet Postes (« roles » reste valable).
  get: () => (route.params.tab === 'positions' ? 'roles' : (route.params.tab || 'departments')),
  set: val => router.replace({ params: { tab: val } }),
})

// ── Departments ──────────────────────────────────────────
const deptLoading = ref(false)

const deptHeaders = computed(() => [
  { title: t('organization.departments.name'), key: 'name', sortable: true },
  { title: t('organization.departments.manager'), key: 'manager', sortable: false },
  { title: t('organization.departments.employeeCount'), key: 'employees_count', sortable: true, width: 160 },
  { title: '', key: 'actions', sortable: false, width: 100 },
])

const deptDrawerOpen = ref(false)
const deptFormLoading = ref(false)
const deptEditId = ref(null)
const deptForm = ref({ name: '', parent_id: null, manager_id: null, sort_order: 0 })

const fetchDepartments = async () => {
  deptLoading.value = true
  try {
    await store.fetchDepartments()
  } finally {
    deptLoading.value = false
  }
}

const openDeptCreate = () => {
  deptEditId.value = null
  deptForm.value = { name: '', parent_id: null, manager_id: null, sort_order: 0 }
  deptDrawerOpen.value = true
}

const openDeptEdit = dept => {
  deptEditId.value = dept.id
  deptForm.value = { name: dept.name, parent_id: dept.parent_id, manager_id: dept.manager_id, sort_order: dept.sort_order }
  deptDrawerOpen.value = true
}

const submitDept = async () => {
  deptFormLoading.value = true
  try {
    if (deptEditId.value) {
      await store.updateDepartment(deptEditId.value, deptForm.value)
      toast(t('organization.departments.updated'), 'success')
    }
    else {
      await store.createDepartment(deptForm.value)
      toast(t('organization.departments.created'), 'success')
    }
    deptDrawerOpen.value = false
    fetchDepartments()
  }
  catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  }
  finally {
    deptFormLoading.value = false
  }
}

// ── Job Roles ────────────────────────────────────────────
const roleLoading = ref(false)

const roleHeaders = computed(() => [
  { title: t('organization.roles.title'), key: 'title', sortable: true },
  { title: t('organization.roles.department'), key: 'department', sortable: false },
  { title: t('organization.roles.level'), key: 'level', sortable: true, width: 120 },

  // Taux par défaut = donnée de rémunération → masquée sans workforce.compensation_read (W-D/W-G1).
  ...(can('workforce.compensation_read') ? [{ title: t('organization.roles.defaultRate'), key: 'default_hourly_rate_cents', sortable: true, width: 140 }] : []),
  { title: t('organization.roles.employeeCount'), key: 'employees_count', sortable: true, width: 140 },
  { title: '', key: 'actions', sortable: false, width: 100 },
])

const roleDrawerOpen = ref(false)
const roleFormLoading = ref(false)
const roleEditId = ref(null)
const roleForm = ref({ title: '', department_id: null, level: '', description: '', default_hourly_rate_cents: null })

const fetchRoles = async () => {
  roleLoading.value = true
  try {
    await store.fetchJobRoles()
  } finally {
    roleLoading.value = false
  }
}

const openRoleCreate = () => {
  roleEditId.value = null
  roleForm.value = { title: '', department_id: null, level: '', description: '', default_hourly_rate_cents: null }
  roleDrawerOpen.value = true
}

const openRoleEdit = role => {
  roleEditId.value = role.id
  roleForm.value = {
    title: role.title,
    department_id: role.department_id,
    level: role.level || '',
    description: role.description || '',
    default_hourly_rate_cents: role.default_hourly_rate_cents,
  }
  roleDrawerOpen.value = true
}

const submitRole = async () => {
  roleFormLoading.value = true
  try {
    const payload = { ...roleForm.value }
    if (payload.default_hourly_rate_cents !== null && payload.default_hourly_rate_cents !== '') {
      payload.default_hourly_rate_cents = parseInt(payload.default_hourly_rate_cents)
    }
    else {
      payload.default_hourly_rate_cents = null
    }

    if (roleEditId.value) {
      await store.updateJobRole(roleEditId.value, payload)
      toast(t('organization.roles.updated'), 'success')
    }
    else {
      await store.createJobRole(payload)
      toast(t('organization.roles.created'), 'success')
    }
    roleDrawerOpen.value = false
    fetchRoles()
  }
  catch (error) {
    toast((error.data?.message || error.response?._data?.message) || t('common.error'), 'error')
  }
  finally {
    roleFormLoading.value = false
  }
}

// ── Employee items for dropdowns ─────────────────────────
const employeeItems = computed(() =>
  store.employees.map(e => ({ title: `${e.first_name} ${e.last_name}`, value: e.id })),
)

const departmentItems = computed(() =>
  store.departments.map(d => ({ title: d.name, value: d.id })),
)

const formatRate = cents => {
  if (!cents) return '—'

  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'EUR' }).format(cents / 100)
}

// ── Stats ────────────────────────────────────────────────
const totalDepartments = computed(() => store.departments.length)

const totalDeptEmployees = computed(() =>
  store.departments.reduce((sum, d) => sum + (d.employees_count ?? 0), 0),
)

const subDepartmentsCount = computed(() =>
  store.departments.filter(d => d.parent_id).length,
)

const totalRoles = computed(() => store.jobRoles.length)

// ADR-823 — liste des postes : recherche, filtres service / occupation, ligne cliquable vers la fiche.
const roleSearch = ref('')
const roleDept = ref(null)
const roleOccupancy = ref('all')
const roleDeptOptions = computed(() => [...new Map(store.jobRoles.filter(r => r.department?.name).map(r => [r.department_id ?? r.department.name, { title: r.department.name, value: r.department_id ?? r.department.name }])).values()])

const filteredRoles = computed(() => store.jobRoles.filter(r =>
  (!roleSearch.value || `${r.title} ${r.description || ''}`.toLowerCase().includes(roleSearch.value.toLowerCase()))
  && (!roleDept.value || (r.department_id ?? r.department?.name) === roleDept.value)
  && (roleOccupancy.value === 'all' || (roleOccupancy.value === 'staffed' ? (r.employees_count ?? 0) > 0 : (r.employees_count ?? 0) === 0))))

const openPosition = item => router.push(`/company/workforce/organization/positions/${item.id}`)

// Bandeau « Organisation proposée » : ouvert tant que l'organisation est vide, sinon replié (à la demande).
const presetOpen = ref(false)
const hasOrganization = computed(() => store.departments.length > 0 || store.jobRoles.length > 0)

const totalRoleEmployees = computed(() =>
  store.jobRoles.reduce((sum, r) => sum + (r.employees_count ?? 0), 0),
)

onMounted(() => {
  fetchDepartments()
  fetchRoles()
  store.fetchEmployees({ perPage: 200 })
})
</script>

<template>
  <div>
    <SettingsReturnLink /> <!-- ADR-781 -->
    <!-- ADR-782 (UX6) : en-tête commun -->
    <AppPageHeader
      :title="$t('organization.title')"
      :description="$t('organization.description')"
    >
      <template #actions>
        <VBtn
          v-if="canOpen('/company/workforce/onboarding')"
          variant="tonal"
          prepend-icon="tabler-wand"
          to="/company/workforce/onboarding"
        >
          {{ $t('workforceOnboarding.launch') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <!-- Organisation proposée (preset) — ADR-636 / W-E ; ADR-823 : repliée une fois l'organisation en place -->
    <OrganizationPresetCard
      v-if="!hasOrganization || presetOpen"
      @applied="fetchDepartments(); fetchRoles(); presetOpen = false"
    />
    <div
      v-else
      class="d-flex justify-end mb-2"
    >
      <VBtn
        v-can="'workforce.manage'"
        variant="text"
        size="small"
        prepend-icon="tabler-sitemap"
        data-test="org-preset-open"
        @click="presetOpen = true"
      >
        {{ $t('organization.presetToggle') }}
      </VBtn>
    </div>

    <!-- Tabs -->
    <VCard>
      <VTabs
        v-model="currentTab"
        class="border-b"
      >
        <VTab value="departments">
          <VIcon
            icon="tabler-building"
            size="20"
            class="me-2"
          />
          {{ $t('organization.tabs.departments') }}
        </VTab>
        <VTab value="roles">
          <VIcon
            icon="tabler-briefcase"
            size="20"
            class="me-2"
          />
          {{ $t('organization.tabs.roles') }}
        </VTab>
        <VTab
          v-if="canLocations"
          value="locations"
        >
          <VIcon
            icon="tabler-map-pin"
            size="20"
            class="me-2"
          />
          {{ $t('organization.tabs.locations') }}
        </VTab>
        <VTab
          value="establishments"
          data-test="org-tab-establishments"
        >
          <VIcon
            icon="tabler-building-community"
            size="20"
            class="me-2"
          />
          {{ $t('establishments.tab') }}
        </VTab>
      </VTabs>

      <VDivider />

      <VCardText>
        <VWindow v-model="currentTab">
          <!-- Departments Tab -->
          <VWindowItem value="departments">
            <!-- Stats Row -->
            <VRow class="card-grid card-grid-xs mb-6">
              <VCol
                cols="12"
                md="4"
              >
                <VCard
                  variant="outlined"
                  class="text-center pa-4"
                >
                  <VIcon
                    icon="tabler-building"
                    size="32"
                    color="primary"
                    class="mb-2"
                  />
                  <div class="text-h5 font-weight-bold">
                    {{ totalDepartments }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ $t('organization.departments.statsTotal') }}
                  </div>
                </VCard>
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <VCard
                  variant="outlined"
                  class="text-center pa-4"
                >
                  <VIcon
                    icon="tabler-users"
                    size="32"
                    color="success"
                    class="mb-2"
                  />
                  <div class="text-h5 font-weight-bold">
                    {{ totalDeptEmployees }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ $t('organization.departments.statsEmployees') }}
                  </div>
                </VCard>
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <VCard
                  variant="outlined"
                  class="text-center pa-4"
                >
                  <VIcon
                    icon="tabler-hierarchy"
                    size="32"
                    color="info"
                    class="mb-2"
                  />
                  <div class="text-h5 font-weight-bold">
                    {{ subDepartmentsCount }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ $t('organization.departments.statsSub') }}
                  </div>
                </VCard>
              </VCol>
            </VRow>

            <div class="d-flex justify-end mb-4">
              <VBtn
                v-can="'workforce.manage'"
                color="primary"
                prepend-icon="tabler-plus"
                @click="openDeptCreate"
              >
                {{ $t('organization.departments.add') }}
              </VBtn>
            </div>

            <VDataTable
              :headers="deptHeaders"
              :items="store.departments"
              :loading="deptLoading"
              :items-per-page="15"
              class="text-no-wrap"
            >
              <!-- Name -->
              <template #item.name="{ item }">
                <div class="d-flex align-center gap-2 py-2">
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    size="34"
                  >
                    <VIcon
                      icon="tabler-building"
                      size="18"
                    />
                  </VAvatar>
                  <div>
                    <div class="font-weight-medium">
                      {{ item.name }}
                    </div>
                    <VChip
                      v-if="item.parent_id"
                      size="x-small"
                      color="secondary"
                      variant="tonal"
                      class="mt-1"
                    >
                      {{ $t('organization.departments.subDept') }}
                    </VChip>
                  </div>
                </div>
              </template>

              <!-- Manager -->
              <template #item.manager="{ item }">
                <div
                  v-if="item.manager"
                  class="d-flex align-center gap-2"
                >
                  <VAvatar
                    color="secondary"
                    variant="tonal"
                    size="30"
                  >
                    <span class="text-xs font-weight-medium">
                      {{ (item.manager.first_name?.[0] || '') + (item.manager.last_name?.[0] || '') }}
                    </span>
                  </VAvatar>
                  <span class="font-weight-medium">
                    {{ item.manager.first_name }} {{ item.manager.last_name }}
                  </span>
                </div>
                <span
                  v-else
                  class="text-medium-emphasis"
                >—</span>
              </template>

              <!-- Employee Count -->
              <template #item.employees_count="{ item }">
                <VChip
                  :color="(item.employees_count ?? 0) > 0 ? 'primary' : 'secondary'"
                  size="small"
                  variant="tonal"
                >
                  <VIcon
                    icon="tabler-users"
                    size="14"
                    class="me-1"
                  />
                  {{ item.employees_count ?? 0 }}
                </VChip>
              </template>

              <!-- Actions -->
              <template #item.actions="{ item }">
                <div
                  v-can="'workforce.manage'"
                  class="d-flex gap-1"
                >
                  <VBtn
                    :aria-label="$t('common.edit')"
                    icon
                    variant="text"
                    size="x-small"
                    color="primary"
                    @click.stop="openDeptEdit(item)"
                  >
                    <VIcon
                      icon="tabler-edit"
                      size="18"
                    />
                    <VTooltip
                      activator="parent"
                      :text="$t('common.edit')"
                      location="top"
                    />
                  </VBtn>
                  <VBtn
                    :aria-label="$t('common.delete')"
                    :title="$t('common.delete')"
                    icon
                    variant="text"
                    size="x-small"
                    color="error"
                    @click.stop="askDelete('dept', item)"
                  >
                    <VIcon
                      icon="tabler-trash"
                      size="18"
                    />
                    <VTooltip
                      activator="parent"
                      :text="$t('common.delete')"
                      location="top"
                    />
                  </VBtn>
                </div>
              </template>

              <!-- Empty state -->
              <template #no-data>
                <div class="text-center pa-8">
                  <VIcon
                    icon="tabler-building-skyscraper"
                    size="48"
                    color="secondary"
                    class="mb-4"
                  />
                  <h6 class="text-h6 mb-2">
                    {{ $t('organization.departments.empty') }}
                  </h6>
                  <p class="text-body-1 text-medium-emphasis mb-4">
                    {{ $t('organization.departments.emptyDescription') }}
                  </p>
                  <VBtn
                    v-can="'workforce.manage'"
                    color="primary"
                    prepend-icon="tabler-plus"
                    @click="openDeptCreate"
                  >
                    {{ $t('organization.departments.add') }}
                  </VBtn>
                </div>
              </template>
            </VDataTable>
          </VWindowItem>

          <!-- Job Roles Tab -->
          <VWindowItem value="roles">
            <div class="d-flex flex-wrap align-center gap-3 mb-4">
              <AppTextField
                v-model="roleSearch"
                :placeholder="$t('organization.roles.search')"
                prepend-inner-icon="tabler-search"
                clearable
                style="flex: 0 1 260px; min-inline-size: 220px;"
                data-test="positions-search"
              />
              <AppSelect
                v-if="roleDeptOptions.length"
                v-model="roleDept"
                :items="roleDeptOptions"
                :placeholder="$t('organization.roles.department')"
                clearable
                style="flex: 0 1 220px; min-inline-size: 180px;"
                data-test="positions-department"
              />
              <VChipGroup
                v-model="roleOccupancy"
                mandatory
                selected-class="text-primary"
                data-test="positions-occupancy"
              >
                <VChip
                  v-for="o in ['all', 'staffed', 'empty']"
                  :key="o"
                  :value="o"
                  label
                  variant="tonal"
                  :data-test="`positions-occupancy-${o}`"
                >
                  {{ $t(`organization.roles.occupancy.${o}`) }}
                </VChip>
              </VChipGroup>
              <VSpacer />
              <span class="text-body-2 text-medium-emphasis">{{ $t('organization.roles.summary', { n: totalRoles, p: totalRoleEmployees }) }}</span>
              <VBtn
                v-can="'workforce.manage'"
                color="primary"
                prepend-icon="tabler-plus"
                data-test="positions-add"
                @click="openRoleCreate"
              >
                {{ $t('organization.roles.add') }}
              </VBtn>
            </div>

            <VDataTable
              :headers="roleHeaders"
              :items="filteredRoles"
              hover
              data-test="positions-table"
              :loading="roleLoading"
              :items-per-page="15"
              class="text-no-wrap cursor-pointer"
              @click:row="(_, { item }) => openPosition(item)"
            >
              <!-- Title -->
              <template #item.title="{ item }">
                <div class="d-flex align-center gap-2 py-2">
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    size="34"
                  >
                    <VIcon
                      icon="tabler-briefcase"
                      size="18"
                    />
                  </VAvatar>
                  <div>
                    <RouterLink
                      :to="`/company/workforce/organization/positions/${item.id}`"
                      class="font-weight-medium text-high-emphasis"
                      data-test="position-open"
                    >
                      {{ item.title }}
                    </RouterLink>
                    <div
                      v-if="item.description"
                      class="text-body-2 text-medium-emphasis"
                    >
                      {{ item.description }}
                    </div>
                  </div>
                </div>
              </template>

              <!-- Department -->
              <template #item.department="{ item }">
                <VChip
                  v-if="item.department?.name"
                  size="small"
                  color="info"
                  variant="tonal"
                >
                  <VIcon
                    icon="tabler-building"
                    size="14"
                    class="me-1"
                  />
                  {{ item.department.name }}
                </VChip>
                <span
                  v-else
                  class="text-medium-emphasis"
                >—</span>
              </template>

              <!-- Level -->
              <template #item.level="{ item }">
                <VChip
                  v-if="item.level"
                  size="small"
                  color="secondary"
                  variant="tonal"
                >
                  {{ item.level }}
                </VChip>
                <span
                  v-else
                  class="text-medium-emphasis"
                >—</span>
              </template>

              <!-- Default Rate -->
              <template #item.default_hourly_rate_cents="{ item }">
                <span
                  v-if="item.default_hourly_rate_cents"
                  class="font-weight-medium"
                >
                  {{ formatRate(item.default_hourly_rate_cents) }}/h
                </span>
                <span
                  v-else
                  class="text-medium-emphasis"
                >—</span>
              </template>

              <!-- Employee Count -->
              <template #item.employees_count="{ item }">
                <VChip
                  :color="(item.employees_count ?? 0) > 0 ? 'primary' : 'secondary'"
                  size="small"
                  variant="tonal"
                >
                  <VIcon
                    icon="tabler-users"
                    size="14"
                    class="me-1"
                  />
                  {{ item.employees_count ?? 0 }}
                </VChip>
              </template>

              <!-- Actions -->
              <template #item.actions="{ item }">
                <div
                  v-can="'workforce.manage'"
                  class="d-flex gap-1"
                >
                  <VBtn
                    :aria-label="$t('common.edit')"
                    icon
                    variant="text"
                    size="x-small"
                    color="primary"
                    @click.stop="openRoleEdit(item)"
                  >
                    <VIcon
                      icon="tabler-edit"
                      size="18"
                    />
                    <VTooltip
                      activator="parent"
                      :text="$t('common.edit')"
                      location="top"
                    />
                  </VBtn>
                  <VBtn
                    :aria-label="$t('common.delete')"
                    :title="$t('common.delete')"
                    icon
                    variant="text"
                    size="x-small"
                    color="error"
                    @click.stop="askDelete('role', item)"
                  >
                    <VIcon
                      icon="tabler-trash"
                      size="18"
                    />
                    <VTooltip
                      activator="parent"
                      :text="$t('common.delete')"
                      location="top"
                    />
                  </VBtn>
                </div>
              </template>

              <!-- Empty state -->
              <template #no-data>
                <div class="text-center pa-8">
                  <VIcon
                    icon="tabler-briefcase-off"
                    size="48"
                    color="secondary"
                    class="mb-4"
                  />
                  <h6 class="text-h6 mb-2">
                    {{ $t('organization.roles.empty') }}
                  </h6>
                  <p class="text-body-1 text-medium-emphasis mb-4">
                    {{ $t('organization.roles.emptyDescription') }}
                  </p>
                  <VBtn
                    v-can="'workforce.manage'"
                    color="primary"
                    prepend-icon="tabler-plus"
                    @click="openRoleCreate"
                  >
                    {{ $t('organization.roles.add') }}
                  </VBtn>
                </div>
              </template>
            </VDataTable>
          </VWindowItem>

          <!-- Locations Tab (P2-C — moved from Planning, overlap H) -->
          <VWindowItem
            v-if="canLocations"
            value="locations"
          >
            <OrganizationLocations />
          </VWindowItem>

          <!-- C1 (ADR-907) — establishments : legal entity, zone, Market subdivision -->
          <VWindowItem value="establishments">
            <OrganizationEstablishments v-if="currentTab === 'establishments'" />
          </VWindowItem>
        </VWindow>
      </VCardText>
    </VCard>

    <!-- Department Drawer -->
    <VNavigationDrawer
      v-model="deptDrawerOpen"
      class="wf-scroll-drawer"
      temporary
      location="end"
      width="400"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ deptEditId ? $t('organization.departments.edit') : $t('organization.departments.add') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="deptDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <VForm @submit.prevent="submitDept">
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="deptForm.name"
                :label="$t('organization.departments.name')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="deptForm.parent_id"
                :items="departmentItems"
                :label="$t('organization.departments.parentDept')"
                clearable
              />
            </VCol>
            <VCol cols="12">
              <AppAutocomplete
                v-model="deptForm.manager_id"
                :items="employeeItems"
                :label="$t('organization.departments.manager')"
                clearable
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="deptForm.sort_order"
                :label="$t('organization.departments.sortOrder')"
                type="number"
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="deptDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  :loading="deptFormLoading"
                >
                  {{ deptEditId ? $t('common.save') : $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Job Role Drawer -->
    <VNavigationDrawer
      v-model="roleDrawerOpen"
      class="wf-scroll-drawer"
      temporary
      location="end"
      width="400"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ roleEditId ? $t('organization.roles.edit') : $t('organization.roles.add') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="roleDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>
      <VDivider />
      <div class="pa-4">
        <VForm @submit.prevent="submitRole">
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="roleForm.title"
                :label="$t('organization.roles.titleField')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppSelect
                v-model="roleForm.department_id"
                :items="departmentItems"
                :label="$t('organization.roles.department')"
                clearable
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="roleForm.level"
                :label="$t('organization.roles.level')"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="roleForm.description"
                :label="$t('organization.roles.descriptionField')"
              />
            </VCol>
            <VCol
              v-if="can('workforce.compensation_read')"
              cols="12"
            >
              <AppMoneyField
                v-model="roleForm.default_hourly_rate_cents"
                :label="$t('organization.roles.defaultRateLabel')"
                :hint="$t('organization.roles.defaultRateHint')"
                persistent-hint
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="roleDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  type="submit"
                  color="primary"
                  :loading="roleFormLoading"
                >
                  {{ roleEditId ? $t('common.save') : $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Confirmation de suppression (département / poste) — W-G1 -->
    <AppConfirmDialog
      v-model="deleteDialog"
      :title="$t('organization.deleteConfirm.title')"
      :message="$t('organization.deleteConfirm.message')"
      :item-name="deleteTarget?.name"
      :consequence="deleteTarget?.consequence"
      :loading="deleteLoading"
      :error="deleteError"
      @confirm="confirmDelete"
    />
  </div>
</template>
