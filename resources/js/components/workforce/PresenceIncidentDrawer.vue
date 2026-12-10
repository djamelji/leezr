<script setup>
// ADR-904 (P0 présence C) — ONE panel to handle a presence incident, opened from the Vue RH, « Demandes & validations »
// and Temps & pointages : planned vs recorded (workplace time), the rule applied, the employee's justification, the
// history, and the actions the reader is allowed : ask a justification, decide with a reason (record the forgotten
// punch, record an absence without counter, unjustified, no follow-up), find a replacement. Composition of the stock
// (AppDrawer, AppStatusChip, App* fields, VTimeline) — no new component.
import { openApiFile } from '@/utils/pdf'
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { instantHm, wallHm, wallOf, zoneHint } from '@/utils/datetime'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  incidentId: { type: Number, default: null },
})
const emit = defineEmits(['update:modelValue', 'changed'])
const { t, te, locale } = useI18n()
const router = useRouter()
const { toast } = useAppToast()

const data = ref(null)
const loading = ref(false)
const busy = ref(null)
const errors = ref({})
const askMessage = ref('')
const form = ref({ qualification: null, reason: '', leave_type_id: null, clock_in: '', clock_out: '' })
// ADR-912 (U4, UX-27) — a standard qualification proposes its standard reason (editable, still required and kept in
// the history) ; a reason the reader typed is never overwritten.
const proposedReason = ref('')
watch(() => form.value.qualification, q => {
  if (!q) return
  const next = te(`presence.defaultReason.${q}`) ? t(`presence.defaultReason.${q}`) : ''
  if (!form.value.reason.trim() || form.value.reason === proposedReason.value) form.value.reason = next
  proposedReason.value = next
})

const TONE = { high: 'error', medium: 'warning', low: 'info' }
const STATUS_TONE = { detected: 'warning', awaiting_justification: 'info', awaiting_decision: 'primary', regularised: 'success', confirmed: 'success', dismissed: 'secondary' }
const open = computed(() => ['detected', 'awaiting_justification', 'awaiting_decision'].includes(data.value?.status))
const zone = computed(() => data.value?.timezone)
const hint = computed(() => zoneHint(zone.value))
const hm = iso => instantHm(iso, zone.value)
const day = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(locale.value, { weekday: 'long', day: 'numeric', month: 'long' }) : '')
const entries = computed(() => data.value?.day?.entries || [])

async function load() {
  if (!props.incidentId) return
  loading.value = true
  errors.value = {}
  try {
    data.value = (await $api(`/workforce/planning/presence-incidents/${props.incidentId}`)).incident
    const i = data.value
    form.value = {
      qualification: null,
      reason: '',
      leave_type_id: null,
      // a forgotten punch is entered in WORKPLACE time : the employee's proposal, else the planned times
      clock_in: (i.proposed_clock_in ? wallOf(i.proposed_clock_in, i.timezone) : (i.start || '')).slice(0, 16),
      clock_out: (i.proposed_clock_out ? wallOf(i.proposed_clock_out, i.timezone) : (i.end || '')).slice(0, 16),
    }
  }
  catch { toast(t('common.error'), 'error') }
  finally { loading.value = false }
}
watch(() => [props.modelValue, props.incidentId], ([o]) => { if (o) load() }, { immediate: true })

