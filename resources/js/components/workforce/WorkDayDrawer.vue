<script setup>
// C3 (ADR-907) — ONE panel « Journée » for one person and one day, opened from the planning, the Vue RH, Temps &
// pointages (manager) and « Mon activité » (employee) : what was planned, worked, the breaks, the absences (whole or
// partial), the missing time and its qualification, the conflicts, the replacement, the validation. Actions only when
// allowed (server `can`) : declare an absence, qualify / resolve through the incident panel, replace (planning),
// regularise after validation. Composition of the stock (AppDrawer, AppStatusChip, App* fields, VList) — no new UI.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import PresenceIncidentDrawer from '@/components/workforce/PresenceIncidentDrawer.vue'
import { $api } from '@/utils/api'
import { openApiFile } from '@/utils/pdf'
import { useAppToast } from '@/composables/useAppToast'
import AbsenceFileDrawer from '@/components/workforce/AbsenceFileDrawer.vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  employeeId: { type: Number, default: null },
  date: { type: String, default: null },
  self: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'changed'])
const { t, locale } = useI18n()
const router = useRouter()
const { toast } = useAppToast()
const day = ref(null)
const loading = ref(false)
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const fileOpen = ref(false) // Finalisation 2 — the absence file
const fileId = ref(null)
async function attachJustification(a, f) {
  const file = Array.isArray(f) ? f[0] : f
  if (!file) return
  const fd = new FormData()
  fd.append('file', file)
  try {
    await $api(`/workforce/absences/${a.leave_request_id}/justification`, { method: 'POST', body: fd })
    toast(t('absenceDialog.declaredJustified'), 'success')
    await load()
    emit('changed')
  }
  catch (e) { toast(errText(e), 'error') }
}

async function load() {
  if (!props.date || (!props.self && !props.employeeId)) return
  loading.value = true
  try {
    day.value = await $api(props.self ? `/workforce/me/workday?date=${props.date}` : `/workforce/employees/${props.employeeId}/workday?date=${props.date}`)
  }
  catch (e) { toast(errText(e), 'error') }
  finally { loading.value = false }
}
watch(() => [props.modelValue, props.employeeId, props.date], ([o]) => { if (o) { day.value = null; mode.value = null; load() } }, { immediate: true })

const hm = m => (m === null || m === undefined ? '—' : `${Math.floor(Math.abs(m) / 60)} h ${String(Math.abs(m) % 60).padStart(2, '0')}`)
const title = computed(() => (props.date ? new Date(`${props.date}T12:00:00`).toLocaleDateString(locale.value, { weekday: 'long', day: 'numeric', month: 'long' }) : ''))
const TONE = { worked: 'success', break: 'secondary', absence: 'info', missing: 'warning', unplanned: 'primary', upcoming: 'secondary', conflict: 'error' }
const segLabel = s => {
  if (s.kind === 'absence') {
    // Lot 3 — the absence's state (signalée, constatée, justifiée, demande de congé) from the server's one vocabulary
    const a = (day.value?.absences || []).find(x => x.leave_request_id === s.leave_request_id)

    return `${t('workday.kind.absence')} · ${s.type_name || s.type}${s.partial ? ` (${t('workday.partial')})` : ''}${a?.state ? ` · ${t(`absenceDialog.state.${a.state}`)}` : ''}`
  }
  if (s.kind === 'missing') return `${t(`workday.cause.${s.cause}`)} · ${s.qualified ? t(`presence.qualification.${s.qualification}`) : t('workday.toQualify')}`

  return t(`workday.kind.${s.kind}`)
}
const totals = computed(() => {
  const x = day.value?.totals || {}

  return [
    ['planned', x.planned], ['worked', x.worked], ['breaks', x.breaks], ['absences', x.absences],
    ['missing', x.missing_to_qualify], ['conflicts', x.conflicts], ['regularized', x.regularized],
  ].filter(([k, v]) => ['planned', 'worked'].includes(k) || v)
})

// incident panel (qualify a missing window, resolve a conflict) — the existing one
const incidentOpen = ref(false)
const incidentId = ref(null)
const openIncident = id => { incidentId.value = id; incidentOpen.value = true }

