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
const cols = computed(() => props.columns || Math.min(Math.max(props.items.length, 2), 5))
// tablet : at most 3 columns (a 6-cell strip broke words like « Anomali-es » at 768 px)
const colsMd = computed(() => (cols.value > 4 ? 3 : cols.value))
</script>

<template>
  <div
    class="app-stat-strip"
    :class="{ 'app-stat-strip--selectable': selectable, 'app-stat-strip--wrap-md': cols > 4 }"
    :style="{ '--app-stat-cols': cols, '--app-stat-cols-md': colsMd }"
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
      <div class="app-stat-strip__label">
        <VIcon
          v-if="s.icon"
          :icon="s.icon"
          size="16"
          :class="`app-stat-strip__icon--${s.tone || 'muted'}`"
        />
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
      <VSkeletonLoader
        v-if="loading"
        type="text"
        width="48"
        class="app-stat-strip__skeleton"
      />
      <div
        v-else
        class="app-stat-strip__value"
        :class="s.tone && s.tone !== 'muted' && s.toneValue !== false ? `text-${s.tone}` : ''"
      >
        {{ s.value }}<span
          v-if="s.sub"
          class="app-stat-strip__sub"
          :class="s.subTone ? `text-${s.subTone}` : ''"
        > · {{ s.sub }}</span>
      </div>
    </component>
  </div>
</template>

<style scoped>
.app-stat-strip {
  display: grid; grid-template-columns: repeat(var(--app-stat-cols, 4), minmax(0, 1fr));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 10px;
  background: rgb(var(--v-theme-surface)); overflow: hidden;
}
.app-stat-strip__cell { padding: 14px 18px; min-inline-size: 0; }
.app-stat-strip__cell + .app-stat-strip__cell { border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
/* ADR-862 (A3) — the label wraps whenever ITS cell is too narrow (tablet with 5 cells, side panel, phone), never
   « Taux de conf… » : the cell width decides, not a viewport breakpoint. Words break only when a single word is wider. */
.app-stat-strip__label { display: flex; align-items: flex-start; gap: 6px; font-size: 0.8125rem; line-height: 1.3; color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)); }
.app-stat-strip__text { min-inline-size: 0; overflow-wrap: break-word; }
.app-stat-strip__label :deep(.v-icon) { margin-block-start: 1px; flex-shrink: 0; }
.app-stat-strip__value { margin-block-start: 4px; font-size: 1.25rem; font-weight: 600; line-height: 1.3; color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); }
.app-stat-strip__sub { font-size: 0.8125rem; font-weight: 500; }
.app-stat-strip__skeleton { margin-block-start: 4px; background: transparent; }
.app-stat-strip__icon--muted { color: rgba(var(--v-theme-on-surface), var(--v-disabled-opacity)); }
.app-stat-strip__icon--success { color: rgb(var(--v-theme-success)); }
.app-stat-strip__icon--warning { color: rgb(var(--v-theme-warning)); }
.app-stat-strip__icon--info { color: rgb(var(--v-theme-info)); }
.app-stat-strip__icon--error { color: rgb(var(--v-theme-error)); }
.app-stat-strip__icon--primary { color: rgb(var(--v-theme-primary)); }
/* selectable : one button per cell ; the active filter carries the primary accent */
.app-stat-strip--selectable .app-stat-strip__cell { border-block: 0; border-inline-end: 0; background: transparent; color: inherit; font: inherit; text-align: start; cursor: pointer; transition: background-color .15s; }
.app-stat-strip--selectable .app-stat-strip__cell:first-child { border-inline-start: 0; }
.app-stat-strip--selectable .app-stat-strip__cell:hover { background: rgba(var(--v-theme-on-surface), var(--v-hover-opacity)); }
.app-stat-strip--selectable .app-stat-strip__cell:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: -2px; }
.app-stat-strip--selectable .app-stat-strip__cell.app-stat-strip__cell--active { background: rgba(var(--v-theme-primary), var(--v-activated-opacity)); box-shadow: inset 0 -2px 0 rgb(var(--v-theme-primary)); }
@media (min-width: 600px) and (max-width: 959px) {
  .app-stat-strip { grid-template-columns: repeat(var(--app-stat-cols-md, 3), minmax(0, 1fr)); }
  .app-stat-strip--wrap-md .app-stat-strip__cell:nth-child(3n+1) { border-inline-start: 0; }
  .app-stat-strip--wrap-md .app-stat-strip__cell:nth-child(n+4) { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
}
@media (max-width: 599px) {
  .app-stat-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .app-stat-strip .app-stat-strip__cell:nth-child(odd) { border-inline-start: 0; }
  .app-stat-strip__cell:nth-child(n+3) { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
  .app-stat-strip--selectable .app-stat-strip__cell:nth-child(n+3) { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
  .app-stat-strip__cell { padding: 12px 14px; }
  /* an odd last cell spans the row (no lone half-cell) */
  .app-stat-strip__cell:last-child:nth-child(odd) { grid-column: 1 / -1; }
}
</style>
