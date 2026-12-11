<script setup>
// Finalisation 2 (ADR-908) — the Company's POLICY of an absence type, inside the existing type drawer : category, allowed
// durations, counting unit, supporting document (required / optional / none) and its deadline (a Company choice ; a
// Market floor is applied by the server and can never be weakened), extension, who declares, who validates, pay effect.
const props = defineProps({ modelValue: { type: Object, required: true } })
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()
const set = (k, v) => emit('update:modelValue', { ...props.modelValue, [k]: v })
// ADR-962.70 — the same natures as AbsenceCategory (server), in the order of the list
const CATEGORIES = ['paid_leave', 'sickness', 'occupational_disease', 'work_accident', 'commute_accident', 'maternity', 'paternity', 'adoption', 'family_event', 'authorized', 'personal', 'unauthorized', 'medical_appointment', 'training', 'other']
const items = (keys, ns) => keys.map(k => ({ value: k, title: t(`${ns}.${k}`) }))
</script>

<template>
  <VRow data-test="absence-policy-fields">
    <VCol cols="12">
      <div class="text-overline text-medium-emphasis">
        {{ t('absencePolicy.title') }}
      </div>
      <div class="text-caption text-medium-emphasis">
        {{ t('absencePolicy.hint') }}
      </div>
    </VCol>
    <VCol cols="12">
      <AppSelect
        :model-value="modelValue.category"
        :items="items(CATEGORIES, 'absencePolicy.categories')"
        :label="t('absencePolicy.category')"
        data-test="absence-policy-category"
        @update:model-value="v => set('category', v)"
      />
    </VCol>
    <VCol cols="12">
      <AppSelect
        :model-value="modelValue.durations"
        :items="items(['full', 'partial', 'multi'], 'absencePolicy.durations')"
        :label="t('absencePolicy.durationsLabel')"
        multiple
        chips
        data-test="absence-policy-durations"
        @update:model-value="v => set('durations', v)"
      />
    </VCol>
    <VCol cols="6">
      <AppSelect
        :model-value="modelValue.counting_unit"
        :items="items(['minutes', 'hours', 'days', 'half_days'], 'absencePolicy.units')"
        :label="t('absencePolicy.unit')"
        data-test="absence-policy-unit"
        @update:model-value="v => set('counting_unit', v)"
      />
    </VCol>
    <VCol cols="6">
      <AppSelect
        :model-value="modelValue.payroll_effect"
        :items="items(['paid', 'unpaid', 'variable'], 'absencePolicy.payroll')"
        :label="t('absencePolicy.payrollLabel')"
        data-test="absence-policy-payroll"
        @update:model-value="v => set('payroll_effect', v)"
      />
    </VCol>
    <VCol cols="12">
      <AppSelect
        :model-value="modelValue.justification_policy"
        :items="items(['required', 'optional', 'none'], 'absencePolicy.justification')"
        :label="t('absencePolicy.justificationLabel')"
        :hint="modelValue.category === 'paid_leave' ? t('absencePolicy.paidLeaveNoDocument') : ''"
        persistent-hint
        data-test="absence-policy-justification"
        @update:model-value="v => set('justification_policy', v)"
      />
    </VCol>
    <!-- ADR-962.68 (P1) — the Company's notice to FILE a request (calendar days ; 0 = none) : a management preference -->
    <VCol cols="12">
      <AppTextField
        :model-value="modelValue.min_notice_days ?? 0"
        type="number"
        min="0"
        max="365"
        :label="t('absencePolicy.minNotice')"
        :hint="t('absencePolicy.minNoticeHint')"
        persistent-hint
        data-test="absence-policy-min-notice"
        @update:model-value="v => set('min_notice_days', v === '' || v === null ? 0 : Math.max(0, Number(v)))"
      />
    </VCol>
    <VCol
      v-if="modelValue.justification_policy === 'required'"
      cols="12"
    >
      <AppTextField
        :model-value="modelValue.justification_delay_hours"
        type="number"
        min="1"
        :label="t('absencePolicy.delay')"
        :hint="t('absencePolicy.delayHint')"
        persistent-hint
        data-test="absence-policy-delay"
        @update:model-value="v => set('justification_delay_hours', v === '' || v === null ? null : Number(v))"
      />
    </VCol>
    <VCol cols="12">
      <AppSelect
        :model-value="modelValue.declarable_by"
        :items="items(['employee', 'manager', 'hr'], 'absencePolicy.actors')"
        :label="t('absencePolicy.declarableBy')"
        multiple
        chips
        @update:model-value="v => set('declarable_by', v)"
      />
    </VCol>
    <VCol cols="12">
      <AppSelect
        :model-value="modelValue.validated_by"
        :items="items(['manager', 'hr'], 'absencePolicy.actors')"
        :label="t('absencePolicy.validatedBy')"
        multiple
        chips
        @update:model-value="v => set('validated_by', v)"
      />
    </VCol>
    <VCol cols="12">
      <VSwitch
        :model-value="modelValue.extendable"
        :label="t('absencePolicy.extendable')"
        color="primary"
        @update:model-value="v => set('extendable', v)"
      />
    </VCol>
  </VRow>
</template>
