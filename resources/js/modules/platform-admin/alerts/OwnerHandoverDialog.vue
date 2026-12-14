<script setup>
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'

// ADR-940.1 — blocked owner hand-over : the only way to close this incident (eligible member + reason + company name).
// M-C.2 (2026-12-14) — one dialog for its two entry points : Operations › Alerts and the company's record (Members).
// Same API, same rights (manage_alerts + manage_companies), same confirmation.
const props = defineProps({ alertId: { type: Number, default: null } })
const emit = defineEmits(['done'])
const open = defineModel({ type: Boolean, default: false })

const { t } = useI18n()
const { toast } = useAppToast()
const handover = ref({ alert: null, candidates: [], successor: null, reason: '', confirm: '', saving: false, error: '' })

watch(open, async isOpen => {
  if (!isOpen || !props.alertId) return
  handover.value = { alert: null, candidates: [], successor: null, reason: '', confirm: '', saving: false, error: '' }
  try {
    const r = await $platformApi(`/alerts/${props.alertId}/owner-handover`)

    handover.value.alert = r.alert
    handover.value.candidates = r.candidates || []
  }
  catch (e) { handover.value.error = e?.data?.message || t('common.error') }
}, { immediate: true })

const submitHandover = async () => {
  const h = handover.value

  h.saving = true
  h.error = ''
  try {
    await $platformApi(`/alerts/${props.alertId}/owner-handover`, { method: 'POST', body: { successor_user_id: h.successor, reason: h.reason, confirm_company_name: h.confirm } })
    open.value = false
    toast(t('alerts.ownerHandover.done'), 'success')
    emit('done')
  }
  catch (e) { h.error = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error') }
  finally { h.saving = false }
}
</script>

<template>
  <VDialog
    v-model="open"
    max-width="520"
  >
    <VCard :title="t('alerts.ownerHandover.title')">
      <VCardText>
        <p class="text-body-2 text-medium-emphasis">
          {{ t('alerts.ownerHandover.hint', { company: handover.alert?.company?.name || '' }) }}
        </p>
        <VAlert
          v-if="handover.alert && !handover.candidates.length"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-3"
        >
          {{ t('alerts.ownerHandover.noCandidate') }}
        </VAlert>
        <AppSelect
          v-model="handover.successor"
          :items="handover.candidates.map(c => ({ value: c.user_id, title: `${c.name} — ${c.email || ''}` }))"
          :label="t('alerts.ownerHandover.successor') + ' *'"
          data-test="handover-successor"
        />
        <AppTextarea
          v-model="handover.reason"
          class="mt-3"
          rows="2"
          :label="t('alerts.ownerHandover.reason') + ' *'"
          :hint="t('alerts.ownerHandover.reasonHint')"
          persistent-hint
          data-test="handover-reason"
        />
        <AppTextField
          v-model="handover.confirm"
          class="mt-3"
          :label="t('alerts.ownerHandover.confirm', { company: handover.alert?.company?.name || '' })"
          data-test="handover-confirm"
        />
        <p
          v-if="handover.error"
          class="text-error text-body-2 mt-2"
        >
          {{ handover.error }}
        </p>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          :disabled="!handover.successor || handover.reason.trim().length < 10 || !handover.confirm"
          :loading="handover.saving"
          data-test="handover-submit"
          @click="submitHandover"
        >
          {{ t('alerts.ownerHandover.submit') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
