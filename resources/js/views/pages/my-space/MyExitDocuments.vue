<script setup>
// ADR-943 — « Fin de contrat » : a former employee reads HER HR documents during her personal access (validated exit
// documents included ; a draft version is never listed — the server decides). Ownership only, no management permission.
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { downloadBlob, fetchPdfBlob } from '@/utils/pdf'
import { useAppToast } from '@/composables/useAppToast'

const { t } = useI18n()
const { toast } = useAppToast()
const documents = ref([])
const loading = ref(true)

onMounted(async () => {
  try { documents.value = (await $api('/workforce/me/documents')).documents || [] }
  catch { documents.value = [] }
  finally { loading.value = false }
})

const fmt = d => (d ? new Date(d).toLocaleDateString(displayLocale()) : '')
async function download(doc) {
  try { downloadBlob(await fetchPdfBlob(`/workforce/me/generated-documents/${doc.id}/download`), `${doc.template?.name || 'document'}.pdf`) }
  catch (e) { toast(e?.message || t('common.error'), 'error') }
}
</script>

<template>
  <div data-test="my-exit-documents">
    <p class="text-body-2 text-medium-emphasis">
      {{ t('mySpace.exitDocuments.intro') }}
    </p>
    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <p
      v-else-if="!documents.length"
      class="text-body-2"
    >
      {{ t('mySpace.exitDocuments.empty') }}
    </p>
    <VList
      v-else
      density="compact"
    >
      <VListItem
        v-for="doc in documents"
        :key="doc.id"
        prepend-icon="tabler-file-certificate"
        :data-test="`my-exit-document-${doc.id}`"
      >
        <VListItemTitle class="text-wrap">
          {{ doc.template?.name || doc.subject_type }}
        </VListItemTitle>
        <VListItemSubtitle>{{ fmt(doc.generated_at) }}</VListItemSubtitle>
        <template #append>
          <VBtn
            icon
            size="small"
            variant="tonal"
            :aria-label="t('common.download')"
            @click="download(doc)"
          >
            <VIcon icon="tabler-download" />
          </VBtn>
        </template>
      </VListItem>
    </VList>
  </div>
</template>
