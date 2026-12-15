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
const { can } = useCan()
const { toast } = useAppToast()

const data = ref(null)
const search = ref('')
const sheet = ref(null) // { type: 'job'|'access', id, data }
const busy = ref(false)
const editingAccess = ref(null) // role id whose rights are being customised
const byFeature = ref(!!route.query.module) // the « per feature » lens of the same rights (ADR-803.1)
const accessRevision = ref(0)
const canManage = computed(() => can('roles.manage'))

const openSheet = async (type, id, silent = false) => {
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
onMounted(() => { poll = setInterval(() => { if (document.visibilityState === 'visible' && !busy.value && !editingAccess.value) load() }, 30000) })
onBeforeUnmount(() => clearInterval(poll))

const match = s => !search.value || s.toLowerCase().includes(search.value.trim().toLowerCase())
const professional = computed(() => (data.value?.professional || []).filter(r => match(`${r.title} ${r.department || ''} ${r.access?.name || ''}`)))
const accessOnly = computed(() => (data.value?.access_only || []).filter(r => match(r.title)))
const accessItems = computed(() => (data.value?.accesses || []).map(a => ({ value: a.id, title: a.name, props: { subtitle: a.is_administrative ? t('roleSpace.administrative') : '' } })))

const linkAccess = async roleId => {
  busy.value = true
  try {
    const d = await $api(`/company/role-space/jobs/${sheet.value.id}/access`, { method: 'PUT', body: { company_role_id: roleId } })

    sheet.value = { ...sheet.value, data: d }
    toast(t('roleSpace.linked'), 'success')
    load()
  }
  catch (e) { toast(e?.data?.message || t('common.operationFailed'), 'error') }
  finally { busy.value = false }
}

const separate = async () => {
  busy.value = true
  try {
    const d = await $api(`/company/role-space/jobs/${sheet.value.id}/separate`, { method: 'POST', body: {} })

    sheet.value = { ...sheet.value, data: d }
    toast(t('roleSpace.separated', { n: d.moved }), 'success')
    load()
  }
  catch (e) { toast(e?.data?.message || t('common.operationFailed'), 'error') }
  finally { busy.value = false }
}

const sourceLabel = s => t(`roleSpace.source.${s}`)
const s = computed(() => sheet.value?.data)
</script>

<template>
  <div data-test="roles-view">
    <PendingAccessReview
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
        variant="text"
        prepend-icon="tabler-layout-grid"
        data-test="roles-view-capabilities"
        @click="byFeature = true"
      >
        {{ t('roleSpace.byFeature') }}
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
        v-if="accessOnly.length || !search"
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
      :title="s ? (sheet.type === 'job' ? s.job.title : s.access.name) : ''"
      :subtitle="s ? (sheet.type === 'job' ? (s.job.department || t('roleSpace.professionalOne')) : t('roleSpace.accessOnlyOne')) : ''"
      :width="600"
      data-test="role-space-sheet"
      @update:model-value="v => { if (!v) closeSheet() }"
    >
      <template v-if="s && sheet.type === 'job'">
        <!-- access -->
        <section class="lz-block">
          <div class="lz-block__label">
            {{ t('roleSpace.sheet.access') }}
          </div>
          <template v-if="s.access">
            <div class="d-flex align-center gap-2 mb-1">
              <span
                class="text-h6"
                data-test="role-sheet-access"
              >{{ s.access.name }}</span>
              <span
                v-if="s.access.is_administrative"
                class="lz-tag lz-tag--accent"
              >{{ t('roleSpace.administrative') }}</span>
            </div>
            <div class="text-body-2 text-medium-emphasis mb-3">
              {{ t('roleSpace.rights', { n: s.access.rights }) }} · {{ sourceLabel(s.access.source) }}
            </div>
            <div
              v-if="s.access.shared_with.length || s.access.other_holders"
              class="text-body-2 mb-3"
              data-test="role-sheet-shared"
            >
              <VIcon
                icon="tabler-share"
                size="16"
                class="me-1"
              />
              {{ s.access.shared_with.length ? t('roleSpace.sharedWith', { jobs: s.access.shared_with.join(', ') }) : t('roleSpace.sharedPeople', { n: s.access.other_holders }) }}
            </div>
            <div
              v-if="canManage"
              class="d-flex flex-wrap gap-2"
            >
              <VBtn
                v-if="!s.access.shared_with.length && !s.access.other_holders"
                size="small"
                prepend-icon="tabler-adjustments"
                data-test="role-sheet-customise"
                @click="editingAccess = s.access.id"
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
                    v-for="a in accessItems.filter(i => i.value !== s.access.id)"
                    :key="a.value"
                    :title="a.title"
                    :subtitle="a.props.subtitle"
                    @click="linkAccess(a.value)"
                  />
                </VList>
              </VMenu>
            </div>
            <div
              v-if="canManage && (s.access.shared_with.length || s.access.other_holders)"
              class="text-caption text-medium-emphasis mt-2"
            >
              {{ t('roleSpace.separateHint') }}
            </div>
          </template>
          <template v-else>
            <div class="text-body-2 mb-3">
              {{ s.proposal ? t('roleSpace.proposal', { name: s.proposal.name }) : t('roleSpace.noAccessYet') }}
            </div>
            <div
              v-if="canManage"
              class="d-flex flex-wrap gap-2"
            >
              <VBtn
                v-if="s.proposal"
                size="small"
                data-test="role-sheet-use-proposal"
                :loading="busy"
                @click="linkAccess(s.proposal.id)"
              >
                {{ t('roleSpace.useProposal') }}
              </VBtn>
              <AppAutocomplete
                :items="accessItems"
                :placeholder="t('roleSpace.choose')"
                density="compact"
                style="min-inline-size: 240px;"
                data-test="role-sheet-choose"
                @update:model-value="v => v && linkAccess(v)"
              />
            </div>
          </template>
        </section>

        <!-- what the role asks -->
        <section
          v-if="s.requirements"
          class="lz-block"
        >
          <div class="d-flex align-center">
            <div class="lz-block__label">
              {{ t('roleSpace.sheet.asks') }}
            </div>
            <VSpacer />
            <VBtn
              size="small"
              variant="text"
              :to="{ name: 'company-workforce-requirements', query: { scope: `job_role:${s.job.id}` } }"
            >
              {{ t('roleSpace.edit') }}
            </VBtn>
          </div>
          <div
            v-if="!s.requirements.fields.length && !s.requirements.documents.length"
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('roleSpace.asksNothing') }}
          </div>
          <div class="d-flex flex-wrap gap-1">
            <span
              v-for="d in s.requirements.documents"
              :key="`d${d}`"
              class="lz-tag"
            ><VIcon
              icon="tabler-file"
              size="14"
            />{{ d }}</span>
            <span
              v-for="f in s.requirements.fields"
              :key="`f${f}`"
              class="lz-tag"
            >{{ f }}</span>
          </div>
        </section>

        <!-- contract template -->
        <section class="lz-block">
          <div class="lz-block__label">
            {{ t('roleSpace.sheet.contract') }}
          </div>
          <div
            v-if="s.contract"
            class="d-flex align-center"
          >
            <span class="text-body-1">{{ s.contract.name }}</span>
            <span
              v-if="s.contract.personalised"
              class="lz-tag ms-2"
            >{{ t('roleSpace.personalised') }}</span>
            <VSpacer />
            <VBtn
              size="small"
              variant="text"
              to="/company/documents/templates"
            >
              {{ t('roleSpace.open') }}
            </VBtn>
          </div>
          <div
            v-else
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('roleSpace.noContract') }}
          </div>
        </section>

        <!-- people -->
        <section class="lz-block">
          <div class="lz-block__label">
            {{ t('roleSpace.sheet.people', { n: s.people.length }) }}
          </div>
          <div
            class="lz-rows"
            data-test="role-sheet-people"
          >
            <RouterLink
              v-for="p in s.people"
              :key="p.employee_id"
              class="lz-row"
              :to="`/company/people/employee-${p.employee_id}/access`"
            >
              <span class="lz-row__main">
                <span class="lz-row__title">{{ p.name }}</span>
                <span class="lz-row__sub">{{ p.is_owner ? t('roleSpace.owner') : (p.access ? p.access.name : t('roleSpace.noAccount')) }}</span>
              </span>
              <span class="lz-row__meta">
                <span
                  v-if="p.differs"
                  class="lz-tag lz-tag--warn"
                >{{ t('roleSpace.differs') }}</span>
                <span
                  v-if="p.exceptions"
                  class="lz-tag"
                >{{ t('roleSpace.exceptions', { n: p.exceptions }) }}</span>
              </span>
              <VIcon
                class="lz-row__go"
                icon="tabler-chevron-right"
                size="16"
              />
            </RouterLink>
            <div
              v-if="!s.people.length"
              class="lz-empty-line"
            >
              {{ t('roleSpace.nobody') }}
            </div>
          </div>
        </section>
      </template>

      <template v-else-if="s && sheet.type === 'access'">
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
      v-model="byFeature"
      :title="t('roleSpace.byFeature')"
      :max-width="980"
    >
      <RoleCapabilities :key="`caps-${accessRevision}`" />
    </AppDialog>
  </div>
</template>
