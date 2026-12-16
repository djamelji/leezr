<script setup>
// The brand mark everywhere (layouts, navigation, auth, invoices, wall screen). Owner directive (RELEASE-FIX-01) :
// the logo is the typographic wordmark « leezr. » only — no uploaded image. The dot is the brand colour on a light
// background and the text colour on a dark one, read from the real background where the mark sits (the theme of its
// area — semi-dark navigation included — or the contrasted panel with on="contrast").
import { useTheme } from 'vuetify'
import { useAppName } from '@/composables/useAppName'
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

const textColor = computed(() => props.on === 'contrast' ? 'rgb(var(--v-theme-on-contrast))' : 'rgb(var(--v-theme-on-surface))')
const dotColor = computed(() => darkBackground.value ? textColor.value : 'rgb(var(--v-theme-primary))')
</script>

<template>
  <span
    class="brand-logo d-inline-flex align-center"
    :class="darkBackground ? 'brand-logo--on-dark' : 'brand-logo--on-light'"
    :style="{ fontSize: sizes[size], fontWeight: 700, lineHeight: 1 }"
  >
    <span
      class="brand-text"
      :style="{ color: textColor }"
    >{{ appName.toLowerCase() }}</span>
    <span
      class="brand-dot"
      :style="{ color: dotColor, fontWeight: 700 }"
    >.</span>
  </span>
</template>
