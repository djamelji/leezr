<script setup>
import DynamicFormRenderer from '@/core/components/DynamicFormRenderer.vue'

const props = defineProps({
  companyFields: { type: Array, required: true },
  markets: { type: Array, required: true },
  legalStatuses: { type: Array, required: true },
  marketsLoading: { type: Boolean, default: false },
  legalStatusesLoading: { type: Boolean, default: false },
  fieldsLoading: { type: Boolean, default: false },
  marketDialCode: { type: String, default: '+33' },
  errors: { type: Object, default: () => ({}) },

  // ADR-834 : the Platform wizard reuses this step with operator wording (default = public sign-up wording)
  i18nPrefix: { type: String, default: 'register' },

  // ADR-962.7 (H2) — fields already asked elsewhere on the same screen (the public sign-up asks the SIRET once, in its lookup)
  hiddenCodes: { type: Array, default: () => [] },

  // MF-3B — the public sign-up keeps the essentials in view and folds the optional details (never asked twice, never lost)
  foldOptional: { type: Boolean, default: false },

  // R2.5 — the public sign-up gives the screen's heading itself
  bare: { type: Boolean, default: false },
})

const { t } = useI18n()

const OPTIONAL_CODES = ['vat_number', 'naf_code', 'company_complement', 'company_region', 'company_phone']
const isFolded = f => props.foldOptional && OPTIONAL_CODES.includes(f.code) && !f.required
const filledOptional = computed(() => OPTIONAL_CODES.filter(c => (dynamicFieldValues.value || {})[c]).length)

const companyName = defineModel('companyName', { type: String })
const selectedMarket = defineModel('selectedMarket', { type: String })
const legalStatusKey = defineModel('legalStatusKey', { type: String })
const dynamicFieldValues = defineModel('dynamicFieldValues', { type: Object })
const billingIsSameAsCompany = defineModel('billingIsSameAsCompany', { type: Boolean })

const generalFields = computed(() =>
  props.companyFields.filter(f => f.group === 'general' && !props.hiddenCodes.includes(f.code) && !isFolded(f)).map(({ group, ...rest }) => rest),
)

const addressFields = computed(() =>
  props.companyFields.filter(f => ['address', 'contact'].includes(f.group) && !isFolded(f)).map(({ group, ...rest }) => rest),
)

const optionalFields = computed(() =>
  props.companyFields.filter(f => isFolded(f) && !props.hiddenCodes.includes(f.code)).map(({ group, ...rest }) => rest),
)

const billingFields = computed(() =>
  props.companyFields.filter(f => f.group === 'billing' && f.code !== 'billing_email').map(({ group, ...rest }) => rest),
)

const billingEmailField = computed(() =>
  props.companyFields.filter(f => f.code === 'billing_email').map(({ group, ...rest }) => rest),
)

const legalStatusItems = computed(() => {
  return props.legalStatuses.map(ls => ({
    title: ls.description ? `${ls.name} — ${ls.description}` : ls.name,
    value: ls.key,
  }))
})
</script>

<template>
  <template v-if="!bare">
    <h4 class="text-h4 mb-1">
      {{ t(`${i18nPrefix}.companyDetails`) }}
    </h4>
    <p class="text-body-1 mb-6">
      {{ t(`${i18nPrefix}.companyDetailsDesc`) }}
    </p>
  </template>

  <!-- Company name + Country + Legal status -->
  <VRow>
    <VCol
      cols="12"
      md="6"
    >
      <AppTextField
        v-model="companyName"
        :label="t(`${i18nPrefix}.companyName`)"
        :placeholder="t(`${i18nPrefix}.companyNamePlaceholder`)"
        :error-messages="errors.company_name"
      />
    </VCol>
    <VCol
      cols="12"
      md="6"
    >
      <AppSelect
        v-model="selectedMarket"
        :label="t(`${i18nPrefix}.country`)"
        :items="markets.map(mk => ({ title: mk.name, value: mk.key }))"
        :placeholder="t(`${i18nPrefix}.selectCountry`)"
        :loading="marketsLoading"
      />
    </VCol>
    <VCol
      cols="12"
      md="6"
    >
      <AppSelect
        v-model="legalStatusKey"
        :label="t(`${i18nPrefix}.legalStatus`)"
        :items="legalStatusItems"
        :placeholder="t(`${i18nPrefix}.selectLegalStatus`)"
        :disabled="!selectedMarket"
        :loading="legalStatusesLoading"
        clearable
      />
    </VCol>
  </VRow>

  <!-- General fields (siret, vat_number, legal_name) -->
  <VSkeletonLoader
    v-if="fieldsLoading"
    type="text, text"
    class="mt-2"
  />
  <template v-else>
    <VRow v-if="generalFields.length > 0">
      <DynamicFormRenderer
        v-model="dynamicFieldValues"
        :fields="generalFields"
        :cols="6"
        :dial-code="marketDialCode"
      />
    </VRow>

    <!-- Company address + contact -->
    <template v-if="addressFields.length > 0">
      <VDivider class="my-4" />
      <h6 class="text-h6 mb-2">
        {{ t(`${i18nPrefix}.companyAddress`) }}
      </h6>
      <VRow>
        <DynamicFormRenderer
          v-model="dynamicFieldValues"
          :fields="addressFields"
          :cols="6"
          :dial-code="marketDialCode"
        />
      </VRow>
    </template>

    <!-- MF-3B : optional details, folded -->
    <VExpansionPanels
      v-if="optionalFields.length > 0"
      variant="accordion"
      class="mt-4"
    >
      <VExpansionPanel
        elevation="0"
        class="border"
        data-test="register-company-optional"
      >
        <VExpansionPanelTitle>
          {{ t('register.companyOptional', { n: filledOptional }, filledOptional) }}
        </VExpansionPanelTitle>
        <VExpansionPanelText>
          <VRow>
            <DynamicFormRenderer
              v-model="dynamicFieldValues"
              :fields="optionalFields"
              :cols="6"
              :dial-code="marketDialCode"
            />
          </VRow>
        </VExpansionPanelText>
      </VExpansionPanel>
    </VExpansionPanels>

    <!-- Billing address toggle -->
    <VDivider class="my-4" />
    <h6 class="text-h6 mb-2">
      {{ t(`${i18nPrefix}.billingAddress`) }}
    </h6>
    <VSwitch
      v-model="billingIsSameAsCompany"
      :label="t(`${i18nPrefix}.billingSameAsCompany`)"
      class="mb-2"
    />

    <!-- Billing address fields (conditional) -->
    <VRow v-if="!billingIsSameAsCompany && billingFields.length > 0">
      <DynamicFormRenderer
        v-model="dynamicFieldValues"
        :fields="billingFields"
        :cols="6"
        :dial-code="marketDialCode"
      />
    </VRow>

    <!-- Billing email (always visible) -->
    <VRow v-if="billingEmailField.length > 0">
      <DynamicFormRenderer
        v-model="dynamicFieldValues"
        :fields="billingEmailField"
        :cols="6"
        :dial-code="marketDialCode"
      />
    </VRow>
  </template>
</template>
