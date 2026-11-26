<script setup>
// C6 (ADR-909) — the decisions of a pre-payroll : controlled reopening (validated, not exported, a written reason ; an
// exported period is corrected by a regularization) and the history (validation, reopening, export…).
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'

const props = defineProps({ run: { type: Object, required: true } })
const emit = defineEmits(['changed'])
const { t, te, locale } = useI18n()
// ADR-910 R7 (GA-33) — an exclusion's reason is a code : its label, never the code
const reasonText = r => (r && te(`payrollPopulation.reasons.${r}`) ? t(`payrollPopulation.reasons.${r}`) : r)
const { toast } = useAppToast()
const { can } = useCan()
const history = ref([])
const reason = ref('')
const busy = ref(false)
const load = async () => { history.value = (await $api(`/workforce/payroll/${props.run.id}/history`).catch(() => ({ history: [] }))).history }
watch(() => [props.run.id, props.run.status], load, { immediate: true })
const reopen = async () => {
  busy.value = true
  try {
    await $api(`/workforce/payroll/${props.run.id}/reopen`, { method: 'POST', body: { reason: reason.value } })
    reason.value = ''
    toast(t('payrollDecisions.reopened'), 'success')
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}
const dt = v => (v ? new Date(v).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '')
</script>

<template>
  <VCard
    class="mb-4"
    data-test="payroll-decisions"
  >
    <VCardItem>
      <VCardTitle>{{ t('payrollDecisions.title') }}</VCardTitle>
    </VCardItem>
    <VCardText>
      <div
        v-if="run.status === 'validated' && can('workforce.payroll_validate')"
        class="d-flex flex-wrap gap-2 mb-3"
      >
        <AppTextField
          v-model="reason"
          :placeholder="t('payrollDecisions.reason')"
          density="compact"
          class="flex-grow-1"
          data-test="payroll-reopen-reason"
        />
        <VBtn
          variant="tonal"
          color="warning"
          :loading="busy"
          :disabled="reason.trim().length < 5"
          data-test="payroll-reopen"
          @click="reopen"
        >
          {{ t('payrollDecisions.reopen') }}
        </VBtn>
      </div>
      <div
        v-else-if="run.status === 'exported'"
        class="text-caption text-medium-emphasis mb-3"
      >
        {{ t('payrollDecisions.exportedHint') }}
      </div>
      <div
        v-if="!history.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('payrollDecisions.empty') }}
      </div>
      <div
        v-for="(h, i) in history"
        :key="i"
        class="text-caption py-1"
        data-test="payroll-history-row"
      >
        <strong>{{ dt(h.at) }}</strong> · {{ t(`payrollDecisions.actions.${h.action.replace('payroll_run.', '').replace('.', '_')}`, h.action) }}<template v-if="h.reason || h.note">
          — « {{ reasonText(h.reason) || h.note }} »
        </template>
      </div>
    </VCardText>
  </VCard>
</template>
