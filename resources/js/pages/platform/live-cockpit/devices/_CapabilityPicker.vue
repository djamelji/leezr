<script setup>
/**
 * ADR-967.8 (LC-1.2) — what a device may do / show, chosen at approval and changed later from its sheet. The list
 * is the application's closed declaration ; a capability the operator can not grant (source permission not held)
 * is shown disabled, never hidden from the count. Grouped by the application's groups (fieldset + legend), with a
 * search and a per-group select / clear. Modern Web Guidance : forms (fieldset + legend, native checkboxes, helper
 * buttons type="button", no auto-submit).
 */
const props = defineProps({
  capabilities: { type: Array, required: true }, // [{ key, label, permission, group }]
  modelValue: { type: Array, default: () => [] },
  canGrant: { type: Function, required: true }, // permission => boolean
})

const emit = defineEmits(['update:modelValue'])

const { t, te, locale } = useI18n()
const query = ref('')

const GROUP_ORDER = ['commercial', 'finance', 'activity', 'technical', 'celebrations']

const label = c => (te(c.label) ? t(c.label) : c.label)
const groupLabel = g => (g && te(`liveCockpit.family.${g}`) ? t(`liveCockpit.family.${g}`) : t('devices.pair.capabilitiesOther'))

const groups = computed(() => {
  const q = query.value.trim().toLocaleLowerCase(locale.value)
  const byGroup = new Map()
  for (const c of props.capabilities) {
    if (q && !label(c).toLocaleLowerCase(locale.value).includes(q))
      continue
    const g = c.group || ''
    if (!byGroup.has(g))
      byGroup.set(g, [])
    byGroup.get(g).push(c)
  }

  return [...byGroup.entries()]
    .sort(([a], [b]) => (GROUP_ORDER.indexOf(a) + 1 || 99) - (GROUP_ORDER.indexOf(b) + 1 || 99))
    .map(([g, items]) => ({ key: g || 'other', label: groupLabel(g), items }))
})

const selected = computed({
  get: () => props.modelValue,
  set: v => emit('update:modelValue', v),
})

// a capability that depends on others (a celebration's detail) : usable only once one of them is ticked (owner :
// « ne pas activer quelque chose qui dépend d'un autre ») — and dropped when the last of them is unticked
const unmet = c => (c.requires || []).length > 0 && !c.requires.some(k => props.modelValue.includes(k))
const usable = c => props.canGrant(c.permission) && !unmet(c)

watch(() => props.modelValue, v => {
  const drop = props.capabilities.filter(c => unmet(c) && v.includes(c.key)).map(c => c.key)
  if (drop.length)
    emit('update:modelValue', v.filter(k => !drop.includes(k)))
}, { immediate: true })

const grantable = items => items.filter(usable).map(c => c.key)
const allSelected = items => grantable(items).length > 0 && grantable(items).every(k => selected.value.includes(k))

const toggleGroup = items => {
  const keys = grantable(items)

  selected.value = allSelected(items)
    ? selected.value.filter(k => !keys.includes(k))
    : [...new Set([...selected.value, ...keys])]
}
</script>

<template>
  <div data-test="capability-picker">
    <div class="d-flex flex-wrap align-center gap-4 mb-2">
      <AppTextField
        v-model="query"
        type="search"
        :placeholder="t('devices.pair.capabilitiesSearch')"
        :aria-label="t('devices.pair.capabilitiesSearch')"
        style="inline-size: 16rem;"
        data-test="capability-search"
      />
      <span
        class="text-body-2 text-medium-emphasis"
        aria-live="polite"
        data-test="capability-count"
      >
        {{ t('devices.pair.capabilitiesSelected', { n: selected.length }, selected.length) }}
      </span>
    </div>

    <fieldset
      v-for="g in groups"
      :key="g.key"
      class="capability-group"
      :data-test="`capability-group-${g.key}`"
    >
      <legend class="d-flex align-center gap-2 text-body-1 font-weight-medium">
        {{ g.label }}
        <VBtn
          type="button"
          variant="text"
          size="small"
          :disabled="!grantable(g.items).length"
          @click="toggleGroup(g.items)"
        >
          {{ allSelected(g.items) ? t('devices.pair.capabilitiesNone') : t('devices.pair.capabilitiesAll') }}
        </VBtn>
      </legend>
      <VRow no-gutters>
        <VCol
          v-for="c in g.items"
          :key="c.key"
          cols="12"
          sm="6"
        >
          <VCheckbox
            v-model="selected"
            :value="c.key"
            :label="label(c)"
            :disabled="!usable(c)"
            :title="!canGrant(c.permission) ? t('devices.pair.capabilityNotGrantable') : (unmet(c) ? t('devices.pair.capabilityRequires') : undefined)"
            density="compact"
            hide-details
            :class="{ 'ms-6': (c.requires || []).length }"
            :data-test="`capability-${c.key}`"
          />
        </VCol>
      </VRow>
    </fieldset>

    <p
      v-if="!groups.length"
      class="text-body-2 text-medium-emphasis"
    >
      {{ t('devices.pair.capabilitiesNoMatch') }}
    </p>
  </div>
</template>

<style scoped>
.capability-group {
  border: 0;
  margin: 0 0 0.75rem;
  padding: 0;
}
</style>
