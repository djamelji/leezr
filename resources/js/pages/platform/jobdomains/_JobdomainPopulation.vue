<script setup>
import AppDialog from '@/components/app/AppDialog.vue'
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'

// MF-4 — what is SPECIFIC to the trade, declared instead of coded : the populations its companies confirm per contract
// (e.g. driving / sedentary staff), its professional activities and the acts it suggests (names and units, never a
// price). Leezr's code gives defaults ; Platform adjusts them here (overlay) — no deploy. Nothing here is a legal rule :
// the regulatory engine decides what applies to a population, the trade only names its populations.
const props = defineProps({
  jobdomainId: { type: Number, required: true },
  canManage: { type: Boolean, default: false },
})

const emit = defineEmits(['changed'])

const { t, te } = useI18n()
const { toast } = useAppToast()

const loading = ref(true)
const saving = ref(false)
const error = ref(null)
const data = ref(null)
const form = ref({ dimensions: [], activities: [], act_presets: [] })
const pristine = ref('')

const slug = s => String(s || '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 60)
const clone = v => JSON.parse(JSON.stringify(v ?? null))

const load = async () => {
  loading.value = true
  error.value = null
  try {
    data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/capabilities`)

    const c = data.value.capabilities || {}

    form.value = {
      dimensions: clone(c.population?.dimensions || []),
      activities: clone(c.activities || []),
      act_presets: clone(c.act_presets || []),
    }
    pristine.value = JSON.stringify(form.value)
  }
  catch (e) { error.value = e?.data?.message || t('jdPopulation.loadFailed') }
  finally { loading.value = false }
}

onMounted(load)

const dirty = computed(() => JSON.stringify(form.value) !== pristine.value)
const adjusted = computed(() => !!data.value?.overlay)
const universal = computed(() => data.value?.universal?.dimensions || [])

const save = async () => {
  saving.value = true
  try {
    data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/capabilities`, { method: 'PUT', body: {
      population: { dimensions: form.value.dimensions },
      activities: form.value.activities.filter(a => !a.module), // the universal activities modules contribute are not the trade's
      act_presets: form.value.act_presets,
    } })
    toast(t('jdPopulation.saved'), 'success')
    await load()
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error'), 'error') }
  finally { saving.value = false }
}

const reset = async () => {
  saving.value = true
  try {
    await $platformApi(`/jobdomains/${props.jobdomainId}/capabilities`, { method: 'PUT', body: { reset: true } })
    toast(t('jdPopulation.resetDone'), 'success')
    await load()
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { saving.value = false }
}

// ── a population (dimension) : edited in a dialog ──
const dialog = ref(false)
const editing = ref(null) // { index, key, label, values: [{key,label}], confirm, depends_on }

const openDimension = index => {
  const d = index === null ? { key: '', label: '', values: [{ key: '', label: '' }, { key: '', label: '' }], confirm: true, depends_on: null } : clone(form.value.dimensions[index])

  const dep = d.depends_on ? Object.entries(d.depends_on)[0] : null

  editing.value = { index, ...d, values: d.values?.length ? d.values : [{ key: '', label: '' }], depDim: dep?.[0] || null, depValue: dep?.[1] || null }
  dialog.value = true
}

const otherDimensions = computed(() => form.value.dimensions.filter((_, i) => i !== editing.value?.index))
const depValues = computed(() => (form.value.dimensions.find(d => d.key === editing.value?.depDim)?.values || []).map(v => ({ title: v.label, value: v.key })))

const dimensionValid = computed(() => {
  const e = editing.value
  if (!e || !e.label?.trim()) return false
  const vals = e.values.filter(v => v.label?.trim())

  return vals.length >= 2 && new Set(vals.map(v => v.key || slug(v.label))).size === vals.length
})

const applyDimension = () => {
  const e = editing.value
  const key = e.key || slug(e.label)
  const values = e.values.filter(v => v.label?.trim()).map(v => ({ ...v, key: v.key || slug(v.label), label: v.label.trim() }))

  const out = { ...(e.index === null ? {} : form.value.dimensions[e.index]), key, label: e.label.trim(), values, confirm: !!e.confirm,
    depends_on: e.depDim && e.depValue ? { [e.depDim]: e.depValue } : null }

  if (e.index === null) form.value.dimensions.push(out)
  else form.value.dimensions.splice(e.index, 1, out)
  dialog.value = false
}

const removeDimension = i => form.value.dimensions.splice(i, 1)

const dependsLabel = d => {
  const [dim, val] = Object.entries(d.depends_on || {})[0] || []
  if (!dim) return null
  const parent = form.value.dimensions.find(x => x.key === dim)

  return t('jdPopulation.dependsOn', { dimension: parent?.label || dim, value: parent?.values?.find(v => v.key === val)?.label || val })
}

// ── activities and acts : edited in place ──
const newActivity = ref('')

const addActivity = () => {
  const label = newActivity.value.trim()
  const key = slug(label)
  if (!label || form.value.activities.some(a => a.key === key)) return
  form.value.activities.push({ key, label })
  newActivity.value = ''
}

const addAct = () => form.value.act_presets.push({ key: '', name: '', unit: '' })
const actKey = a => { if (!a.key && a.name) a.key = slug(a.name) }
</script>

<template>
  <div data-test="jd-population">
    <div
      v-if="loading"
      class="d-flex justify-center pa-8"
    >
      <VProgressCircular indeterminate />
    </div>

    <VAlert
      v-else-if="error"
      type="error"
      variant="tonal"
      data-test="jd-population-error"
    >
      {{ error }}
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          @click="load"
        >
          {{ t('jobdomainProfile.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <template v-else>
      <!-- origin of what is shown : Leezr's defaults or Platform's adjustment -->
      <div class="d-flex flex-wrap align-center gap-2 mb-4">
        <VChip
          size="small"
          label
          variant="tonal"
          :color="adjusted ? 'primary' : 'secondary'"
          data-test="jd-population-origin"
        >
          {{ t(adjusted ? 'jdPopulation.adjusted' : 'jdPopulation.defaults') }}
        </VChip>
        <span
          v-if="data?.version"
          class="text-caption text-medium-emphasis"
          data-test="jd-population-version"
        >{{ t('jdPopulation.version', { v: data.version }) }}</span>
        <VSpacer />
        <VBtn
          v-if="canManage && adjusted"
          size="small"
          variant="text"
          :disabled="saving"
          data-test="jd-population-reset"
          @click="reset"
        >
          {{ t('jdPopulation.reset') }}
        </VBtn>
        <VBtn
          v-if="canManage"
          size="small"
          color="primary"
          :disabled="!dirty"
          :loading="saving"
          data-test="jd-population-save"
          @click="save"
        >
          {{ t('jdPopulation.save') }}
        </VBtn>
      </div>

      <!-- populations -->
      <VCard
        class="mb-6"
        data-test="jd-dimensions"
      >
        <VCardItem>
          <VCardTitle>{{ t('jdPopulation.dimensions.title') }}</VCardTitle>
          <VCardSubtitle class="text-wrap">
            {{ t('jdPopulation.dimensions.subtitle') }}
          </VCardSubtitle>
          <template
            v-if="canManage"
            #append
          >
            <VBtn
              size="small"
              variant="tonal"
              prepend-icon="tabler-plus"
              data-test="jd-dimension-add"
              @click="openDimension(null)"
            >
              {{ t('jdPopulation.dimensions.add') }}
            </VBtn>
          </template>
        </VCardItem>
        <VDivider />
        <div
          v-if="!form.dimensions.length"
          class="pa-6 text-body-2 text-medium-emphasis"
          data-test="jd-dimensions-empty"
        >
          {{ t('jdPopulation.dimensions.empty') }}
        </div>
        <VList
          v-else
          class="py-0"
        >
          <template
            v-for="(d, i) in form.dimensions"
            :key="d.key"
          >
            <VDivider v-if="i" />
            <VListItem
              class="py-3"
              :data-test="`jd-dimension-${d.key}`"
            >
              <VListItemTitle class="font-weight-medium d-flex flex-wrap align-center gap-2">
                {{ d.label }}
                <VChip
                  v-if="d.confirm"
                  size="x-small"
                  label
                  color="info"
                  variant="tonal"
                >
                  {{ t('jdPopulation.dimensions.confirmed') }}
                </VChip>
              </VListItemTitle>
              <div class="d-flex flex-wrap gap-1 mt-2">
                <VChip
                  v-for="v in d.values"
                  :key="v.key"
                  size="small"
                  variant="outlined"
                >
                  {{ v.label }}
                </VChip>
              </div>
              <div
                v-if="dependsLabel(d)"
                class="text-caption text-medium-emphasis mt-1"
              >
                {{ dependsLabel(d) }}
              </div>
              <template
                v-if="canManage"
                #append
              >
                <IconBtn
                  :aria-label="t('jdPopulation.dimensions.edit', { name: d.label })"
                  :data-test="`jd-dimension-edit-${d.key}`"
                  @click="openDimension(i)"
                >
                  <VIcon icon="tabler-pencil" />
                </IconBtn>
                <IconBtn
                  :aria-label="t('jdPopulation.dimensions.remove', { name: d.label })"
                  @click="removeDimension(i)"
                >
                  <VIcon icon="tabler-trash" />
                </IconBtn>
              </template>
            </VListItem>
          </template>
        </VList>
        <VDivider v-if="universal.length" />
        <VCardText
          v-if="universal.length"
          class="text-caption text-medium-emphasis"
        >
          {{ t('jdPopulation.dimensions.universal', { list: universal.map(u => u.label || u.key).join(', ') }) }}
        </VCardText>
      </VCard>

      <VRow>
        <!-- activities -->
        <VCol
          cols="12"
          md="6"
        >
          <VCard
            class="h-100"
            data-test="jd-activities"
          >
            <VCardItem>
              <VCardTitle>{{ t('jdPopulation.activities.title') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('jdPopulation.activities.subtitle') }}
              </VCardSubtitle>
            </VCardItem>
            <VCardText>
              <div class="d-flex flex-wrap gap-2 mb-4">
                <VChip
                  v-for="(a, i) in form.activities"
                  :key="a.key"
                  :closable="canManage && !a.module"
                  :close-label="t('jdPopulation.activities.remove', { name: a.label })"
                  :data-test="`jd-activity-${a.key}`"
                  @click:close="form.activities.splice(i, 1)"
                >
                  {{ a.module && te(`l7.activity.${a.key}`) ? t(`l7.activity.${a.key}`) : a.label }}
                  <span
                    v-if="a.module"
                    class="text-caption text-medium-emphasis ms-1"
                  >· {{ t('jdPopulation.activities.fromModule') }}</span>
                </VChip>
                <span
                  v-if="!form.activities.length"
                  class="text-body-2 text-medium-emphasis"
                >{{ t('jdPopulation.activities.empty') }}</span>
              </div>
              <div
                v-if="canManage"
                class="d-flex gap-2"
              >
                <AppTextField
                  v-model="newActivity"
                  :placeholder="t('jdPopulation.activities.placeholder')"
                  :aria-label="t('jdPopulation.activities.placeholder')"
                  density="compact"
                  data-test="jd-activity-input"
                  @keydown.enter.prevent="addActivity"
                />
                <VBtn
                  variant="tonal"
                  :disabled="!newActivity.trim()"
                  data-test="jd-activity-add"
                  @click="addActivity"
                >
                  {{ t('jdPopulation.activities.add') }}
                </VBtn>
              </div>
            </VCardText>
          </VCard>
        </VCol>

        <!-- acts suggested -->
        <VCol
          cols="12"
          md="6"
        >
          <VCard
            class="h-100"
            data-test="jd-acts"
          >
            <VCardItem>
              <VCardTitle>{{ t('jdPopulation.acts.title') }}</VCardTitle>
              <VCardSubtitle class="text-wrap">
                {{ t('jdPopulation.acts.subtitle') }}
              </VCardSubtitle>
            </VCardItem>
            <VCardText>
              <div
                v-for="(a, i) in form.act_presets"
                :key="i"
                class="d-flex gap-2 mb-2"
                :data-test="`jd-act-${i}`"
              >
                <AppTextField
                  v-model="a.name"
                  :label="t('jdPopulation.acts.name')"
                  density="compact"
                  :readonly="!canManage"
                  @blur="actKey(a)"
                />
                <AppTextField
                  v-model="a.unit"
                  :label="t('jdPopulation.acts.unit')"
                  density="compact"
                  style="max-inline-size: 160px;"
                  :readonly="!canManage"
                />
                <IconBtn
                  v-if="canManage"
                  class="mt-6"
                  :aria-label="t('jdPopulation.acts.remove', { name: a.name })"
                  @click="form.act_presets.splice(i, 1)"
                >
                  <VIcon icon="tabler-trash" />
                </IconBtn>
              </div>
              <p
                v-if="!form.act_presets.length"
                class="text-body-2 text-medium-emphasis"
              >
                {{ t('jdPopulation.acts.empty') }}
              </p>
              <VBtn
                v-if="canManage"
                variant="tonal"
                size="small"
                prepend-icon="tabler-plus"
                data-test="jd-act-add"
                @click="addAct"
              >
                {{ t('jdPopulation.acts.add') }}
              </VBtn>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>

    <AppDialog
      v-model="dialog"
      :title="editing?.index === null ? t('jdPopulation.dimensions.add') : t('jdPopulation.dimensions.editTitle')"
      :subtitle="t('jdPopulation.dimensions.dialogHint')"
      :max-width="620"
    >
      <div
        v-if="editing"
        class="d-flex flex-column gap-4"
        data-test="jd-dimension-dialog"
      >
        <AppTextField
          v-model="editing.label"
          :label="t('jdPopulation.dimensions.label')"
          :placeholder="t('jdPopulation.dimensions.labelExample')"
          data-test="jd-dimension-label"
        />
        <div>
          <div class="text-body-2 font-weight-medium mb-2">
            {{ t('jdPopulation.dimensions.values') }}
          </div>
          <div
            v-for="(v, i) in editing.values"
            :key="i"
            class="d-flex gap-2 mb-2"
          >
            <AppTextField
              v-model="v.label"
              :aria-label="t('jdPopulation.dimensions.value', { n: i + 1 })"
              :placeholder="t('jdPopulation.dimensions.value', { n: i + 1 })"
              density="compact"
              :data-test="`jd-dimension-value-${i}`"
            />
            <IconBtn
              :aria-label="t('jdPopulation.dimensions.removeValue')"
              :disabled="editing.values.length <= 1"
              @click="editing.values.splice(i, 1)"
            >
              <VIcon icon="tabler-x" />
            </IconBtn>
          </div>
          <VBtn
            size="small"
            variant="text"
            prepend-icon="tabler-plus"
            data-test="jd-dimension-value-add"
            @click="editing.values.push({ key: '', label: '' })"
          >
            {{ t('jdPopulation.dimensions.addValue') }}
          </VBtn>
        </div>
        <VSwitch
          v-model="editing.confirm"
          :label="t('jdPopulation.dimensions.confirm')"
          :hint="t('jdPopulation.dimensions.confirmHint')"
          persistent-hint
          color="primary"
        />
        <div
          v-if="otherDimensions.length"
          class="d-flex flex-wrap gap-2"
        >
          <AppSelect
            v-model="editing.depDim"
            :items="otherDimensions.map(d => ({ title: d.label, value: d.key }))"
            :label="t('jdPopulation.dimensions.askOnlyIf')"
            clearable
            style="min-inline-size: 220px;"
            class="flex-grow-1"
          />
          <AppSelect
            v-model="editing.depValue"
            :items="depValues"
            :label="t('jdPopulation.dimensions.isValue')"
            :disabled="!editing.depDim"
            style="min-inline-size: 180px;"
            class="flex-grow-1"
          />
        </div>
      </div>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          @click="dialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!dimensionValid"
          data-test="jd-dimension-apply"
          @click="applyDimension"
        >
          {{ t('jdPopulation.dimensions.apply') }}
        </VBtn>
      </template>
    </AppDialog>
  </div>
</template>
