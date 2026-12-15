<script setup>
import { formatDate } from '@/utils/datetime'
import { formatMoney } from '@/utils/money'
import StatusChip from '@/core/components/StatusChip.vue'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import { useModuleStore } from '@/core/stores/module'
import { useCatalogText } from '@/composables/useCatalogText'

/*
 * MF-3B — the Abonnement tab at a glance (Stripe customer-portal pattern) : what the subscription is made of, line by
 * line with its price ; how it is paid ; the latest invoices, downloadable — without changing tab. Read-only : every
 * change keeps its single place (Fonctionnalités for options, Moyens de paiement, Factures et paiements).
 * Data : the next invoice preview and the invoices list already served (no new endpoint).
 */
const props = defineProps({
  preview: { type: Object, default: null },
  paymentMethodLabel: { type: String, default: null },
})

const { t } = useI18n()
const store = useCompanyBillingStore()
const moduleStore = useModuleStore()
const { moduleName } = useCatalogText()

// the active business options the next bill does not charge (included in the plan or the trade, or free today) —
// listed too, so the company reads EVERYTHING it has, not only what it pays
const uncharged = computed(() => {
  const billed = new Set((props.preview?.addons || []).map(a => a.module_key))

  return (moduleStore.modules || [])
    .filter(m => m.type !== 'core' && m.is_active && !billed.has(m.key))
    .sort((a, b) => moduleName(a.key, a.name).localeCompare(moduleName(b.key, b.name)))
})

const latest = ref([])
const loadingInvoices = ref(true)

onMounted(async () => {
  if (!moduleStore.modules?.length) moduleStore.fetchModules().catch(() => {})
  try {
    await store.fetchInvoices({ page: 1 })
    latest.value = (store.invoices || []).slice(0, 4)
  }
  catch {
    latest.value = []
  }
  finally {
    loadingInvoices.value = false
  }
})

const money = (cents, currency) => formatMoney(cents, { currency: currency ?? props.preview?.currency ?? 'EUR' })

const statusLabel = s => t(`companyBilling.invoiceStatus${{ draft: 'Draft', open: 'Open', overdue: 'Overdue', paid: 'Paid', void: 'Voided', voided: 'Voided' }[s] || 'Open'}`)