// declare an absence (manager) / regularise after validation
const mode = ref(null)
const form = ref({})
const busy = ref(false)
function startAbsence() { form.value = { whole: true, leave_type_id: day.value?.absence_types?.[0]?.id ?? null, from: '', to: '', reason: '' }; mode.value = 'absence' }
function startRegularize() { form.value = { kind: 'worked_added', from: '', to: '', reason: '' }; mode.value = 'regularize' }
async function submit() {
  busy.value = true
  try {
    if (mode.value === 'absence') {
      const body = { date: props.date, leave_type_id: form.value.leave_type_id, reason: form.value.reason, ...(form.value.whole ? {} : { from: form.value.from, to: form.value.to }) }
      day.value = { ...day.value, ...(await $api(`/workforce/employees/${props.employeeId}/workday/absence`, { method: 'POST', body })).day }
      toast(t('workday.done.absence'), 'success')
    }
    else {
      day.value = { ...day.value, ...(await $api(`/workforce/employees/${props.employeeId}/workday/regularizations`, { method: 'POST', body: { date: props.date, ...form.value } })).day }
      toast(t('workday.done.regularized'), 'success')
    }
    mode.value = null
    emit('changed')
  }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = false }
}
// a replacement makes sense for a shift not yet over, with nobody working on it (absent or not arrived) — never for a
// past late arrival or a day already worked
const replaceable = p => !p.replaced_by.length && new Date(p.to_at) > new Date()
  && !day.value.segments.some(s => s.shift_id === p.shift_id && s.kind === 'worked')
  && day.value.segments.some(s => s.shift_id === p.shift_id && (s.kind === 'absence' || (s.kind === 'missing' && s.cause === 'not_arrived')))
