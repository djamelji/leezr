<script setup>
// ADR-918 (O2) — shown ONLY when Leezr cannot propose one convention : the company picks among the candidates (each
// with its plain explanation) or says it does not know yet (then the country rules apply and the Home asks again).
const { t } = useI18n()

const props = defineProps({
  candidates: { type: Array, default: () => [] },
  establishments: { type: Array, default: () => [] },
})

const choice = defineModel('choice', { type: String, default: null })

const LEGAL = { validated: 'success', partially_validated: 'warning', not_validated: 'secondary', no_rules: 'secondary' }
</script>

<template>
  <h4 class="text-h4 mb-1">
    {{ t('register.intelligent.conventionTitle') }}
  </h4>
  <p class="text-body-1 mb-6">
    {{ t('register.intelligent.conventionIntro') }}
  </p>

  <CustomRadios
    :selected-radio="choice || ''"
    :radio-content="[...props.candidates.map(c => ({ title: c.name, desc: c.explanation, value: String(c.id), subtitle: `IDCC ${c.idcc}` })),
                     { title: t('register.intelligent.conventionUnknown'), desc: t('register.intelligent.conventionUnknownHint'), value: 'none' }]"
    :grid-column="{ cols: '12' }"
    data-test="register-convention-choice"
    @update:selected-radio="choice = $event"
  >
    <template #default="{ item }">
      <div class="flex-grow-1">
        <div class="d-flex align-center flex-wrap gap-2 mb-1">
          <h6 class="text-h6">
            {{ item.title }}
          </h6>
          <VSpacer />
          <!-- ADR-950.2 (F) : the server's ranking (trade fit) is SAID — a recommendation, never a pre-selected choice -->
          <VChip
            v-if="props.candidates.length > 1 && item.value === String(props.candidates[0].id)"
            size="x-small"
            label
            color="primary"
            variant="tonal"
            data-test="register-convention-best"
          >
            {{ t('register.intelligent.conventionBestFit') }}
          </VChip>
          <span
            v-if="item.subtitle"
            class="text-disabled text-body-2"
          >{{ item.subtitle }}</span>
          <VChip
            v-if="props.candidates.find(c => String(c.id) === item.value)"
            size="x-small"
            label
            variant="tonal"
            :color="LEGAL[props.candidates.find(c => String(c.id) === item.value).legal_status] || 'secondary'"
          >
            {{ t('register.intelligent.legal.' + props.candidates.find(c => String(c.id) === item.value).legal_status) }}
          </VChip>
        </div>
        <p class="text-body-2 mb-0">
          {{ item.desc }}
        </p>
      </div>
    </template>
  </CustomRadios>

  <VAlert
    v-if="props.establishments.length"
    type="info"
    variant="tonal"
    class="mt-4"
  >
    {{ t('register.intelligent.establishmentsLater', { list: props.establishments.join(', ') }) }}
  </VAlert>
</template>
