<script setup>
// Finalisation 2 (ADR-908) — ONE absence file for everyone : the three INDEPENDENT dimensions (nature = the type,
// authorization, justification) never mixed, the deadline, the documents (versions ; content readable by the person and
// HR only), the history, and the actions each reader may take (send / replace / complement, review, ask a document,
// authorize, extend, stoppage / AT-MP formalities). The server decides every right ; this panel only shows them.
import AppDateField from '@/components/app/AppDateField.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { openApiFile } from '@/utils/pdf'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ modelValue: { type: Boolean, default: false }, leaveId: { type: [Number, String], default: null } })
const emit = defineEmits(['update:modelValue', 'changed'])
const open = computed({ get: () => props.modelValue, set: v => emit('update:modelValue', v) })
const { t, locale } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const busy = ref(false)
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const load = async () => { data.value = props.leaveId ? await $api(`/workforce/absences/${props.leaveId}`).catch(e => { toast(errText(e), 'error'); return null }) : null }
watch(() => [props.modelValue, props.leaveId], ([o]) => { if (o) load() }, { immediate: true })
const f = computed(() => data.value?.file || {})
const r = computed(() => data.value?.rights || {})
const dt = v => (v ? new Date(v).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—')
const jTone = s => ({ accepted: 'success', submitted: 'info', expected: 'warning', late: 'error', refused: 'error' })[s] || 'secondary'
const aTone = s => ({ authorized: 'success', requested: 'info', to_review: 'warning', unauthorized: 'error' })[s] || 'secondary'
const act = async (fn, msg) => {
  busy.value = true
  try { const res = await fn(); if (res?.file) data.value = res; else await load(); toast(msg || t('absenceFile.saved'), 'success'); emit('changed') }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = false }
}

// upload
const up = ref({ file: null, kind: 'initial', comment: '' })
const send = () => act(async () => {
  const fd = new FormData()
  fd.append('file', Array.isArray(up.value.file) ? up.value.file[0] : up.value.file)
  fd.append('kind', up.value.kind)
  if (up.value.comment) fd.append('comment', up.value.comment)
  const res = await $api(`/workforce/absences/${props.leaveId}/documents`, { method: 'POST', body: fd })
  up.value = { file: null, kind: 'complement', comment: '' }

  return res.file
}, t('absenceFile.sent'))

// ADR-962.25 : through the API client — a plain link had no company context (400)
const view = d => openApiFile(`/workforce/absences/${props.leaveId}/documents/${d.id}`).catch(() => toast(t('common.error'), 'error'))
const refuseReason = ref('')
const review = (d, accept) => {
  if (!accept && refuseReason.value.trim().length < 3) return toast(t('absenceFile.refuseReason'), 'warning')
  act(() => $api(`/workforce/absences/${props.leaveId}/documents/${d.id}/review`, { method: 'POST', body: { accept, reason: accept ? null : refuseReason.value } }))
  refuseReason.value = ''
}
// manager / HR actions
const ask = ref({ reason: '', delay_hours: null })
const askDoc = () => act(() => $api(`/workforce/absences/${props.leaveId}/request-document`, { method: 'POST', body: ask.value }), t('absenceFile.requested'))
const auth = ref({ status: 'authorized', reason: '' })
const setAuth = () => act(() => $api(`/workforce/absences/${props.leaveId}/authorization`, { method: 'POST', body: auth.value }))
const ext = ref({ date_to: '', reason: '' })
const extend = () => act(async () => { await $api(`/workforce/absences/${props.leaveId}/extend`, { method: 'POST', body: ext.value }); ext.value = { date_to: '', reason: '' } }, t('absenceFile.extended'))
const stop = ref({})
watch(data, d => { stop.value = { ...(d?.stoppage?.data || {}) } })
const saveStoppage = () => act(() => $api(`/workforce/absences/${props.leaveId}/stoppage`, { method: 'PUT', body: stop.value }))
const formality = (k, status) => { stop.value = { ...stop.value, formalities: { ...(stop.value.formalities || {}), [k]: { ...(stop.value.formalities?.[k] || {}), status, done_on: status === 'done' ? new Date().toISOString().slice(0, 10) : null } } }; saveStoppage() }
</script>

