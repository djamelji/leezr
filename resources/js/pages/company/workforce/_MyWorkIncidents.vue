<script setup>
// ADR-962.79 (D4) — my professional incidents (owner's decision : told at once). What I am told, its status, the
// decision with its reason ; I answer with my observations and pieces (antivirus-scanned), before or after the
// examination ; I may contest a fact recorded against me. Never the witnesses, the internal description, nor an employer
// piece not marked communicable. Composition of the stock (VCard, VList, AppDrawer, App* fields) — no new component.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { openApiFile } from '@/utils/pdf'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate } from '@/utils/datetime'
import { useAuthStore } from '@/core/stores/auth'

// EMP-FIX-01 (Option A) — `emptyState` : a section of its own (former employee's « Mes documents ») says when there is nothing
const props = defineProps({ emptyState: { type: Boolean, default: false } })

const { t } = useI18n()
const { toast } = useAppToast()
const incidents = ref([])
const facts = ref([])
const loaded = ref(false)
const open = ref(false)
const mode = ref('observe')
const current = ref(null)
const form = ref({ text: '', files: [] })
const errors = ref({})
const busy = ref(false)
const STATUS_TONE = { declared: 'warning', established: 'error', no_action: 'success', cancelled: 'secondary' }
const day = d => formatDate(d, { timeZone: 'UTC' })

// ADR-962.82 — my convocations and my NOTIFIED sanctions with their letter (shown here : never a legal notification)
const convocations = ref([])
const sanctions = ref([])

// EMP-FIX-01 (Option A) — served by the server : a former employee consults, no action is offered (the server refuses them)
const readOnly = ref(false)

// EMP-FIX-01 (B1) — a failed load is never shown as « nothing communicated » : a neutral state, retry offered
const failed = ref(false)

// EMP-FIX-01 (round 4, L4) — these lists belong to ONE company. A switch made in another tab (broadcast, no reload) :
// the layout's AppShellGate unmounts the page while the context reboots and remounts it afterwards (a fresh load) ; on top
// of that, the lists are cleared as soon as the current company changes and an answer that arrives for the company left
// (or for an older request) is dropped — company A's incidents are never shown under company B.
const auth = useAuthStore()
let generation = 0

function clear() {
  incidents.value = []; facts.value = []; convocations.value = []; sanctions.value = []
  readOnly.value = false; failed.value = false; loaded.value = false; open.value = false; current.value = null
}

async function load() {
  const gen = ++generation
  const company = String(auth.currentCompanyId ?? '')
  const stale = () => gen !== generation || company !== String(auth.currentCompanyId ?? '')
  try {
    const r = await $api('/workforce/me/work-incidents')
    if (stale()) return

    incidents.value = r.incidents || []
    facts.value = r.facts || []
    convocations.value = r.convocations || []
    sanctions.value = r.sanctions || []
    readOnly.value = !!r.read_only
    failed.value = false
    loaded.value = true
  }
  catch {
    if (stale()) return
    incidents.value = []; facts.value = []; convocations.value = []; sanctions.value = []; loaded.value = true; failed.value = true }
}
onMounted(load)
watch(() => auth.currentCompanyId, (now, before) => {
  if (String(now ?? '') === String(before ?? '')) return
  generation++
  clear()
  if (now) load()
})

const mine = i => (i.events || []).filter(e => e.event === 'observation')
function observe(i) { current.value = i; mode.value = 'observe'; form.value = { text: '', files: [] }; errors.value = {}; open.value = true }
function contest(f) { current.value = f; mode.value = 'contest'; form.value = { text: '', files: [] }; errors.value = {}; open.value = true }

// Modern Web Guidance : an error appears only after a send attempt and leaves as soon as the field is corrected
watch(() => form.value.text, v => {
  if (v?.trim() && (errors.value.text || errors.value.reason))
    errors.value = { ...errors.value, text: undefined, reason: undefined }
})