const replace = shiftId => {
  emit('update:modelValue', false)
  setTimeout(() => router.push({ path: '/company/workforce/planning', query: { date: props.date, replace: shiftId } }), 50)
}
const openIncidents = computed(() => (day.value?.incidents || []).filter(i => i.open))
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="day?.employee?.name ? `${day.employee.name} · ${title}` : title"
    data-test="workday-drawer"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <VSkeletonLoader
      v-if="loading && !day"
      type="list-item-three-line"
    />
    <div
      v-else-if="day"
      class="d-flex flex-column gap-4"
    >
      <div class="d-flex flex-wrap gap-2 align-center">
        <AppStatusChip
          v-if="day.validation.validated"
          tone="success"
          :label="t('workday.validated')"
          data-test="workday-validated"
        />
        <span class="text-caption text-medium-emphasis">{{ day.timezone }}</span>
      </div>

      <!-- totals : one line, only what is not empty -->
      <div
        class="d-flex flex-wrap gap-2"
        data-test="workday-totals"
      >
        <VChip
          v-for="[k, v] in totals"
          :key="k"
          size="small"
          :color="k === 'missing' ? 'warning' : (k === 'conflicts' ? 'error' : undefined)"
          :data-test="`workday-total-${k}`"
        >
          {{ t(`workday.total.${k}`) }} : {{ hm(v) }}
        </VChip>
      </div>

      <!-- planned, with the replacement -->
      <div
        v-for="p in day.planned"
        :key="p.shift_id"
        class="text-body-2"
      >
        <VIcon
          icon="tabler-calendar"
          size="16"
          class="me-1"
        />
        {{ t('workday.plannedLine', { from: p.from, to: p.to }) }}
        <template v-if="p.replaced_by.length">
          · {{ t('workday.replacedBy', { name: p.replaced_by[0].name, from: p.replaced_by[0].from, to: p.replaced_by[0].to }) }}
        </template>
        <VBtn
          v-if="!self && day.can?.replace && replaceable(p)"
          size="x-small"
          variant="text"
          data-test="workday-replace"
          @click="replace(p.shift_id)"
        >
          {{ t('workday.replace') }}
        </VBtn>
      </div>

      <!-- the day, minute by minute (each planned minute has exactly one nature) -->
      <VList
        density="compact"
        class="py-0"
        data-test="workday-segments"
      >
        <VListItem
          v-for="(s, i) in day.segments"
          :key="i"
          :data-test="`workday-seg-${s.kind}`"
        >
          <div class="d-flex align-center gap-2 flex-wrap">
            <span class="text-body-2 font-weight-medium">{{ s.from }}–{{ s.to }}</span>
            <AppStatusChip
              :tone="TONE[s.kind]"
              :label="segLabel(s)"
            />
            <span class="text-caption text-medium-emphasis">{{ hm(s.minutes) }}</span>
            <VBtn
              v-if="s.kind === 'missing' && s.incident_id && !s.qualified && (self || day.can?.qualify)"
              size="x-small"
              variant="tonal"
              color="warning"
              :data-test="`workday-qualify-${s.incident_id}`"
              @click="self ? router.push('/company/workforce/me') : openIncident(s.incident_id)"
            >
              {{ self ? t('workday.justify') : t('workday.qualify') }}
            </VBtn>
          </div>
        </VListItem>
        <VListItem
          v-for="(c, i) in day.conflicts"
          :key="`c${i}`"
          data-test="workday-conflict"
        >
          <div class="d-flex align-center gap-2 flex-wrap">
            <span class="text-body-2 font-weight-medium">{{ c.from }}–{{ c.to }}</span>
            <AppStatusChip
              tone="error"
              :label="t('workday.conflict', { type: c.type_name || c.type })"
            />
            <VBtn
              v-if="!self && c.incident_id && day.can?.qualify"
              size="x-small"
              variant="tonal"
              color="error"
              data-test="workday-resolve"
              @click="openIncident(c.incident_id)"
            >
              {{ t('workday.resolve') }}
            </VBtn>
          </div>
        </VListItem>
      </VList>
      <div
        v-if="!day.segments.length && !day.conflicts.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('workday.empty') }}
      </div>
      <!-- Lot 3 — the absences of the day, their state, and the supporting document (fail-closed antivirus) -->
      <div
        v-if="day.absences?.length"
        class="mt-3"
        data-test="workday-absences"
      >
        <div
          v-for="a in day.absences"
          :key="a.leave_request_id"
          class="d-flex align-center flex-wrap gap-2 py-1"
          :data-test="`workday-absence-${a.leave_request_id}`"
        >
          <span class="text-body-2">{{ a.from }}–{{ a.to }} · {{ a.type_name || a.type }}</span>
          <AppStatusChip
            :tone="a.state === 'justified' ? 'success' : a.state === 'reported' || a.state === 'leave_request' ? 'warning' : 'info'"
            :label="t(`absenceDialog.state.${a.state}`)"
          />
          <VBtn
            size="x-small"
            variant="tonal"
            prepend-icon="tabler-folder"
            :data-test="`workday-absence-file-${a.leave_request_id}`"
            @click="fileId = a.leave_request_id; fileOpen = true"
          >
            {{ t('absenceFile.title') }}
          </VBtn>
          <VBtn
            v-if="a.justified"
            size="x-small"
            variant="text"
            prepend-icon="tabler-paperclip"
            data-test="workday-justification-open"
            @click="openApiFile(`/workforce/absences/${a.leave_request_id}/justification`).catch(() => toast(t('common.error'), 'error'))"
          >
            {{ t('workday.justificationOpen') }}
          </VBtn>
          <VFileInput
            v-else
            :label="t('workday.justificationAttach')"
            accept="application/pdf,image/jpeg,image/png"
            prepend-icon="tabler-paperclip"
            density="compact"
            hide-details
            style="max-inline-size: 260px;"
            :data-test="`workday-justify-${a.leave_request_id}`"
            @update:model-value="f => attachJustification(a, f)"
          />
        </div>
      </div>

      <div
        v-for="r in day.regularizations"
        :key="`r${r.id}`"
        class="text-body-2"
        data-test="workday-regularization"
      >
        <VIcon
          icon="tabler-history"
          size="16"
          class="me-1"
        />
        {{ t('workday.regularizationLine', { sign: r.minutes > 0 ? '+' : '−', hm: hm(r.minutes), from: r.from, to: r.to, booked: r.booked_on, reason: r.reason }) }}
        <!-- C3.1 — its processing by payroll preparation -->
        <AppStatusChip
          :tone="{ to_process: 'warning', included: 'success', dismissed: 'secondary' }[r.status] || 'warning'"
          :label="t(`payrollReg.status.${r.status || 'to_process'}`)"
          class="ms-1"
        />
      </div>

      <!-- actions -->
      <div
        v-if="!self && !mode"
        class="d-flex flex-wrap gap-2"
      >
        <VBtn
          v-if="day.can?.declare_absence && !day.validation.validated"
          variant="tonal"
          prepend-icon="tabler-calendar-off"
          data-test="workday-declare-absence"
          @click="startAbsence"
        >
          {{ t('workday.declareAbsence') }}
        </VBtn>
        <VBtn
          v-if="day.can?.regularize && day.validation.validated"
          variant="tonal"
          prepend-icon="tabler-history"
          data-test="workday-regularize"
          @click="startRegularize"
        >
          {{ t('workday.regularize') }}
        </VBtn>
      </div>
      <div
        v-if="self"
        class="d-flex flex-wrap gap-2"
      >
        <VBtn
          variant="tonal"
          prepend-icon="tabler-calendar-off"
          to="/company/workforce/leave"
          data-test="workday-request-absence"
        >
          {{ t('workday.requestAbsence') }}
        </VBtn>
        <VBtn
          v-if="openIncidents.length"
          variant="tonal"
          color="warning"
          prepend-icon="tabler-message"
          to="/company/workforce/me"
        >
          {{ t('workday.justifyOrForgot') }}
        </VBtn>
      </div>

      <VCard
        v-if="mode"
        variant="outlined"
        data-test="workday-form"
      >
        <VCardText class="d-flex flex-column gap-3">
          <template v-if="mode === 'absence'">
            <AppSelect
              v-model="form.leave_type_id"
              :items="(day.absence_types || []).map(a => ({ value: a.id, title: a.name }))"
              :label="t('workday.absenceType')"
              :hint="t('workday.absenceTypeHint')"
              persistent-hint
              data-test="workday-absence-type"
            />
            <VSwitch
              v-model="form.whole"
              :label="t('workday.wholeDay')"
              color="primary"
              hide-details
              data-test="workday-whole-day"
            />
          </template>
          <AppSelect
            v-else
            v-model="form.kind"
            :items="['worked_added', 'worked_removed'].map(k => ({ value: k, title: t(`workday.regKind.${k}`) }))"
            :label="t('workday.regKindLabel')"
          />
          <div
            v-if="mode === 'regularize' || !form.whole"
            class="d-flex gap-2"
          >
            <AppTextField
              v-model="form.from"
              type="time"
              :label="t('workday.from')"
              data-test="workday-from"
            />
            <AppTextField
              v-model="form.to"
              type="time"
              :label="t('workday.to')"
              data-test="workday-to"
            />
          </div>
          <AppTextarea
            v-model="form.reason"
            rows="2"
            :label="t('workday.reason')"
            data-test="workday-reason"
          />
          <div class="d-flex justify-end gap-2">
            <VBtn
              variant="text"
              @click="mode = null"
            >
              {{ t('common.cancel') }}
            </VBtn>
            <VBtn
              color="primary"
              :loading="busy"
              :disabled="form.reason.trim().length < 3"
              data-test="workday-submit"
              @click="submit"
            >
              {{ t('common.save') }}
            </VBtn>
          </div>
        </VCardText>
      </VCard>
    </div>

    </AppDrawer>
  <!-- the existing incident panel, beside (not inside) this one -->
  <PresenceIncidentDrawer
    v-model="incidentOpen"
    :incident-id="incidentId"
    @changed="load(); emit('changed')"
  />
  <!-- Finalisation 2 — the absence file, beside this panel -->
  <AbsenceFileDrawer
    v-model="fileOpen"
    :leave-id="fileId"
    @changed="load(); emit('changed')"
  />
</template>
