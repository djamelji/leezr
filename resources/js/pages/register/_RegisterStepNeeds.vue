<script setup>
import { useCatalogText } from '@/composables/useCatalogText'

/*
 * MF-3B — « what do you need ? » : the team size and the needs, then ONE recommendation (plan + options) the person
 * applies or not. Nothing is ticked behind their back : the recommendation is explained, applied on click, and every
 * choice stays editable below (plan, options, prices — MF-3A consent unchanged). Sizes and needs are not stored.
 */
const props = defineProps({
  plans: { type: Array, required: true },
  addons: { type: Array, required: true },
  selectedPlan: { type: String, default: null },
  selectedAddons: { type: Array, default: () => [] },
})

const emit = defineEmits(['apply'])

const { t } = useI18n()
const { moduleName } = useCatalogText()

const SIZES = [
  { key: 's', max: 5 },
  { key: 'm', max: 15 },
  { key: 'l', max: 50 },
  { key: 'xl', max: null },
]

// a need is a module the trade can add ; only the ones really offered are asked
const NEEDS = [
  { key: 'planning', module: 'workforce_planning', icon: 'tabler-calendar-time' },
  { key: 'leave', module: 'workforce_leave', icon: 'tabler-beach' },
  { key: 'payroll', module: 'workforce_payroll', icon: 'tabler-receipt' },
  { key: 'documents', module: 'workforce_documents', icon: 'tabler-file-certificate' },
  { key: 'team', module: 'workforce', icon: 'tabler-users' },
]

// held by the page : going back a step or choosing another plan never asks the needs again
const size = defineModel('size', { type: String, default: null })
const needs = defineModel('needs', { type: Array, default: () => [] })

const offeredNeeds = computed(() => NEEDS.filter(n => props.addons.some(a => a.key === n.module)))

const toggleNeed = key => {
  needs.value = needs.value.includes(key) ? needs.value.filter(k => k !== key) : [...needs.value, key]
}

// the smallest plan whose member limit fits the team (limits come from the catalogue)
const recommendedPlan = computed(() => {
  if (!size.value) return null
  const max = SIZES.find(s => s.key === size.value)?.max
  const sorted = [...props.plans].sort((a, b) => (a.level ?? 0) - (b.level ?? 0))

  return sorted.find(p => p.limits?.members == null || (max != null && p.limits.members >= max)) ?? sorted[sorted.length - 1] ?? null
})

const recommendedModules = computed(() => {
  const keys = needs.value.map(n => NEEDS.find(x => x.key === n)?.module).filter(Boolean)

  // the paid requirements come along (the same closure the options step and the server apply)
  const withRequires = new Set(keys)
  for (const k of keys)
    for (const r of props.addons.find(a => a.key === k)?.requires || []) withRequires.add(r)

  return [...withRequires].filter(k => props.addons.some(a => a.key === k))
})

const isApplied = computed(() => !!recommendedPlan.value
  && props.selectedPlan === recommendedPlan.value.key
  && recommendedModules.value.every(k => props.selectedAddons.includes(k)))

const apply = () => emit('apply', { plan: recommendedPlan.value.key, modules: recommendedModules.value, size: size.value, needs: needs.value })
</script>

<template>
  <div data-test="register-needs">
    <h4 class="text-h4 mb-1">
      {{ t('register.needs.title') }}
    </h4>
    <p class="text-body-1 mb-6">
      {{ t('register.needs.subtitle') }}
    </p>

    <div class="text-body-1 font-weight-medium mb-2">
      {{ t('register.needs.sizeQuestion') }}
    </div>
    <VChipGroup
      v-model="size"
      selected-class="text-primary"
      class="mb-4"
      data-test="register-needs-size"
    >
      <VChip
        v-for="s in SIZES"
        :key="s.key"
        :value="s.key"
        variant="outlined"
        filter
        :data-test="`register-needs-size-${s.key}`"
      >
        {{ t(`register.needs.size.${s.key}`) }}
      </VChip>
    </VChipGroup>

    <div class="text-body-1 font-weight-medium mb-2">
      {{ t('register.needs.needsQuestion') }}
    </div>
    <VRow class="mb-2">
      <VCol
        v-for="n in offeredNeeds"
        :key="n.key"
        cols="12"
        sm="6"
        md="4"
      >
        <VCard
          :variant="needs.includes(n.key) ? 'tonal' : 'outlined'"
          :color="needs.includes(n.key) ? 'primary' : undefined"
          class="h-100"
          role="checkbox"
          :aria-checked="needs.includes(n.key)"
          tabindex="0"
          :data-test="`register-need-${n.key}`"
          @click="toggleNeed(n.key)"
          @keydown.enter.prevent="toggleNeed(n.key)"
          @keydown.space.prevent="toggleNeed(n.key)"
        >
          <VCardText class="d-flex align-center gap-3">
            <VIcon
              :icon="needs.includes(n.key) ? 'tabler-square-check' : n.icon"
              size="22"
            />
            <span class="text-body-1">{{ t(`register.needs.need.${n.key}`) }}</span>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <VAlert
      v-if="recommendedPlan"
      :type="isApplied ? 'success' : 'info'"
      variant="tonal"
      class="mt-2"
      data-test="register-recommendation"
    >
      <div class="font-weight-medium mb-1">
        {{ isApplied ? t('register.needs.applied') : t('register.needs.recommendation') }}
      </div>
      <div class="text-body-2">
        {{ t('register.needs.planLine', { plan: recommendedPlan.name }) }}
        <template v-if="recommendedModules.length">
          · {{ recommendedModules.map(k => moduleName(k, props.addons.find(a => a.key === k)?.name)).join(', ') }}
        </template>
      </div>
      <div class="text-caption mt-1">
        {{ t('register.needs.why') }}
      </div>
      <template
        v-if="!isApplied"
        #append
      >
        <VBtn
          color="primary"
          size="small"
          data-test="register-recommendation-apply"
          @click="apply"
        >
          {{ t('register.needs.apply') }}
        </VBtn>
      </template>
    </VAlert>
  </div>
</template>
