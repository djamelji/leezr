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

  // R2.2 LEEZR ONE : the monogram « l. » of the collapsed rail (maquette accueil-nav-reduite)
  compact: { type: Boolean, default: false },
})

const appName = useAppName()
const theme = useTheme()

// R2.1 : rem (the user's text size is respected) ; md is the canonical logo step (34 desktop / 26 phone). The family is
// always the wordmark's — Poppins 700, bundled (`.brand-logo`, resources/styles/leezr/_foundation.scss) —, never the
// interface font.
const sizes = {
  sm: '1.25rem',
  md: 'var(--lz-type-logo-size)',
  lg: '2.625rem',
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
    >{{ compact ? appName.toLowerCase().slice(0, 1) : appName.toLowerCase() }}</span>
    <span
      class="brand-dot"
      :style="{ color: dotColor, fontWeight: 700 }"
    >.</span>
  </span>
</template>