const downloadPdf = async invoice => {
  try {
    const blob = await $api(`/billing/invoices/${invoice.id}/pdf`, { responseType: 'blob' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = `${invoice.number || `invoice-${invoice.id}`}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  }
  catch {
    // error toast handled by $api
  }
}
</script>

<template>
  <VRow
    class="mb-6"
    data-test="billing-at-a-glance"
  >
    <!-- What the subscription is made of -->
    <VCol
      cols="12"
      md="7"
    >
      <VCard class="h-100">
        <VCardItem>
          <VCardTitle>{{ t('companyBilling.glance.contentsTitle') }}</VCardTitle>
          <VCardSubtitle>{{ t('companyBilling.glance.contentsSubtitle') }}</VCardSubtitle>
          <template #append>
            <VBtn
              variant="text"
              size="small"
              :to="{ name: 'company-modules' }"
              data-test="glance-manage-options"
            >
              {{ t('companyBilling.glance.manageOptions') }}
            </VBtn>
          </template>
        </VCardItem>
        <VDivider />
        <VTable
          v-if="preview"
          density="comfortable"
          data-test="glance-contents"
        >
          <tbody>
            <tr v-if="preview.plan">
              <td>
                <div class="font-weight-medium">
                  {{ preview.plan.name }}
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ t('companyBilling.nextInvoice.planLabel') }}
                </div>
              </td>
              <td class="text-end text-no-wrap">
                {{ money(preview.plan.price) }}
              </td>
            </tr>
            <tr
              v-for="addon in preview.addons || []"
              :key="addon.module_key"
              :data-test="`glance-line-${addon.module_key}`"
            >
              <td>
                <div class="font-weight-medium">
                  {{ addon.name }}
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ t('companyBilling.nextInvoice.addonLabel') }}
                </div>
              </td>
              <td class="text-end text-no-wrap">
                {{ addon.price ? money(addon.price) : t('companyBilling.glance.noCharge') }}
              </td>
            </tr>
            <tr
              v-for="m in uncharged"
              :key="m.key"
              :data-test="`glance-line-${m.key}`"
            >
              <td>
                <div class="font-weight-medium">
                  {{ moduleName(m.key, m.name) }}
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ m.display_state === 'included' ? t('companyBilling.glance.includedInOffer') : t('companyBilling.nextInvoice.addonLabel') }}
                </div>
              </td>
              <td class="text-end text-no-wrap text-medium-emphasis">
                {{ m.display_state === 'included' ? t('companyBilling.glance.included') : t('companyBilling.glance.noCharge') }}
              </td>
            </tr>
            <tr class="glance-total">
              <td class="font-weight-medium">
                {{ t('companyBilling.glance.totalHt') }}
              </td>
              <td
                class="text-end text-no-wrap font-weight-medium"
                data-test="glance-total"
              >
                {{ money(preview.subtotal ?? preview.total) }}
              </td>
            </tr>
          </tbody>
        </VTable>
        <VCardText
          v-else
          class="text-body-2 text-medium-emphasis"
        >
          —
        </VCardText>
      </VCard>
    </VCol>

    <!-- How it is paid, and the latest invoices -->
    <VCol
      cols="12"
      md="5"
      class="d-flex flex-column gap-6"
    >
      <VCard data-test="glance-payment-method">
        <VCardText class="d-flex align-center gap-4">
          <VAvatar
            color="primary"
            variant="tonal"
            rounded
          >
            <VIcon icon="tabler-credit-card" />
          </VAvatar>
          <div class="flex-grow-1">
            <div class="text-body-2 text-medium-emphasis">
              {{ t('companyBilling.glance.paymentMethod') }}
            </div>
            <div :class="paymentMethodLabel ? 'text-body-1 font-weight-medium' : 'text-body-1 text-warning'">
              {{ paymentMethodLabel || t('companyBilling.glance.noPaymentMethod') }}
            </div>
          </div>
          <VBtn
            variant="tonal"
            size="small"
            :to="{ name: 'company-billing-tab', params: { tab: 'payment-methods' } }"
          >
            {{ paymentMethodLabel ? t('companyBilling.glance.change') : t('companyBilling.glance.add') }}
          </VBtn>
        </VCardText>
      </VCard>

      <VCard
        class="flex-grow-1"
        data-test="glance-invoices"
      >
        <VCardItem>
          <VCardTitle>{{ t('companyBilling.glance.latestInvoices') }}</VCardTitle>
          <template #append>
            <VBtn
              variant="text"
              size="small"
              :to="{ name: 'company-billing-tab', params: { tab: 'invoices' } }"
            >
              {{ t('companyBilling.glance.allInvoices') }}
            </VBtn>
          </template>
        </VCardItem>
        <VDivider />
        <VSkeletonLoader
          v-if="loadingInvoices"
          type="list-item-two-line@3"
        />
        <VCardText
          v-else-if="!latest.length"
          class="text-body-2 text-medium-emphasis"
        >
          {{ t('companyBilling.glance.noInvoice') }}
        </VCardText>
        <VList
          v-else
          density="compact"
          class="py-0"
        >
          <template
            v-for="(inv, i) in latest"
            :key="inv.id"
          >
            <VDivider v-if="i" />
            <VListItem :data-test="`glance-invoice-${inv.id}`">
              <VListItemTitle class="d-flex align-center gap-2">
                <span class="font-weight-medium">{{ money(inv.amount, inv.currency) }}</span>
                <StatusChip
                  :status="inv.status"
                  domain="invoice"
                  size="x-small"
                >
                  {{ statusLabel(inv.status) }}
                </StatusChip>
              </VListItemTitle>
              <VListItemSubtitle>
                {{ inv.display_number || inv.number }} · {{ formatDate(inv.issued_at) }}
              </VListItemSubtitle>
              <template #append>
                <IconBtn
                  size="small"
                  :aria-label="t('companyBilling.invoiceDownloadPdf')"
                  @click="downloadPdf(inv)"
                >
                  <VIcon icon="tabler-download" />
                </IconBtn>
              </template>
            </VListItem>
          </template>
        </VList>
      </VCard>
    </VCol>
  </VRow>
</template>

<style scoped>
.glance-total td {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
