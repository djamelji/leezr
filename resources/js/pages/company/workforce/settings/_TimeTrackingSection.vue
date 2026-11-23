<script setup>
// ADR-870 (Workforce 6.0 phase 4) — Réglages RH › Suivi du temps : politique Company (mode A/B/C, canaux,
// géolocalisation, validation), exceptions par poste, exceptions individuelles datées. Tout est daté et jamais
// rétroactif ; le serveur refuse ce que le marché n'autorise pas (mode C sans substitution, géoloc requise sans
// justification). Lecture seule sans workforce.manage.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const { t } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const canManage = computed(() => can('workforce.manage'))

const data = ref(null)
const loading = ref(true)
const error = ref(false)

async function load() {
  error.value = false
  try { data.value = await $api('/workforce/time-policies') }
  catch { error.value = true }
  finally { loading.value = false }
}
onMounted(load)

const policies = computed(() => data.value?.policies || [])
const byId = computed(() => Object.fromEntries(policies.value.map(p => [p.id, p])))
const companyPolicy = computed(() => policies.value.find(p => p.is_default) || null)
const summary = p => p
  ? [t(`timePolicy.modes.${p.mode}`), p.mode === 'A' ? t(`timePolicy.geo.${p.geolocation}`) : null, (p.channels || []).map(c => t(`timePolicy.channels.${c}`)).join(', ')].filter(Boolean).join(' · ')
  : t('timePolicy.builtin')
const today = () => new Date().toISOString().slice(0, 10)

// ── policy editor ──
const editor = ref(false)
const form = ref({})
const errors = ref({})
const saving = ref(false)
const blank = () => ({ id: null, name: '', mode: 'A', substitution: null, half_day_allowed: true, validation: 'manager', channels: ['web', 'mobile'], geolocation: 'off', geo_justification: '', geo_radius_m: 200, correction_delay_days: 7 })

// ADR-886 — `asDefault` : the company card defines the company rule ; « Nouvelle politique » never replaces it silently
function edit(p, asDefault = false) {
  form.value = p ? { ...blank(), ...JSON.parse(JSON.stringify(p)) } : { ...blank(), as_default: asDefault }
  errors.value = {}
  editor.value = true
}

async function save() {
  saving.value = true
  errors.value = {}
  try {
    const body = { ...form.value, expected_version: form.value.version }
    if (form.value.id) await $api(`/workforce/time-policies/${form.value.id}`, { method: 'PUT', body })
    else await $api('/workforce/time-policies', { method: 'POST', body })
    editor.value = false
    toast(t('timePolicy.saved'), 'success')
    await load()
  }
  catch (e) {
    const b = e?.data || e?.response?._data || {}
    errors.value = Object.fromEntries(Object.entries(b.errors || {}).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]))
    if ((e?.statusCode || e?.response?.status) === 409) toast(t('timePolicy.changedMeanwhile'), 'warning')
    else if (!b.errors) toast(b.message || t('common.error'), 'error')
  }
  finally { saving.value = false }
}

async function makeDefault(p) {
  await $api(`/workforce/time-policies/${p.id}/default`, { method: 'POST' })
  toast(t('timePolicy.defaultChanged'), 'success')
  await load()
}

// ── assignments (position / employee) ──
const assignOpen = ref(false)
const assign = ref({})
const assignError = ref('')
const employees = ref([])

async function openAssign(scope, target, current) {
  assign.value = { scope, scope_id: target?.id || null, title: target?.title || target?.name || '', policy_id: current?.policy_id ?? null, effective_from: today(), reason: '' }
  assignError.value = ''
  assignOpen.value = true
  if (scope === 'employee' && !employees.value.length) {
    try { employees.value = ((await $api('/workforce/employees', { query: { per_page: 200, status: 'active' } })).data || []).map(e => ({ value: e.id, title: `${e.first_name} ${e.last_name}` })) }
    catch { employees.value = [] }
  }
}

async function saveAssign(restore = false) {
  assignError.value = ''
  try {
    await $api('/workforce/time-policies/assign', { method: 'POST', body: { ...assign.value, policy_id: restore ? null : assign.value.policy_id } })
    assignOpen.value = false
    toast(restore ? t('timePolicy.restored') : t('timePolicy.assigned'), 'success')
    await load()
  }
  catch (e) {
    const b = e?.data || e?.response?._data || {}
    assignError.value = Object.values(b.errors || {})[0]?.[0] || b.message || t('common.error')
  }
}

