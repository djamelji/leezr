<script setup>
// The brand mark everywhere (layouts, navigation, auth, invoices, wall screen). MF-6 : the platform's logo for light or
// dark backgrounds, chosen from the real background where it sits (the theme of its area — semi-dark navigation
// included — or the contrasted panel with on="contrast") ; without that variant, the text wordmark in the readable colour.
import { useTheme } from 'vuetify'
import { useAppName } from '@/composables/useAppName'
import { useBrandLogos } from '@/composables/useBrandLogos'
import { isDarkColor } from '@/core/theme/palette'

const props = defineProps({
  size: {
    type: String,
    default: 'md',
    validator: v => ['sm', 'md', 'lg', 'display'].includes(v),
  },
  on: {
    type: String,
    default: 'surface',
    validator: v => ['surface', 'contrast'].includes(v),
  },
})

const appName = useAppName()
const logos = useBrandLogos()
const theme = useTheme()

const sizes = {
  sm: '20px',
  md: '34px',
  lg: '42px',
  display: 'clamp(3.5rem, 12vmin, 8rem)', // a wall screen (/display waiting for content)
}

const darkBackground = computed(() => {
  const colors = theme.current.value.colors

  return isDarkColor(colors[props.on] ?? colors.surface)
})

const src = computed(() => darkBackground.value ? logos.value.dark : logos.value.light)
const textColor = computed(() => props.on === 'contrast' ? 'rgb(var(--v-theme-on-contrast))' : 'rgb(var(--v-theme-on-surface))')
</script>

<template>
  <span
    class="brand-logo d-inline-flex align-center"
    :style="{ fontSize: sizes[size], fontWeight: 700, lineHeight: 1 }"
  >
    <img
      v-if="src"
      :src="src"
      :alt="appName"
      class="brand-logo__img"
    >
    <template v-else>
      <span
        class="brand-text"
        :style="{ color: textColor }"
      >{{ appName.toLowerCase() }}</span>
      <span
        class="brand-dot"
        :style="{ color: 'rgb(var(--v-theme-primary))', fontWeight: 700 }"
      >.</span>
    </template>
  </span>
</template>

<style scoped>
/* the image takes the wordmark's height (1em of the requested size) : every place that sizes the logo keeps working */
.brand-logo__img {
  display: block;
  block-size: 1em;
  inline-size: auto;
  max-inline-size: 8em;
  object-fit: contain;
}
</style>
