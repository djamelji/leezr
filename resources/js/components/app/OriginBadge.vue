<script setup>
// ADR-868 — where an effective value comes from ("inherited from position Driver", "amendment #3", "Silae").
const props = defineProps({
  origin: { type: String, required: true }, // e.g. contract:12 | amendment:3 | position:Chauffeur | company | user:5 | connection:Silae
  label: { type: String, default: '' }, // optional ready-made label (wins)
})

const { t } = useI18n()

const text = computed(() => {
  if (props.label) return props.label
  const [kind, ...rest] = props.origin.split(':')
  const ref = rest.join(':')
  const key = `live.origin.${kind}`

  return t(key, { ref })
})

const icon = computed(() => ({
  contract: 'tabler-file-text', amendment: 'tabler-file-plus', position: 'tabler-briefcase', company: 'tabler-building',
  market: 'tabler-world', employee: 'tabler-user', user: 'tabler-user', connection: 'tabler-plug-connected', ai: 'tabler-sparkles', system: 'tabler-settings',
})[props.origin.split(':')[0]] || 'tabler-info-circle')
</script>

<template>
  <span
    class="app-origin text-caption text-medium-emphasis d-inline-flex align-center gap-1"
    data-test="origin-badge"
  >
    <VIcon
      :icon="icon"
      size="14"
      aria-hidden="true"
    />{{ text }}
  </span>
</template>