// ADR-886 — cascade readings (display only; the resolver stays the server's TimePolicyResolver)
const MODE_ICON = { A: 'tabler-clock-play', B: 'tabler-calendar-check', C: 'tabler-file-check' }
const MODE_COLOR = { A: 'primary', B: 'info', C: 'secondary' }
const currentOf = r => [...(r.assignments || [])].filter(a => a.from <= today()).pop() || null
const positionsWithOwn = computed(() => (data.value?.positions || []).filter(r => currentOf(r)).length)
const inheritingPeople = computed(() => (data.value?.positions || []).filter(r => !currentOf(r)).reduce((n, r) => n + (r.employees || 0), 0))
const usage = p => {
  const pos = (data.value?.positions || []).filter(r => currentOf(r)?.policy_id === p.id || (p.is_default && !currentOf(r)))

  return { positions: pos.length, people: pos.reduce((n, r) => n + (r.employees || 0), 0) + (data.value?.exceptions || []).filter(e => e.policy_id === p.id).length }
}

const policyItems = computed(() => policies.value.map(p => ({ value: p.id, title: `${p.name} — ${summary(p)}` })))
const channelItems = computed(() => (data.value?.channels || []).map(c => ({ ...c, label: t(`timePolicy.channels.${c.key}`) })))
</script>

