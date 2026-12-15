<script setup>
import AppDrawer from '@/components/app/AppDrawer.vue'
import LzSection from '@/components/app/LzSection.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
import RolesManager from './_RolesManager.vue'
import RoleCapabilities from './_RoleCapabilities.vue'
import PendingAccessReview from './_PendingAccessReview.vue'

// MF-5 — the company's ONE « Rôles » space. A professional role = a job with its MAIN access ; an access held
// without a job is listed apart. One list, one sheet per role : access (customise, separate when shared), what the
// role asks, its contract template, its people (different access, individual exceptions). Choosing a main access
// never changes anyone's current access. Live : rbac.changed + visible-page polling.

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useCan()
const { toast } = useAppToast()

const data = ref(null)
const search = ref('')
const sheet = ref(null) // { type: 'job'|'access', id, data }
const editingAccess = ref(null) // role id whose rights are being customised
const byFeature = ref(!!route.query.module) // the « per feature » lens of the same rights (ADR-803.1)
const accessRevision = ref(0)
const canManage = computed(() => can('roles.manage'))
const canSeeAccess = computed(() => can('roles.view'))

// ── creating a role : a job role (a job + its main access) or an access without a job (the RBAC editor) ──
const creating = ref(null) // { kind, title, department_id, access_id }
const creatingAccess = ref(false)
const departments = ref([])
const saving = ref(false)
const canCreateJob = computed(() => can('workforce.manage'))

const startCreate = async () => {
  creating.value = { kind: canCreateJob.value ? 'job' : 'access', title: '', department_id: null, access_id: null }
  if (canCreateJob.value && !departments.value.length) {
    const d = await $api('/workforce/departments').catch(() => [])

    departments.value = (Array.isArray(d) ? d : (d.data || [])).map(x => ({ title: x.name, value: x.id }))
  }
}

