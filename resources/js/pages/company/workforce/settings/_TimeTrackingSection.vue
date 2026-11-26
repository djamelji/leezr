<script setup>
// ADR-870 (Workforce 6.0 phase 4) — Réglages RH › Suivi du temps : politique Company (mode A/B/C, canaux,
// géolocalisation, validation), exceptions par poste, exceptions individuelles datées. Tout est daté et jamais
// rétroactif ; le serveur refuse ce que le marché n'autorise pas (mode C sans substitution, géoloc requise sans
// justification). Lecture seule sans workforce.manage.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import { useDisplay } from 'vuetify'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { formatDate, localIsoDate } from '@/utils/datetime'

const { t } = useI18n()
const { xs } = useDisplay()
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
const today = () => localIsoDate()

// ── policy editor ──
const editor = ref(false)
const form = ref({})
const errors = ref({})
const saving = ref(false)
// ADR-903 — product defaults (PresenceRules::KEYS), shown as the inherited value of an empty field
const PRESENCE_DEFAULTS = { arrival_tolerance_minutes: 15, departure_tolerance_minutes: 15, employee_reminder_after_minutes: 15, manager_alert_after_minutes: 30, escalation_after_minutes: 120, missing_clock_out_after_minutes: 120 }
const blank = () => ({ id: null, name: '', mode: 'A', acts_tracking: false, substitution: null, half_day_allowed: true, validation: 'manager', channels: ['web', 'mobile'], geolocation: 'off', geo_justification: '', geo_radius_m: 200, correction_delay_days: 7, presence_rules: {} })