<template>
  <div data-test="time-tracking-section">
    <VSkeletonLoader
      v-if="loading"
      type="article"
    />
    <VAlert
      v-else-if="error"
      type="error"
      variant="tonal"
    >
      {{ t('common.error') }}
    </VAlert>
    <template v-else>
      <VAlert
        v-if="!canManage"
        type="info"
        variant="tonal"
        class="mb-4"
      >
        {{ t('timePolicy.readOnly') }}
      </VAlert>

      <!-- ADR-886 — la cascade : Entreprise → Poste → Collaborateur (la règle la plus précise l'emporte) -->
      <div
        class="tp-cascade mb-6"
        data-test="time-policy-cascade"
      >
        <div class="tp-step">
          <VAvatar
            color="primary"
            variant="tonal"
            rounded="lg"
            size="40"
          >
            <VIcon icon="tabler-building" />
          </VAvatar>
          <div class="min-w-0 flex-grow-1">
            <div class="text-overline text-medium-emphasis">
              {{ t('timePolicy.companyTitle') }}
            </div>
            <div class="text-subtitle-1 font-weight-medium text-truncate">
              {{ companyPolicy?.name || t('timePolicy.builtinName') }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ t('timePolicy.cascade.coversCompany', { n: inheritingPeople }) }}
            </div>
          </div>
          <VBtn
            v-if="canManage"
            size="small"
            variant="tonal"
            data-test="time-policy-edit-company"
            @click="edit(companyPolicy, true)"
          >
            {{ companyPolicy ? t('common.edit') : t('timePolicy.define') }}
          </VBtn>
        </div>
        <VIcon
          icon="tabler-chevron-right"
          class="tp-arrow"
        />
        <div class="tp-step">
          <VAvatar
            color="info"
            variant="tonal"
            rounded="lg"
            size="40"
          >
            <VIcon icon="tabler-briefcase" />
          </VAvatar>
          <div>
            <div class="text-overline text-medium-emphasis">
              {{ t('timePolicy.positionsTitle') }}
            </div>
            <div class="text-subtitle-1 font-weight-medium">
              {{ t('timePolicy.cascade.positions', { n: positionsWithOwn, total: data.positions.length }) }}
            </div>
          </div>
        </div>
        <VIcon
          icon="tabler-chevron-right"
          class="tp-arrow"
        />
        <div class="tp-step">
          <VAvatar
            color="warning"
            variant="tonal"
            rounded="lg"
            size="40"
          >
            <VIcon icon="tabler-user-exclamation" />
          </VAvatar>
          <div>
            <div class="text-overline text-medium-emphasis">
              {{ t('timePolicy.exceptionsTitle') }}
            </div>
            <div class="text-subtitle-1 font-weight-medium">
              {{ t('timePolicy.cascade.exceptions', { n: data.exceptions.length }) }}
            </div>
          </div>
        </div>
      </div>

      <!-- Bibliothèque : une carte par politique -->
      <div class="d-flex align-center mb-3">
        <h6 class="text-h6">
          {{ t('timePolicy.policiesTitle') }}
        </h6>
        <VSpacer />
        <VBtn
          v-if="canManage"
          size="small"
          prepend-icon="tabler-plus"
          data-test="time-policy-new"
          @click="edit(null)"
        >
          {{ t('timePolicy.new') }}
        </VBtn>
      </div>
      <div class="tp-library mb-6">
        <div
          v-if="!policies.length"
          class="tp-policy tp-policy--builtin"
        >
          <div class="d-flex align-center gap-2 mb-1">
            <VIcon :icon="MODE_ICON.A" />
            <span class="font-weight-medium">{{ t('timePolicy.builtinName') }}</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ t('timePolicy.cascade.builtinHint') }}
          </div>
        </div>
        <div
          v-for="p in policies"
          :key="p.id"
          class="tp-policy"
          :class="{ 'tp-policy--default': p.is_default }"
          :data-test="`time-policy-card-${p.id}`"
        >
          <div class="d-flex align-center gap-2 mb-1">
            <VAvatar
              size="30"
              rounded
              :color="MODE_COLOR[p.mode]"
              variant="tonal"
            >
              <VIcon
                :icon="MODE_ICON[p.mode]"
                size="18"
              />
            </VAvatar>
            <span class="font-weight-medium text-truncate">{{ p.name }}</span>
            <VSpacer />
            <AppStatusChip
              v-if="p.is_default"
              tone="success"
              :label="t('timePolicy.default')"
            />
          </div>
          <div class="text-body-2 mb-2">
            {{ t(`timePolicy.modes.${p.mode}`) }}
          </div>
          <div class="d-flex flex-wrap gap-1 mb-2">
            <VChip
              v-for="c in (p.channels || [])"
              :key="c"
              size="x-small"
              label
            >
              {{ t(`timePolicy.channels.${c}`) }}
            </VChip>
            <VChip
              v-if="p.mode === 'A' && p.geolocation !== 'off'"
              size="x-small"
              label
              color="warning"
            >
              {{ t('timePolicy.geoLabel') }} : {{ t(`timePolicy.geo.${p.geolocation}`) }}
            </VChip>
            <VChip
              size="x-small"
              label
              color="info"
            >
              {{ t('timePolicy.validationLabel') }} : {{ t(`timePolicy.validation.${p.validation}`) }}
            </VChip>
          </div>
          <div class="text-caption text-medium-emphasis mb-2">
            {{ t('timePolicy.cascade.usage', { positions: usage(p).positions, people: usage(p).people }) }}
          </div>
          <div
            v-if="canManage"
            class="d-flex gap-1"
          >
            <VBtn
              size="small"
              variant="tonal"
              @click="edit(p)"
            >
              {{ t('common.edit') }}
            </VBtn>
            <VBtn
              v-if="!p.is_default"
              size="small"
              variant="text"
              @click="makeDefault(p)"
            >
              {{ t('timePolicy.makeDefault') }}
            </VBtn>
          </div>
        </div>
      </div>

      <!-- Postes métier -->
      <h6 class="text-h6 mb-1">
        {{ t('timePolicy.positionsTitle') }}
      </h6>
      <p class="text-body-2 text-medium-emphasis mb-3">
        {{ t('timePolicy.positionsHint') }}
      </p>
      <VTable
        class="tp-table mb-6 border rounded"
        density="comfortable"
      >
        <thead>
          <tr>
            <th>{{ t('timePolicy.cascade.colPosition') }}</th>
            <th class="text-end">
              {{ t('timePolicy.cascade.colPeople') }}
            </th>
            <th>{{ t('timePolicy.cascade.colApplied') }}</th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="r in data.positions"
            :key="r.id"
            :data-test="`time-position-${r.id}`"
          >
            <td class="font-weight-medium">
              {{ r.title }}
            </td>
            <td class="text-end">
              {{ r.employees }}
            </td>
            <td>
              <template v-if="currentOf(r)">
                <VChip
                  size="small"
                  label
                  color="primary"
                >
                  {{ byId[currentOf(r).policy_id]?.name }}
                </VChip>
                <span class="text-caption text-medium-emphasis ms-2">{{ t('timePolicy.from', { date: formatDate(currentOf(r).from) }) }}</span>
              </template>
              <span
                v-else
                class="text-medium-emphasis"
              >
                <VIcon
                  icon="tabler-arrow-back-up"
                  size="16"
                  class="me-1"
                />{{ t('timePolicy.cascade.inherits', { name: companyPolicy?.name || t('timePolicy.builtinName') }) }}
              </span>
            </td>
            <td class="text-end">
              <VBtn
                v-if="canManage"
                size="small"
                variant="text"
                :data-test="`time-position-change-${r.id}`"
                @click="openAssign('job_role', r, r.assignments[r.assignments.length - 1])"
              >
                {{ t('timePolicy.cascade.change') }}
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>

      <!-- Exceptions individuelles -->
      <div class="d-flex align-center mb-1">
        <h6 class="text-h6">
          {{ t('timePolicy.exceptionsTitle') }}
        </h6>
        <VSpacer />
        <VBtn
          v-if="canManage"
          size="small"
          variant="tonal"
          prepend-icon="tabler-user-plus"
          @click="openAssign('employee', null, null)"
        >
          {{ t('timePolicy.addException') }}
        </VBtn>
      </div>
      <p class="text-body-2 text-medium-emphasis mb-3">
        {{ t('timePolicy.exceptionsHint') }}
      </p>
      <div
        v-if="!data.exceptions.length"
        class="tp-empty text-body-2 text-medium-emphasis"
      >
        {{ t('timePolicy.noException') }}
      </div>
      <VTable
        v-else
        class="tp-table border rounded"
        density="comfortable"
      >
        <tbody>
          <tr
            v-for="a in data.exceptions"
            :key="a.id"
          >
            <td class="font-weight-medium">
              {{ a.employee?.name }}
            </td>
            <td>
              <VChip
                size="small"
                label
                color="warning"
              >
                {{ byId[a.policy_id]?.name }}
              </VChip>
            </td>
            <td class="text-caption text-medium-emphasis">
              {{ t('timePolicy.from', { date: formatDate(a.from) }) }}<span v-if="a.reason"> · {{ a.reason }}</span>
            </td>
            <td class="text-end">
              <VBtn
                v-if="canManage"
                size="small"
                variant="text"
                @click="openAssign('employee', a.employee, a)"
              >
                {{ t('common.edit') }}
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>
      <p class="text-caption text-medium-emphasis mt-4 mb-0">
        {{ t('timePolicy.retention', { days: data.retention_days }) }}
      </p>
    </template>

    <!-- Policy editor -->
    <AppDrawer
      v-model="editor"
      :title="form.id ? t('timePolicy.editTitle') : t('timePolicy.newTitle')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="form.name"
          :label="t('timePolicy.name')"
          :error-messages="errors.name"
          data-test="time-policy-name"
        />
        <div>
          <div class="text-body-2 mb-2">
            {{ t('timePolicy.modeQuestion') }}
          </div>
          <VRadioGroup
            v-model="form.mode"
            :error-messages="errors.mode"
          >
            <VRadio
              v-for="m in ['A', 'B', 'C']"
              :key="m"
              :value="m"
              :data-test="`time-policy-mode-${m}`"
            >
              <template #label>
                <div>
                  <div>{{ t(`timePolicy.modes.${m}`) }}</div>
                  <div class="text-caption text-medium-emphasis">
                    {{ t(`timePolicy.modeHelp.${m}`) }}
                  </div>
                </div>
              </template>
            </VRadio>
          </VRadioGroup>
        </div>
        <AppSelect
          v-if="form.mode === 'C'"
          v-model="form.substitution"
          :items="(data?.substitutes || []).map(s => ({ value: s, title: t(`timePolicy.substitutes.${s}`) }))"
          :label="t('timePolicy.substitution')"
          :no-data-text="t('timePolicy.noSubstitute')"
          :error-messages="errors.substitution"
          data-test="time-policy-substitution"
        />
        <VSwitch
          v-if="form.mode === 'B'"
          v-model="form.half_day_allowed"
          :label="t('timePolicy.halfDay')"
        />
        <template v-if="form.mode === 'A'">
          <div>
            <div class="text-body-2 mb-1">
              {{ t('timePolicy.channelsLabel') }}
            </div>
            <div class="d-flex flex-wrap gap-x-4">
              <VCheckbox
                v-for="c in channelItems"
                :key="c.key"
                v-model="form.channels"
                :value="c.key"
                :disabled="!c.available"
                :label="c.available ? c.label : `${c.label} — ${t('timePolicy.notConfigured')}`"
                density="compact"
                hide-details
              />
            </div>
          </div>
          <AppSelect
            v-model="form.geolocation"
            :items="['off', 'conditional', 'required'].map(g => ({ value: g, title: t(`timePolicy.geo.${g}`) }))"
            :label="t('timePolicy.geoLabel')"
            :hint="t(`timePolicy.geoHelp.${form.geolocation}`)"
            persistent-hint
            data-test="time-policy-geo"
          />
          <AppTextarea
            v-if="form.geolocation === 'required'"
            v-model="form.geo_justification"
            :label="t('timePolicy.geoJustification')"
            :error-messages="errors.geo_justification"
            rows="2"
          />
        </template>
        <AppSelect
          v-model="form.validation"
          :items="['auto', 'manager', 'hr'].map(v => ({ value: v, title: t(`timePolicy.validation.${v}`) }))"
          :label="t('timePolicy.validationLabel')"
        />
        <AppTextField
          v-model.number="form.correction_delay_days"
          type="number"
          :label="t('timePolicy.correctionDelay')"
        />
        <VBtn
          color="primary"
          size="large"
          :loading="saving"
          data-test="time-policy-save"
          @click="save"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDrawer>

    <!-- Assignment -->
    <AppDrawer
      v-model="assignOpen"
      :title="assign.scope === 'employee' ? t('timePolicy.exceptionTitle') : t('timePolicy.positionTitle', { title: assign.title })"
    >
      <div class="d-flex flex-column gap-4">
        <AppSelect
          v-if="assign.scope === 'employee' && !assign.title"
          v-model="assign.scope_id"
          :items="employees"
          :label="t('timePolicy.employee')"
        />
        <AppSelect
          v-model="assign.policy_id"
          :items="policyItems"
          :label="t('timePolicy.policy')"
        />
        <AppTextField
          v-model="assign.effective_from"
          type="date"
          :label="t('timePolicy.effectiveFrom')"
          :hint="t('timePolicy.noRetro')"
          persistent-hint
        />
        <AppTextField
          v-if="assign.scope === 'employee'"
          v-model="assign.reason"
          :label="t('timePolicy.reason')"
        />
        <VAlert
          v-if="assignError"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ assignError }}
        </VAlert>
        <VBtn
          color="primary"
          :disabled="!assign.policy_id || !assign.scope_id"
          data-test="time-assign-save"
          @click="saveAssign(false)"
        >
          {{ t('common.save') }}
        </VBtn>
        <VBtn
          variant="text"
          :disabled="!assign.scope_id"
          @click="saveAssign(true)"
        >
          {{ t('timePolicy.restoreInherited') }}
        </VBtn>
      </div>
    </AppDrawer>
  </div>
</template>

<style scoped>
.tp-cascade { display: grid; grid-template-columns: minmax(0, 1.4fr) auto minmax(0, 1fr) auto minmax(0, 1fr); align-items: stretch; gap: 8px; }
.tp-step { display: flex; align-items: center; gap: 12px; padding: 14px 16px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 12px; background: rgb(var(--v-theme-surface)); min-inline-size: 0; }
.tp-arrow { align-self: center; color: rgba(var(--v-theme-on-surface), .35); }
.tp-library { display: grid; gap: 12px; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); }
.tp-policy { padding: 14px 16px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 12px; background: rgb(var(--v-theme-surface)); }
.tp-policy--default { border-color: rgba(var(--v-theme-success), .55); }
.tp-policy--builtin { border-style: dashed; }
.tp-empty { padding: 14px 16px; border: 1px dashed rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 12px; }
@media (max-width: 900px) {
  .tp-cascade { grid-template-columns: 1fr; }
  .tp-arrow { transform: rotate(90deg); justify-self: center; }
}
</style>