async function ask() {
  busy.value = 'ask'
  try {
    await $api(`/workforce/planning/presence-incidents/${props.incidentId}/request-justification`, { method: 'POST', body: { message: askMessage.value || null } })
    toast(t('presence.done.asked'), 'success')
    askMessage.value = ''
    await load()
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}

async function decide() {
  errors.value = {}
  if (!form.value.qualification) { errors.value = { qualification: [t('presence.errors.qualification')] }; return }
  if (!form.value.reason.trim()) { errors.value = { reason: [t('presence.errors.reason')] }; return }
  busy.value = 'decide'
  const body = { qualification: form.value.qualification, reason: form.value.reason, expected_version: data.value.version }
  // C3 (ADR-907) — a partial absence is TYPED : the missing window becomes an absence of that type (leave engine)
  if (['justified_absence', 'partial_absence'].includes(form.value.qualification) && form.value.leave_type_id) body.leave_type_id = form.value.leave_type_id
  if (form.value.qualification === 'forgotten_punch') { body.clock_in = form.value.clock_in || null; body.clock_out = form.value.clock_out || null }
  try {
    await $api(`/workforce/planning/presence-incidents/${props.incidentId}/decide`, { method: 'POST', body })
    toast(t('presence.done.decided'), 'success')
    await load()
    emit('changed')
  }
  catch (e) {
    errors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = null }
}

const replace = () => router.push({ name: 'company-workforce-planning', query: { date: data.value.date, replace: data.value.shift_id, rstart: data.value.start, rend: data.value.end } })
const openPerson = () => router.push({ name: 'company-people-person-ref', params: { personRef: `employee-${data.value.employee.id}`, tab: 'time' } })
const eventLabel = e => t(`presence.events.${e.event}`, { qualification: e.payload?.qualification ? t(`presence.qualification.${e.payload.qualification}`) : '', reason: e.payload?.reason ? t(`presence.reasons.${e.payload.reason}`, e.payload.reason) : '' })
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="data ? t(`presence.type.${data.type}`) : t('presence.title')"
    :subtitle="data ? `${data.employee?.name || ''} · ${day(data.date)}` : ''"
    :width="520"
    data-test="presence-incident-drawer"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VSkeletonLoader
      v-if="loading && !data"
      type="list-item-two-line@4"
    />
    <div
      v-else-if="data"
      class="d-flex flex-column gap-4"
    >
      <div class="d-flex flex-wrap gap-2">
        <AppStatusChip
          :tone="STATUS_TONE[data.status]"
          :label="t(`presence.status.${data.status}`)"
          data-test="presence-incident-status"
        />
        <AppStatusChip
          v-if="data.qualification"
          tone="success"
          :label="t(`presence.qualification.${data.qualification}`)"
        />
        <AppStatusChip
          v-if="data.blocks_timesheet && open"
          tone="error"
          :label="t('presence.blocksTimesheet')"
        />
      </div>

      <!-- planned vs recorded, workplace time -->
      <VCard
        variant="tonal"
        :color="TONE[data.severity]"
      >
        <VCardText class="d-flex flex-column gap-1">
          <div data-test="presence-incident-planned">
            <strong>{{ t('presence.planned') }}</strong> {{ wallHm(data.start) }}–{{ wallHm(data.end) }}<span v-if="hint"> · {{ t('time.zoneHint', { zone: hint }) }}</span>
          </div>
          <div data-test="presence-incident-recorded">
            <strong>{{ t('presence.recorded') }}</strong>
            <!-- ADR-912 (U4, UX-27) — one line per punch (they were concatenated on one line) -->
            <ul
              v-if="entries.length"
              class="ps-5 mb-0"
            >
              <li
                v-for="e in entries"
                :key="e.id"
                :data-test="`presence-incident-punch-${e.id}`"
              >
                {{ hm(e.clock_in) }}–{{ e.clock_out ? hm(e.clock_out) : t('presence.open') }}
              </li>
            </ul>
            <span v-else> {{ t('presence.noPunch') }}</span>
          </div>
          <div v-if="data.minutes">
            {{ t(`presence.minutes.${data.type}`, { min: data.minutes }) }}
          </div>
          <div class="text-caption">
            {{ t('presence.rule', { tolerance: data.rules?.arrival_tolerance_minutes ?? 15 }) }}
          </div>
        </VCardText>
      </VCard>

      <!-- the employee's justification -->
      <VAlert
        v-if="data.justified_at"
        type="info"
        variant="tonal"
        :title="t(`presence.justifKind.${data.justification_kind}`)"
        data-test="presence-incident-justification"
      >
        « {{ data.justification }} »
        <div v-if="data.proposed_clock_in">
          {{ t('presence.proposed', { from: hm(data.proposed_clock_in), to: data.proposed_clock_out ? hm(data.proposed_clock_out) : '…' }) }}
        </div>
        <!-- ADR-962.76 — the supporting document, opened through the API (403 for a reader who may not qualify) -->
        <VBtn
          v-if="data.justification_document"
          size="small"
          variant="tonal"
          prepend-icon="tabler-paperclip"
          class="mt-2"
          data-test="presence-incident-document"
          @click="openApiFile(`/workforce/planning/presence-incidents/${data.id}/document`).catch(() => {})"
        >
          {{ data.justification_document.name || t('presence.document') }}
        </VBtn>
      </VAlert>
      <VAlert
        v-if="data.decided_at"
        type="success"
        variant="tonal"
        :title="t('presence.decision')"
      >
        {{ data.decision_reason }}
      </VAlert>

      <!-- actions -->
      <template v-if="open && data.can?.decide">
        <div
          v-if="data.status === 'detected' && data.has_account"
          class="d-flex flex-column gap-2"
        >
          <AppTextField
            v-model="askMessage"
            :label="t('presence.askMessage')"
            data-test="presence-ask-message"
          />
          <VBtn
            variant="tonal"
            prepend-icon="tabler-message-question"
            :loading="busy === 'ask'"
            data-test="presence-ask"
            @click="ask"
          >
            {{ t('presence.actions.ask') }}
          </VBtn>
        </div>

        <div class="text-subtitle-2">
          {{ t('presence.decideTitle') }}
        </div>
        <AppSelect
          v-model="form.qualification"
          :items="(data.qualifications || []).map(q => ({ value: q, title: t(`presence.qualification.${q}`) }))"
          :label="t('presence.qualificationLabel')"
          :error-messages="errors.qualification"
          data-test="presence-qualification"
        />
        <AppSelect
          v-if="['justified_absence', 'partial_absence'].includes(form.qualification) && data.can?.record_absence"
          v-model="form.leave_type_id"
          :items="(data.absence_types || []).map(a => ({ value: a.id, title: a.name }))"
          :label="t('presence.absenceType')"
          :hint="t('presence.absenceTypeHint')"
          persistent-hint
          clearable
          :error-messages="errors.leave_type_id"
          data-test="presence-absence-type"
        />
        <div
          v-if="form.qualification === 'forgotten_punch'"
          class="d-flex gap-2"
        >
          <AppTextField
            v-model="form.clock_in"
            type="datetime-local"
            :label="t('presence.clockIn')"
            :error-messages="errors.clock_in"
            data-test="presence-clock-in"
          />
          <AppTextField
            v-model="form.clock_out"
            type="datetime-local"
            :label="t('presence.clockOut')"
            data-test="presence-clock-out"
          />
        </div>
        <AppTextarea
          v-model="form.reason"
          :label="t('presence.reasonLabel')"
          rows="2"
          :error-messages="errors.reason"
          data-test="presence-reason"
        />
        <VBtn
          color="primary"
          :loading="busy === 'decide'"
          data-test="presence-decide"
          @click="decide"
        >
          {{ t('presence.actions.decide') }}
        </VBtn>
      </template>
      <VAlert
        v-else-if="open"
        type="info"
        variant="tonal"
      >
        {{ t('presence.cannotDecide') }}
      </VAlert>

      <div class="d-flex flex-wrap gap-2">
        <VBtn
          v-if="data.can?.replace"
          variant="outlined"
          prepend-icon="tabler-user-plus"
          data-test="presence-replace"
          @click="replace"
        >
          {{ t('presence.actions.replace') }}
        </VBtn>
        <VBtn
          variant="text"
          prepend-icon="tabler-user"
          @click="openPerson"
        >
          {{ t('presence.actions.person') }}
        </VBtn>
      </div>

      <div>
        <div class="text-subtitle-2 mb-2">
          {{ t('presence.history') }}
        </div>
        <VTimeline
          density="compact"
          side="end"
          truncate-line="both"
          data-test="presence-incident-history"
        >
          <VTimelineItem
            v-for="(e, k) in data.events"
            :key="k"
            size="x-small"
            :dot-color="e.actor_kind === 'system' ? 'secondary' : (e.actor_kind === 'employee' ? 'info' : 'primary')"
          >
            <div class="text-body-2">
              {{ eventLabel(e) }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ hm(e.at) }} · {{ new Date(e.at).toLocaleDateString(locale, { day: 'numeric', month: 'short' }) }} · {{ e.actor || t(`presence.actor.${e.actor_kind}`) }}
            </div>
          </VTimelineItem>
        </VTimeline>
      </div>
    </div>
  </AppDrawer>
</template>
