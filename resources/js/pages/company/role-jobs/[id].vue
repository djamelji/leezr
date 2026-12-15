<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import LzSection from '@/components/app/LzSection.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
import RolesManager from '@/pages/company/people/_RolesManager.vue'

// MF-5 — ONE page per job role, in the Rôles space (it replaces Organisation › Postes › fiche) : what the job is,
// its main access, what it asks of the people (and applying it to those in place), the historical rules to adopt,
// its contract template, its people and open hires. Open composition : a main column for the work, a side column
// for the facts ; no tabs, no card per block. Every write keeps its existing endpoint and server rule.
definePage({ path: '/company/roles/jobs/:id(\\d+)', meta: { module: 'workforce', anyPermission: ['workforce.view', 'roles.view'] } })

const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useCan()
const { toast } = useAppToast()
const docLabel = (code, fallback) => (te(`documents.type.${code}`) ? t(`documents.type.${code}`) : fallback)

const id = computed(() => Number(route.params.id))
const position = ref(null)
const notFound = ref(false)
const canEditInfo = computed(() => can('workforce.manage'))
const canConfigure = computed(() => can('settings.manage') || can('documents.configure'))
const canRoles = computed(() => can('roles.view'))
const canManageRoles = computed(() => can('roles.manage'))

// ── the job ──
const loadPosition = async () => {
  const list = await $api('/workforce/job-roles').catch(() => [])
  const rows = Array.isArray(list) ? list : Object.values(list || {}).filter(r => r && typeof r === 'object' && r.id)

  position.value = rows.find(r => r.id === id.value) || null
  notFound.value = !position.value
}

const departments = ref([])
const editing = ref(false)
const form = ref({})
const savingInfo = ref(false)

const startEdit = async () => {
  form.value = { title: position.value.title, department_id: position.value.department_id || null, level: position.value.level || '', description: position.value.description || '',
    ...(canRate.value ? { default_hourly_rate_cents: position.value.default_hourly_rate_cents ?? null } : {}) }
  if (!departments.value.length) {
    const d = await $api('/workforce/departments')

    departments.value = (Array.isArray(d) ? d : (d.data || [])).map(x => ({ title: x.name, value: x.id }))
  }
  editing.value = true
}

const canRate = computed(() => can('workforce.compensation_read'))

