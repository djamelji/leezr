<script setup>
// M-D.2 — the DPAE, a MANUAL formality of the hiring file : the company declares on the organisation's own service, then
// records here the day, the organisation's reference and its proof. Leezr transmits nothing and never blocks the payroll.
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { openApiFile } from '@/utils/pdf'

const props = defineProps({
  fileId: { type: [Number, String], required: true },
  dpae: { type: Object, required: true },
})

const emit = defineEmits(['updated'])

const { t, locale } = useI18n()
const { toast } = useAppToast()
const open = ref(false)
const saving = ref(false)
const form = ref(null)
const data = ref({ declared_on: null, reference: '', note: '', proof: null })
const correction = computed(() => props.dpae.status === 'recorded')
const today = new Date().toISOString().slice(0, 10)
const fmtDate = v => (v ? new Date(v).toLocaleDateString(locale.value) : '')
const fmtDateTime = v => (v ? new Date(v).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : '')

const rules = {
  required: v => (!!v && (!Array.isArray(v) || v.length > 0)) || t('validation.required'),
  notFuture: v => !v || v <= today || t('hiringDpae.futureDate'),
  reason: v => !correction.value || (v || '').trim().length >= 10 || t('hiringDpae.reasonRequired'),
}

const openDialog = () => {
  data.value = { declared_on: null, reference: '', note: '', proof: null }
  open.value = true
}

const submit = async () => {
  const { valid } = await form.value.validate()
  if (!valid)
    return

  saving.value = true

  const body = new FormData()

  body.append('declared_on', data.value.declared_on)
  if (data.value.reference)
    body.append('reference', data.value.reference)
  if (data.value.note)
    body.append('note', data.value.note)
  body.append('proof', Array.isArray(data.value.proof) ? data.value.proof[0] : data.value.proof)
  try {
    const res = await $api(`/workforce/onboarding-files/${props.fileId}/dpae`, { method: 'POST', body })

    emit('updated', res.dpae)
    open.value = false
    toast(t('hiringDpae.saved'), 'success')
  }
  catch (e) {
    toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error')
  }
  finally {
    saving.value = false
  }
}

const proof = r => openApiFile(`/workforce/onboarding-files/${props.fileId}/dpae/${r.id}/proof`)
</script>

<template>
  <VCard
    class="mb-4"
    data-test="hiring-dpae"
  >
    <VCardItem>
      <VCardTitle>{{ t('hiringDpae.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('hiringDpae.subtitle') }}
      </VCardSubtitle>
      <template #append>
        <VBtn
          :variant="correction ? 'tonal' : 'flat'"
          :prepend-icon="correction ? 'tabler-edit' : 'tabler-file-certificate'"
          :disabled="!dpae.proof_upload_available"
          data-test="hiring-dpae-open"
          @click="openDialog"
        >
          {{ correction ? t('hiringDpae.correct') : t('hiringDpae.record') }}
        </VBtn>
      </template>
    </VCardItem>
    <VCardText>
      <!-- M-D.2 : no antivirus configured → no proof accepted (said, never hidden) -->
      <VAlert
        v-if="!dpae.proof_upload_available"
        type="info"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="hiring-dpae-upload-unavailable"
      >
        {{ t('hiringDpae.uploadUnavailable') }}
      </VAlert>
      <VAlert
        v-if="dpae.status === 'to_do'"
        type="warning"
        variant="tonal"
        density="compact"
        data-test="hiring-dpae-to-do"
      >
        {{ t('hiringDpae.toDo') }}
      </VAlert>
      <template v-else>
        <div
          class="d-flex flex-wrap align-center gap-2 mb-2"
          data-test="hiring-dpae-recorded"
        >
          <VChip
            color="success"
            variant="tonal"
            size="small"
          >
            {{ t('hiringDpae.recorded') }}
          </VChip>
          <span class="text-body-1">{{ t('hiringDpae.declaredOn', { date: fmtDate(dpae.current.declared_on) }) }}</span>
          <span
            v-if="dpae.current.reference"
            class="text-body-2 text-medium-emphasis"
          >{{ t('hiringDpae.referenceShown', { ref: dpae.current.reference }) }}</span>
        </div>
        <div
          v-if="dpae.current.after_hire_date"
          class="text-body-2 text-warning mb-2"
          data-test="hiring-dpae-after-hire"
        >
          {{ t('hiringDpae.afterHireDate', { hire: fmtDate(dpae.hire_date) }) }}
        </div>
        <VList density="compact">
          <VListItem
            v-for="r in dpae.history"
            :key="r.id"
            :data-test="`hiring-dpae-row-${r.id}`"
            :title="t('hiringDpae.rowTitle', { date: fmtDate(r.declared_on), by: r.by || '—', at: fmtDateTime(r.at) })"
            :subtitle="r.note || (r.corrects_id ? '' : t('hiringDpae.firstStatement'))"
          >
            <template #append>
              <VChip
                v-if="r.proof_status === 'not_scanned'"
                size="small"
                color="warning"
                variant="tonal"
                prepend-icon="tabler-shield-question"
                :data-test="`hiring-dpae-not-scanned-${r.id}`"
              >
                {{ t('hiringDpae.proofNotScanned') }}
              </VChip>
              <VBtn
                v-else
                size="small"
                variant="text"
                prepend-icon="tabler-paperclip"
                @click="proof(r)"
              >
                {{ t('hiringDpae.proof') }}
              </VBtn>
            </template>
          </VListItem>
        </VList>
      </template>
      <div class="text-caption text-medium-emphasis mt-2">
        {{ t('hiringDpae.notice') }}
      </div>
    </VCardText>
  </VCard>

  <VDialog
    v-model="open"
    max-width="560"
  >
    <DialogCloseBtn @click="open = false" />
    <VCard :title="correction ? t('hiringDpae.correctTitle') : t('hiringDpae.recordTitle')">
      <VCardText>
        <VForm
          ref="form"
          @submit.prevent="submit"
        >
          <VRow>
            <VCol cols="12">
              <AppDateTimePicker
                v-model="data.declared_on"
                :config="{ maxDate: today }"
                :label="t('hiringDpae.date')"
                :rules="[rules.required, rules.notFuture]"
                data-test="hiring-dpae-date"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="data.reference"
                :label="t('hiringDpae.reference')"
                :hint="t('hiringDpae.referenceHint')"
                persistent-hint
                maxlength="120"
                data-test="hiring-dpae-reference"
              />
            </VCol>
            <VCol cols="12">
              <VFileInput
                v-model="data.proof"
                :label="t('hiringDpae.proofLabel')"
                :hint="t('hiringDpae.proofHint')"
                persistent-hint
                accept=".pdf,.png,.jpg,.jpeg"
                prepend-icon=""
                prepend-inner-icon="tabler-paperclip"
                :rules="[rules.required]"
                data-test="hiring-dpae-proof"
              />
            </VCol>
            <VCol
              v-if="correction"
              cols="12"
            >
              <AppTextarea
                v-model="data.note"
                rows="3"
                :label="t('hiringDpae.reason')"
                :rules="[rules.reason]"
                data-test="hiring-dpae-reason"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          variant="elevated"
          :loading="saving"
          data-test="hiring-dpae-submit"
          @click="submit"
        >
          {{ t('hiringDpae.save') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
