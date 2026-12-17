<script setup>
import { useLiveRefresh } from '@/core/live/useLiveRefresh'
// ADR-640 (W-C) + ADR-771 — documents GÉNÉRÉS du collaborateur, classés dans son dossier PAR RÉFÉRENCE
// (contrat compris : son sujet est le contrat RH, il n'apparaissait pas ici et il fallait le
// téléverser à la main). L'état de signature est celui des demandes réelles ; la version signée est
// servie au même endroit une fois la signature finalisée, l'original reste téléchargeable.
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'
import { letterCommunication } from '@/utils/disciplineLetter'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({ employeeId: { type: [String, Number], required: true } })
const { t } = useI18n()
const showAll = ref(false) // ADR-823 : 8 éléments, puis « Tout afficher »
const router = useRouter()
const { toast } = useAppToast()
const loading = ref(true)
const docs = ref([])
const busy = ref(null)

const SIGNATURE = {
  pending: { color: 'warning', key: 'signaturePending' },
  in_progress: { color: 'info', key: 'signatureInProgress' },
  signed: { color: 'success', key: 'signatureSigned' },
  declined: { color: 'error', key: 'signatureDeclined' },
  expired: { color: 'secondary', key: 'signatureExpired' },
  cancelled: { color: 'secondary', key: 'signatureCancelled' },
  failed: { color: 'error', key: 'signatureFailed' },
}

async function loadDocs() {
  try { docs.value = (await $api(`/workforce/documents/by-employee/${props.employeeId}`)).documents || [] }
  catch { docs.value = [] }
  finally { loading.value = false }
}
onMounted(loadDocs)
// ADR-885 — an amendment document generated or sent for signature on this file appears without reloading the page
useLiveRefresh(['contract.', 'signature.'], loadDocs) // DOC-SIGN-01 : signature state of each document

const download = async (doc, signed = false) => {
  busy.value = `${doc.id}-${signed}`
  try {
    const blob = await $api(`/workforce/documents/${doc.id}/${signed ? 'signed' : 'download'}`, { responseType: 'blob' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = `${doc.template_code || 'document'}-${doc.id}${signed ? '-signe' : ''}.pdf`
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 10000)
  }
  catch { toast(t('common.error'), 'error') }
  finally { busy.value = null }
}
</script>

<template>
  <div data-test="employee-generated-documents">
    <VSkeletonLoader
      v-if="loading"
      type="table-row@3"
    />
    <template v-else>
      <!-- ADR-962.21 (C-024 P6-A) — rows that wrap on a phone : the actions stay reachable (no sideways scroll) -->
      <div
        v-if="docs.length"
        data-test="generated-documents-list"
      >
        <div
          v-for="d in (showAll ? docs : docs.slice(0, 8))"
          :key="d.id"
          class="d-flex flex-wrap align-center gap-2 py-2 border-b"
          :data-test="`generated-document-${d.id}`"
        >
          <div
            class="flex-grow-1"
            style="min-inline-size: 0;"
          >
            <div class="font-weight-medium text-body-1">
              {{ d.label }}
            </div>
            <div class="d-flex align-center flex-wrap gap-2 text-caption text-medium-emphasis">
              <span>{{ formatDate(d.generated_at) }}</span>
              <VChip
                v-if="SIGNATURE[d.signature_status]"
                :color="SIGNATURE[d.signature_status].color"
                size="x-small"
                variant="tonal"
                label
              >
                {{ t('employeeFile.' + SIGNATURE[d.signature_status].key) }}
              </VChip>
              <!-- ADR-970.2 — a disciplinary letter : internal project or communicated (and when) -->
              <VChip
                v-if="letterCommunication(d.communication, t)"
                :color="letterCommunication(d.communication, t).color"
                :title="letterCommunication(d.communication, t).title"
                size="x-small"
                variant="tonal"
                label
                data-test="letter-communication"
              >
                {{ letterCommunication(d.communication, t).label }}
              </VChip>
            </div>
          </div>
          <div class="d-flex align-center gap-1 ms-auto">
            <template v-if="d.can_download">
              <VBtn
                v-if="d.signed.available"
                size="small"
                variant="tonal"
                color="success"
                prepend-icon="tabler-certificate"
                :loading="busy === `${d.id}-true`"
                data-test="generated-document-signed"
                @click="download(d, true)"
              >
                {{ t('employeeFile.signedVersion') }}
              </VBtn>
              <IconBtn
                size="small"
                :aria-label="t('employeeFile.downloadOriginal')"
                :title="t('employeeFile.downloadOriginal')"
                :loading="busy === `${d.id}-false`"
                @click="download(d)"
              >
                <VIcon icon="tabler-download" />
              </IconBtn>
            </template>
            <span
              v-else
              class="text-caption text-medium-emphasis"
            >{{ t('employeeFile.restricted') }}</span>
          </div>
        </div>
      </div>
      <div
        v-else
        class="text-center text-disabled py-4"
      >
        {{ t('employeeFile.noDocuments') }}
      </div>
      <VBtn
        v-if="docs.length > 8"
        variant="text"
        size="small"
        class="mt-1"
        @click="showAll = !showAll"
      >
        {{ showAll ? t('employeeFile.showLess') : t('employeeFile.showAll', { n: docs.length }) }}
      </VBtn>
      <VBtn
        class="mt-3"
        variant="text"
        size="small"
        data-test="person-seeall-documents"
        append-icon="tabler-arrow-right"
        @click="router.push({ path: '/company/documents/people', query: { view: 'generated', employee: employeeId } })"
      >
        {{ t('employeeFile.seeAll') }}
      </VBtn>
    </template>
  </div>
</template>
