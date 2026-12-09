<script setup>
// ADR-768 (M7 LOT 2) — bulletins PUBLIÉS d'une personne, dans sa fiche. Consommateur de
// `GET /company/people/{ref}/payslips` : l'autorité paie (DocumentAccessPolicy) décide côté
// serveur — ni `documents.view` ni `members.view` ne donnent accès à cet onglet.
import { usePersonStore } from '@/modules/company/people/person.store'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  personRef: { type: String, required: true },
})

const { t } = useI18n()
const store = usePersonStore()
const { toast } = useAppToast()
const downloading = ref(null)

onMounted(() => store.loadPayslips(props.personRef))
watch(() => props.personRef, r => store.loadPayslips(r))

const download = async p => {
  downloading.value = p.id
  try {
    const blob = await store.downloadPayslip(props.personRef, p.id)
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = `bulletin-${p.period}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  }
  catch { toast(t('common.error'), 'error') }
  finally { downloading.value = null }
}
</script>

<template>
  <div data-test="person-payslips">
    <VProgressLinear
      v-if="store.payslipsLoading"
      indeterminate
      color="primary"
    />
    <!-- ADR-962.21 (C-024 P6-A) — rows that wrap on a phone, download always reachable -->
    <div
      v-else-if="store.payslips.length"
      data-test="person-payslips-list"
    >
      <div
        v-for="p in store.payslips"
        :key="p.id"
        class="d-flex flex-wrap align-center gap-2 py-2 border-b"
      >
        <div
          class="flex-grow-1"
          style="min-inline-size: 0;"
        >
          <div class="font-weight-medium text-body-1">
            {{ p.period }}
            <VChip
              v-if="p.version_no > 1"
              size="x-small"
              class="ms-2"
              label
            >
              v{{ p.version_no }}
            </VChip>
          </div>
          <div class="d-flex align-center flex-wrap gap-2 text-caption text-medium-emphasis">
            <span>{{ p.source === 'external_import' ? t('documents.payslip.external') : t('documents.payslip.generated') }}</span>
            <VChip
              size="x-small"
              variant="tonal"
              label
              :color="p.status === 'revoked' ? 'error' : 'success'"
            >
              {{ p.status === 'revoked' ? t('documents.payslip.revoked') : t('documents.payslip.available') }}
            </VChip>
          </div>
        </div>
        <VBtn
          v-if="p.can_download"
          size="small"
          variant="text"
          icon="tabler-download"
          class="ms-auto"
          :loading="downloading === p.id"
          :aria-label="t('common.download')"
          @click="download(p)"
        />
      </div>
    </div>
    <div
      v-else
      class="text-center text-medium-emphasis py-8"
    >
      <VIcon
        icon="tabler-receipt-off"
        size="40"
        class="text-disabled mb-2"
      />
      <div>{{ t('people.payslips.empty') }}</div>
    </div>
  </div>
</template>
