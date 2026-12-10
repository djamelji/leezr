<script setup>
// ADR-962.79 (D4) — « Incidents and facts » in the employee file, apart from presence. The declarer sees what HE declared ;
// the disciplinary file (discipline_view / review) sees every incident and the facts REGISTRY : each fact with its
// state, its contestation and its regulatory reading (« unavailable » without a validated Market rule — never guessed).
// A reviewer may dismiss a fact, correct the date of knowledge (traced) or resolve a contestation, always motivated.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import DisciplineCaseDrawer from '@/components/workforce/DisciplineCaseDrawer.vue'
import DisciplineCaseOpenDrawer from '@/components/workforce/DisciplineCaseOpenDrawer.vue'
import WorkIncidentDeclareDrawer from '@/components/workforce/WorkIncidentDeclareDrawer.vue'
import WorkIncidentDrawer from '@/components/workforce/WorkIncidentDrawer.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate, localIsoDate } from '@/utils/datetime'

const props = defineProps({
  employeeId: { type: [Number, String], required: true },
  employeeName: { type: String, default: '' },
})

const { t } = useI18n()
const { toast } = useAppToast()
const incidents = ref([])
const facts = ref([])
const can = ref({})
const loaded = ref(false)
const declareOpen = ref(false)
const detailOpen = ref(false)
const current = ref(null)
const fact = ref(null)
const factOpen = ref(false)
const factForm = ref({ action: null, reason: '', known_on: '', upheld: null })
const factErrors = ref({})
const busy = ref(false)

// ADR-962.81 (D5a) — choose admissible facts, open a case ; see the case a reserved fact belongs to
const scale = ref([])
const selected = ref([])
const openCaseOpen = ref(false)
const caseOpen = ref(false)
const caseId = ref(null)
const selectedFacts = computed(() => facts.value.filter(f => selected.value.includes(f.id)))
function showCase(id) { caseId.value = id; caseOpen.value = true }

const STATUS_TONE = { declared: 'warning', established: 'error', no_action: 'secondary', cancelled: 'secondary' }
const FACT_TONE = { eligible: 'warning', reserved: 'primary', sanctioned: 'error', time_barred: 'secondary', invalidated: 'secondary', dismissed: 'secondary' }
const day = d => formatDate(d, { timeZone: 'UTC' })

async function load() {
  try {
    const r = await $api('/workforce/work-incidents', { query: { employee_id: props.employeeId } })

    incidents.value = r.incidents || []
    facts.value = r.facts || []
    can.value = r.can || {}
    scale.value = r.scale || []
    selected.value = selected.value.filter(id => facts.value.some(f => f.id === id && !f.opening_refusal))
  }
  catch { incidents.value = []; facts.value = []; can.value = {}; scale.value = [] }
  finally { loaded.value = true }
}
watch(() => props.employeeId, load, { immediate: true })

const regulatory = f => (f.regulatory?.status === 'unavailable'
  ? t('discipline.regulatory.unavailable')
  : t(`discipline.regulatory.${f.regulatory.status}`, { date: day(f.regulatory.deadline) }))

function openFact(f) {
  fact.value = f
  factErrors.value = {}
  factForm.value = { action: f.contest.status === 'open' ? 'resolve' : null, reason: '', known_on: f.known_on, upheld: null }
  factOpen.value = true
}

const factActions = computed(() => {
  const f = fact.value
  if (!f) return []
  const out = []
  if (f.contest.status === 'open') out.push('resolve')
  if (f.state === 'eligible') out.push('dismiss')
  if (!f.known_on_confirmed) out.push('confirm_known_on')
  out.push('known_on')

  return out
})