<template>
  <AppDrawer
    v-model="open"
    :title="t('absenceFile.title')"
  >
    <div
      v-if="data"
      data-test="absence-file"
    >
      <div class="text-subtitle-1 font-weight-medium">
        {{ f.type }}
      </div>
      <div class="text-body-2 text-medium-emphasis mb-2">
        {{ formatDate(f.date_from) }}<template v-if="f.date_to !== f.date_from">
          → {{ formatDate(f.date_to) }}
        </template><template v-if="f.start_time">
          · {{ f.start_time }}–{{ f.end_time }}
        </template>
      </div>
      <!-- three independent dimensions -->
      <div
        class="d-flex flex-wrap gap-2 mb-2"
        data-test="absence-file-dimensions"
      >
        <VChip
          size="small"
          label
        >
          {{ t('absenceFile.nature') }} : {{ t(`absencePolicy.categories.${f.category}`, f.category || '—') }}
        </VChip>
        <AppStatusChip
          :tone="aTone(f.authorization)"
          :label="`${t('absenceFile.authorization')} : ${t(`absenceFile.auth.${f.authorization || 'none'}`)}`"
          data-test="absence-file-authorization"
        />
        <AppStatusChip
          :tone="jTone(f.justification)"
          :label="`${t('absenceFile.justification')} : ${t(`absenceFile.just.${f.justification || 'none'}`)}`"
          data-test="absence-file-justification"
        />
      </div>
      <div
        v-if="f.due && ['expected', 'late', 'refused'].includes(f.justification)"
        class="text-body-2 mb-2"
        :class="f.justification === 'late' ? 'text-error' : 'text-warning'"
        data-test="absence-file-due"
      >
        {{ t('absenceFile.due', { date: dt(f.due) }) }}
      </div>
      <div
        v-if="f.late"
        class="text-caption text-medium-emphasis mb-2"
      >
        {{ t('absenceFile.lateNote') }}
      </div>

      <!-- documents -->
      <VDivider class="my-3" />
      <div class="text-overline text-medium-emphasis">
        {{ t('absenceFile.documents') }}
      </div>
      <div
        v-if="!data.documents.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('absenceFile.noDocument') }}
      </div>
      <div
        v-for="d in data.documents"
        :key="d.id"
        class="d-flex flex-wrap align-center gap-2 py-1"
        :data-test="`absence-file-doc-${d.id}`"
      >
        <VIcon
          icon="tabler-paperclip"
          size="16"
        />
        <span class="text-body-2">{{ d.name || t('absenceFile.restricted') }}</span>
        <span class="text-caption text-medium-emphasis">{{ t(`absenceFile.kind.${d.kind}`) }} · {{ dt(d.created_at) }}</span>
        <AppStatusChip
          :tone="d.review_status === 'accepted' ? 'success' : d.review_status === 'refused' ? 'error' : 'info'"
          :label="t(`absenceFile.review.${d.review_status}`)"
        />
        <span
          v-if="d.review_reason"
          class="text-caption"
        >« {{ d.review_reason }} »</span>
        <VSpacer />
        <VBtn
          v-if="d.readable"
          size="x-small"
          variant="text"
          @click="view(d)"
        >
          {{ t('absenceFile.open') }}
        </VBtn>
        <template v-if="r.review && d.review_status === 'submitted'">
          <AppTextField
            v-model="refuseReason"
            :placeholder="t('absenceFile.refuseReason')"
            density="compact"
            style="max-inline-size: 220px;"
            :data-test="`absence-file-refuse-reason-${d.id}`"
          />
          <VBtn
            size="x-small"
            color="success"
            variant="tonal"
            :data-test="`absence-file-accept-${d.id}`"
            @click="review(d, true)"
          >
            {{ t('absenceFile.accept') }}
          </VBtn>
          <VBtn
            size="x-small"
            color="error"
            variant="text"
            :data-test="`absence-file-refuse-${d.id}`"
            @click="review(d, false)"
          >
            {{ t('absenceFile.refuse') }}
          </VBtn>
        </template>
      </div>
      <div
        v-if="r.upload"
        class="mt-2"
        data-test="absence-file-upload"
      >
        <VAlert
          v-if="data?.scanner_ready === false"
          type="error"
          variant="tonal"
          density="compact"
          class="mb-2"
          data-test="absence-file-scanner"
        >
          {{ t('absenceQueue.scannerOff') }}
        </VAlert>
        <VFileInput
          v-model="up.file"
          :label="t('absenceFile.choose')"
          accept="application/pdf,image/jpeg,image/png"
          prepend-icon="tabler-paperclip"
          density="compact"
          :hint="t('absenceDialog.fileHint')"
          persistent-hint
          data-test="absence-file-input"
        />
        <div class="d-flex flex-wrap gap-2 mt-2">
          <AppSelect
            v-model="up.kind"
            :items="['initial', 'replacement', 'complement'].map(k => ({ value: k, title: t(`absenceFile.kind.${k}`) }))"
            density="compact"
            style="max-inline-size: 200px;"
          />
          <AppTextField
            v-model="up.comment"
            :placeholder="t('absenceFile.comment')"
            density="compact"
            class="flex-grow-1"
          />
          <VBtn
            color="primary"
            :disabled="!up.file"
            :loading="busy"
            data-test="absence-file-send"
            @click="send"
          >
            {{ t('absenceFile.send') }}
          </VBtn>
        </div>
      </div>

      <!-- manager / HR -->
      <template v-if="r.request_document || r.authorize">
        <VDivider class="my-3" />
        <div class="text-overline text-medium-emphasis">
          {{ t('absenceFile.decisions') }}
        </div>
        <div
          v-if="r.request_document"
          class="d-flex flex-wrap gap-2 mb-2"
        >
          <AppTextField
            v-model="ask.reason"
            :placeholder="t('absenceFile.askReason')"
            density="compact"
            class="flex-grow-1"
            data-test="absence-file-ask-reason"
          />
          <VBtn
            variant="tonal"
            :disabled="(ask.reason || '').length < 3"
            data-test="absence-file-ask"
            @click="askDoc"
          >
            {{ t('absenceFile.ask') }}
          </VBtn>
        </div>
        <div
          v-if="r.authorize"
          class="d-flex flex-wrap gap-2"
        >
          <AppSelect
            v-model="auth.status"
            :items="['authorized', 'unauthorized', 'to_review'].map(k => ({ value: k, title: t(`absenceFile.auth.${k}`) }))"
            density="compact"
            style="max-inline-size: 200px;"
            data-test="absence-file-auth-status"
          />
          <AppTextField
            v-model="auth.reason"
            :placeholder="t('absenceFile.reason')"
            density="compact"
            class="flex-grow-1"
            data-test="absence-file-auth-reason"
          />
          <VBtn
            variant="tonal"
            :disabled="(auth.reason || '').length < 3"
            data-test="absence-file-auth-save"
            @click="setAuth"
          >
            {{ t('common.save') }}
          </VBtn>
        </div>
      </template>

      <!-- extension -->
      <template v-if="r.extend">
        <VDivider class="my-3" />
        <div class="text-overline text-medium-emphasis">
          {{ t('absenceFile.extendTitle') }}
        </div>
        <div class="d-flex flex-wrap gap-2">
          <AppDateField
            v-model="ext.date_to"
            :min="f.date_to"
            :label="t('absenceFile.until')"
            style="inline-size: 170px;"
            data-test="absence-file-extend-to"
          />
          <AppTextField
            v-model="ext.reason"
            :label="t('absenceFile.reason')"
            class="flex-grow-1"
            style="min-inline-size: 200px;"
            data-test="absence-file-extend-reason"
          />
          <VBtn
            variant="tonal"
            :disabled="!ext.date_to || (ext.reason || '').length < 3"
            data-test="absence-file-extend"
            @click="extend"
          >
            {{ t('absenceFile.extend') }}
          </VBtn>
        </div>
      </template>

      <!-- stoppage / AT-MP (HR) -->
      <template v-if="data.stoppage">
        <VDivider class="my-3" />
        <div class="text-overline text-medium-emphasis">
          {{ t('absenceFile.stoppageTitle') }}
        </div>
        <div class="text-caption text-medium-emphasis mb-2">
          {{ t('absenceFile.stoppageHint') }}
        </div>
        <template v-if="r.stoppage">
          <VRow dense>
            <VCol
              v-if="['work_accident', 'commute_accident'].includes(f.category)"
              cols="6"
            >
              <AppDateField
                v-model="stop.accident_date"
                :label="t('absenceFile.accidentDate')"
              />
            </VCol>
            <VCol
              v-if="['work_accident', 'commute_accident'].includes(f.category)"
              cols="6"
            >
              <AppTextField
                v-model="stop.accident_place"
                :label="t('absenceFile.accidentPlace')"
                data-test="absence-file-accident-place"
              />
            </VCol>
            <VCol
              v-if="['work_accident', 'commute_accident'].includes(f.category)"
              cols="12"
            >
              <AppTextField
                v-model="stop.circumstances"
                :label="t('absenceFile.circumstances')"
                :hint="t('absenceFile.noDiagnosis')"
                persistent-hint
              />
            </VCol>
            <VCol cols="6">
              <AppDateField
                v-model="stop.return_date"
                :label="t('absenceFile.returnDate')"
              />
            </VCol>
            <VCol
              cols="6"
              class="d-flex align-end"
            >
              <VBtn
                variant="tonal"
                data-test="absence-file-stoppage-save"
                @click="saveStoppage"
              >
                {{ t('common.save') }}
              </VBtn>
            </VCol>
          </VRow>
        </template>
        <div
          v-for="k in data.stoppage.formalities"
          :key="k"
          class="d-flex flex-wrap align-center gap-2 py-1"
          :data-test="`absence-file-formality-${k}`"
        >
          <span class="text-body-2">{{ t(`absenceFile.formalities.${k}`) }}</span>
          <span class="text-caption text-medium-emphasis">{{ data.stoppage.deadlines[k]?.due ? t('absenceFile.formalityDue', { date: dt(data.stoppage.deadlines[k].due) }) : t('absenceFile.formalityNoDue') }}</span>
          <AppStatusChip
            :tone="stop.formalities?.[k]?.status === 'done' ? 'success' : 'warning'"
            :label="t(`absenceFile.formality.${stop.formalities?.[k]?.status || 'todo'}`)"
          />
          <VSpacer />
          <VBtn
            v-if="r.stoppage && stop.formalities?.[k]?.status !== 'done'"
            size="x-small"
            variant="text"
            :data-test="`absence-file-formality-done-${k}`"
            @click="formality(k, 'done')"
          >
            {{ t('absenceFile.markDone') }}
          </VBtn>
        </div>
      </template>

      <!-- history -->
      <VDivider class="my-3" />
      <div class="text-overline text-medium-emphasis">
        {{ t('absenceFile.history') }}
      </div>
      <div
        v-for="(e, i) in data.events"
        :key="i"
        class="text-caption py-1"
        data-test="absence-file-event"
      >
        <strong>{{ dt(e.created_at) }}</strong> · {{ t(`absenceFile.events.${e.event}`, e.event) }}<template v-if="e.payload?.reason">
          — « {{ e.payload.reason }} »
        </template>
      </div>
    </div>
    <VSkeletonLoader
      v-else
      type="article"
    />
  </AppDrawer>
</template>
