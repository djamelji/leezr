<script setup>
// ADR-782 (UX6.1) — bande d'indicateurs : UNE surface, des cellules séparées par des filets
// (4 colonnes desktop, 2 sur mobile). Remplace les rangées de petites cartes KPI.
// ADR-861 (L7.7) : as many columns as cells (2–5 on desktop), optional `help` (AppMetricHelp) and `testid`.
// ADR-891 (Lot 1) — the ONE indicator strip of Leezr, extended instead of re-implemented per page :
//   item.sub / item.subTone : complement after the value (e.g. « 2 à signer ») ; item.active : current filter
//   item.dataTest           : keeps an existing e2e hook on the cell
//   selectable              : cells are buttons (aria-pressed) emitting `select(key)` — a strip that filters a list
//   loading                 : skeleton values while the numbers load
//   columns                 : number of desktop columns (default = number of cells, 2–5), e.g. a 7-day strip
const props = defineProps({
  // [{ key, label, value, icon?, tone? ('success' | 'warning' | 'info' | 'error' | 'primary' | 'muted'), sub?, subTone?, active?, help?, testid?, dataTest? }]
  items: { type: Array, required: true },
  selectable: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  columns: { type: Number, default: null },
  ariaLabel: { type: String, default: '' },
})

const emit = defineEmits(['select'])

// MF-5 / Leezr 2027 — an OPEN strip : no frame, radius or compartments ; the number first, large, in tabular figures,
// every number on the same line (row subgrid), the label under it and never cut inside a word ; the grid adapts to the
// width it gets (auto-fit), `columns` only caps it. Tone colours the number, icons are not drawn (no decoration).
const cols = computed(() => props.columns || Math.min(Math.max(props.items.length, 2), 6))
</script>

<template>
  <div
    class="app-stat-strip"
    :class="{ 'app-stat-strip--selectable': selectable }"
    :style="{ '--app-stat-cols': cols }"
    :role="selectable ? 'toolbar' : undefined"
    :aria-label="ariaLabel || undefined"
  >
    <component
      :is="selectable ? 'button' : 'div'"
      v-for="s in items"
      :key="s.key"
      :type="selectable ? 'button' : undefined"
      class="app-stat-strip__cell"
      :class="{ 'app-stat-strip__cell--active': selectable && s.active }"
      :aria-pressed="selectable ? !!s.active : undefined"
      :data-test="s.dataTest || `stat-${s.key}`"
      @click="selectable && emit('select', s.key)"
    >
      <VSkeletonLoader
        v-if="loading"
        type="text"
        width="56"
        class="app-stat-strip__skeleton"
      />
      <div
        v-else
        class="app-stat-strip__value"
        :class="s.tone && s.tone !== 'muted' && s.toneValue !== false ? `app-stat-strip__value--${s.tone}` : ''"
      >
        {{ s.value }}
      </div>
      <div class="app-stat-strip__label">
        <span
          class="app-stat-strip__text"
          :data-testid="s.testid"
        >{{ s.label }}</span>
        <AppMetricHelp
          v-if="s.help"
          :text="s.help"
          :label="s.label"
        />
      </div>
      <div
        class="app-stat-strip__sub"
        :class="s.subTone ? `text-${s.subTone}` : ''"
      >
        {{ s.sub || '' }}
      </div>
    </component>
  </div>
</template>

<style scoped>
/* open surface ; the strip takes the width it is given and decides its columns from it */
.app-stat-strip {
  display: grid;
  gap: 0 clamp(1rem, 3vw, 2.5rem);
  grid-auto-rows: auto;
  grid-template-columns: repeat(auto-fit, minmax(max(8.5rem, calc((100% - (var(--app-stat-cols) - 1) * 2.5rem) / var(--app-stat-cols))), 1fr));
  inline-size: 100%;
}

/* each cell spans three shared rows : every number on one line, every label on the next */
.app-stat-strip__cell {
  display: grid;
  grid-row: span 3;
  grid-template-rows: auto auto auto;
  grid-template-rows: subgrid;
  align-content: start;
  min-inline-size: 0;
  padding-block: 0.5rem;
  row-gap: 0.25rem;
}

.app-stat-strip__value {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-size: var(--lz-type-banner-size); /* R2.1 scale : 28 desktop / 24 phone, no vw */
  font-variant-numeric: tabular-nums;
  font-weight: 600;
  letter-spacing: -0.02em;
  line-height: 1.1;
  white-space: nowrap;
}

.app-stat-strip__value--success { color: rgb(var(--v-theme-success)); }
.app-stat-strip__value--warning { color: rgb(var(--v-theme-warning)); }
.app-stat-strip__value--info { color: rgb(var(--v-theme-info)); }
.app-stat-strip__value--error { color: rgb(var(--v-theme-error)); }
.app-stat-strip__value--primary { color: rgb(var(--v-theme-primary)); }

/* never « Recommanda-tions » : words stay whole, lines balance */
.app-stat-strip__label {
  display: flex;
  align-items: baseline;
  color: rgb(var(--v-theme-muted));
  font-size: 0.8125rem;
  font-weight: 500;
  gap: 0.375rem;
  hyphens: manual;
  line-height: 1.35;
  overflow-wrap: normal;
  text-wrap: balance;
  word-break: normal;
}

.app-stat-strip__text { min-inline-size: 0; }

.app-stat-strip__sub {
  color: rgb(var(--v-theme-muted));
  font-size: 0.75rem;
  line-height: 1.35;
}

.app-stat-strip__sub:empty { display: none; }
.app-stat-strip__skeleton { background: transparent; block-size: 2rem; }

/* selectable : the cells are buttons ; the active filter is underlined under its number */
.app-stat-strip--selectable .app-stat-strip__cell {
  border: 0;
  border-radius: 6px;
  margin-inline: -0.5rem;
  padding-inline: 0.5rem;
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
  text-align: start;
  transition: background-color 0.15s;
}

.app-stat-strip--selectable .app-stat-strip__cell:hover { background: rgba(var(--v-theme-on-surface), 0.04); }
.app-stat-strip--selectable .app-stat-strip__cell:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 0; }
.app-stat-strip--selectable .app-stat-strip__cell:active { transform: scale(0.98); }

.app-stat-strip--selectable .app-stat-strip__cell--active .app-stat-strip__value {
  text-decoration: underline;
  text-decoration-color: rgb(var(--v-theme-primary));
  text-decoration-thickness: 2px;
  text-underline-offset: 0.3em;
}

.app-stat-strip--selectable .app-stat-strip__cell--active .app-stat-strip__label { color: rgb(var(--v-theme-primary-on-tint)); } /* R2.1 : reads on the hover veil too */

@media (prefers-reduced-motion: reduce) {
  .app-stat-strip--selectable .app-stat-strip__cell { transition: none; }
  .app-stat-strip--selectable .app-stat-strip__cell:active { transform: none; }
}
</style>
