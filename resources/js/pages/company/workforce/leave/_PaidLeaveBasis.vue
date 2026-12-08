<script setup>
// ADR-926 — the counting basis of the paid-leave type (ouvrables / ouvrés) and how its right is fixed : a preview of the
// applicable rule and, when the basis changes, of each balance converted (no right lost) ; nothing changes before « Adopt ».
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

const props = defineProps({ typeId: { type: Number, required: true } })
const { t } = useI18n()
const { toast } = useAppToast()
const basis = ref('ouvrables')
const entitlement = ref('inherited')
const confirm = ref(false)
const preview = ref(null)
const saving = ref(false)
const days = h => (h == null ? '—' : (h / 100).toLocaleString(undefined, { maximumFractionDigits: 2 }))

const load = async () => {
  preview.value = await $api(`/workforce/leaves/types/${props.typeId}/paid-leave`, { query: { basis: basis.value, entitlement: entitlement.value } }).catch(() => null)
}

onMounted(async () => {
  await load()
  if (preview.value?.current) {
    basis.value = preview.value.current.basis
    entitlement.value = preview.value.current.entitlement
    await load()
  }
})
watch([basis, entitlement], () => { confirm.value = false; load() })

const adopt = async () => {
  saving.value = true
  try {
    const r = await $api(`/workforce/leaves/types/${props.typeId}/paid-leave`, { method: 'POST', body: { basis: basis.value, entitlement: entitlement.value, confirm_conversion: confirm.value } })

    toast(t('paidLeaveBasis.adopted', { n: r.balances_converted }), 'success')
    await load()
  } catch (e) { toast(e?.data?.message || t('common.error'), 'error') } finally { saving.value = false }
}
</script>

<template>
  <VCard
    variant="outlined"
    class="mt-2"
    data-test="paid-leave-basis"
  >
    <VCardText>
      <div class="text-subtitle-1 font-weight-medium mb-1">
        {{ t('paidLeaveBasis.title') }}
      </div>
      <p class="text-body-2 text-medium-emphasis mb-3">
        {{ t('paidLeaveBasis.hint') }}
      </p>
      <VRadioGroup
        v-model="basis"
        inline
        density="compact"
        data-test="paid-leave-basis-choice"
      >
        <VRadio
          value="ouvrables"
          :label="t('paidLeaveBasis.ouvrables')"
        />
        <VRadio
          value="ouvres"
          :label="t('paidLeaveBasis.ouvres')"
        />
      </VRadioGroup>
      <VRadioGroup
        v-model="entitlement"
        inline
        density="compact"
      >
        <VRadio
          value="inherited"
          :label="t('paidLeaveBasis.inherited')"
          :disabled="preview && !preview.rule?.usable && preview.current?.entitlement !== 'inherited'"
        />
        <VRadio
          value="own"
          :label="t('paidLeaveBasis.own')"
        />
      </VRadioGroup>
      <template v-if="preview">
        <VAlert
          :type="preview.rule.usable ? 'info' : 'warning'"
          variant="tonal"
          density="compact"
          class="mb-3"
          data-test="paid-leave-rule"
        >
          {{ preview.rule.usable ? t('paidLeaveBasis.rule', { n: days(preview.legal_annual_hundredths), basis: t(`paidLeaveBasis.${basis}`), ref: preview.rule.reference }) : t('paidLeaveBasis.noRule') }}
        </VAlert>
        <VAlert
          v-if="preview.own_below_rule"
          type="error"
          variant="tonal"
          density="compact"
          class="mb-3"
        >
          {{ t('paidLeaveBasis.ownBelow', { own: days(preview.own_annual_hundredths), legal: days(preview.legal_annual_hundredths) }) }}
        </VAlert>
        <VAlert
          v-if="preview.current_more_favourable"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-3"
          data-test="paid-leave-more-favourable"
        >
          {{ t('paidLeaveBasis.moreFavourable', { current: days(preview.current_annual_hundredths), legal: days(preview.legal_annual_hundredths) }) }}
        </VAlert>
        <template v-if="preview.conversion_needed">
          <div class="text-body-2 mb-2">
            {{ t('paidLeaveBasis.conversion', { from: t(`paidLeaveBasis.${preview.from_basis}`), to: t(`paidLeaveBasis.${basis}`) }) }}
          </div>
          <VTable
            density="compact"
            class="mb-2"
            data-test="paid-leave-conversion"
          >
            <tbody>
              <tr
                v-for="b in preview.balances.slice(0, 20)"
                :key="b.employee_id"
              >
                <td>{{ b.name }}</td>
                <td class="text-end">
                  {{ days(b.available) }} → <strong>{{ days(b.converted) }}</strong>
                </td>
              </tr>
            </tbody>
          </VTable>
          <VCheckbox
            v-model="confirm"
            density="compact"
            :label="t('paidLeaveBasis.confirm', { n: preview.balances.length })"
            data-test="paid-leave-confirm"
          />
        </template>
        <VBtn
          :loading="saving"
          :disabled="(entitlement === 'inherited' && !preview.rule?.usable) || preview.own_below_rule || preview.current_more_favourable || (preview.conversion_needed && !confirm) || (preview.current?.basis === basis && preview.current?.entitlement === entitlement)"
          data-test="paid-leave-adopt"
          @click="adopt"
        >
          {{ t('paidLeaveBasis.adopt') }}
        </VBtn>
      </template>
    </VCardText>
  </VCard>
</template>