async function send() {
  errors.value = {}
  if (!form.value.text.trim()) { errors.value = { text: [t('discipline.errors.required')] } 

    return }
  busy.value = true
  try {
    if (mode.value === 'contest') {
      await $api(`/workforce/me/discipline-facts/${current.value.id}/contest`, { method: 'POST', body: { reason: form.value.text } })
    }
    else {
      const body = new FormData()

      body.append('text', form.value.text)

      const files = Array.isArray(form.value.files) ? form.value.files : (form.value.files ? [form.value.files] : [])

      files.forEach((f, n) => body.append(`documents[${n}][file]`, f))
      await $api(`/workforce/me/work-incidents/${current.value.id}/observations`, { method: 'POST', body })
    }
    toast(t(mode.value === 'contest' ? 'discipline.mine.contested' : 'discipline.mine.sent'), 'success')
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
    v-if="loaded && failed"
    class="lzr-card mb-4"
    data-test="me-work-incidents-failed"
  >
    <VCardText class="text-center text-medium-emphasis py-8">
      <div class="mb-3">
        {{ t('discipline.mine.loadFailed') }}
      </div>
      <VBtn
        size="small"
        variant="tonal"
        data-test="me-work-incidents-retry"
        @click="load"
      >
        {{ t('discipline.mine.retry') }}
      </VBtn>
    </VCardText>
  </VCard>
  <VCard
    v-else-if="loaded && props.emptyState && !(incidents.length || facts.length || convocations.length || sanctions.length)"
    class="lzr-card mb-4"
    data-test="me-work-incidents-empty"
  >
    <VCardText class="text-center text-medium-emphasis py-10">
      {{ t('discipline.mine.empty') }}
    </VCardText>
  </VCard>
  <VCard
    v-else-if="loaded && (incidents.length || facts.length || convocations.length || sanctions.length)"
    class="lzr-card mb-4"
    data-test="me-work-incidents"
    :data-read-only="readOnly || null"
  >
    <VCardItem>
      <VCardTitle>{{ t('discipline.mine.title') }}</VCardTitle>
      <VCardSubtitle data-test="me-work-incidents-subtitle">
        {{ readOnly ? t('discipline.mine.readOnly') : t('discipline.mine.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText
      v-if="convocations.length || sanctions.length"
      class="d-flex flex-column gap-3"
      data-test="me-discipline"
    >
      <div v-if="convocations.length">
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.mine.convocationTitle') }}
        </div>
        <div
          v-for="cv in convocations"
          :key="cv.id"
          class="text-body-2"
          :data-test="`me-convocation-${cv.id}`"
        >
          {{ t('discipline.mine.convocationLine', { sent: day(cv.sent_on), mode: cv.mode_label, interview: day(cv.interview_on) }) }}
          <VBtn
            v-if="cv.letter"
            size="small"
            variant="text"
            prepend-icon="tabler-file-text"
            :data-test="`me-convocation-letter-${cv.id}`"
            @click="openApiFile(`/workforce/me/discipline-convocations/${cv.id}/letter`).catch(() => {})"
          >
            {{ t('discipline.mine.convocationLetter') }}
          </VBtn>
        </div>
      </div>
      <div v-if="sanctions.length">
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.mine.sanctionTitle') }}
        </div>
        <div
          v-for="s in sanctions"
          :key="s.id"
          class="d-flex flex-wrap align-center gap-2 text-body-2"
          :data-test="`me-sanction-${s.id}`"
        >
          {{ t('discipline.mine.sanctionLine', { label: s.label, date: day(s.notified_on), mode: s.mode_label }) }}
          <VChip
            v-if="s.cancelled"
            size="small"
            color="secondary"
            :data-test="`me-sanction-cancelled-${s.id}`"
          >
            {{ t('discipline.mine.cancelledOn', { date: day(s.cancelled_on) }) }}
          </VChip>
          <VBtn
            v-if="s.letter_id"
            size="small"
            variant="text"
            prepend-icon="tabler-file-text"
            :data-test="`me-sanction-letter-${s.id}`"
            @click="openApiFile(`/workforce/me/discipline-sanctions/${s.id}/letter`).catch(() => {})"
          >
            {{ t('discipline.mine.letter') }}
          </VBtn>
          <VBtn
            v-if="s.cancellation_letter_id"
            size="small"
            variant="text"
            prepend-icon="tabler-file-x"
            :data-test="`me-sanction-cancellation-letter-${s.id}`"
            @click="openApiFile(`/workforce/me/discipline-sanctions/${s.id}/letter?kind=cancellation_letter`).catch(() => {})"
          >
            {{ t('discipline.mine.cancellationLetter') }}
          </VBtn>
        </div>
      </div>
    </VCardText>
    <VList lines="three">
      <VListItem
        v-for="i in incidents"
        :key="i.id"
        :data-test="`me-wi-${i.id}`"
      >
        <VListItemTitle class="d-flex flex-wrap align-center gap-2">
          {{ i.category_label }} · {{ day(i.occurred_on) }}
          <AppStatusChip
            :tone="STATUS_TONE[i.status]"
            :label="i.status_label"
          />
        </VListItemTitle>
        <div class="text-body-2 mt-1 text-pre-wrap">
          {{ i.employee_summary }}
        </div>
        <div
          v-for="(o, k) in mine(i)"
          :key="k"
          class="text-body-2 mt-1 text-medium-emphasis"
        >
          {{ t('discipline.mine.yourObservation') }} : « {{ o.text }} »
        </div>
        <div
          v-if="i.qualification_reason"
          class="text-body-2 mt-1"
          :data-test="`me-wi-decision-${i.id}`"
        >
          {{ t('discipline.mine.decision') }} : {{ i.qualification_reason }}
        </div>
        <div class="d-flex flex-wrap gap-2 mt-2">
          <VBtn
            v-for="d in i.documents || []"
            :key="d.id"
            size="small"
            variant="text"
            prepend-icon="tabler-paperclip"
            @click="openApiFile(`/workforce/me/work-incidents/${i.id}/documents/${d.id}`).catch(() => {})"
          >
            {{ d.name }}
          </VBtn>
          <VBtn
            v-if="!readOnly && i.status !== 'cancelled'"
            size="small"
            color="primary"
            variant="tonal"
            :data-test="`me-wi-observe-${i.id}`"
            @click="observe(i)"
          >
            {{ t('discipline.mine.observe') }}
          </VBtn>
        </div>
      </VListItem>
    </VList>
    <template v-if="facts.length">
      <VDivider />
      <VCardText>
        <div class="text-subtitle-2 mb-2">
          {{ t('discipline.mine.factsTitle') }}
        </div>
        <div
          v-for="f in facts"
          :key="f.id"
          class="d-flex flex-wrap align-center gap-2 mb-2"
          :data-test="`me-fact-${f.id}`"
        >
          <span class="text-body-2">{{ day(f.occurred_on) }} · {{ f.nature_label }}</span>
          <AppStatusChip
            v-if="f.contest.status !== 'none'"
            :tone="f.contest.status === 'open' ? 'info' : 'secondary'"
            :label="t(`discipline.contest.${f.contest.status}`)"
          />
          <VBtn
            v-if="!readOnly && f.contest.status !== 'open'"
            size="x-small"
            variant="text"
            :data-test="`me-fact-contest-${f.id}`"
            @click="contest(f)"
          >
            {{ t('discipline.mine.contest') }}
          </VBtn>
        </div>
      </VCardText>
    </template>

    <AppDrawer
      v-model="open"
      :title="t(mode === 'contest' ? 'discipline.mine.contestTitle' : 'discipline.mine.observeTitle')"
      :subtitle="current ? day(current.occurred_on) : ''"
      data-test="me-wi-drawer"
    >
      <div class="d-flex flex-column gap-3">
        <AppTextarea
          v-model="form.text"
          :label="t(mode === 'contest' ? 'discipline.mine.contestText' : 'discipline.mine.observationText')"
          rows="4"
          :error-messages="errors.text || errors.reason"
          data-test="me-wi-text"
        />
        <VFileInput
          v-if="mode === 'observe'"
          v-model="form.files"
          multiple
          :label="t('discipline.mine.files')"
          accept="application/pdf,image/jpeg,image/png"
          prepend-icon="tabler-paperclip"
          density="compact"
          :hint="t('discipline.declare.filesHint')"
          persistent-hint
          :error-messages="errors.documents"
          data-test="me-wi-files"
        />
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
            data-test="me-wi-send"
            @click="send"
          >
            {{ t('discipline.mine.send') }}
          </VBtn>
        </div>
      </div>
    </AppDrawer>
  </VCard>
</template>
