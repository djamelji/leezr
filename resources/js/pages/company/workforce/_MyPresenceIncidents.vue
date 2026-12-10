<script setup>
// ADR-904 (P0 présence C) — « À régulariser » on the employee's portal (mobile first) : why he is flagged, his planned
// time, his justification (forgotten punch with the real times, absence with its type, other explanation) and the
// decision with its reason. He never changes a punch nor deletes an incident : he explains, his manager decides.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { wallHm } from '@/utils/datetime'
import { useLiveRefresh } from '@/core/live/useLiveRefresh'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const incidents = ref([])
const absenceTypes = ref([])
const loaded = ref(false)
const open = ref(false)
const current = ref(null)
const busy = ref(false)
const errors = ref({})
const form = ref({ kind: 'forgotten_punch', text: '', clock_in: '', clock_out: '', leave_type_id: null })

const STATUS_TONE = { detected: 'warning', awaiting_justification: 'warning', awaiting_decision: 'info', regularised: 'success', confirmed: 'success', dismissed: 'secondary' }
const day = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(locale.value, { weekday: 'short', day: 'numeric', month: 'short' }) : '')
const why = i => t(`presence.mine.why.${i.type}`, { start: wallHm(i.start), end: wallHm(i.end), min: i.minutes || 0 })
const openItems = computed(() => incidents.value.filter(i => ['detected', 'awaiting_justification', 'awaiting_decision'].includes(i.status)))
const recent = computed(() => incidents.value.filter(i => !openItems.value.includes(i)).slice(0, 5))

async function load() {
  try {
    const r = await $api('/workforce/me/presence-incidents')
    incidents.value = r.incidents || []
    absenceTypes.value = r.absence_types || []
  }
  catch { incidents.value = [] }
  finally { loaded.value = true }
}
onMounted(load)
useLiveRefresh(['time.', 'presence.', 'request.'], () => load(), { delay: 400 })