// ADR-886 — `asDefault` : the company card defines the company rule ; « Nouvelle politique » never replaces it silently
function edit(p, asDefault = false) {
  // P1-1 — defining the company rule from the built-in one (to set a tolerance, for instance) starts from its name :
  // an empty name was refused (422) although the user only meant to adjust one value.
  form.value = p ? { ...blank(), ...JSON.parse(JSON.stringify(p)) } : { ...blank(), as_default: asDefault, name: asDefault ? t('timePolicy.builtinName') : '' }
  if (!form.value.presence_rules || Array.isArray(form.value.presence_rules)) form.value.presence_rules = {} // ADR-903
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
  assign.value = { scope, scope_id: target?.id || null, title: target?.title || target?.name || '', policy_id: current?.policy_id ?? null, effective_from: today(), reason: '',
    ...(scope === 'work_model' ? { scope_key: target.key, scope_id: null } : {}) } // C2.3 — a policy per contract regime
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
const MODE_ICON = { A: 'tabler-clock-play', B: 'tabler-calendar-check', C: 'tabler-file-check', D: 'tabler-receipt' }
const MODE_COLOR = { A: 'primary', B: 'info', C: 'secondary', D: 'warning' }
const currentOf = r => [...(r.assignments || [])].filter(a => a.from <= today()).pop() || null
const positionsWithOwn = computed(() => (data.value?.positions || []).filter(r => currentOf(r)).length)
const usage = p => {
  const pos = (data.value?.positions || []).filter(r => currentOf(r)?.policy_id === p.id || (p.is_default && !currentOf(r)))

  return { positions: pos.length, people: pos.reduce((n, r) => n + (r.employees || 0), 0) + (data.value?.exceptions || []).filter(e => e.policy_id === p.id).length }
}

const cascadeItems = computed(() => [
  { key: 'company', icon: 'tabler-building', tone: 'primary', toneValue: false, label: t('timePolicy.companyTitle'), value: companyPolicy.value?.name || t('timePolicy.builtinName') },
  { key: 'positions', icon: 'tabler-briefcase', tone: 'info', toneValue: false, label: t('timePolicy.positionsTitle'), value: t('timePolicy.cascade.positions', { n: positionsWithOwn.value, total: (data.value?.positions || []).length }) },
  { key: 'exceptions', icon: 'tabler-user-exclamation', tone: (data.value?.exceptions || []).length ? 'warning' : 'muted', toneValue: false, label: t('timePolicy.exceptionsTitle'), value: t('timePolicy.cascade.exceptions', { n: (data.value?.exceptions || []).length }) },
])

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

      <!-- ADR-886 — la cascade : Entreprise → Poste → Collaborateur (la règle la plus précise l'emporte).
           ADR-891 — rendue avec AppStatStrip (pas de tuiles propres à la page). -->
      <div class="d-flex align-center flex-wrap gap-2 mb-3">
        <div>
          <h6 class="text-h6">
            {{ t('timePolicy.companyTitle') }}
          </h6>
          <div class="text-body-2 text-medium-emphasis">
            {{ t('timePolicy.cascade.coversCompany') }}
          </div>
        </div>
        <VSpacer />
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
      <AppStatStrip
        class="mb-6"
        :items="cascadeItems"
        data-test="time-policy-cascade"
      />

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
      <VRow class="card-grid card-grid-xs mb-4">
        <VCol
          v-if="!policies.length"
          cols="12"
        >
          <VAlert
            type="info"
            variant="tonal"
            :icon="MODE_ICON.A"
            :title="t('timePolicy.builtinName')"
            :text="t('timePolicy.cascade.builtinHint')"
          />
        </VCol>
        <VCol
          v-for="p in policies"
          :key="p.id"
          cols="12"
          sm="6"
          lg="4"
        >
        <VCard
          class="lzr-card lzr-card--flat pa-4"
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
        </VCard>
        </VCol>
      </VRow>

      <!-- C2.3 — a policy per contract REGIME (dated) : e.g. days package → days tracking. It never changes a contract ;
           a position or a role never exempts someone from hourly tracking (only the contract regime counts in days). -->
      <template v-if="data.regimes">
        <h6 class="text-h6 mb-1">
          {{ t('timePolicy.regimesTitle') }}
        </h6>
        <p class="text-body-2 text-medium-emphasis mb-3">
          {{ t('timePolicy.regimesHint') }}
        </p>
        <VList
          class="mb-6 border rounded py-0"
          lines="two"
          data-test="time-regimes"
        >
          <VListItem
            v-for="r in data.regimes"
            :key="r.key"
            :data-test="`time-regime-${r.key}`"
          >
            <VListItemTitle class="font-weight-medium">
              {{ t(`tracking.workModel.${r.key}`) }}
            </VListItemTitle>
            <VListItemSubtitle>
              {{ currentOf(r) ? byId[currentOf(r).policy_id]?.name : t('timePolicy.regimeInherits') }}<template v-if="(r.assignments || []).some(a => a.from > today())">
                · {{ t('timePolicy.regimeScheduled', { date: r.assignments.find(a => a.from > today()).from, name: byId[r.assignments.find(a => a.from > today()).policy_id]?.name }) }}
              </template>
            </VListItemSubtitle>
            <template
              v-if="canManage"
              #append
            >
              <VBtn
                size="small"
                variant="text"
                :data-test="`time-regime-change-${r.key}`"
                @click="openAssign('work_model', { key: r.key, title: t(`tracking.workModel.${r.key}`) }, r.assignments[r.assignments.length - 1])"
              >
                {{ t('timePolicy.cascade.change') }}
              </VBtn>
            </template>
          </VListItem>
        </VList>
      </template>

      <!-- Postes métier -->
      <h6 class="text-h6 mb-1">
        {{ t('timePolicy.positionsTitle') }}
      </h6>
      <p class="text-body-2 text-medium-emphasis mb-3">
        {{ t('timePolicy.positionsHint') }}
      </p>
      <!-- ADR-891 — phone: a standard list (the table needs more width than 390 px) -->
      <VList
        v-if="xs"
        class="mb-6 border rounded py-0"
        lines="two"
      >
        <VListItem
          v-for="r in data.positions"
          :key="`xs-${r.id}`"
          :data-test="`time-position-${r.id}`"
        >
          <VListItemTitle class="font-weight-medium">
            {{ r.title }}
          </VListItemTitle>
          <VListItemSubtitle>
            {{ currentOf(r) ? byId[currentOf(r).policy_id]?.name : t('timePolicy.cascade.inherits', { name: companyPolicy?.name || t('timePolicy.builtinName') }) }} · {{ t('timePolicy.employees', { n: r.employees }) }}
          </VListItemSubtitle>
          <template
            v-if="canManage"
            #append
          >
            <VBtn
              size="small"
              variant="text"
              :data-test="`time-position-change-${r.id}`"
              @click="openAssign('job_role', r, r.assignments[r.assignments.length - 1])"
            >
              {{ t('timePolicy.cascade.change') }}
            </VBtn>
          </template>
        </VListItem>
      </VList>
      <VTable
        v-else
        class="mb-6 border rounded"
        density="comfortable"
      >
        <thead>
          <tr>
            <th>{{ t('timePolicy.cascade.colPosition') }}</th>
            <th class="text-end d-none d-sm-table-cell">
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
            <td>
              <div class="font-weight-medium">
                {{ r.title }}
              </div>
              <div class="text-caption text-medium-emphasis d-sm-none">
                {{ t('timePolicy.employees', { n: r.employees }) }}
              </div>
            </td>
            <td class="text-end d-none d-sm-table-cell">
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
      <AppEmptyState
        v-if="!data.exceptions.length"
        compact
        icon="tabler-user-check"
        :title="t('timePolicy.noException')"
      />
      <VTable
        v-else
        class="border rounded"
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
              v-for="m in ['A', 'B', 'C', 'D']"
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
        <!-- Lot 1 — acts / services tracked in addition to the time (mixed) -->
        <VSwitch
          v-if="form.mode !== 'D'"
          v-model="form.acts_tracking"
          :label="t('timePolicy.actsTracking')"
          :hint="t('timePolicy.actsTrackingHint')"
          persistent-hint
          data-test="time-policy-acts"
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
        <!-- ADR-903 — presence rules (hourly punch only) : an empty field inherits the company rule, else the default -->
        <template v-if="form.mode === 'A'">
          <div
            class="text-subtitle-2 mt-2"
            data-test="presence-rules"
          >
            {{ t('timePolicy.presence.title') }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ t('timePolicy.presence.hint') }}
          </div>
          <AppTextField
            v-for="key in ['arrival_tolerance_minutes', 'departure_tolerance_minutes', 'employee_reminder_after_minutes', 'manager_alert_after_minutes', 'escalation_after_minutes', 'missing_clock_out_after_minutes']"
            :key="key"
            v-model.number="form.presence_rules[key]"
            type="number"
            min="0"
            :data-test="`presence-${key}`"
            :label="t(`timePolicy.presence.${key}`)"
            :placeholder="t('timePolicy.presence.inherited', { value: PRESENCE_DEFAULTS[key] })"
            :error-messages="errors[`presence_rules.${key}`]"
          />
          <VSwitch
            v-model="form.presence_rules.employee_reminder_enabled"
            :label="t('timePolicy.presence.employee_reminder_enabled')"
            :true-value="true"
            :false-value="false"
            data-test="presence-employee-reminder"
            hide-details
          />
        </template>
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
      :title="assign.scope === 'employee' ? t('timePolicy.exceptionTitle') : assign.scope === 'work_model' ? t('timePolicy.regimeTitle', { title: assign.title }) : t('timePolicy.positionTitle', { title: assign.title })"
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

