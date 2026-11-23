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
    <AppTextarea
      v-model="text"
      rows="3"
      autofocus
      :label="required ? t('requests.reason.required') : t('requests.reason.optional')"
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
        color="error"
        :disabled="required && !text.trim()"
        data-test="request-reject-confirm"
        @click="confirm"
      >
        {{ t('requests.actions.reject') }}
      </VBtn>
    </div>
  </AppDialog>
</template>
