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

function edit(p) {
  form.value = p ? { ...blank(), ...JSON.parse(JSON.stringify(p)) } : blank()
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

      <!-- Company policy -->
      <VCard
        variant="outlined"
        class="mb-4"
      >
        <VCardText>
          <div class="d-flex flex-wrap align-center gap-3">
            <div class="flex-grow-1">
              <div class="text-overline text-medium-emphasis">
                {{ t('timePolicy.companyTitle') }}
              </div>
              <div class="text-h6">
                {{ companyPolicy?.name || t('timePolicy.builtinName') }}
              </div>
              <div class="text-body-2 text-medium-emphasis">
                {{ summary(companyPolicy) }}
              </div>
            </div>
            <VBtn
              v-if="canManage"
              variant="tonal"
              data-test="time-policy-edit-company"
              @click="edit(companyPolicy)"
            >
              {{ companyPolicy ? t('common.edit') : t('timePolicy.define') }}
            </VBtn>
          </div>
          <p class="text-caption text-medium-emphasis mt-3 mb-0">
            {{ t('timePolicy.retention', { days: data.retention_days }) }}
          </p>
        </VCardText>
      </VCard>

      <!-- Other named policies -->
      <VCard
        variant="outlined"
        class="mb-4"
      >
        <VCardItem>
          <VCardTitle>{{ t('timePolicy.policiesTitle') }}</VCardTitle>
          <template #append>
            <VBtn
              v-if="canManage"
              size="small"
              prepend-icon="tabler-plus"
              data-test="time-policy-new"
              @click="edit(null)"
            >
              {{ t('timePolicy.new') }}
            </VBtn>
          </template>
        </VCardItem>
        <VList density="compact">
          <VListItem
            v-for="p in policies"
            :key="p.id"
            :title="p.name"
            :subtitle="summary(p)"
          >
            <template #append>
              <AppStatusChip
                v-if="p.is_default"
                tone="success"
                :label="t('timePolicy.default')"
              />
              <template v-else-if="canManage">
                <VBtn
                  size="x-small"
                  variant="text"
                  @click="makeDefault(p)"
                >
                  {{ t('timePolicy.makeDefault') }}
                </VBtn>
              </template>
              <VBtn
                v-if="canManage"
                size="x-small"
                variant="text"
                icon="tabler-pencil"
                :aria-label="t('common.edit')"
                @click="edit(p)"
              />
            </template>
          </VListItem>
        </VList>
      </VCard>

      <!-- Positions -->
      <VCard
        variant="outlined"
        class="mb-4"
      >
        <VCardItem>
          <VCardTitle>{{ t('timePolicy.positionsTitle') }}</VCardTitle>
          <VCardSubtitle>{{ t('timePolicy.positionsHint') }}</VCardSubtitle>
        </VCardItem>
        <VList density="compact">
          <VListItem
            v-for="r in data.positions"
            :key="r.id"
            :data-test="`time-position-${r.id}`"
          >
            <VListItemTitle>{{ r.title }} <span class="text-caption text-medium-emphasis">· {{ t('timePolicy.employees', { n: r.employees }) }}</span></VListItemTitle>
            <VListItemSubtitle>
              <template v-if="r.assignments.length">
                <span
                  v-for="a in r.assignments"
                  :key="a.id"
                >{{ byId[a.policy_id]?.name }} — {{ t('timePolicy.from', { date: a.from }) }} </span>
              </template>
              <template v-else>
                {{ t('timePolicy.inheritsCompany') }}
              </template>
            </VListItemSubtitle>
            <template #append>
              <VBtn
                v-if="canManage"
                size="x-small"
                variant="text"
                @click="openAssign('job_role', r, r.assignments[r.assignments.length - 1])"
              >
                {{ t('common.edit') }}
              </VBtn>
            </template>
          </VListItem>
        </VList>
      </VCard>

      <!-- Individual exceptions -->
      <VCard variant="outlined">
        <VCardItem>
          <VCardTitle>{{ t('timePolicy.exceptionsTitle') }}</VCardTitle>
          <VCardSubtitle>{{ t('timePolicy.exceptionsHint') }}</VCardSubtitle>
          <template #append>
            <VBtn
              v-if="canManage"
              size="small"
              variant="tonal"
              prepend-icon="tabler-user-plus"
              @click="openAssign('employee', null, null)"
            >
              {{ t('timePolicy.addException') }}
            </VBtn>
          </template>
        </VCardItem>
        <VList density="compact">
          <VListItem
            v-if="!data.exceptions.length"
            :title="t('timePolicy.noException')"
          />
          <VListItem
            v-for="a in data.exceptions"
            :key="a.id"
            :title="a.employee?.name"
            :subtitle="`${byId[a.policy_id]?.name} — ${t('timePolicy.from', { date: a.from })} · ${a.reason || ''}`"
          >
            <template #append>
              <VBtn
                v-if="canManage"
                size="x-small"
                variant="text"
                @click="openAssign('employee', a.employee, a)"
              >
                {{ t('common.edit') }}
              </VBtn>
            </template>
          </VListItem>
        </VList>
      </VCard>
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
