<script setup>
const props = defineProps({
  action: { type: String, required: true }, // activate | deactivate
})

// P3-c — when an activation / deactivation takes effect : now, or on a chosen date (D-P3-2 / D-P3-3). Offered only where
// the server allows it ; it re-checks everything at the due date (price, dependencies, rights).
const mode = defineModel('mode', { type: String, default: 'now' })
const date = defineModel('date', { type: String, default: '' })
const { t } = useI18n()

const tomorrow = (() => {
  const d = new Date()

  d.setDate(d.getDate() + 1)

  return d.toISOString().slice(0, 10)
})()
</script>

<template>
  <div
    class="mt-4"
    :data-test="`module-when-${props.action}`"
  >
    <VRadioGroup
      v-model="mode"
      inline
      hide-details
      :label="t('companyModules.when.label')"
    >
      <VRadio
        value="now"
        :label="t(`companyModules.when.now_${props.action}`)"
        data-test="module-when-now"
      />
      <VRadio
        value="date"
        :label="t('companyModules.when.onDate')"
        data-test="module-when-date"
      />
    </VRadioGroup>
    <AppDateTimePicker
      v-if="mode === 'date'"
      v-model="date"
      class="mt-2"
      :label="t('companyModules.when.date')"
      :config="{ minDate: tomorrow }"
      data-test="module-when-date-input"
    />
    <p
      v-if="mode === 'date'"
      class="text-caption text-medium-emphasis mt-2 mb-0"
    >
      {{ t(`companyModules.when.hint_${props.action}`) }}
    </p>
  </div>
</template>