watch(factForm, v => {
  if (v.action && factErrors.value.action) factErrors.value = { ...factErrors.value, action: undefined }
  if (v.reason?.trim() && factErrors.value.reason) factErrors.value = { ...factErrors.value, reason: undefined }
  if (v.upheld !== null && factErrors.value.upheld) factErrors.value = { ...factErrors.value, upheld: undefined }
}, { deep: true })
async function sendFact() {
  factErrors.value = {}

  const a = factForm.value.action
  if (!a) { factErrors.value = { action: [t('discipline.errors.required')] } 

    return }
  if (a !== 'confirm_known_on' && !factForm.value.reason.trim()) { factErrors.value = { reason: [t('discipline.errors.reasonRequired')] } 

    return }
  if (a === 'resolve' && factForm.value.upheld === null) { factErrors.value = { upheld: [t('discipline.errors.required')] } 

    return }

  const [url, body] = {
    resolve: ['resolve-contest', { upheld: factForm.value.upheld, resolution: factForm.value.reason }],
    dismiss: ['dismiss', { reason: factForm.value.reason }],
    known_on: ['known-on', { known_on: factForm.value.known_on, reason: factForm.value.reason }],
    confirm_known_on: ['confirm-known-on', {}],
  }[a]

  busy.value = true
  try {
    await $api(`/workforce/discipline-facts/${fact.value.id}/${url}`, { method: 'POST', body })
    toast(t('discipline.done.fact'), 'success')
    factOpen.value = false
    await load()
  }
  catch (e) {
    factErrors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}
</script>

<template>
  <div
    v-if="loaded && (can.declare || can.view)"
    data-test="person-work-incidents"
  >
    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
      <div>
        <h6 class="text-subtitle-1 font-weight-medium">
          {{ t('discipline.section.title') }}
        </h6>
        <div class="text-caption text-medium-emphasis">
          {{ t(can.view ? (can.facts ? 'discipline.section.subtitle' : 'discipline.section.subtitleIncidents') : 'discipline.section.subtitleDeclarer') }}
        </div>
      </div>
      <VBtn
        v-if="can.declare"
        size="small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-file-alert"
        data-test="wi-declare"
        @click="declareOpen = true"
      >
        {{ t('discipline.actions.declare') }}
      </VBtn>
    </div>

    <VTable
      v-if="incidents.length"
      density="compact"
      data-test="wi-table"
    >
      <thead>
        <tr>
          <th>{{ t('discipline.col.date') }}</th>
          <th>{{ t('discipline.col.category') }}</th>
          <th>{{ t('discipline.col.title') }}</th>
          <th>{{ t('discipline.col.status') }}</th>
          <th />
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="i in incidents"
          :key="i.id"
          :data-test="`wi-row-${i.id}`"
        >
          <td class="text-no-wrap">
            {{ day(i.occurred_on) }}
          </td>
          <td>{{ i.category_label }}</td>
          <td>
            {{ i.title }}
            <VIcon
              v-if="i.observations_count"
              icon="tabler-message-2"
              size="16"
              class="ms-1"
              :aria-label="t('discipline.hasObservations')"
            />
          </td>
          <td>
            <AppStatusChip
              :tone="STATUS_TONE[i.status]"
              :label="i.status_label"
            />
          </td>
          <td class="text-end">
            <VBtn
              size="small"
              variant="text"
              :data-test="`wi-open-${i.id}`"
              @click="current = i.id; detailOpen = true"
            >
              {{ t('discipline.actions.open') }}
            </VBtn>
          </td>
        </tr>
      </tbody>
    </VTable>
    <div
      v-else
      class="text-body-2 text-medium-emphasis"
      data-test="wi-empty"
    >
      {{ t('discipline.section.empty') }}
    </div>

    <!-- the facts registry : never a counter ; what is not counted is shown with its state -->
    <!-- ADR-962.80 — the registry belongs to the Discipline module : shown only when it is active and readable -->
    <template v-if="can.facts">
      <div class="text-subtitle-2 mt-6 mb-1">
        {{ t('discipline.registry.title') }}
      </div>
      <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-2">
        <div class="text-caption text-medium-emphasis">
          {{ t('discipline.registry.subtitle') }}
        </div>
        <VBtn
          v-if="can.open_case"
          size="small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-gavel"
          :disabled="!selected.length"
          data-test="wi-open-case"
          @click="openCaseOpen = true"
        >
          {{ t('discipline.cases.openWith', { n: selected.length }) }}
        </VBtn>
      </div>
      <VTable
        v-if="facts.length"
        density="compact"
        data-test="wi-facts"
      >
        <thead>
          <tr>
            <th
              v-if="can.open_case"
              class="pe-0"
            >
              <span class="d-sr-only">{{ t('discipline.cases.select') }}</span>
            </th>
            <th>{{ t('discipline.col.date') }}</th>
            <th>{{ t('discipline.col.nature') }}</th>
            <th>{{ t('discipline.col.state') }}</th>
            <th>{{ t('discipline.col.regulatory') }}</th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="f in facts"
            :key="f.id"
            :data-test="`wi-fact-${f.id}`"
          >
            <td
              v-if="can.open_case"
              class="pe-0"
            >
              <VCheckbox
                v-if="!f.opening_refusal"
                v-model="selected"
                :value="f.id"
                density="compact"
                hide-details
                :aria-label="t('discipline.cases.selectFact', { what: f.nature_label })"
                :data-test="`wi-fact-select-${f.id}`"
              />
            </td>
            <td class="text-no-wrap">
              {{ day(f.occurred_on) }}
              <div class="text-caption text-medium-emphasis">
                {{ t('discipline.knownShort', { date: day(f.known_on) }) }}
              </div>
            </td>
            <td>{{ f.nature_label }}</td>
            <td>
              <div class="d-flex flex-wrap gap-1">
                <AppStatusChip
                  :tone="FACT_TONE[f.state]"
                  :label="f.state_label"
                />
                <AppStatusChip
                  v-if="f.contest.status !== 'none'"
                  :tone="f.contest.status === 'open' ? 'warning' : 'secondary'"
                  :label="t(`discipline.contest.${f.contest.status}`)"
                  :data-test="`wi-fact-contest-${f.id}`"
                />
              </div>
            </td>
            <td
              class="text-caption"
              :data-test="`wi-fact-regulatory-${f.id}`"
            >
              {{ regulatory(f) }}
              <div
                v-if="can.open_case && f.opening_refusal && f.state === 'eligible'"
                class="text-medium-emphasis"
                :data-test="`wi-fact-refusal-${f.id}`"
              >
                {{ t(`discipline.cases.refusal.${f.opening_refusal}`) }}
              </div>
              <div
                v-if="f.state === 'eligible' && f.state_reason === 'case_abandoned'"
                class="text-medium-emphasis"
                :data-test="`wi-fact-abandoned-${f.id}`"
              >
                {{ t('discipline.cases.fromAbandoned') }}
              </div>
              <a
                v-if="f.case_id"
                href="#"
                class="d-block"
                :data-test="`wi-fact-case-${f.id}`"
                @click.prevent="showCase(f.case_id)"
              >{{ t('discipline.cases.see') }}</a>
            </td>
            <td class="text-end">
              <VBtn
                v-if="can.facts_review"
                size="small"
                variant="text"
                :data-test="`wi-fact-act-${f.id}`"
                @click="openFact(f)"
              >
                {{ t('discipline.actions.examine') }}
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>
      <div
        v-else
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('discipline.registry.empty') }}
      </div>
    </template>

    <WorkIncidentDeclareDrawer
      v-model="declareOpen"
      :employee-id="employeeId"
      :employee-name="employeeName"
      @declared="load"
    />
    <WorkIncidentDrawer
      v-model="detailOpen"
      :incident-id="current"
      :can-review="!!can.review"
      @changed="load"
    />
    <DisciplineCaseOpenDrawer
      v-model="openCaseOpen"
      :employee-id="employeeId"
      :facts="selectedFacts"
      :scale="scale"
      @opened="c => { selected = []; load(); showCase(c.id) }"
    />
    <DisciplineCaseDrawer
      v-model="caseOpen"
      :case-id="caseId"
      @changed="load"
    />
    <AppDrawer
      v-model="factOpen"
      :title="fact ? fact.nature_label : ''"
      :subtitle="fact ? `${day(fact.occurred_on)} · ${fact.state_label}` : ''"
      data-test="wi-fact-drawer"
    >
      <div
        v-if="fact"
        class="d-flex flex-column gap-3"
      >
        <VAlert
          v-if="fact.contest.status === 'open'"
          type="warning"
          variant="tonal"
          :title="t('discipline.contest.open')"
        >
          « {{ fact.contest.reason }} »
        </VAlert>
        <AppSelect
          v-model="factForm.action"
          :items="factActions.map(a => ({ value: a, title: t(`discipline.factAction.${a}`) }))"
          :label="t('discipline.factActionLabel')"
          :error-messages="factErrors.action"
          data-test="wi-fact-action"
        />
        <AppSelect
          v-if="factForm.action === 'resolve'"
          v-model="factForm.upheld"
          :items="[{ value: true, title: t('discipline.contest.uphold') }, { value: false, title: t('discipline.contest.reject') }]"
          :label="t('discipline.contest.decision')"
          :error-messages="factErrors.upheld"
          data-test="wi-fact-upheld"
        />
        <AppTextField
          v-if="factForm.action === 'known_on'"
          v-model="factForm.known_on"
          type="date"
          :min="fact.occurred_on"
          :max="localIsoDate(new Date())"
          :label="t('discipline.declare.knownOn')"
          :error-messages="factErrors.known_on"
          data-test="wi-fact-known-on"
        />
        <div
          v-if="factForm.action === 'confirm_known_on'"
          class="text-body-2"
        >
          {{ t('discipline.cases.confirmKnownOnText', { date: day(fact.known_on) }) }}
        </div>
        <AppTextarea
          v-if="factForm.action !== 'confirm_known_on'"
          v-model="factForm.reason"
          :label="t('discipline.reasonLabel')"
          rows="2"
          :error-messages="factErrors.reason || factErrors.resolution"
          data-test="wi-fact-reason"
        />
        <div class="app-drawer-actions d-flex gap-2">
          <VBtn
            variant="text"
            @click="factOpen = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            data-test="wi-fact-send"
            @click="sendFact"
          >
            {{ t('common.save') }}
          </VBtn>
        </div>
      </div>
    </AppDrawer>
  </div>
</template>
