<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { $api } from '@/utils/api'
import { useAuthStore } from '@/core/stores/auth'
import { useShipmentStore } from '@/modules/logistics-shipments/stores/shipment.store'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'

definePage({ meta: { module: 'logistics_shipments', surface: 'operations', permission: 'shipments.create' } })

const { t } = useI18n()
const shipmentStore = useShipmentStore()
const auth = useAuthStore()

// ADR-962.34 (H4.2, C-032) — the driver can be chosen while creating (optional) : the shipment is created, then assigned
// through the SAME assignment endpoint and right (`shipments.assign`) as on its page ; nothing is assigned without it.
const canAssign = computed(() => auth.hasPermission('shipments.assign'))
const assignees = ref({ identifier_required: false, identifier_label: null, people: [] })
const driver = ref(null)
const driverOptions = computed(() => assignees.value.people.map(p => ({
  title: p.name,
  value: p.key,
  subtitle: [p.role, p.on_shift_today ? t('shipments.detail.onShiftToday') : null, p.has_account ? null : t('shipments.detail.noAccount'),
    p.driver_identifier || (assignees.value.identifier_required ? t('shipments.detail.identifierMissing') : null)].filter(Boolean).join(' · '),
  props: { disabled: assignees.value.identifier_required && !p.driver_identifier },
})))
onMounted(async () => { if (canAssign.value) assignees.value = await $api('/shipments/assignees').catch(() => assignees.value) })
const router = useRouter()
const { toast } = useAppToast()

const formRef = ref()

const initialForm = {
  origin_address: '',
  destination_address: '',
  scheduled_at: '',
  notes: '',
}

const form = ref({ ...initialForm })

// Unsaved changes guard
const { markClean } = useUnsavedChanges(form, ref({ ...initialForm }))

// Submit via useAsyncAction
const { isLoading: isSubmitting, execute: submitForm } = useAsyncAction(async () => {
  const shipment = await shipmentStore.createShipment({
    origin_address: form.value.origin_address || null,
    destination_address: form.value.destination_address || null,
    scheduled_at: form.value.scheduled_at || null,
    notes: form.value.notes || null,
  })

  markClean()
  if (driver.value) {
    try { await shipmentStore.assignShipment(shipment.id, driver.value) }
    catch (e) { toast(e?.data?.message || t('shipments.failedToAssign'), 'error') } // created anyway : assign it from its page
  }
  toast(t('shipments.created'), 'success')
  await router.push({ name: 'company-shipments-id', params: { id: shipment.id } })

  return shipment
})

const handleSubmit = async () => {
  const { valid } = await formRef.value.validate()
  if (!valid) return
  await submitForm()
}
</script>

<template>
  <div>
    <!-- ADR-962.34 — the page says what it is and where it returns (the breadcrumb rendered nothing) -->
    <AppPageHeader
      :back="{ to: { name: 'company-shipments' }, label: t('shipments.title') }"
      :title="t('shipments.newShipment')"
      :description="t('shipments.createHint')"
      data-test="shipment-create-header"
    />

    <VCard>
      <VCardText>
        <VForm
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.origin_address"
                :label="t('shipments.originAddress')"
                :placeholder="t('shipments.pickupLocation')"
                :rules="[requiredValidator]"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.destination_address"
                :label="t('shipments.destinationAddress')"
                :placeholder="t('shipments.deliveryLocation')"
                :rules="[requiredValidator]"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <div class="d-flex align-center gap-1">
                <AppTextField
                  v-model="form.scheduled_at"
                  :label="t('shipments.scheduledDate')"
                  type="datetime-local"
                  class="flex-grow-1"
                />
                <AppTooltipHelp :text="t('shipments.scheduledDateHelp')" />
              </div>
            </VCol>

            <VCol
              v-if="canAssign"
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="driver"
                :items="driverOptions"
                :label="t('shipments.createDriver')"
                :placeholder="t('shipments.createDriverHint')"
                clearable
                data-test="shipment-create-driver"
              >
                <template #item="{ props: itemProps, item }">
                  <VListItem
                    v-bind="itemProps"
                    :subtitle="item.raw.subtitle"
                  />
                </template>
              </AppSelect>
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="form.notes"
                :label="t('shipments.notes')"
                :placeholder="t('shipments.additionalInfo')"
              />
            </VCol>

            <VCol cols="12">
              <div class="d-flex flex-wrap gap-4">
                <VBtn
                  type="submit"
                  data-test="shipment-create-submit"
                  :loading="isSubmitting"
                  :disabled="isSubmitting"
                >
                  {{ t('shipments.createShipment') }}
                </VBtn>
                <VBtn
                  variant="tonal"
                  color="secondary"
                  :to="{ name: 'company-shipments' }"
                >
                  {{ t('common.cancel') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </VCardText>
    </VCard>
  </div>
</template>
