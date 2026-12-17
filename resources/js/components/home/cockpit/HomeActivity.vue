<script setup>
// R2.3 LEEZR ONE — « Activité de l'entreprise · Aujourd'hui » (sketch y 394) : the day's milestones derived from the HR
// cockpit summary already loaded for the day band (no extra request) and, with Shipments, the day's departures (G7).
// Horizontal track on a desktop, a vertical list on a phone ; a fixed minimum height in every state.
import { compactTimeline, timelineMilestones } from '@/core/home/companyHome'

const props = defineProps({
  state: { type: String, default: 'loading' }, // loading | ready | error
  data: { type: Object, default: null }, // HR cockpit summary
  departures: { type: Array, default: () => [] },
})

const emit = defineEmits(['retry'])

const { t } = useI18n()

const milestones = computed(() => compactTimeline(timelineMilestones({ today: props.data?.today || [], nowWall: props.data?.now_wall, departures: props.departures })))
const hasDay = computed(() => milestones.value.some(m => m.kind !== 'now'))

const sub = m => {
  if (m.kind === 'departures') return t('home.cockpit.activity.departuresSub', { n: m.count }, m.count)
  if (m.kind === 'start') {
    const base = t('home.cockpit.activity.startSub', { present: m.present, expected: m.expected }, m.expected)

    return m.late ? `${base} · ${t('home.cockpit.activity.late', { n: m.late }, m.late)}` : base
  }
  if (m.kind === 'handover') return t('home.cockpit.activity.handoverSub', { n: m.expected }, m.expected)
  if (m.kind === 'end') return t('home.cockpit.activity.endSub', { n: m.ending }, m.ending)

  return ''
}
</script>

<template>
  <section
    class="lz-act"
    aria-labelledby="lz-act-title"
    data-test="r23-home-activity"
  >
    <header class="lz-act__head">
      <h2
        id="lz-act-title"
        class="lz-act__title"
      >
        {{ t('home.cockpit.activity.title') }}
      </h2>
      <span class="lz-act__when">{{ t('home.cockpit.activity.today') }}</span>
    </header>
    <div
      class="lz-act__box"
      :aria-busy="state === 'loading' ? 'true' : 'false'"
    >
      <div
        v-if="state === 'loading'"
        class="lz-act__sk"
        aria-hidden="true"
      />
      <div
        v-else-if="state === 'error'"
        class="lz-act__state"
        role="alert"
      >
        <span>{{ t('home.cockpit.activity.error') }}</span>
        <VBtn
          variant="outlined"
          size="small"
          @click="emit('retry')"
        >
          {{ t('home.cockpit.priorities.retry') }}
        </VBtn>
      </div>
      <p
        v-else-if="!hasDay"
        class="lz-act__state"
      >
        {{ t('home.cockpit.activity.empty') }}
      </p>
      <ol
        v-else
        class="lz-act__track"
        :style="{ '--lz-act-n': milestones.length }"
      >
        <li
          v-for="m in milestones"
          :key="`${m.kind}-${m.at}`"
          class="lz-act__step"
          :class="`lz-act__step--${m.kind}`"
          :data-kind="m.kind"
          data-test="r23-home-milestone"
        >
          <span
            class="lz-act__dot"
            aria-hidden="true"
          />
          <time class="lz-act__at">{{ m.at }}</time>
          <span class="lz-act__name">{{ t(`home.cockpit.activity.${m.kind}`) }}</span>
          <span
            v-if="sub(m)"
            class="lz-act__sub"
            :title="sub(m)"
          >{{ sub(m) }}</span>
        </li>
      </ol>
    </div>
  </section>
</template>

<style scoped>
.lz-act__head { display: flex; align-items: baseline; gap: .75rem; margin-block-end: .75rem; }
.lz-act__title { margin: 0; font-size: var(--lz-type-section-size); line-height: var(--lz-type-section-line); font-weight: 600; letter-spacing: -.01em; color: rgb(var(--v-theme-on-surface)); }
.lz-act__when { font-size: var(--lz-type-secondary-size); color: rgb(var(--v-theme-muted)); }
.lz-act__box { min-block-size: 8.5rem; border-radius: 16px; background: rgb(var(--v-theme-surface)); border: 1px solid rgba(var(--v-border-color), .08); padding: 1.5rem 1.25rem 1.25rem; }
.lz-act__sk { block-size: 5.5rem; border-radius: 10px; background: rgba(var(--v-theme-on-surface), .05); }
.lz-act__state { margin: 0; min-block-size: 5.5rem; display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .75rem; color: rgb(var(--v-theme-muted)); }
.lz-act__track { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(var(--lz-act-n), minmax(0, 1fr)); position: relative; }
/* the day's line, through the dots */
.lz-act__track::before { content: ""; position: absolute; inset-inline: 0; inset-block-start: 5px; block-size: 2px; border-radius: 1px; background: rgba(var(--v-border-color), .16); }
.lz-act__step { position: relative; min-inline-size: 0; display: flex; flex-direction: column; gap: .125rem; padding-inline-end: .75rem; }
.lz-act__dot { inline-size: 12px; block-size: 12px; border-radius: 50%; background: rgb(var(--v-theme-surface)); border: 2px solid rgba(var(--v-theme-on-surface), .35); margin-block-end: .625rem; position: relative; }
.lz-act__step--now .lz-act__dot { background: rgb(var(--v-theme-primary)); border-color: rgb(var(--v-theme-primary)); box-shadow: 0 0 0 4px color-mix(in srgb, rgb(var(--v-theme-primary)) 18%, transparent); }
.lz-act__at { font-size: var(--lz-type-secondary-size); line-height: var(--lz-type-secondary-line); font-variant-numeric: tabular-nums; color: rgb(var(--v-theme-muted)); }
.lz-act__name { font-size: var(--lz-type-body-size); line-height: var(--lz-type-body-line); font-weight: 600; color: rgb(var(--v-theme-on-surface)); overflow-wrap: anywhere; }
.lz-act__step--now .lz-act__name { color: rgb(var(--v-theme-primary)); }
.lz-act__sub { font-size: var(--lz-type-caption-size); line-height: var(--lz-type-caption-line); color: rgb(var(--v-theme-muted)); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@media (max-width: 959px) {
  .lz-act__track { grid-template-columns: 1fr; row-gap: 1rem; }
  .lz-act__track::before { inset-inline: auto; inset-inline-start: 5px; inset-block: 6px; inline-size: 2px; block-size: auto; }
  .lz-act__step { display: grid; grid-template-columns: 12px 3.25rem minmax(0, 1fr); column-gap: .75rem; align-items: baseline; padding-inline-end: 0; }
  .lz-act__dot { margin: 0; align-self: center; }
  .lz-act__sub { grid-column: 3; white-space: normal; }
}
</style>
