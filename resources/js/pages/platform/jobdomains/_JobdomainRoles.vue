<script setup>
// MF-5 — « Rôles du métier » : ONE list of the trade's roles. A role is a canonical identity (server) that links, explicitly,
// its job function (identity, activities, information and documents asked), its MAIN access (permission sets, shared by
// several roles when relevant) and its contract templates (the trade's own or a common one, associated without copy).
// Administrative roles (owner, accountant…) carry an access only : no contract, population or qualification is asked.
// The engines stay distinct : changing an access never touches a contract. One sheet per role, everything configured there.
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
import JobdomainFunctionDialog from './_JobdomainFunctionDialog.vue'
import JobdomainContractDialog from './_JobdomainContractDialog.vue'

const props = defineProps({
  jobdomainId: { type: Number, required: true },
  canManage: { type: Boolean, default: false },
  canReview: { type: Boolean, default: false },
})

const emit = defineEmits(['edit-access', 'go', 'changed'])
const { t, te } = useI18n()
const { toast } = useAppToast()

const data = ref(null) // roles, unlinked, access_roles, draft, published_version
const fx = ref(null) // job functions (options, departments) — the function editor's source
const busy = ref(null)
const sheetId = ref(null)
const fnEdit = ref(null) // { function, isNew }
const contractFor = ref(null)
const creating = ref(null) // { label, kind, access_role_key }
const reuse = ref(null) // template id chosen to associate
const templates = ref([])

const load = async () => {
  const [roles, functions, lib] = await Promise.all([
    $platformApi(`/jobdomains/${props.jobdomainId}/roles`),
    $platformApi(`/jobdomains/${props.jobdomainId}/functions`),
    $platformApi(`/jobdomains/${props.jobdomainId}/contract-library`).catch(() => ({ templates: [] })),
  ])

  data.value = roles
  fx.value = functions
  templates.value = lib.templates || []
}

onMounted(load)

const commonLine = c => (c.other_trades?.length ? t('jdRoles.contract.common', { n: c.other_trades.length }) : t('jdRoles.contract.commonAlone'))

// a common model is managed in the trade's library (below the roles) : close the sheet and bring its row into view
const showInLibrary = async id => {
  sheetId.value = null
  await nextTick()

  const row = document.querySelector(`[data-test="contract-tpl-${id}"]`)

  row?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  row?.classList.add('lz-flash')
  setTimeout(() => row?.classList.remove('lz-flash'), 1600)
}

// MF-5 realtime : another session changes this trade → the list and the open sheet refresh in place (SSE ; a 30 s poll
// while the page is visible is the fallback when the stream is down)
useRealtimeSubscription('jobdomain.updated', e => { if (!e?.payload?.jobdomain_id || Number(e.payload.jobdomain_id) === Number(props.jobdomainId)) load() })

const poll = setInterval(() => { if (document.visibilityState === 'visible') load().catch(() => {}) }, 30000)

onBeforeUnmount(() => clearInterval(poll))

const sheet = computed(() => data.value?.roles.find(r => r.id === sheetId.value) || null)
const professional = computed(() => (data.value?.roles || []).filter(r => r.kind === 'professional'))
const administrative = computed(() => (data.value?.roles || []).filter(r => r.kind === 'administrative'))
const toComplete = computed(() => (data.value?.roles || []).filter(r => r.missing.length).length)

const run = async (key, fn, ok) => {
  busy.value = key
  try {
    const res = await fn()
    if (res?.roles)
      data.value = res
    if (ok)
      toast(ok, 'success')
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {}).flat().join(' · ') || t('common.error'), 'error') }
  finally { busy.value = null }
}

const patchRole = (role, body, ok = t('jdRoles.saved')) => run(`role-${role.id}`, () => $platformApi(`/jobdomains/${props.jobdomainId}/roles/${role.id}`, { method: 'PUT', body }), ok)

