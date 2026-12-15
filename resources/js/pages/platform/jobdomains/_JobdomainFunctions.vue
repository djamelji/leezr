<script setup>
// ADR-934 — JobDomain › Fonctions métier : the job functions a company of this trade receives (HR functions : driver,
// order picker… — never access roles). Each function : title, department, category, coefficient, sub-sector, driving /
// sedentary staff, activities, requirements on canonical fields / documents, a proposed access role (distinct), and its
// smart contract (« Contrat type », opened here). Saved as a draft of the trade's organization and requirements presets,
// then published : companies created afterwards receive them. Stock components only.
import { useDisplay } from 'vuetify'
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import JobdomainContractDialog from './_JobdomainContractDialog.vue'

const props = defineProps({ jobdomainId: { type: Number, required: true }, canManage: { type: Boolean, default: false }, canReview: { type: Boolean, default: false } })
const { t, te } = useI18n()
const { lgAndDown: compact } = useDisplay() // MF-4 : beside the studio rail the table is wide only from xl ; below, one row per function
const { toast } = useAppToast()
const data = ref(null)
const rows = ref([])
const departments = ref([])
const dirty = ref(false)
const busy = ref(null)
const edit = ref(null) // { index, f }
const contractFor = ref(null)

const load = async () => {
  data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/functions`)
  rows.value = JSON.parse(JSON.stringify(data.value.functions))
  departments.value = JSON.parse(JSON.stringify(data.value.departments))
  dirty.value = false
}
onMounted(load)

// ADR-934.2 — the state of each function's smart contract, in one word the trade understands
const STATE_COLOR = { none: 'primary', draft: 'warning', in_review: 'info', ready: 'info', published: 'success', published_unvalidated: 'error' }
const stateText = c => (c ? `${t(`jdContract.state.${c.state}`)} · v${c.version}${c.contract_types?.length ? ` · ${c.contract_types.map(x => x.toUpperCase()).join(', ')}` : ''}` : t('jdContract.state.none'))
const deptName = k => departments.value.find(d => d.key === k)?.name || '—'
const docLabel = code => (te(`documents.type.${code}`) ? t(`documents.type.${code}`) : null) || data.value?.options.documents.find(d => d.code === code)?.label || data.value?.options.fields.find(d => d.code === code)?.label || code
const slug = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 60)
const blank = () => ({ key: '', title: '', department_key: null, level: null, category: null, coefficient: null, sub_sector: null, staff_group: null, access_role: null, activities: [], requirements: [] })
const open = (f, index = null) => { edit.value = { index, f: JSON.parse(JSON.stringify(f || blank())) } }
const apply = () => {
  const f = edit.value.f
  if (!f.key)
    f.key = slug(f.title)
  if (edit.value.index === null)
    rows.value.push(f)
  else rows.value.splice(edit.value.index, 1, f)
  edit.value = null
  dirty.value = true
}
const remove = i => { rows.value.splice(i, 1); dirty.value = true }
const toggleReq = (kind, code) => {
  const r = edit.value.f.requirements
  const i = r.findIndex(x => x.kind === kind && x.code === code)
  i >= 0 ? r.splice(i, 1) : r.push({ kind, code, level: 'default' })
}
const hasReq = (kind, code) => edit.value.f.requirements.some(x => x.kind === kind && x.code === code)

const save = async () => {
  busy.value = 'save'
  try {
    data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/functions`, { method: 'PUT', body: { functions: rows.value, departments: departments.value } })
    rows.value = JSON.parse(JSON.stringify(data.value.functions))
    dirty.value = false
    toast(t('jdFunctions.saved'), 'success')
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {}).flat().join(' · ') || t('common.error'), 'error') }
  finally { busy.value = null }
}
const publish = async () => {
  busy.value = 'publish'
  try {
    if (dirty.value)
      await save()
    data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/functions/publish`, { method: 'POST' })
    toast(t('jdFunctions.published'), 'success')
    await load()
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}
const openContract = f => {
  if (dirty.value || !data.value.functions.some(x => x.key === f.key)) {
    toast(t('jdFunctions.saveFirst'), 'warning')

    return
  }
  contractFor.value = f
}
// ADR-934.7 : professional categories shown by their label, never the raw key (free text still allowed)
const categoryLabel = c => (c ? (te(`jdFunctions.category.${c}`) ? t(`jdFunctions.category.${c}`) : ((data.value?.options?.categories || []).find(x => x.key === c)?.label || c)) : '')
const categoryItems = computed(() => [...new Set(['ouvrier', 'employe', 'agent_maitrise', 'cadre', ...(data.value?.options?.categories || []).map(c => c.key)])]
  .map(k => ({ value: k, title: categoryLabel(k) })))
const newDept = ref('')
const addDept = () => {
  const name = newDept.value.trim()
  if (name.length < 2)
    return
  departments.value.push({ key: slug(name), name, parent_key: null })
  newDept.value = ''
  dirty.value = true
}
</script>

<template>
  <VCard data-test="jd-functions">
    <VCardItem>
      <VCardTitle>{{ t('jdFunctions.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('jdFunctions.hint') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText
      v-if="data"
      class="pt-0"
    >
      <div
        v-if="canManage"
        class="d-flex flex-wrap gap-2 mb-3"
      >
        <VBtn
          size="small"
          prepend-icon="tabler-plus"
          data-test="jd-function-add"
          @click="open(null)"
        >
          {{ t('jdFunctions.add') }}
        </VBtn>
        <VBtn
          size="small"
          variant="tonal"
          :disabled="!dirty"
          :loading="busy === 'save'"
          data-test="jd-functions-save"
          @click="save"
        >
          {{ t('jdFunctions.saveDraft') }}
        </VBtn>
        <VBtn
          size="small"
          color="primary"
          :disabled="!dirty && !data?.draft"
          :loading="busy === 'publish'"
          data-test="jd-functions-publish"
          @click="publish"
        >
          {{ t('jdFunctions.publish') }}
        </VBtn>
      </div>
      <VAlert
        v-if="data.draft || dirty"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="jd-functions-draft"
      >
        {{ dirty ? t('jdFunctions.unsaved') : t('jdFunctions.draft', { v: data.published_version || '—' }) }}
      </VAlert>
      <VAlert
        v-if="data.functions.length && !data.workforce_included"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="jd-functions-hr-option"
      >
        {{ t('jdFunctions.hrNotIncluded') }}
      </VAlert>
      <!-- a phone : one card per function (the table would hide the actions) -->
      <VList
        v-if="compact"
        class="pa-0"
        data-test="jd-functions-list"
      >
        <VListItem
          v-for="(f, i) in rows"
          :key="f.key || i"
          class="px-0 border-b"
          :data-test="`jd-function-${f.key}`"
        >
          <VListItemTitle class="font-weight-medium text-wrap">
            {{ f.title }} <span class="text-caption text-medium-emphasis">{{ deptName(f.department_key) }}</span>
          </VListItemTitle>
          <div class="text-caption text-wrap">
            {{ [f.category && `${categoryLabel(f.category)}${f.coefficient ? ` · ${f.coefficient}` : ''}`, f.staff_group && t(`popc.values.${f.staff_group}`), (f.requirements || []).map(r => docLabel(r.code)).join(', ')].filter(Boolean).join(' · ') }}
          </div>
          <div class="d-flex flex-wrap align-center gap-1 mt-1">
            <VBtn
              size="small"
              variant="tonal"
              :color="STATE_COLOR[f.contract?.state || 'none']"
              prepend-icon="tabler-file-certificate"
              @click="openContract(f)"
            >
              {{ f.contract ? t('jdFunctions.contractEdit') : t('jdFunctions.contractCreate') }}
            </VBtn>
            <template v-if="canManage">
              <IconBtn
                :aria-label="t('common.edit')"
                @click="open(f, i)"
              >
                <VIcon icon="tabler-pencil" />
              </IconBtn>
              <IconBtn
                :aria-label="t('common.delete')"
                @click="remove(i)"
              >
                <VIcon icon="tabler-trash" />
              </IconBtn>
            </template>
          </div>
        </VListItem>
      </VList>
      <VTable
        v-else
        density="comfortable"
        class="text-no-wrap"
      >
        <thead>
          <tr>
            <th>{{ t('jdFunctions.col.function') }}</th>
            <th>{{ t('jdFunctions.col.profile') }}</th>
            <th>{{ t('jdFunctions.col.requirements') }}</th>
            <th>{{ t('jdFunctions.col.contract') }}</th>
            <th>{{ t('jdFunctions.col.access') }}</th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(f, i) in rows"
            :key="f.key || i"
            :data-test="`jd-function-${f.key}`"
          >
            <td>
              <div class="font-weight-medium">
                {{ f.title }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ deptName(f.department_key) }}
              </div>
            </td>
            <td class="text-wrap">
              <VChip
                v-if="f.category"
                size="x-small"
                label
                class="me-1"
              >
                {{ categoryLabel(f.category) }}{{ f.coefficient ? ` · ${f.coefficient}` : '' }}
              </VChip>
              <VChip
                v-if="f.staff_group"
                size="x-small"
                label
                color="info"
                variant="tonal"
                class="me-1"
              >
                {{ t(`popc.values.${f.staff_group}`, f.staff_group) }}
              </VChip>
              <VChip
                v-for="a in f.activities || []"
                :key="a"
                size="x-small"
                label
                variant="tonal"
                class="me-1"
              >
                {{ te(`jdFunctions.activity.${a}`) ? t(`jdFunctions.activity.${a}`) : a }}
              </VChip>
            </td>
            <td class="text-wrap">
              <span class="text-caption">{{ (f.requirements || []).map(r => docLabel(r.code)).join(', ') || '—' }}</span>
            </td>
            <td>
              <VBtn
                size="small"
                variant="tonal"
                :color="STATE_COLOR[f.contract?.state || 'none']"
                prepend-icon="tabler-file-certificate"
                :data-test="`jd-function-contract-${f.key}`"
                @click="openContract(f)"
              >
                {{ f.contract ? t('jdFunctions.contractEdit') : t('jdFunctions.contractCreate') }}
              </VBtn>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ stateText(f.contract) }}
              </div>
            </td>
            <td>
              <span class="text-caption">{{ data.options.access_roles.find(r => r.key === f.access_role)?.name || '—' }}</span>
            </td>
            <td>
              <template v-if="canManage">
                <IconBtn
                  :aria-label="t('common.edit')"
                  :data-test="`jd-function-edit-${f.key}`"
                  @click="open(f, i)"
                >
                  <VIcon icon="tabler-pencil" />
                </IconBtn>
                <IconBtn
                  :aria-label="t('common.delete')"
                  @click="remove(i)"
                >
                  <VIcon icon="tabler-trash" />
                </IconBtn>
              </template>
            </td>
          </tr>
          <tr v-if="!rows.length">
            <td
              colspan="6"
              class="text-medium-emphasis"
            >
              {{ t('jdFunctions.none') }}
            </td>
          </tr>
        </tbody>
      </VTable>
      <div
        v-if="canManage"
        class="d-flex flex-wrap align-center gap-2 mt-3"
      >
        <span class="text-caption text-medium-emphasis">{{ t('jdFunctions.departments') }} : {{ departments.map(d => d.name).join(' · ') || '—' }}</span>
        <AppTextField
          v-model="newDept"
          density="compact"
          :placeholder="t('jdFunctions.newDepartment')"
          style="max-inline-size: 240px;"
          @keyup.enter="addDept"
        />
        <VBtn
          size="small"
          variant="text"
          prepend-icon="tabler-sitemap"
          :disabled="newDept.trim().length < 2"
          @click="addDept"
        >
          {{ t('jdFunctions.addDepartment') }}
        </VBtn>
      </div>
    </VCardText>
  </VCard>

  <!-- one function : its profile and requirements, in a dialog of the same page -->
  <VDialog
    :model-value="!!edit"
    max-width="760"
    scrollable
    @update:model-value="v => { if (!v) edit = null }"
  >
    <VCard
      v-if="edit"
      :title="edit.index === null ? t('jdFunctions.add') : edit.f.title"
      data-test="jd-function-dialog"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="8"
          >
            <AppTextField
              v-model="edit.f.title"
              :label="t('jdFunctions.f.title')"
              data-test="jd-function-title"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="edit.f.department_key"
              :items="departments.map(d => ({ value: d.key, title: d.name }))"
              :label="t('jdFunctions.f.department')"
              clearable
              data-test="jd-function-department"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppCombobox
              v-model="edit.f.category"
              :items="categoryItems"
              :return-object="false"
              :label="t('jdFunctions.f.category')"
              data-test="jd-function-category"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="edit.f.coefficient"
              :label="t('jdFunctions.f.coefficient')"
              data-test="jd-function-coefficient"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="edit.f.staff_group"
              :items="[{ value: null, title: '—' }, { value: 'roulant', title: t('popc.values.roulant') }, { value: 'sedentaire', title: t('popc.values.sedentaire') }]"
              :label="t('popc.keys.staff_group')"
              data-test="jd-function-staff"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="edit.f.sub_sector"
              :label="t('jdFunctions.f.subSector')"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="edit.f.access_role"
              :items="[{ value: null, title: '—' }, ...data.options.access_roles.map(r => ({ value: r.key, title: r.name }))]"
              :label="t('jdFunctions.f.accessRole')"
              :hint="t('jdFunctions.f.accessRoleHint')"
              persistent-hint
            />
          </VCol>
          <VCol cols="12">
            <div class="text-overline">
              {{ t('jdFunctions.f.activities') }}
            </div>
            <VChipGroup
              v-model="edit.f.activities"
              multiple
              column
            >
              <VChip
                v-for="a in data.options.activities"
                :key="a"
                :value="a"
                filter
                label
              >
                {{ te(`jdFunctions.activity.${a}`) ? t(`jdFunctions.activity.${a}`) : a }}
              </VChip>
            </VChipGroup>
          </VCol>
          <VCol cols="12">
            <div class="text-overline">
              {{ t('jdFunctions.f.documents') }}
            </div>
            <div class="d-flex flex-wrap gap-1 mb-3">
              <VChip
                v-for="d in data.options.documents"
                :key="d.code"
                size="small"
                label
                :variant="hasReq('document', d.code) ? 'flat' : 'outlined'"
                :color="hasReq('document', d.code) ? 'primary' : undefined"
                :data-test="`jd-function-doc-${d.code}`"
                @click="toggleReq('document', d.code)"
              >
                {{ te(`documents.type.${d.code}`) ? t(`documents.type.${d.code}`) : d.label }}
              </VChip>
            </div>
            <div class="text-overline">
              {{ t('jdFunctions.f.fields') }}
            </div>
            <AppAutocomplete
              :model-value="edit.f.requirements.filter(r => r.kind === 'field').map(r => r.code)"
              :items="data.options.fields.map(f => ({ value: f.code, title: f.label }))"
              multiple
              chips
              closable-chips
              :label="t('jdFunctions.f.fieldsHint')"
              @update:model-value="codes => { edit.f.requirements = [...edit.f.requirements.filter(r => r.kind !== 'field'), ...codes.map(c => ({ kind: 'field', code: c, level: 'default' }))] }"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="edit = null"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!edit.f.title || edit.f.title.length < 2"
          data-test="jd-function-apply"
          @click="apply"
        >
          {{ t('common.apply') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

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
