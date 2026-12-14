<script setup>
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { displayLocale, formatDate } from '@/utils/datetime'

// MF-2 (M-E J-03) — a BACKDATED contract : the monthly runs could not credit its first months. Nothing is credited by
// itself : HR enters the days taken over per type (statement of the previous employer, payslips…) or records that there
// is nothing to take over — one explicit decision, a reason always, audited server side.

const props = defineProps({ employeeId: { type: Number, required: true } })
const emit = defineEmits(['done'])

const { t } = useI18n()
const { toast } = useAppToast()
const pending = ref(null)
const open = ref(false)
const days = ref({})
const reason = ref('')
const busy = ref(false)
const error = ref('')

const load = async () => {
  pending.value = null
  pending.value = (await $api(`/workforce/employees/${props.employeeId}/leave-rights-takeover`).catch(() => ({ pending: null }))).pending
}

watch(() => props.employeeId, load, { immediate: true })

const monthLabel = p => new Date(`${p}-01T12:00:00`).toLocaleDateString(displayLocale(), { month: 'long', year: 'numeric' })
const reasonOk = computed(() => reason.value.trim().length >= 3)
const lines = computed(() => (pending.value?.types || []).map(ty => ({ leave_type_id: ty.id, amount_hundredths: Math.round(Number(days.value[ty.id] || 0) * 100) })))
const total = computed(() => lines.value.reduce((s, l) => s + Math.max(0, l.amount_hundredths), 0))
const valid = computed(() => lines.value.every(l => l.amount_hundredths >= 0 && l.amount_hundredths <= 36500))

const openDialog = () => { days.value = {}; reason.value = ''; error.value = ''; open.value = true }

const submit = async () => {
  busy.value = true
  error.value = ''
  try {
    const r = await $api(`/workforce/employees/${props.employeeId}/leave-rights-takeover`, { method: 'POST', body: { lines: lines.value, reason: reason.value.trim() } })

    toast(t(r.decision === 'credited' ? 'leaveTakeOver.doneCredited' : 'leaveTakeOver.doneNothing'), 'success')
    open.value = false
    await load()
    emit('done')
  }
  catch (e) {
    error.value = e?.data?.errors?.lines?.[0] || e?.data?.message || t('common.error')
  }
  finally { busy.value = false }
}
</script>

<template>
  <VAlert
    v-if="pending"
    type="warning"
    variant="tonal"
    density="compact"
    class="ma-4"
    data-test="leave-takeover-pending"
  >
    <div class="d-flex flex-wrap align-center justify-space-between gap-2">
      <span>{{ t('leaveTakeOver.pending', { start: formatDate(pending.start_date), from: monthLabel(pending.from), to: monthLabel(pending.to) }) }}</span>
      <VBtn
        size="small"
        variant="tonal"
        color="warning"
        data-test="leave-takeover-open"
        @click="openDialog"
      >
        {{ t('leaveTakeOver.action') }}
      </VBtn>
    </div>
  </VAlert>

  <VDialog
    v-model="open"
    max-width="560"
  >
    <VCard
      v-if="pending"
      data-test="leave-takeover-dialog"
    >
      <VCardItem>
        <VCardTitle>{{ t('leaveTakeOver.title') }}</VCardTitle>
        <VCardSubtitle class="text-wrap">
          {{ t('leaveTakeOver.subtitle', { from: monthLabel(pending.from), to: monthLabel(pending.to) }) }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <p class="text-body-2 mb-4">
          {{ t('leaveTakeOver.hint') }}
        </p>
        <AppTextField
          v-for="ty in pending.types"
          :key="ty.id"
          v-model="days[ty.id]"
          type="number"
          min="0"
          step="0.5"
          :label="ty.name"
          :suffix="t('timeSpace.leave.daysSuffix')"
          :data-test="`leave-takeover-days-${ty.id}`"
          class="mb-3"
        />
        <AppTextarea
          v-model="reason"
          :label="t('leaveTakeOver.reason')"
          :hint="t('leaveTakeOver.reasonHint')"
          persistent-hint
          rows="2"
          auto-grow
          data-test="leave-takeover-reason"
        />
        <VAlert
          v-if="error"
          type="error"
          variant="tonal"
          density="compact"
          class="mt-3"
        >
          {{ error }}
        </VAlert>
      </VCardText>
      <VCardText class="d-flex justify-end flex-wrap gap-3 pt-0">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!reasonOk || !valid || busy"
          :loading="busy"
          data-test="leave-takeover-submit"
          @click="submit"
        >
          {{ total > 0 ? t('leaveTakeOver.credit') : t('leaveTakeOver.nothing') }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>
</template>