const create = () => run('create', async () => {
  const res = await $platformApi(`/jobdomains/${props.jobdomainId}/roles`, { method: 'POST', body: creating.value })
  const made = res.roles.find(r => r.label === creating.value.label) || res.roles.at(-1)

  creating.value = null
  sheetId.value = made?.id ?? null
  await load()

  return res
}, t('jdRoles.created'))

const removeRole = role => run(`remove-${role.id}`, async () => {
  const res = await $platformApi(`/jobdomains/${props.jobdomainId}/roles/${role.id}`, { method: 'DELETE' })

  sheetId.value = null

  return res
}, t('jdRoles.removed'))

// the job function is edited in its own dialog, saved in the trade's draft (published with « Publier les rôles »)
const editFunction = role => { fnEdit.value = { function: fx.value.functions.find(f => f.key === role.function.key), isNew: false } }

const applyFunction = f => run('function', async () => {
  const rows = fx.value.functions.map(x => (x.key === f.key ? f : x))

  fx.value = await $platformApi(`/jobdomains/${props.jobdomainId}/functions`, { method: 'PUT', body: { functions: rows, departments: fx.value.departments } })
  fnEdit.value = null

  return $platformApi(`/jobdomains/${props.jobdomainId}/roles`)
}, t('jdRoles.functionSaved'))

const publish = () => run('publish', async () => {
  await $platformApi(`/jobdomains/${props.jobdomainId}/functions/publish`, { method: 'POST' })
  await load()
}, t('jdRoles.published'))

const associate = (role, templateId, detach = false) => run(`tpl-${templateId}`, async () => {
  const res = await $platformApi(`/jobdomains/${props.jobdomainId}/roles/${role.id}/contracts`, { method: 'POST', body: { template_id: templateId, detach } })

  reuse.value = null
  templates.value = (await $platformApi(`/jobdomains/${props.jobdomainId}/contract-library`).catch(() => ({ templates: templates.value }))).templates || templates.value

  return res
}, detach ? t('jdRoles.contract.detached') : t('jdRoles.contract.attached'))

// MF-5 : « duplicate to adapt » — the copy (this trade's own draft) replaces the source for this role, then the editor opens
const router = useRouter()
const route = useRoute()

const duplicateFor = async (role, templateId) => {
  busy.value = `dup-${templateId}`
  try {
    const res = await $platformApi(`/jobdomains/${props.jobdomainId}/roles/${role.id}/contracts/duplicate`, { method: 'POST', body: { template_id: templateId } })

    toast(t('jdRoles.contract.duplicated'), 'success')
    router.push({ path: `/platform/contract-templates/${res.template_id}`, query: { from: route.fullPath } })
  }
  catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { busy.value = null }
}

const reusable = role => templates.value.filter(tp => !role.contracts.some(c => c.id === tp.id))

const MISSING_TONE = { function: 'warning', access: 'warning', contract: 'info', access_link: 'info' }
const contractState = c => (c.is_active ? (c.legal_status === 'validated' ? 'published' : 'published_unvalidated') : (c.status === 'archived' ? 'archived' : 'draft'))
const STATE_COLOR = { published: 'success', published_unvalidated: 'warning', draft: 'secondary', archived: 'secondary' }
const docLabel = code => (te(`documents.type.${code}`) ? t(`documents.type.${code}`) : null) || fx.value?.options?.documents.find(d => d.code === code)?.label || fx.value?.options?.fields.find(d => d.code === code)?.label || code
const accessItems = computed(() => [{ value: null, title: t('jdRoles.access.none') }, ...(data.value?.access_roles || []).map(a => ({ value: a.key, title: a.name, props: { subtitle: t('jdRoles.access.sets', { n: a.bundles }) } }))])
</script>