function justify(i) {
  current.value = i
  errors.value = {}
  // the real times are typed in WORKPLACE time, pre-filled with the planned ones
  // P1-5 — the default reason follows the fact : a late arrival / early departure happened (the punch exists) → explain
  // it ; a missing clock-out → the forgotten punch ; no punch at all → forgotten punch (the most frequent), editable
  const kind = ['late_arrival', 'early_departure', 'unplanned_work'].includes(i.type) ? 'other' : 'forgotten_punch'
  form.value = { kind, text: '', clock_in: (i.start || '').slice(0, 16), clock_out: (i.end || '').slice(0, 16), leave_type_id: null, document: null }
  open.value = true
}
async function send() {
  errors.value = {}
  if (!form.value.text.trim()) { errors.value = { text: [t('presence.errors.text')] }; return }
  if (form.value.kind === 'forgotten_punch' && !form.value.clock_in) { errors.value = { clock_in: [t('presence.errors.times')] }; return }
  busy.value = true
  const body = { kind: form.value.kind, text: form.value.text }
  if (form.value.kind === 'forgotten_punch') { body.clock_in = form.value.clock_in; body.clock_out = form.value.clock_out || null }
  if (form.value.kind === 'absence' && form.value.leave_type_id) body.leave_type_id = form.value.leave_type_id
  // ADR-962.76 — with a document the same fields travel as multipart form data
  const doc = Array.isArray(form.value.document) ? form.value.document[0] : form.value.document
  let payload = body
  if (doc) {
    payload = new FormData()
    Object.entries(body).forEach(([k, v]) => { if (v !== null && v !== undefined) payload.append(k, v) })
    payload.append('document', doc)
  }
  try {
    await $api(`/workforce/me/presence-incidents/${current.value.id}/justify`, { method: 'POST', body: payload })
    toast(t('presence.done.justified'), 'success')
    open.value = false
    await load()
  }
  catch (e) {
    errors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}
</script>

<template>
  <VCard
    v-if="loaded && (openItems.length || recent.length)"
    class="lzr-card mb-4"
    data-test="me-presence-incidents"
  >
    <VCardItem>
      <VCardTitle>{{ t('presence.mine.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('presence.mine.subtitle') }}</VCardSubtitle>
    </VCardItem>
    <VList lines="three">
      <VListItem
        v-for="i in [...openItems, ...recent]"
        :key="i.id"
        :data-test="`me-incident-${i.id}`"
      >
        <VListItemTitle class="d-flex flex-wrap align-center gap-2">
          {{ t(`presence.type.${i.type}`) }}
          <AppStatusChip
            :tone="STATUS_TONE[i.status]"
            :label="i.qualification ? t(`presence.qualification.${i.qualification}`) : t(`presence.status.${i.status}`)"
          />
        </VListItemTitle>
        <VListItemSubtitle class="request-sub--wrap">
          {{ day(i.date) }} · {{ why(i) }}
        </VListItemSubtitle>
        <div
          v-if="i.justification"
          class="text-body-2 mt-1"
        >
          {{ t('presence.mine.yourJustification') }} : « {{ i.justification }} »
          <span
            v-if="i.status === 'awaiting_decision'"
            class="text-medium-emphasis"
          > — {{ t('presence.mine.pending') }}</span>
        </div>
        <div
          v-if="i.decision_reason"
          class="text-body-2 mt-1"
          :data-test="`me-incident-decision-${i.id}`"
        >
          {{ t('presence.mine.decision') }} : {{ i.decision_reason }}
        </div>
        <VBtn
          v-if="i.can_justify"
          class="mt-2"
          size="small"
          color="primary"
          variant="tonal"
          :data-test="`me-incident-justify-${i.id}`"
          @click="justify(i)"
        >
          {{ t('presence.actions.justify') }}
        </VBtn>
      </VListItem>
    </VList>

    <AppDrawer
      v-model="open"
      :title="current ? t(`presence.type.${current.type}`) : ''"
      :subtitle="current ? `${day(current.date)} · ${why(current)}` : ''"
      data-test="me-justify-drawer"
    >
      <div class="d-flex flex-column gap-3">
        <AppSelect
          v-model="form.kind"
          :items="['forgotten_punch', 'absence', 'other'].map(k => ({ value: k, title: t(`presence.mine.kinds.${k}`) }))"
          :label="t('presence.mine.kind')"
          data-test="me-justify-kind"
        />
        <template v-if="form.kind === 'forgotten_punch'">
          <AppTextField
            v-model="form.clock_in"
            type="datetime-local"
            :label="t('presence.mine.clockIn')"
            :error-messages="errors.clock_in"
            data-test="me-justify-in"
          />
          <AppTextField
            v-model="form.clock_out"
            type="datetime-local"
            :label="t('presence.mine.clockOut')"
            data-test="me-justify-out"
          />
        </template>
        <AppSelect
          v-if="form.kind === 'absence'"
          v-model="form.leave_type_id"
          :items="absenceTypes.map(a => ({ value: a.id, title: a.name }))"
          :label="t('presence.mine.absenceType')"
          clearable
          data-test="me-justify-absence-type"
        />
        <AppTextarea
          v-model="form.text"
          :label="t('presence.mine.text')"
          rows="3"
          :error-messages="errors.text"
          data-test="me-justify-text"
        />
        <!-- ADR-962.76 (D2) — an optional supporting document (antivirus-scanned) ; never a medical one here -->
        <VFileInput
          v-model="form.document"
          :label="t('presence.mine.document')"
          accept="application/pdf,image/jpeg,image/png"
          prepend-icon="tabler-paperclip"
          density="compact"
          :hint="t('presence.mine.documentHint')"
          persistent-hint
          :error-messages="errors.document"
          data-test="me-justify-document"
        />
        <div
          class="text-caption text-medium-emphasis mb-3"
          data-test="me-justify-document-medical"
        >
          {{ t('presence.mine.documentMedical') }}
        </div>
        <div class="app-drawer-actions d-flex gap-2">
          <VBtn
            variant="text"
            @click="open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            data-test="me-justify-send"
            @click="send"
          >
            {{ t('presence.mine.send') }}
          </VBtn>
        </div>
      </div>
    </AppDrawer>
  </VCard>
</template>

<style scoped>
.request-sub--wrap { white-space: normal; -webkit-line-clamp: unset; }
</style>