const confirmCreate = async () => {
  if (creating.value.kind === 'access') {
    creating.value = null
    creatingAccess.value = true

    return
  }
  saving.value = true
  try {
    const job = await $api('/workforce/job-roles', { method: 'POST', body: { title: creating.value.title, department_id: creating.value.department_id } })
    if (creating.value.access_id && canManage.value)
      await $api(`/company/role-space/jobs/${job.id}/access`, { method: 'PUT', body: { company_role_id: creating.value.access_id } })
    toast(t('organization.roles.created'), 'success')
    creating.value = null
    router.push(`/company/roles/jobs/${job.id}`)
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.operationFailed'), 'error') }
  finally { saving.value = false }
}

const openSheet = async (type, id, silent = false) => {
  if (type === 'job')
    return router.push(`/company/roles/jobs/${id}`) // a job role has its own page
  try {
    const d = await $api(type === 'job' ? `/company/role-space/jobs/${id}` : `/company/role-space/accesses/${id}`)

    sheet.value = { type, id, data: d }
  }
  catch {
    if (!silent) toast(t('common.operationFailed'), 'error')
    sheet.value = null
  }
}

const load = async () => {
  try { data.value = await $api('/company/role-space') }
  catch { data.value ??= { professional: [], access_only: [], accesses: [] } }
  if (sheet.value) await openSheet(sheet.value.type, sheet.value.id, true)
}

const closeSheet = () => { sheet.value = null }

onMounted(load)
useRealtimeSubscription('rbac.changed', () => load())

let poll = null
onMounted(() => { poll = setInterval(() => { if (document.visibilityState === 'visible' && !editingAccess.value && !creating.value) load() }, 30000) })
onBeforeUnmount(() => clearInterval(poll))

const match = s => !search.value || s.toLowerCase().includes(search.value.trim().toLowerCase())
const professional = computed(() => (data.value?.professional || []).filter(r => match(`${r.title} ${r.department || ''} ${r.access?.name || ''}`)))
const accessOnly = computed(() => (data.value?.access_only || []).filter(r => match(r.title)))
const accessItems = computed(() => (data.value?.accesses || []).map(a => ({ value: a.id, title: a.name, props: { subtitle: a.is_administrative ? t('roleSpace.administrative') : '' } })))

const s = computed(() => sheet.value?.data)
</script>

<template>
  <div data-test="roles-view">
    <PendingAccessReview
      v-if="canSeeAccess"
      class="mb-6"
      @confirmed="accessRevision++; load()"
    />

    <div class="d-flex flex-wrap align-center gap-3 mb-8">
      <AppTextField
        v-model="search"
        :placeholder="t('roleSpace.search')"
        prepend-inner-icon="tabler-search"
        clearable
        style="max-inline-size: 360px;"
        data-test="role-space-search"
      />
      <VSpacer />
      <VBtn
        v-if="canSeeAccess"
        variant="text"
        prepend-icon="tabler-layout-grid"
        data-test="roles-view-capabilities"
        @click="byFeature = true"
      >
        {{ t('roleSpace.byFeature') }}
      </VBtn>
      <VBtn
        v-if="canCreateJob || canManage"
        prepend-icon="tabler-plus"
        data-test="role-space-create"
        @click="startCreate"
      >
        {{ t('roleSpace.create') }}
      </VBtn>
    </div>

    <VSkeletonLoader
      v-if="!data"
      type="list-item-two-line@4"
    />

    <template v-else>
      <LzSection
        :title="t('roleSpace.professional')"
        :count="professional.length"
      >
        <div
          class="lz-rows"
          data-test="role-space-jobs"
        >
          <button
            v-for="r in professional"
            :key="`j${r.id}`"
            type="button"
            class="lz-row"
            :aria-current="sheet?.type === 'job' && sheet.id === r.id ? 'true' : undefined"
            :data-test="`role-space-job-${r.id}`"
            @click="openSheet('job', r.id)"
          >
            <span class="lz-row__main">
              <span class="lz-row__title">{{ r.title }}</span>
              <span class="lz-row__sub">{{ [r.department, t('roleSpace.people', { n: r.people })].filter(Boolean).join(' · ') }}</span>
            </span>
            <span class="lz-row__meta">
              <span
                v-if="r.different_access"
                class="lz-tag lz-tag--warn"
              >{{ t('roleSpace.differentAccess', { n: r.different_access }) }}</span>
              <span
                v-if="r.access"
                class="lz-tag"
                :class="{ 'lz-tag--accent': r.access.is_administrative }"
              >{{ r.access.name }}</span>
              <span
                v-else
                class="text-medium-emphasis"
              >{{ t('roleSpace.noAccess') }}</span>
            </span>
            <VIcon
              class="lz-row__go"
              icon="tabler-chevron-right"
              size="18"
            />
          </button>
          <div
            v-if="!professional.length"
            class="lz-empty-line"
          >
            {{ t('roleSpace.noneFound') }}
          </div>
        </div>
      </LzSection>

      <LzSection
        v-if="data.can_see_access !== false && (accessOnly.length || !search)"
        :title="t('roleSpace.accessOnly')"
        :count="accessOnly.length"
      >
        <div
          class="lz-rows"
          data-test="role-space-accesses"
        >
          <button
            v-for="r in accessOnly"
            :key="`a${r.id}`"
            type="button"
            class="lz-row"
            :aria-current="sheet?.type === 'access' && sheet.id === r.id ? 'true' : undefined"
            :data-test="`role-space-access-${r.id}`"
            @click="openSheet('access', r.id)"
          >
            <span class="lz-row__main">
              <span class="lz-row__title">{{ r.title }}</span>
              <span class="lz-row__sub">{{ [t('roleSpace.people', { n: r.people }), t('roleSpace.rights', { n: r.rights })].join(' · ') }}</span>
            </span>
            <span class="lz-row__meta">
              <span
                v-if="r.is_administrative"
                class="lz-tag lz-tag--accent"
              >{{ t('roleSpace.administrative') }}</span>
            </span>
            <VIcon
              class="lz-row__go"
              icon="tabler-chevron-right"
              size="18"
            />
          </button>
          <div
            v-if="!accessOnly.length"
            class="lz-empty-line"
          >
            {{ t('roleSpace.noneFound') }}
          </div>
        </div>
      </LzSection>
    </template>

    <!-- one sheet per role -->
    <AppDrawer
      :model-value="!!sheet"
      :title="s ? s.access.name : ''"
      :subtitle="t('roleSpace.accessOnlyOne')"
      :width="600"
      data-test="role-space-sheet"
      @update:model-value="v => { if (!v) closeSheet() }"
    >
      <template v-if="s && sheet.type === 'access'">
        <section class="lz-block">
          <div class="lz-block__label">
            {{ t('roleSpace.sheet.access') }}
          </div>
          <div class="text-body-2 text-medium-emphasis mb-3">
            {{ t('roleSpace.rights', { n: s.access.rights }) }}
          </div>
          <VBtn
            v-if="canManage"
            size="small"
            prepend-icon="tabler-adjustments"
            data-test="role-sheet-customise"
            @click="editingAccess = s.access.id"
          >
            {{ t('roleSpace.customise') }}
          </VBtn>
        </section>
        <section class="lz-block">
          <div class="lz-block__label">
            {{ t('roleSpace.sheet.people', { n: s.people.length }) }}
          </div>
          <div class="lz-rows">
            <div
              v-for="p in s.people"
              :key="p.membership_id"
              class="lz-row lz-row--static"
            >
              <span class="lz-row__main">
                <span class="lz-row__title">{{ p.name }}</span>
              </span>
              <span class="lz-row__meta">
                <span
                  v-if="p.exceptions"
                  class="lz-tag"
                >{{ t('roleSpace.exceptions', { n: p.exceptions }) }}</span>
              </span>
              <span />
            </div>
            <div
              v-if="!s.people.length"
              class="lz-empty-line"
            >
              {{ t('roleSpace.nobody') }}
            </div>
          </div>
        </section>
      </template>
    </AppDrawer>

    <!-- customising the rights of one access : the existing RBAC editor (same server policy), for that access only -->
    <RolesManager
      v-if="editingAccess"
      :key="`edit-${editingAccess}`"
      :role-id="editingAccess"
      @saved="load"
      @close="editingAccess = null"
    />

    <AppDialog
      :model-value="!!creating"
      :title="t('roleSpace.create')"
      @update:model-value="v => { if (!v) creating = null }"
    >
      <template v-if="creating">
        <VRadioGroup
          v-if="canCreateJob && canManage"
          v-model="creating.kind"
          inline
          hide-details
          class="mb-4"
          data-test="role-create-kind"
        >
          <VRadio
            value="job"
            :label="t('roleSpace.professionalOne')"
          />
          <VRadio
            value="access"
            :label="t('roleSpace.accessOnlyOne')"
          />
        </VRadioGroup>
        <template v-if="creating.kind === 'job'">
          <AppTextField
            v-model="creating.title"
            :label="t('positions.fields.title')"
            autofocus
            class="mb-3"
            data-test="role-create-title"
          />
          <AppSelect
            v-model="creating.department_id"
            :items="departments"
            :label="t('positions.fields.department')"
            clearable
            class="mb-3"
          />
          <AppAutocomplete
            v-if="canManage"
            v-model="creating.access_id"
            :items="accessItems"
            :label="t('roleSpace.sheet.access')"
            clearable
            data-test="role-create-access"
          />
        </template>
        <p
          v-else
          class="text-body-2 text-medium-emphasis"
        >
          {{ t('roleSpace.createAccessHint') }}
        </p>
        <div class="d-flex justify-end gap-2 mt-4">
          <VBtn
            variant="text"
            @click="creating = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            :disabled="creating.kind === 'job' && !creating.title.trim()"
            :loading="saving"
            data-test="role-create-confirm"
            @click="confirmCreate"
          >
            {{ creating.kind === 'job' ? t('roleSpace.createJob') : t('roleSpace.continue') }}
          </VBtn>
        </div>
      </template>
    </AppDialog>

    <RolesManager
      v-if="creatingAccess"
      create
      @saved="load"
      @close="creatingAccess = false"
    />

    <AppDialog
      v-model="byFeature"
      :title="t('roleSpace.byFeature')"
      :max-width="980"
    >
      <RoleCapabilities :key="`caps-${accessRevision}`" />
    </AppDialog>
  </div>
</template>