<template>
  <div
    v-if="data"
    data-test="jd-roles"
  >
    <!-- the whole trade in one line : what it has, what remains, what is not published -->
    <div class="d-flex flex-wrap align-center gap-3 mb-4">
      <div class="text-body-1">
        {{ t('jdRoles.summary', { professional: professional.length, administrative: administrative.length }) }}
        <span
          v-if="toComplete"
          class="text-warning"
        > · {{ t('jdRoles.toComplete', { n: toComplete }) }}</span>
      </div>
      <VSpacer />
      <template v-if="canManage">
        <VBtn
          variant="text"
          prepend-icon="tabler-shield-lock"
          data-test="jd-roles-access"
          @click="emit('edit-access')"
        >
          {{ t('jdRoles.accessEditor.title') }}
        </VBtn>
        <VBtn
          variant="tonal"
          prepend-icon="tabler-plus"
          data-test="jd-role-add"
          @click="creating = { label: '', kind: 'professional', access_role_key: null }"
        >
          {{ t('jdRoles.add') }}
        </VBtn>
        <VChip
          v-if="data.draft"
          size="small"
          label
          variant="tonal"
          color="warning"
          data-test="jd-roles-draft"
        >
          {{ t('jdRoles.toPublish') }}
        </VChip>
        <VBtn
          v-if="data.draft || !data.published_version"
          color="primary"
          prepend-icon="tabler-send"
          :loading="busy === 'publish'"
          data-test="jd-roles-publish"
          @click="publish"
        >
          {{ t('jdRoles.publish') }}
        </VBtn>
      </template>
    </div>

    <template
      v-for="group in [{ key: 'professional', rows: professional }, { key: 'administrative', rows: administrative }]"
      :key="group.key"
    >
      <div class="text-overline mt-2">
        {{ t(`jdRoles.group.${group.key}`) }}
      </div>
      <div
        v-if="!group.rows.length"
        class="text-body-2 text-medium-emphasis mb-4"
      >
        {{ t(`jdRoles.empty.${group.key}`) }}
      </div>
      <div
        v-else
        class="border rounded mb-6"
      >
        <button
          v-for="(r, i) in group.rows"
          :key="r.id"
          type="button"
          class="jd-role-row d-flex flex-wrap align-center gap-3 px-4 py-3 w-100 text-start"
          :class="{ 'border-t': i }"
          :data-test="`jd-role-${r.key}`"
          @click="sheetId = r.id"
        >
          <div
            class="flex-grow-1"
            style="min-inline-size: 200px;"
          >
            <div class="font-weight-medium text-high-emphasis">
              {{ r.label }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              <template v-if="r.access">
                {{ t('jdRoles.access.line', { name: r.access.name }) }}<template v-if="r.access.shared_with">
                  · {{ t('jdRoles.access.shared', { n: r.access.shared_with }) }}
                </template>
              </template>
              <template v-else>
                {{ t('jdRoles.access.missing') }}
              </template>
              <template v-if="r.kind === 'professional' && r.function">
                <template v-if="r.contracts.length">
                  · {{ t('jdRoles.contractsCount', { n: r.contracts.length }) }}
                </template>
                <template v-if="r.function.requirements.length">
                  · {{ t('jdRoles.requirementsCount', { n: r.function.requirements.length }) }}
                </template>
              </template>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-1">
            <VChip
              v-for="m in r.missing"
              :key="m"
              size="small"
              label
              variant="tonal"
              :color="MISSING_TONE[m]"
            >
              {{ t(`jdRoles.missing.${m}`) }}
            </VChip>
          </div>
          <VIcon
            icon="tabler-chevron-right"
            size="18"
            class="text-disabled"
          />
        </button>
      </div>
    </template>

    <!-- items an engine holds that no role links yet (created elsewhere) : said, attachable from a role's sheet -->
    <VAlert
      v-if="data.unlinked.functions.length || data.unlinked.access.length"
      type="warning"
      variant="tonal"
      class="mb-4"
      data-test="jd-roles-unlinked"
    >
      {{ t('jdRoles.unlinked', { list: [...data.unlinked.functions.map(f => f.title), ...data.unlinked.access.map(a => a.name)].join(', ') }) }}
    </VAlert>
  </div>
  <VProgressLinear
    v-else
    indeterminate
  />

  <!-- ONE sheet per role -->
  <AppDrawer
    :model-value="!!sheet"
    :title="sheet?.label || ''"
    :subtitle="sheet ? t(`jdRoles.kind.${sheet.kind}`) : ''"
    :width="640"
    data-test="jd-role-sheet"
    @update:model-value="v => { if (!v) sheetId = null }"
  >
    <template v-if="sheet">
      <!-- nature -->
      <section class="mb-6">
        <div class="text-overline">
          {{ t('jdRoles.sheet.nature') }}
        </div>
        <VRadioGroup
          :model-value="sheet.kind"
          inline
          hide-details
          :disabled="!canManage"
          data-test="jd-role-kind"
          @update:model-value="k => k !== sheet.kind && patchRole(sheet, { kind: k })"
        >
          <VRadio
            value="professional"
            :label="t('jdRoles.kind.professional')"
          />
          <VRadio
            value="administrative"
            :label="t('jdRoles.kind.administrative')"
          />
        </VRadioGroup>
      </section>

      <!-- access -->
      <section
        class="mb-6"
        data-test="jd-role-access"
      >
        <div class="text-overline">
          {{ t('jdRoles.sheet.access') }}
        </div>
        <AppSelect
          :model-value="sheet.access?.key ?? null"
          :items="accessItems"
          :label="t('jdRoles.access.label')"
          :hint="t('jdRoles.access.hint')"
          persistent-hint
          :disabled="!canManage"
          data-test="jd-role-access-select"
          @update:model-value="k => patchRole(sheet, { access_role_key: k })"
        />
        <VAlert
          v-if="sheet.access_link === 'proposed'"
          type="info"
          variant="tonal"
          density="compact"
          class="mt-2"
        >
          {{ t('jdRoles.access.proposed') }}
          <template
            v-if="canManage"
            #append
          >
            <VBtn
              size="small"
              color="primary"
              data-test="jd-role-access-confirm"
              @click="patchRole(sheet, { confirm_access: true })"
            >
              {{ t('jdRoles.access.confirm') }}
            </VBtn>
          </template>
        </VAlert>
        <div
          v-if="sheet.access"
          class="d-flex flex-wrap align-center gap-2 mt-2"
        >
          <span class="text-body-2">{{ t('jdRoles.access.sets', { n: sheet.access.bundles }) }}<template v-if="sheet.access.shared_with"> · {{ t('jdRoles.access.shared', { n: sheet.access.shared_with }) }}</template></span>
          <VSpacer />
          <VBtn
            v-if="canManage"
            size="small"
            variant="text"
            prepend-icon="tabler-shield-lock"
            data-test="jd-role-access-edit"
            @click="emit('edit-access')"
          >
            {{ t('jdRoles.access.edit') }}
          </VBtn>
        </div>
      </section>

      <!-- job function : identity, activities, information and documents asked (professional only) -->
      <section
        v-if="sheet.kind === 'professional'"
        class="mb-6"
        data-test="jd-role-function"
      >
        <div class="text-overline">
          {{ t('jdRoles.sheet.function') }}
        </div>
        <template v-if="sheet.function">
          <div class="text-body-2 mb-2">
            {{ [sheet.function.category && (te(`jdFunctions.category.${sheet.function.category}`) ? t(`jdFunctions.category.${sheet.function.category}`) : sheet.function.category), sheet.function.coefficient && t('jdRoles.coefficient', { c: sheet.function.coefficient }), (fx?.departments || []).find(d => d.key === sheet.function.department_key)?.name].filter(Boolean).join(' · ') || t('jdRoles.functionBare') }}
          </div>
          <div
            v-if="sheet.function.activities.length"
            class="d-flex flex-wrap gap-1 mb-2"
          >
            <VChip
              v-for="a in sheet.function.activities"
              :key="a"
              size="small"
              label
            >
              {{ te(`jdFunctions.activity.${a}`) ? t(`jdFunctions.activity.${a}`) : a }}
            </VChip>
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ sheet.function.requirements.length ? t('jdRoles.asks', { list: sheet.function.requirements.map(r => docLabel(r.code)).join(', ') }) : t('jdRoles.asksNothing') }}
          </div>
          <VBtn
            v-if="canManage"
            size="small"
            variant="tonal"
            prepend-icon="tabler-pencil"
            class="mt-3"
            data-test="jd-role-function-edit"
            @click="editFunction(sheet)"
          >
            {{ t('jdRoles.functionEdit') }}
          </VBtn>
        </template>
        <template v-else>
          <p class="text-body-2">
            {{ t('jdRoles.functionMissing') }}
          </p>
          <VBtn
            v-if="canManage"
            size="small"
            color="primary"
            data-test="jd-role-function-write"
            @click="patchRole(sheet, { write_function: true, label: sheet.label })"
          >
            {{ t('jdRoles.functionWrite') }}
          </VBtn>
        </template>
      </section>

      <!-- contract templates (professional with a job function) -->
      <section
        v-if="sheet.kind === 'professional' && sheet.function"
        class="mb-6"
        data-test="jd-role-contracts"
      >
        <div class="text-overline">
          {{ t('jdRoles.sheet.contracts') }}
        </div>
        <div
          v-for="c in sheet.contracts"
          :key="c.id"
          class="d-flex flex-wrap align-center gap-2 py-2 border-b"
        >
          <div
            class="flex-grow-1"
            style="flex-basis: 0; min-inline-size: 200px;"
          >
            <div class="text-body-1">
              {{ c.name }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ c.common ? commonLine(c) : t('jdRoles.contract.own') }} · v{{ c.version }}
              <template v-if="c.contract_types.length">
                · {{ c.contract_types.map(x => x.toUpperCase()).join(', ') }}
              </template>
            </div>
          </div>
          <VChip
            size="small"
            label
            variant="tonal"
            :color="STATE_COLOR[contractState(c)]"
          >
            {{ t(`jdRoles.contract.state.${contractState(c)}`) }}
          </VChip>
          <VBtn
            size="small"
            variant="text"
            :data-test="`jd-role-contract-open-${c.id}`"
            @click="c.common ? showInLibrary(c.id) : (contractFor = { key: sheet.function.key, title: sheet.label })"
          >
            {{ canManage ? t('jdRoles.contract.edit') : t('jdRoles.contract.view') }}
          </VBtn>
          <VBtn
            v-if="canManage"
            size="small"
            variant="text"
            prepend-icon="tabler-copy"
            :loading="busy === `dup-${c.id}`"
            :data-test="`jd-role-contract-duplicate-${c.id}`"
            @click="duplicateFor(sheet, c.id)"
          >
            {{ t('jdRoles.contract.duplicate') }}
          </VBtn>
          <IconBtn
            v-if="canManage"
            :aria-label="t('jdRoles.contract.detach')"
            @click="associate(sheet, c.id, true)"
          >
            <VIcon icon="tabler-unlink" />
          </IconBtn>
        </div>
        <p
          v-if="!sheet.contracts.length"
          class="text-body-2"
        >
          {{ t('jdRoles.contract.none') }}
        </p>
        <div
          v-if="canManage"
          class="d-flex flex-wrap align-center gap-2 mt-3"
        >
          <VBtn
            v-if="!sheet.contracts.some(c => !c.common)"
            size="small"
            color="primary"
            prepend-icon="tabler-file-plus"
            data-test="jd-role-contract-create"
            @click="contractFor = { key: sheet.function.key, title: sheet.label }"
          >
            {{ t('jdRoles.contract.create') }}
          </VBtn>
          <AppSelect
            v-if="reusable(sheet).length"
            v-model="reuse"
            :items="reusable(sheet).map(tp => ({ value: tp.id, title: tp.name, props: { subtitle: tp.common ? commonLine(tp) : t('jdRoles.contract.ownOther', { n: tp.function_keys.length }) } }))"
            :label="t('jdRoles.contract.reuse')"
            density="compact"
            style="min-inline-size: 260px;"
            data-test="jd-role-contract-reuse"
          />
          <VBtn
            v-if="reuse"
            size="small"
            variant="tonal"
            :loading="busy === `tpl-${reuse}`"
            data-test="jd-role-contract-attach"
            @click="associate(sheet, reuse)"
          >
            {{ t('jdRoles.contract.attach') }}
          </VBtn>
        </div>
      </section>

      <!-- work organisation : recommended in the trade's work rules -->
      <VBtn
        v-if="sheet.kind === 'professional'"
        variant="text"
        append-icon="tabler-arrow-right"
        class="mb-4 px-0"
        @click="emit('go', 'rules')"
      >
        {{ t('jdRoles.workGo') }}
      </VBtn>

      <VBtn
        v-if="canManage && (sheet.kind === 'administrative' || !sheet.function)"
        variant="text"
        color="error"
        prepend-icon="tabler-trash"
        :loading="busy === `remove-${sheet.id}`"
        data-test="jd-role-remove"
        @click="removeRole(sheet)"
      >
        {{ t('jdRoles.remove') }}
      </VBtn>
    </template>
  </AppDrawer>

  <!-- a new role -->
  <AppDialog
    :model-value="!!creating"
    :title="t('jdRoles.add')"
    @update:model-value="v => { if (!v) creating = null }"
  >
    <template v-if="creating">
      <AppTextField
        v-model="creating.label"
        :label="t('jdRoles.f.label')"
        autofocus
        class="mb-4"
        data-test="jd-role-new-label"
      />
      <VRadioGroup
        v-model="creating.kind"
        class="mb-2"
      >
        <VRadio
          value="professional"
          :label="t('jdRoles.kind.professional')"
        />
        <div class="text-body-2 text-medium-emphasis ms-8 mb-2">
          {{ t('jdRoles.kindHint.professional') }}
        </div>
        <VRadio
          value="administrative"
          :label="t('jdRoles.kind.administrative')"
        />
        <div class="text-body-2 text-medium-emphasis ms-8">
          {{ t('jdRoles.kindHint.administrative') }}
        </div>
      </VRadioGroup>
      <AppSelect
        v-model="creating.access_role_key"
        :items="accessItems"
        :label="t('jdRoles.access.label')"
        data-test="jd-role-new-access"
      />
    </template>
    <template #actions>
      <VBtn
        variant="tonal"
        color="secondary"
        @click="creating = null"
      >
        {{ t('common.cancel') }}
      </VBtn>
      <VBtn
        color="primary"
        :disabled="!creating || creating.label.trim().length < 2"
        :loading="busy === 'create'"
        data-test="jd-role-new-submit"
        @click="create"
      >
        {{ t('jdRoles.create') }}
      </VBtn>
    </template>
  </AppDialog>

  <JobdomainFunctionDialog
    v-if="fx"
    :function="fnEdit?.function || null"
    :is-new="fnEdit?.isNew"
    :options="fx.options"
    :departments="fx.departments"
    @apply="applyFunction"
    @close="fnEdit = null"
  />
  <JobdomainContractDialog
    :model-value="!!contractFor"
    :jobdomain-id="jobdomainId"
    :fn="contractFor"
    :can-manage="canManage"
    :can-review="canReview"
    @update:model-value="v => { if (!v) { contractFor = null; load() } }"
    @changed="() => {}"
  />
</template>

<style scoped>
.jd-role-row {
  background: transparent;
  cursor: pointer;
}

.jd-role-row:hover,
.jd-role-row:focus-visible {
  background: rgba(var(--v-theme-on-surface), var(--v-hover-opacity));
  outline: none;
}

:global(.lz-flash) { animation: lz-flash 1.6s ease-out; }
@keyframes lz-flash { from { background: rgba(var(--v-theme-primary), 0.14); } to { background: transparent; } }
</style>
