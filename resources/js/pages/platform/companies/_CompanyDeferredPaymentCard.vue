<script setup>
// ADR-952 (owner decision 2026-12-08) — deferred payment (paid options invoiced at 30 days) is RESERVED to companies a
// Platform user authorises here, with a mandatory reason recorded in the Platform audit log. Reading : view_billing ;
// changing : manage_billing. Nothing already invoiced or subscribed is touched.
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const props = defineProps({ companyId: { type: Number, required: true } })

const { t } = useI18n()
const { toast } = useAppToast()
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_billing'))

const state = ref(null)
const dialog = ref(false)
const target = ref(false)
const reason = ref('')
const saving = ref(false)

const load = async () => {
  try { state.value = await $platformApi(`/billing/companies/${props.companyId}/deferred-payment`) }
  catch { state.value = null }
}
onMounted(load)

const ask = v => { target.value = v; reason.value = ''; dialog.value = true }
const save = async () => {
  saving.value = true
  try {
    state.value = await $platformApi(`/billing/companies/${props.companyId}/deferred-payment`, { method: 'PUT', body: { allowed: target.value, reason: reason.value } })
    dialog.value = false
    toast(t(target.value ? 'deferredPayment.granted' : 'deferredPayment.withdrawn'), 'success')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { saving.value = false }
}
</script>

<template>
  <VCard
    v-if="state"
    flat
    border
    class="mb-4"
    data-test="company-deferred-payment"
  >
    <VCardItem
      :title="t('deferredPayment.title')"
      :subtitle="t('deferredPayment.hint')"
    >
      <template #append>
        <VSwitch
          :model-value="state.deferred_payment_allowed"
          :disabled="!canManage"
          color="primary"
          hide-details
          inset
          data-test="company-deferred-payment-switch"
          @update:model-value="ask"
        />
      </template>
    </VCardItem>
    <VCardText class="pt-0 d-flex flex-wrap gap-2">
      <VChip
        size="small"
        label
        :color="state.deferred_payment_allowed ? 'success' : 'secondary'"
      >
        {{ t(state.deferred_payment_allowed ? 'deferredPayment.allowed' : 'deferredPayment.notAllowed') }}
      </VChip>
      <VChip
        v-if="state.billing_identity_missing.length"
        size="small"
        label
        color="warning"
      >
        {{ t('deferredPayment.identityMissing', { n: state.billing_identity_missing.length }) }}
      </VChip>
    </VCardText>

    <VDialog
      v-model="dialog"
      max-width="480"
    >
      <VCard :title="t(target ? 'deferredPayment.grantTitle' : 'deferredPayment.withdrawTitle')">
        <VCardText>
          <p class="text-body-2">
            {{ t(target ? 'deferredPayment.grantText' : 'deferredPayment.withdrawText') }}
          </p>
          <AppTextarea
            v-model="reason"
            :label="t('deferredPayment.reason')"
            rows="2"
            data-test="company-deferred-payment-reason"
          />
        </VCardText>
        <VCardActions class="justify-end">
          <VBtn
            variant="text"
            @click="dialog = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            variant="elevated"
            :loading="saving"
            :disabled="reason.trim().length < 3"
            data-test="company-deferred-payment-save"
            @click="save"
          >
            {{ t('common.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCard>
</template>
