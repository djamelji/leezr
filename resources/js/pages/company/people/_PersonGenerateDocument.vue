<script setup>
// MF-5 — « Générer un document » from the person file : any active HR template whose subject is an employee
// (attestation, certificate…, Company override over the platform template), produced through the one document
// pipeline (POST workforce/documents/generate : scope + confidentiality checked by the server). Contracts keep their
// own dialog (contract choice per job, ADR-648) ; the generated document lands in the file's documents area.
import DocumentTemplatePicker from '@/components/workforce/DocumentTemplatePicker.vue'
import { useWorkforceDocumentsStore } from '@/modules/company/workforce/workforce-documents.store'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  employeeId: { type: Number, required: true },
})

const emit = defineEmits(['update:modelValue', 'generated'])

const { t } = useI18n()
const store = useWorkforceDocumentsStore()

const code = ref('')
const busy = ref(false)
const error = ref('')

const open = computed({
  get: () => props.modelValue,
  set: v => emit('update:modelValue', v),
})

watch(open, v => { if (v) { code.value = ''; error.value = '' } })

const submit = async () => {
  if (!code.value) return
  busy.value = true
  error.value = ''
  try {
    const doc = await store.generateDocument({ templateCode: code.value, subjectType: 'employee', subjectId: props.employeeId })

    emit('generated', doc)
    open.value = false
  }
  catch (e) {
    error.value = e?.data?.message || t('people.generateDoc.error')
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="open"
    max-width="520"
  >
    <VCard data-test="person-generate-document">
      <VCardItem>
        <VCardTitle>{{ t('people.generateDoc.title') }}</VCardTitle>
        <VCardSubtitle class="text-wrap">
          {{ t('people.generateDoc.hint') }}
        </VCardSubtitle>
      </VCardItem>
      <VCardText>
        <DocumentTemplatePicker
          v-model="code"
          subject-type="employee"
          :label="t('people.generateDoc.template')"
          data-test="person-generate-document-template"
        />
        <VAlert
          v-if="error"
          type="error"
          variant="tonal"
          density="compact"
          class="mt-3"
          data-test="person-generate-document-error"
        >
          {{ error }}
        </VAlert>
      </VCardText>
      <VCardActions class="px-6 pb-5">
        <VSpacer />
        <VBtn
          variant="text"
          @click="open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :disabled="!code"
          :loading="busy"
          data-test="person-generate-document-submit"
          @click="submit"
        >
          {{ t('people.generateDoc.submit') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
