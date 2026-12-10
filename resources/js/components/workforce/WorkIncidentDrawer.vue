<script setup>
// ADR-962.79 (D4) — ONE panel to examine a professional incident : what was declared (and what the employee was told),
// the employee's observations and pieces, the history ; a reviewer qualifies it (established / no action, motivated,
// after reading the observations) or cancels a wrong declaration. Nothing automatic, nothing on pay or contract.
// Composition of the stock (AppDrawer, AppStatusChip, App* fields, VTimeline) — no new component.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { openApiFile } from '@/utils/pdf'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate } from '@/utils/datetime'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  incidentId: { type: Number, default: null },
  canReview: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'changed'])
const { t, locale } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const busy = ref(null)
const errors = ref({})
const form = ref({ outcome: null, reason: '' })
const cancelReason = ref('')

const STATUS_TONE = { declared: 'warning', established: 'error', no_action: 'secondary', cancelled: 'secondary' }
const day = d => formatDate(d, { timeZone: 'UTC' })

async function load() {
  if (!props.incidentId) return
  errors.value = {}
  form.value = { outcome: null, reason: '' }
  cancelReason.value = ''
  data.value = (await $api(`/workforce/work-incidents/${props.incidentId}`)).incident
}
watch(() => [props.modelValue, props.incidentId], ([open]) => { if (open) load().catch(() => {}) }, { immediate: true })

async function act(kind) {
  errors.value = {}
  const url = `/workforce/work-incidents/${data.value.id}/${kind}`
  const body = kind === 'qualify'
    ? { outcome: form.value.outcome, reason: form.value.reason, expected_version: data.value.lock_version }
    : { reason: cancelReason.value, expected_version: data.value.lock_version }
  if (kind === 'qualify' && !form.value.outcome) { errors.value = { outcome: [t('discipline.errors.required')] }; return }
  if (!String(body.reason || '').trim()) { errors.value = { [kind === 'qualify' ? 'reason' : 'cancel_reason']: [t('discipline.errors.reasonRequired')] }; return }
  busy.value = kind
  try {
    data.value = (await $api(url, { method: 'POST', body })).incident
    toast(t(`discipline.done.${kind}`), 'success')
    emit('changed')
  }
  catch (e) {
    errors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = null }
}
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="data ? data.title : t('discipline.incident')"
    :subtitle="data ? `${data.category_label} · ${day(data.occurred_on)}` : ''"
    :width="500"
    data-test="work-incident-drawer"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <div
      v-if="data"
      class="d-flex flex-column gap-4"
    >
      <div class="d-flex flex-wrap gap-2 align-center">
        <AppStatusChip
          :tone="STATUS_TONE[data.status]"
          :label="data.status_label"
          data-test="wi-status"
        />
        <span class="text-caption text-medium-emphasis">
          {{ t('discipline.dates', { occurred: day(data.occurred_on), known: day(data.known_on) }) }}
        </span>
      </div>

      <div>
        <div class="text-subtitle-2">
          {{ t('discipline.declare.description') }}
        </div>
        <div class="text-body-2 text-pre-wrap">
          {{ data.description }}
        </div>
      </div>
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
        :title="t('discipline.toldEmployee')"
      >
        {{ data.employee_summary }}
      </VAlert>
      <div v-if="data.witnesses?.length">
        <div class="text-subtitle-2">
          {{ t('discipline.witnessesTitle') }}
        </div>
        <div class="text-body-2">
          {{ data.witnesses.join(', ') }}
        </div>
      </div>
      <div
        v-if="data.documents?.length"
        class="d-flex flex-wrap gap-2"
        data-test="wi-documents"
      >
        <VBtn
          v-for="d in data.documents"
          :key="d.id"
          size="small"
          variant="tonal"
          prepend-icon="tabler-paperclip"
          :data-test="`wi-document-${d.id}`"
          @click="openApiFile(`/workforce/work-incidents/${data.id}/documents/${d.id}`).catch(() => {})"
        >
          {{ d.name }} · {{ t(d.side === 'employee' ? 'discipline.fromEmployee' : (d.communicable ? 'discipline.communicable' : 'discipline.confidential')) }}
        </VBtn>
      </div>
      <VAlert
        v-if="data.qualification_reason"
        :type="data.status === 'established' ? 'warning' : 'success'"
        variant="tonal"
        :title="data.status_label"
      >
        {{ data.qualification_reason }}
      </VAlert>

      <!-- examination : the observations are listed above the decision, the reason is required -->
      <template v-if="canReview && data.status === 'declared'">
        <div class="text-subtitle-2">
          {{ t('discipline.qualifyTitle') }}
        </div>
        <VAlert
          v-if="!data.observations_count"
          type="warning"
          variant="tonal"
          density="compact"
          data-test="wi-no-observation"
        >
          {{ t('discipline.noObservationYet') }}
        </VAlert>
        <AppSelect
          v-model="form.outcome"
          :items="['established', 'no_action'].map(o => ({ value: o, title: t(`discipline.outcome.${o}`) }))"
          :label="t('discipline.outcomeLabel')"
          :error-messages="errors.outcome"
          data-test="wi-outcome"
        />
        <AppTextarea
          v-model="form.reason"
          :label="t('discipline.reasonLabel')"
          rows="2"
          :error-messages="errors.reason"
          data-test="wi-reason"
        />
        <VBtn
          color="primary"
          :loading="busy === 'qualify'"
          data-test="wi-qualify"
          @click="act('qualify')"
        >
          {{ t('discipline.actions.qualify') }}
        </VBtn>
      </template>
      <template v-if="canReview && data.status !== 'cancelled'">
        <VExpansionPanels variant="accordion">
          <VExpansionPanel :title="t('discipline.cancelTitle')">
            <VExpansionPanelText>
              <AppTextarea
                v-model="cancelReason"
                :label="t('discipline.reasonLabel')"
                rows="2"
                :error-messages="errors.cancel_reason || errors.reason"
                data-test="wi-cancel-reason"
              />
              <VBtn
                class="mt-2"
                color="error"
                variant="tonal"
                :loading="busy === 'cancel'"
                data-test="wi-cancel"
                @click="act('cancel')"
              >
                {{ t('discipline.actions.cancel') }}
              </VBtn>
            </VExpansionPanelText>
          </VExpansionPanel>
        </VExpansionPanels>
      </template>

      <div>
        <div class="text-subtitle-2 mb-2">
          {{ t('discipline.history') }}
        </div>
        <VTimeline
          density="compact"
          side="end"
          truncate-line="both"
          data-test="wi-history"
        >
          <VTimelineItem
            v-for="(e, k) in data.events"
            :key="k"
            size="x-small"
            :dot-color="e.actor_kind === 'employee' ? 'info' : 'primary'"
          >
            <div class="text-body-2">
              {{ e.event_label }}
            </div>
            <div
              v-if="e.text"
              class="text-body-2 text-pre-wrap"
            >
              « {{ e.text }} »
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ new Date(e.at).toLocaleString(locale, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) }}
            </div>
          </VTimelineItem>
        </VTimeline>
      </div>
    </div>
  </AppDrawer>
</template>