const saveInfo = async () => {
  savingInfo.value = true
  try {
    const body = { ...form.value }
    if ('default_hourly_rate_cents' in body)
      body.default_hourly_rate_cents = body.default_hourly_rate_cents === '' || body.default_hourly_rate_cents === null ? null : Number.parseInt(body.default_hourly_rate_cents)
    await $api(`/workforce/job-roles/${id.value}`, { method: 'PUT', body })
    toast(t('positions.saved'), 'success')
    editing.value = false
    await loadPosition()
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { savingInfo.value = false }
}


// deleting a job : the server refuses while people or files still use it (its message is shown as is)
const deleteOpen = ref(false)
const deleting = ref(false)
const deleteError = ref('')

const removeJob = async () => {
  deleting.value = true
  deleteError.value = ''
  try {
    await $api(`/workforce/job-roles/${id.value}`, { method: 'DELETE' })
    toast(t('organization.roles.deleted'), 'success')
    router.replace('/company/roles')
  }
  catch (e) { deleteError.value = e?.data?.message || t('common.error') }
  finally { deleting.value = false }
}

const ACTIVITIES = ['driving', 'dispatching', 'management']
const activities = computed(() => position.value?.metadata?.activities || [])
const savingActivity = ref(null)

const toggleActivity = async (key, on) => {
  savingActivity.value = key
  try {
    const next = on ? [...new Set([...activities.value, key])] : activities.value.filter(a => a !== key)

    await $api(`/workforce/job-roles/${id.value}`, { method: 'PUT', body: { activities: next } })
    toast(t('l7.activity.saved'), 'success')
    await loadPosition()
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { savingActivity.value = null }
}

watchEffect(() => { if (position.value) document.title = `${position.value.title} · ${t('peopleList.tabRoles')} · Leezr` })

// ── main access, contract (Rôles space) ──
const sheet = ref(null)
const busy = ref(false)
const editingAccess = ref(null)
const accesses = ref([])

const loadSheet = async () => {
  if (!canRoles.value)
    return
  sheet.value = await $api(`/company/role-space/jobs/${id.value}`).catch(() => null)
  if (!accesses.value.length)
    accesses.value = (await $api('/company/role-space').catch(() => ({ accesses: [] }))).accesses || []
}

// MF-5 — the contract template the company chooses for this role (its own, its copy or a Platform one)
const canChooseContract = computed(() => can('workforce_contract.manage_templates'))
const contractOptions = ref(null)

const loadContractOptions = async () => {
  if (contractOptions.value === null && canChooseContract.value)
    contractOptions.value = (await $api('/company/role-space/contract-options').catch(() => ({ templates: [] }))).templates || []
}

const contractItems = computed(() => [
  { value: null, title: t('roleSpace.contractTrade') },
  ...(contractOptions.value || []).map(o => ({ value: o.code, title: o.name, props: { subtitle: o.own ? t('roleSpace.contractOwn') : t('roleSpace.contractPlatform') } })),
])

const chooseContract = async code => {
  busy.value = true
  try {
    sheet.value = await $api(`/company/role-space/jobs/${id.value}/contract`, { method: 'PUT', body: { code } })
    toast(t('roleSpace.contractChosen'), 'success')
  }
  catch (e) { toast(e?.data?.message || t('common.operationFailed'), 'error') }
  finally { busy.value = false }
}

const accessItems = computed(() => accesses.value.map(a => ({ value: a.id, title: a.name, props: { subtitle: a.is_administrative ? t('roleSpace.administrative') : '' } })))

const linkAccess = async roleId => {
  busy.value = true
  try {
    sheet.value = await $api(`/company/role-space/jobs/${id.value}/access`, { method: 'PUT', body: { company_role_id: roleId } })
    toast(t('roleSpace.linked'), 'success')
  }
  catch (e) { toast(e?.data?.message || t('common.operationFailed'), 'error') }
  finally { busy.value = false }
}

const separate = async () => {
  busy.value = true
  try {
    const d = await $api(`/company/role-space/jobs/${id.value}/separate`, { method: 'POST', body: {} })

    sheet.value = d
    toast(t('roleSpace.separated', { n: d.moved }), 'success')
  }
  catch (e) { toast(e?.data?.message || t('common.operationFailed'), 'error') }
  finally { busy.value = false }
}

const shared = computed(() => !!(sheet.value?.access && (sheet.value.access.shared_with.length || sheet.value.access.other_holders)))

// ── what the job asks (effective requirements, read) ──
const requirements = ref(null)

const loadRequirements = async () => {
  if (!canConfigure.value)
    return
  requirements.value = await $api('/workforce/requirements', { query: { scope: `job_role:${id.value}` } }).catch(() => null)
}

const reqList = kind => (requirements.value?.state?.[kind] || []).filter(r => r.state === 'required')
  .map(r => (kind === 'documents' ? docLabel(r.code, r.label) : r.label))

const requirementsLink = computed(() => ({ name: 'company-workforce-requirements', query: { scope: `job_role:${id.value}` } }))

// ── people + their file, applying the requirements to those in place (preview, then explicit confirmation) ──
const people = ref([])
const peopleLoaded = ref(false)
const application = ref(null)
const canDocs = computed(() => can('documents.view'))

const loadPeople = async () => {
  if (canDocs.value) {
    application.value = await $api(`/workforce/job-roles/${id.value}/people-documents`).catch(() => null)
    people.value = application.value?.people || []
  }
  else {
    const res = await $api('/workforce/employees', { query: { job_role_id: id.value, per_page: 100 } })

    people.value = (res.data || res || []).map(p => ({ id: p.id, name: `${p.first_name} ${p.last_name}`, status: p.status, account: !!p.user_id }))
  }
  peopleLoaded.value = true
}

const accessOf = empId => sheet.value?.people?.find(p => p.employee_id === empId)
const docName = code => docLabel(code, code)
const applyOpen = ref(false)
const applying = ref(false)
const applyTargets = computed(() => people.value.filter(p => p.to_request?.length && !p.preparatory && p.status !== 'terminated'))

const applyRequirements = async () => {
  applying.value = true
  try {
    const res = await $api(`/workforce/job-roles/${id.value}/apply-requirements`, { method: 'POST', body: { employee_ids: applyTargets.value.map(p => p.id) } })
    const n = Object.values(res.created || {}).reduce((a, c) => a + c.length, 0)

    toast(t('positions.apply.done', { n }), 'success')
    applyOpen.value = false
    await loadPeople()
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error'), 'error') }
  finally { applying.value = false }
}

// ── historical rules to adopt (read only, explicit adoption) — progressive disclosure ──
const proposal = ref(null)
const selected = ref([])
const adoptPreview = ref(null)
const adopting = ref(false)
const repriseOpen = ref(false)

const loadProposal = async () => {
  proposal.value = await $api('/workforce/requirements/proposal', { query: { scope: `job_role:${id.value}` } }).catch(() => null)
  selected.value = []
}

watch(repriseOpen, v => { if (v && !proposal.value) loadProposal() })

const selectable = item => ['new', 'partial'].includes(item.status)
const itemLabel = item => (item.kind === 'document' ? docLabel(item.code, item.label) : item.label)
const ruleText = o => t(`positions.reprise.rule.${o.rule}`, { role: o.role, n: o.people })

const adoptItems = () => selected.value.map(key => { const [kind, code] = key.split(':') 

  return { kind, code, state: 'required' } })

const previewAdoption = async () => {
  try { adoptPreview.value = await $api('/workforce/requirements/preview', { method: 'POST', body: { scope: `job_role:${id.value}`, items: adoptItems() } }) }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
}

const adopt = async () => {
  adopting.value = true
  try {
    await $api('/workforce/requirements', { method: 'POST', body: { scope: `job_role:${id.value}`, items: adoptItems() } })
    toast(t('positions.reprise.adopted', { n: selected.value.length }), 'success')
    adoptPreview.value = null
    await Promise.all([loadProposal(), loadRequirements()])
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { adopting.value = false }
}

// ── open hires on this job ──
const canHiring = computed(() => can('workforce.manage'))
const hiringFiles = ref([])

const loadHiring = async () => {
  if (!canHiring.value)
    return
  hiringFiles.value = (await $api('/workforce/onboarding-files', { query: { job_role_id: id.value } }).catch(() => ({ invitations: [] }))).invitations || []
}

const openHiring = computed(() => hiringFiles.value.filter(f => !['done', 'abandoned'].includes(f.bucket)))

const loadAll = () => Promise.all([loadPosition(), loadSheet(), loadRequirements(), loadPeople(), loadHiring()])

onMounted(loadAll)
watch(id, loadAll)
useRealtimeSubscription('rbac.changed', () => loadSheet())
let poll = null
onMounted(() => { poll = setInterval(() => { if (document.visibilityState === 'visible' && !editing.value && !editingAccess.value && !busy.value) { loadSheet(); loadPeople() } }, 30000) })
onBeforeUnmount(() => clearInterval(poll))
</script>

<template>
  <div>
    <VAlert
      v-if="notFound"
      type="warning"
      variant="tonal"
      :title="t('positions.notFoundTitle')"
      :text="t('positions.notFoundMessage')"
      data-test="position-not-found"
    />

    <VProgressLinear
      v-else-if="!position"
      indeterminate
    />

    <template v-else>
      <AppPageHeader
        :back="{ to: '/company/roles', label: t('peopleList.tabRoles') }"
        :title="position.title"
        :description="[position.department?.name, position.level, t('positions.peopleCount', { n: position.employees_count ?? 0 })].filter(Boolean).join(' · ')"
        data-test="position-header"
      >
        <template
          v-if="canEditInfo && !editing"
          #actions
        >
          <VBtn
            variant="tonal"
            prepend-icon="tabler-edit"
            data-test="position-edit"
            @click="startEdit"
          >
            {{ t('common.edit') }}
          </VBtn>
        </template>
      </AppPageHeader>

      <div class="lz-job">
        <!-- main column : the work -->
        <div class="lz-job__main">
          <LzSection
            v-if="editing"
            :title="t('common.edit')"
          >
            <div class="lz-job__form">
              <AppTextField
                v-model="form.title"
                :label="t('positions.fields.title')"
              />
              <AppSelect
                v-model="form.department_id"
                :items="departments"
                :label="t('positions.fields.department')"
                clearable
              />
              <AppTextField
                v-model="form.level"
                :label="t('positions.fields.level')"
              />
              <AppTextField
                v-if="canRate"
                v-model="form.default_hourly_rate_cents"
                type="number"
                :label="t('organization.roles.defaultRate')"
                data-test="position-rate"
              />
              <AppTextarea
                v-model="form.description"
                :label="t('positions.fields.description')"
                rows="3"
                class="lz-job__wide"
              />
            </div>
            <div class="d-flex gap-2 mt-4">
              <VBtn
                :loading="savingInfo"
                data-test="position-save"
                @click="saveInfo"
              >
                {{ t('common.save') }}
              </VBtn>
              <VBtn
                variant="text"
                @click="editing = false"
              >
                {{ t('common.cancel') }}
              </VBtn>
              <VSpacer />
              <VBtn
                variant="text"
                color="error"
                prepend-icon="tabler-trash"
                data-test="position-delete"
                @click="deleteOpen = true"
              >
                {{ t('roleSpace.delete') }}
              </VBtn>
            </div>
          </LzSection>
          <p
            v-else-if="position.description"
            class="lz-job__description"
          >
            {{ position.description }}
          </p>

          <LzSection
            v-if="canConfigure"
            :title="t('roleSpace.sheet.asks')"
            data-test="position-effective"
          >
            <template #action>
              <VBtn
                variant="text"
                size="small"
                :to="requirementsLink"
                data-test="position-effective-edit-fields"
              >
                {{ t('roleSpace.edit') }}
              </VBtn>
            </template>
            <div
              v-if="application && application.authority !== 'position'"
              class="lz-note"
              data-test="position-authority-role"
            >
              {{ t('positions.effective.roleAuthority') }}
            </div>
            <div
              v-for="kind in ['documents', 'fields']"
              :key="kind"
              class="lz-job__asks"
            >
              <span class="lz-job__asks-label">{{ t(`positions.effective.${kind}`, { n: reqList(kind).length }) }}</span>
              <div class="d-flex flex-wrap gap-1">
                <span
                  v-for="label in reqList(kind)"
                  :key="label"
                  class="lz-tag"
                >{{ label }}</span>
                <span
                  v-if="!reqList(kind).length"
                  class="text-body-2 text-disabled"
                >{{ t('positions.effective.none') }}</span>
              </div>
            </div>
            <div
              v-if="application?.to_request_total && can('documents.manage')"
              class="lz-job__apply"
            >
              <span>{{ t('positions.apply.summary', { n: application.to_request_total, p: applyTargets.length }) }}</span>
              <VBtn
                size="small"
                prepend-icon="tabler-send"
                data-test="position-apply-open"
                @click="applyOpen = true"
              >
                {{ t('positions.apply.action') }}
              </VBtn>
            </div>

            <!-- historical rules : on demand -->
            <button
              type="button"
              class="lz-disclosure"
              :aria-expanded="repriseOpen"
              data-test="position-tab-reprise"
              @click="repriseOpen = !repriseOpen"
            >
              <VIcon
                :icon="repriseOpen ? 'tabler-chevron-down' : 'tabler-chevron-right'"
                size="16"
              />
              {{ t('positions.tabs.reprise') }}
            </button>
            <div
              v-if="repriseOpen"
              class="lz-job__reprise"
            >
              <VProgressLinear
                v-if="!proposal"
                indeterminate
              />
              <template v-else>
                <p class="text-body-2 text-medium-emphasis mb-2">
                  {{ t('positions.reprise.intro') }} {{ t('positions.reprise.people', { n: proposal.people.total, a: proposal.people.accountless, r: proposal.people.without_role }) }}
                </p>
                <div
                  v-if="!proposal.items.length"
                  class="text-medium-emphasis"
                  data-test="position-reprise-empty"
                >
                  {{ t('positions.reprise.empty') }}
                </div>
                <div class="lz-rows">
                  <label
                    v-for="item in proposal.items"
                    :key="`${item.kind}:${item.code}`"
                    class="lz-row lz-row--static"
                    data-test="position-reprise-item"
                  >
                    <span class="lz-row__main">
                      <span class="lz-row__title">{{ itemLabel(item) }}</span>
                      <span class="lz-row__sub">{{ item.origins.map(ruleText).join(' · ') }}</span>
                      <span
                        v-if="item.not_from.length"
                        class="lz-row__sub text-warning"
                      >{{ t('positions.reprise.notFrom', { roles: item.not_from.map(r => `${r.role} (${r.people})`).join(', ') }) }}</span>
                    </span>
                    <span class="lz-row__meta">
                      <span class="lz-tag">{{ t(`positions.reprise.status.${item.status}`) }}</span>
                    </span>
                    <VCheckbox
                      v-model="selected"
                      :value="`${item.kind}:${item.code}`"
                      :disabled="!selectable(item)"
                      density="compact"
                      hide-details
                    />
                  </label>
                </div>
                <p
                  v-if="proposal.hidden_by_roles.length || proposal.visibility_rules"
                  class="lz-note mt-3"
                >
                  {{ t('positions.reprise.notCarried', { n: proposal.hidden_by_roles.length + proposal.visibility_rules }) }}
                </p>
                <div class="d-flex flex-wrap align-center gap-3 mt-3">
                  <VBtn
                    size="small"
                    variant="tonal"
                    :disabled="!selected.length"
                    data-test="position-reprise-preview"
                    @click="previewAdoption"
                  >
                    {{ t('positions.reprise.preview', { n: selected.length }) }}
                  </VBtn>
                  <template v-if="adoptPreview">
                    <span
                      class="text-body-2"
                      data-test="position-reprise-preview-result"
                    >{{ t('positions.reprise.previewResult', { n: adoptPreview.changes?.added?.length ?? 0, p: adoptPreview.people?.total ?? adoptPreview.people ?? 0 }) }}</span>
                    <VBtn
                      size="small"
                      :loading="adopting"
                      data-test="position-reprise-adopt"
                      @click="adopt"
                    >
                      {{ t('positions.reprise.adopt') }}
                    </VBtn>
                  </template>
                </div>
                <p class="text-caption text-medium-emphasis mt-2">
                  {{ t('positions.reprise.consequences') }}
                </p>
              </template>
            </div>
          </LzSection>

          <LzSection
            :title="t('positions.tabs.people', { n: people.length })"
            :hint="t('positions.peopleScope')"
          >
            <div
              class="lz-rows"
              data-test="position-people"
            >
              <RouterLink
                v-for="p in people"
                :key="p.id"
                class="lz-row"
                :to="`/company/people/employee-${p.id}`"
              >
                <span class="lz-row__main">
                  <span class="lz-row__title">{{ p.name }}</span>
                  <span class="lz-row__sub">{{ [t(`positions.status.${p.preparatory ? 'preparatory' : p.status}`), accessOf(p.id)?.access?.name || (p.account ? t('positions.withAccount') : t('positions.withoutAccount'))].join(' · ') }}</span>
                </span>
                <span class="lz-row__meta">
                  <span
                    v-if="accessOf(p.id)?.differs"
                    class="lz-tag lz-tag--warn"
                  >{{ t('roleSpace.differs') }}</span>
                  <span
                    v-if="accessOf(p.id)?.exceptions"
                    class="lz-tag"
                  >{{ t('roleSpace.exceptions', { n: accessOf(p.id).exceptions }) }}</span>
                  <span
                    v-if="p.complete !== undefined"
                    class="lz-tag"
                    :class="{ 'lz-tag--warn': !p.complete && p.to_request.length }"
                    :data-test="`position-person-state-${p.id}`"
                  >{{ p.complete ? t('positions.file.complete') : p.to_request.length ? t('positions.file.missing', { n: p.to_request.length }) : t('positions.file.requested', { n: p.requested.length }) }}</span>
                </span>
                <VIcon
                  class="lz-row__go"
                  icon="tabler-chevron-right"
                  size="16"
                />
              </RouterLink>
              <div
                v-if="peopleLoaded && !people.length"
                class="lz-empty-line"
              >
                {{ t('positions.noPeople') }}
              </div>
            </div>
          </LzSection>
        </div>

        <!-- side column : the facts -->
        <aside class="lz-job__side">
          <section
            v-if="canRoles && sheet"
            class="lz-block"
            data-test="role-sheet-access-block"
          >
            <h3 class="lz-block__label">
              {{ t('roleSpace.sheet.access') }}
            </h3>
            <template v-if="sheet.access">
              <div class="d-flex align-center gap-2">
                <span
                  class="text-h6"
                  data-test="role-sheet-access"
                >{{ sheet.access.name }}</span>
                <span
                  v-if="sheet.access.is_administrative"
                  class="lz-tag lz-tag--accent"
                >{{ t('roleSpace.administrative') }}</span>
              </div>
              <div class="text-body-2 text-medium-emphasis">
                {{ t('roleSpace.rights', { n: sheet.access.rights }) }} · {{ t(`roleSpace.source.${sheet.access.source}`) }}
              </div>
              <div
                v-if="shared"
                class="text-body-2 mt-2"
                data-test="role-sheet-shared"
              >
                {{ sheet.access.shared_with.length ? t('roleSpace.sharedWith', { jobs: sheet.access.shared_with.join(', ') }) : t('roleSpace.sharedPeople', { n: sheet.access.other_holders }) }}
              </div>
              <div
                v-if="canManageRoles"
                class="d-flex flex-wrap gap-2 mt-3"
              >
                <VBtn
                  v-if="!shared"
                  size="small"
                  prepend-icon="tabler-adjustments"
                  data-test="role-sheet-customise"
                  @click="editingAccess = sheet.access.id"
                >
                  {{ t('roleSpace.customise') }}
                </VBtn>
                <VBtn
                  v-else
                  size="small"
                  prepend-icon="tabler-git-fork"
                  :loading="busy"
                  data-test="role-sheet-separate"
                  @click="separate"
                >
                  {{ t('roleSpace.separate') }}
                </VBtn>
                <VMenu>
                  <template #activator="{ props: p }">
                    <VBtn
                      v-bind="p"
                      size="small"
                      variant="text"
                      data-test="role-sheet-change"
                    >
                      {{ t('roleSpace.change') }}
                    </VBtn>
                  </template>
                  <VList
                    density="compact"
                    max-height="320"
                  >
                    <VListItem
                      v-for="a in accessItems.filter(i => i.value !== sheet.access.id)"
                      :key="a.value"
                      :title="a.title"
                      :subtitle="a.props.subtitle"
                      @click="linkAccess(a.value)"
                    />
                  </VList>
                </VMenu>
              </div>
              <p
                v-if="canManageRoles && shared"
                class="text-caption text-medium-emphasis mt-2 mb-0"
              >
                {{ t('roleSpace.separateHint') }}
              </p>
            </template>
            <template v-else>
              <p class="text-body-2 mb-2">
                {{ sheet.proposal ? t('roleSpace.proposal', { name: sheet.proposal.name }) : t('roleSpace.noAccessYet') }}
              </p>
              <div
                v-if="canManageRoles"
                class="d-flex flex-column gap-2"
              >
                <VBtn
                  v-if="sheet.proposal"
                  size="small"
                  :loading="busy"
                  data-test="role-sheet-use-proposal"
                  @click="linkAccess(sheet.proposal.id)"
                >
                  {{ t('roleSpace.useProposal') }}
                </VBtn>
                <AppAutocomplete
                  :items="accessItems"
                  :placeholder="t('roleSpace.choose')"
                  density="compact"
                  data-test="role-sheet-choose"
                  @update:model-value="v => v && linkAccess(v)"
                />
              </div>
            </template>
          </section>

          <section
            v-if="sheet"
            class="lz-block"
          >
            <h3 class="lz-block__label">
              {{ t('roleSpace.sheet.contract') }}
            </h3>
            <div
              v-if="sheet.contract"
              class="d-flex align-center flex-wrap gap-2"
            >
              <span
                v-if="!canChooseContract"
                data-test="role-contract-name"
              >{{ sheet.contract.name }}</span>
              <span
                v-if="sheet.contract.personalised"
                class="lz-tag"
              >{{ t('roleSpace.personalised') }}</span>
              <VBtn
                size="small"
                variant="text"
                to="/company/documents/templates"
              >
                {{ t('roleSpace.open') }}
              </VBtn>
            </div>
            <p
              v-else
              class="text-body-2 text-medium-emphasis mb-0"
            >
              {{ t('roleSpace.noContract') }}
            </p>
            <p
              v-if="sheet.contract_choice && sheet.contract"
              class="text-caption text-medium-emphasis mb-0"
            >
              {{ t('roleSpace.contractChosenByCompany') }}
            </p>
            <AppSelect
              v-if="canChooseContract"
              class="mt-3"
              :model-value="sheet.contract_choice"
              :items="contractItems"
              :label="t('roleSpace.contractChoose')"
              :disabled="busy"
              data-test="role-contract-choose"
              @focus="loadContractOptions"
              @click="loadContractOptions"
              @update:model-value="chooseContract"
            />
          </section>

          <section
            class="lz-block"
            data-test="position-activities"
          >
            <h3 class="lz-block__label">
              {{ t('l7.activity.title') }}
            </h3>
            <p class="text-caption text-medium-emphasis mb-1">
              {{ t('l7.activity.hint') }}
            </p>
            <template v-if="canEditInfo">
              <VSwitch
                v-for="a in ACTIVITIES"
                :key="a"
                :model-value="activities.includes(a)"
                :label="t(`l7.activity.${a}`)"
                :loading="savingActivity === a"
                :disabled="!!savingActivity"
                density="compact"
                hide-details
                :data-test="`position-activity-${a}`"
                @update:model-value="v => toggleActivity(a, v)"
              />
            </template>
            <div
              v-else
              class="d-flex flex-wrap gap-1"
            >
              <span
                v-for="a in activities"
                :key="a"
                class="lz-tag"
              >{{ t(`l7.activity.${a}`) }}</span>
              <span
                v-if="!activities.length"
                class="text-disabled text-body-2"
              >{{ t('l7.activity.none') }}</span>
            </div>
          </section>

          <section
            v-if="canHiring"
            class="lz-block"
            data-test="position-usage"
          >
            <h3 class="lz-block__label">
              {{ t('positions.usage.hiring', { n: openHiring.length }) }}
            </h3>
            <div class="lz-rows">
              <RouterLink
                v-for="f in openHiring"
                :key="f.id"
                class="lz-row"
                :to="`/company/workforce/hiring/${f.id}`"
                :data-test="`position-usage-file-${f.id}`"
              >
                <span class="lz-row__main">
                  <span class="lz-row__title">{{ f.name || t('positions.usage.unnamed') }}</span>
                  <span class="lz-row__sub">{{ t(`hiring.bucket.${f.bucket}`, f.bucket) }}</span>
                </span>
                <span />
                <VIcon
                  class="lz-row__go"
                  icon="tabler-chevron-right"
                  size="16"
                />
              </RouterLink>
            </div>
            <VBtn
              size="small"
              variant="text"
              prepend-icon="tabler-user-plus"
              class="mt-2"
              to="/company/workforce/hiring"
              data-test="position-usage-hiring-link"
            >
              {{ t('positions.usage.openHiring') }}
            </VBtn>
          </section>
        </aside>
      </div>
    </template>

    <RolesManager
      v-if="editingAccess"
      :key="`edit-${editingAccess}`"
      :role-id="editingAccess"
      @saved="loadSheet"
      @close="editingAccess = null"
    />

    <AppDialog
      v-model="deleteOpen"
      :title="t('roleSpace.deleteTitle', { name: position?.title || '' })"
    >
      <p class="text-body-2">
        {{ t('roleSpace.deleteText') }}
      </p>
      <p
        v-if="deleteError"
        class="lz-note text-error"
        data-test="position-delete-error"
      >
        {{ deleteError }}
      </p>
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="text"
          @click="deleteOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          :loading="deleting"
          data-test="position-delete-confirm"
          @click="removeJob"
        >
          {{ t('roleSpace.delete') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="applyOpen"
      :title="t('positions.apply.title')"
    >
      <p
        v-if="!application?.can_apply"
        class="lz-note"
      >
        {{ t('positions.effective.role') }}
      </p>
      <p class="text-body-2">
        {{ t('positions.apply.intro') }}
      </p>
      <div class="lz-rows">
        <div
          v-for="p in applyTargets"
          :key="p.id"
          class="lz-row lz-row--static"
        >
          <span class="lz-row__main">
            <span class="lz-row__title">{{ p.name }}</span>
            <span class="lz-row__sub">{{ p.to_request.map(docName).join(', ') }}</span>
          </span>
          <span /><span />
        </div>
      </div>
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="text"
          @click="applyOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :disabled="!application?.can_apply || !applyTargets.length"
          :loading="applying"
          data-test="position-apply-confirm"
          @click="applyRequirements"
        >
          {{ t('positions.apply.confirm') }}
        </VBtn>
      </div>
    </AppDialog>
  </div>
</template>

<style scoped>
.lz-job { display: grid; grid-template-columns: minmax(0, 1fr); gap: 2.5rem; margin-block-start: 1.5rem; }
@media (min-width: 1100px) { .lz-job { grid-template-columns: minmax(0, 1fr) 20rem; gap: 3.5rem; } }
.lz-job__side { align-self: start; }
@media (min-width: 1100px) { .lz-job__side { position: sticky; inset-block-start: 5rem; } }
.lz-job__description { max-inline-size: 70ch; margin: 0 0 2rem; white-space: pre-line; text-wrap: pretty; font-size: 1rem; line-height: 1.6; }
.lz-job__form { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 1rem; }
.lz-job__wide { grid-column: 1 / -1; }
.lz-job__asks { display: grid; grid-template-columns: 11rem minmax(0, 1fr); gap: 0.25rem 1rem; padding-block: 0.75rem; border-block-end: 1px solid var(--lz-hairline); }
@media (max-width: 600px) { .lz-job__asks { grid-template-columns: 1fr; } }
.lz-job__asks-label { font-size: 0.875rem; color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)); }
.lz-job__apply { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding-block: 0.875rem; font-size: 0.875rem; }
.lz-job__reprise { padding-block: 0.5rem 1rem; }
</style>
