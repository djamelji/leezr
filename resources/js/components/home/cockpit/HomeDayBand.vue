<script setup>
// R2.3 LEEZR ONE — « Votre journée » : the dark band of the sketch (accueil-cockpit.svg, y 111–202). Its cells are decided
// WITHOUT network (modules + permissions) so the skeleton already has the final shape (no layout shift) ; each cell keeps
// its box whatever its state (loading, error, empty). « En direct » only when the live client is really live.
import { liveLabel } from '@/core/home/companyHome'

const props = defineProps({
  cells: { type: Array, required: true }, // [{ key, state: loading|ready|error, value, sub, to? }]
  liveStatus: { type: String, default: 'syncing' },
  updatedAt: { type: String, default: null },
})

const { t } = useI18n()
const busy = computed(() => props.cells.some(c => c.state === 'loading'))
const status = computed(() => liveLabel({ status: props.liveStatus, at: props.updatedAt }))
</script>

<template>
  <section
    class="lz-day"
    :aria-busy="busy ? 'true' : 'false'"
    aria-labelledby="lz-day-title"
    data-test="r23-home-day"
    :style="{ '--lz-day-n': Math.max(cells.length, 1), '--lz-day-n-sm': Math.min(Math.max(cells.length, 1), 2) }"
  >
    <VThemeProvider
      theme="dark"
      class="lz-day__theme"
    >
      <header class="lz-day__head">
        <h2
          id="lz-day-title"
          class="lz-day__title"
        >
          {{ t('home.cockpit.day.title') }}
        </h2>
        <span
          class="lz-day__live"
          :class="`lz-day__live--${status.tone}`"
          :data-status="liveStatus"
          data-test="r23-home-live"
          aria-live="polite"
        >
          <span
            class="lz-day__dot"
            aria-hidden="true"
          />{{ t(status.key, status.params || {}) }}
        </span>
      </header>
      <ul class="lz-day__cells">
        <li
          v-for="cell in cells"
          :key="cell.key"
          class="lz-day__cell"
          :data-key="cell.key"
          data-test="r23-home-day-cell"
        >
          <component
            :is="cell.to && cell.state === 'ready' ? 'RouterLink' : 'div'"
            :to="cell.to && cell.state === 'ready' ? cell.to : undefined"
            class="lz-day__link"
          >
            <span
              v-if="cell.state === 'loading'"
              class="lz-day__value lz-day__value--skeleton"
              aria-hidden="true"
            />
            <span
              v-else
              class="lz-day__value"
              data-test="r23-home-value"
            >{{ cell.state === 'error' ? '—' : cell.value }}</span>
            <span class="lz-day__label">{{ t(`home.cockpit.day.${cell.key}.label`) }}</span>
            <span
              class="lz-day__sub"
              :title="cell.state === 'error' ? t('home.cockpit.day.unavailable') : cell.sub"
            >{{ cell.state === 'error' ? t('home.cockpit.day.unavailable') : cell.state === 'loading' ? ' ' : cell.sub }}</span>
          </component>
        </li>
      </ul>
    </VThemeProvider>
  </section>
</template>

<style scoped>
/* the ink of the contrasted panel is the LIGHT theme's `contrast` (brand-generated) : read outside the dark provider */
.lz-day {
  --lz-day-ink: rgb(var(--v-theme-contrast));
  border-radius: 18px;
  background: var(--lz-day-ink);
  color: #fff;
  padding: 1.5rem 1.5rem 1.375rem;
}
.lz-day__theme { background: transparent !important; color: inherit; }
.lz-day__head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-block-end: 1.25rem; }
.lz-day__title { margin: 0; font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); font-weight: 600; color: #fff; }
.lz-day__live { display: inline-flex; align-items: center; gap: .5rem; font-size: var(--lz-type-caption-size); line-height: var(--lz-type-caption-line); color: rgba(255, 255, 255, .78); white-space: nowrap; }
.lz-day__dot { inline-size: 8px; block-size: 8px; border-radius: 50%; background: rgba(255, 255, 255, .5); }
.lz-day__live--success .lz-day__dot { background: rgb(var(--v-theme-success)); }
.lz-day__live--error .lz-day__dot { background: rgb(var(--v-theme-error)); }
.lz-day__cells { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(var(--lz-day-n), minmax(0, 1fr)); }
.lz-day__cell { min-inline-size: 0; padding-inline: 1.25rem; border-inline-start: 1px solid rgba(255, 255, 255, .13); }
.lz-day__cell:first-child { padding-inline-start: 0; border-inline-start: 0; }
.lz-day__link { display: flex; flex-direction: column; min-inline-size: 0; color: inherit; text-decoration: none; border-radius: 8px; }
.lz-day__link:focus-visible { outline: 2px solid #fff; outline-offset: 4px; }
a.lz-day__link:hover .lz-day__label { text-decoration: underline; text-underline-offset: 3px; }
.lz-day__value { font-size: var(--lz-type-kpi-size); line-height: var(--lz-type-kpi-line); font-weight: 600; letter-spacing: -.02em; font-variant-numeric: tabular-nums; color: #fff; }
.lz-day__value--skeleton { display: block; inline-size: 3.5rem; block-size: var(--lz-type-kpi-line); border-radius: 8px; background: rgba(255, 255, 255, .12); }
.lz-day__label { margin-block-start: .25rem; font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); color: #fff; overflow-wrap: anywhere; }
.lz-day__sub { font-size: var(--lz-type-secondary-size); line-height: var(--lz-type-secondary-line); color: rgba(255, 255, 255, .72); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@media (max-width: 959px) {
  .lz-day { padding: 1.25rem; }
  .lz-day__cells { grid-template-columns: repeat(var(--lz-day-n-sm), minmax(0, 1fr)); row-gap: 1.25rem; }
  .lz-day__cell:nth-child(odd) { padding-inline-start: 0; border-inline-start: 0; }
  .lz-day__sub { white-space: normal; }
}
</style>
