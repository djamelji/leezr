<script setup>
// ADR-887 — shared by « Demandes & validations » and the HR cockpit: a rejection asks its reason (required where the
// server requires it, e.g. timesheets) and sends it in the field the server names for that request type.
import AppDialog from '@/components/app/AppDialog.vue'

const props = defineProps({ target: { type: Object, default: null } }) // { item, action }
const emit = defineEmits(['cancel', 'confirm'])
const { t } = useI18n()
const text = ref('')
watch(() => props.target, () => { text.value = '' })
const required = computed(() => !!props.target?.action?.reason_required)
const ack = computed(() => props.target?.action?.ack ?? null) // C2.2.1 — approving with essential checks not verifiable
const acknowledged = ref(false)
watch(() => props.target, () => { acknowledged.value = false })

function confirm() {
  const { item, action } = props.target
  emit('confirm', item, { ...action, _reason: true, body: { ...(action.body || {}), [action.reason_field]: text.value.trim() || undefined } })
}
</script>

<template>
  <AppDialog
    :model-value="!!target"
    :title="t('requests.reason.title')"
    :subtitle="target ? `${target.item.employee?.name || ''} · ${t(`requests.types.${target.item.type}`)}` : ''"
    max-width="480"
    @update:model-value="v => { if (!v) emit('cancel') }"
  >
    <VAlert
      v-if="ack"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-3"
      data-test="request-ack"
    >
      {{ ack }}
      <VCheckbox
        v-model="acknowledged"
        density="compact"
        hide-details
        :label="t('planning.compliance.ackLabel')"
        data-test="request-ack-check"
      />
    </VAlert>
    <AppTextarea
      v-model="text"
      rows="3"
      autofocus
      :label="ack ? t('planning.compliance.ackReasonLabel') : required ? t('requests.reason.required') : t('requests.reason.optional')"
      data-test="request-reject-reason"
    />
    <div class="d-flex justify-end gap-2 mt-4">
      <VBtn
        variant="text"
        @click="emit('cancel')"
      >
        {{ t('common.cancel') }}
      </VBtn>
      <VBtn
        :color="ack ? 'success' : 'error'"
        :disabled="(required && !text.trim()) || (!!ack && (!acknowledged || text.trim().length < 5))"
        data-test="request-reject-confirm"
        @click="confirm"
      >
        {{ ack ? t('requests.actions.approve') : t('requests.actions.reject') }}
      </VBtn>
    </div>
  </AppDialog>
</template>
