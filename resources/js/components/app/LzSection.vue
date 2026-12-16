<script setup>
// MF-5 (no « card everywhere », owner 2026-12-15) — an OPEN section : a strong title, an optional count and a
// contextual action, then its content directly on the page. No frame, no shadow ; rows (.lz-row) are separated by
// hairlines. Use a card only when it brings a real ergonomic value.
defineProps({
  title: { type: String, required: true },
  count: { type: [Number, String], default: null },
  hint: { type: String, default: '' },
})
</script>

<template>
  <section class="lz-section">
    <header class="lz-section__head">
      <h2 class="lz-section__title">
        {{ title }}
        <span
          v-if="count !== null"
          class="lz-section__count"
        >{{ count }}</span>
      </h2>
      <p
        v-if="hint"
        class="lz-section__hint"
      >
        {{ hint }}
      </p>
      <div class="lz-section__action">
        <slot name="action" />
      </div>
    </header>
    <slot />
  </section>
</template>

<style scoped>
.lz-section + .lz-section { margin-block-start: 2.5rem; }
.lz-section__head { display: grid; grid-template-columns: 1fr auto; align-items: end; column-gap: 1rem; margin-block-end: 0.5rem; }
.lz-section__title { grid-column: 1; margin: 0; font-size: var(--lz-type-section-size); font-weight: 600; line-height: var(--lz-type-section-line); letter-spacing: -0.01em; text-wrap: balance; color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); }
.lz-section__count { margin-inline-start: 0.5rem; font-weight: 500; font-variant-numeric: tabular-nums; color: rgba(var(--v-theme-on-surface), var(--v-disabled-opacity)); }
.lz-section__hint { grid-column: 1; margin: 0.125rem 0 0; max-inline-size: 70ch; font-size: 0.875rem; line-height: 1.5; text-wrap: pretty; color: rgb(var(--v-theme-muted)); }
.lz-section__action { grid-column: 2; grid-row: 1 / span 2; align-self: end; }
</style>
