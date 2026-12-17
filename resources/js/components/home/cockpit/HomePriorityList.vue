<script setup>
// R2.3 LEEZR ONE — « Vos priorités » (sketch y 228–369) : ONE list (urgencies → decisions → deadlines → setup), each row
// = status dot + what + who / when + ONE action « Traiter → ». Rows beyond PRIORITY_ROWS behind « Tout afficher » (the
// rows stay in the page, so every served priority remains reachable). The box keeps its reserved height in every state.
import { PRIORITY_ROWS } from '@/core/home/companyHome'
import { formatDate } from '@/utils/datetime'

const props = defineProps({
  rows: { type: Array, required: true },
  state: { type: String, default: 'loading' }, // loading | ready | error
  partial: { type: Boolean, default: false },
  timeZone: { type: String, default: null },
})

const emit = defineEmits(['retry'])

const { t, te } = useI18n()
const expanded = ref(false)
const hidden = computed(() => Math.max(0, props.rows.length - PRIORITY_ROWS))

const title = row => (row.type
  ? (te(`requests.types.${row.type}`) ? t(`requests.types.${row.type}`) : row.type)
  : (te(`home.priorities.${row.key}`) ? t(`home.priorities.${row.key}`) : row.key))

const day = value => formatDate(value?.length === 10 ? `${value}T12:00:00` : value, { timeZone: props.timeZone || undefined })

const detail = row => {
  if (row.type) {
    const [a, b] = row.names || []
    if (!a) return t('home.cockpit.priorities.toReview')
    if (!b) return a
    const more = row.count - 2

    return more > 0 ? t('home.cockpit.priorities.namesMore', { a, b, n: more }, more) : t('home.cockpit.priorities.names2', { a, b })
  }
  if (!row.subject) return ''
  if (row.detail && /^\d{2}:\d{2}$/.test(row.detail)) return t('home.cockpit.priorities.detail.time', { subject: row.subject, time: row.detail })
  if (row.detail && row.dueAt && te(`home.cockpit.priorities.detail.${row.detail}`)) return t(`home.cockpit.priorities.detail.${row.detail}`, { subject: row.subject, date: day(row.dueAt) })

  return row.subject
}
</script>

<template>
  <section
    class="lz-prio"
    aria-labelledby="lz-prio-title"
    data-test="r23-home-priorities"
  >
    <header class="lz-prio__head">
      <h2
        id="lz-prio-title"
        class="lz-prio__title"
      >
        {{ t('home.cockpit.priorities.title') }}
      </h2>
      <VBtn
        v-if="state === 'ready' && hidden > 0"
        variant="text"
        size="small"
        class="lz-prio__more"
        :aria-expanded="expanded ? 'true' : 'false'"
        aria-controls="lz-prio-list"
        data-test="r23-home-priorities-more"
        @click="expanded = !expanded"
      >
        {{ expanded ? t('home.cockpit.priorities.less') : t('home.cockpit.priorities.more', { n: rows.length }) }}
      </VBtn>
    </header>
    <div
      class="lz-prio__box"
      :aria-busy="state === 'loading' ? 'true' : 'false'"
    >
      <ul
        v-if="state === 'loading'"
        class="lz-prio__list"
        aria-hidden="true"
      >
        <li
          v-for="n in 3"
          :key="n"
          class="lz-prio__row lz-prio__row--skeleton"
        >
          <span class="lz-prio__sk lz-prio__sk--title" />
          <span class="lz-prio__sk lz-prio__sk--detail" />
        </li>
      </ul>
      <div
        v-else-if="state === 'error'"
        class="lz-prio__state"
        role="alert"
      >
        <span>{{ t('home.cockpit.priorities.error') }}</span>
        <VBtn
          variant="outlined"
          size="small"
          data-test="r23-home-retry"
          @click="emit('retry')"
        >
          {{ t('home.cockpit.priorities.retry') }}
        </VBtn>
      </div>
      <div
        v-else-if="!rows.length"
        class="lz-prio__state"
        data-test="home-priorities-clear"
      >
        <VIcon
          icon="tabler-circle-check"
          size="22"
          class="lz-prio__ok"
        />
        <span>{{ t('home.cockpit.priorities.clear') }}</span>
      </div>
      <ul
        v-else
        id="lz-prio-list"
        class="lz-prio__list"
      >
        <li
          v-for="(row, i) in rows"
          v-show="expanded || i < PRIORITY_ROWS"
          :key="row.id"
          class="lz-prio__row"
          data-test="r23-home-priority-row"
          :data-hidden="!expanded && i >= PRIORITY_ROWS ? 'true' : null"
        >
          <span
            class="lz-prio__dot"
            :class="`lz-prio__dot--${row.tone}`"
            aria-hidden="true"
          />
          <div class="lz-prio__text">
            <span
              class="lz-prio__what"
              :title="title(row)"
            >{{ title(row) }}<span class="lz-prio__count">{{ row.count }}</span></span>
            <span
              v-if="detail(row)"
              class="lz-prio__detail"
              :title="detail(row)"
            >{{ detail(row) }}</span>
          </div>
          <VBtn
            :to="row.to"
            variant="outlined"
            color="default"
            size="small"
            class="lz-prio__action"
            append-icon="tabler-arrow-right"
            :aria-label="t('home.cockpit.priorities.treatLabel', { label: title(row) })"
            :data-test="row.test"
          >
            {{ t('home.cockpit.priorities.treat') }}
          </VBtn>
        </li>
      </ul>
      <p
        v-if="state === 'ready' && partial"
        class="lz-prio__partial"
      >
        {{ t('home.cockpit.priorities.partial') }}
      </p>
    </div>
  </section>
</template>

<style scoped>
.lz-prio { min-inline-size: 0; }
.lz-prio__head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; min-block-size: 2.25rem; margin-block-end: .75rem; }
.lz-prio__title { margin: 0; font-size: var(--lz-type-section-size); line-height: var(--lz-type-section-line); font-weight: 600; letter-spacing: -.01em; color: rgb(var(--v-theme-on-surface)); }
.lz-prio__box {
  /* reserved : three rows (the sketch) whatever the state, so nothing below moves when the answer arrives */
  min-block-size: calc(3 * 4.5rem + 1rem);
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), .08);
  padding: .5rem 1.25rem;
}
.lz-prio__list { list-style: none; margin: 0; padding: 0; }
.lz-prio__row { display: flex; align-items: center; gap: .875rem; min-block-size: 4.5rem; padding-block: .75rem; }
.lz-prio__row + .lz-prio__row { border-block-start: 1px solid rgba(var(--v-border-color), .1); }
.lz-prio__dot { flex: none; inline-size: 8px; block-size: 8px; border-radius: 50%; background: rgb(var(--v-theme-info)); align-self: center; }
.lz-prio__dot--error { background: rgb(var(--v-theme-error)); }
.lz-prio__dot--warning { background: rgb(var(--v-theme-warning)); }
.lz-prio__text { flex: 1 1 auto; min-inline-size: 0; display: flex; flex-direction: column; }
.lz-prio__what, .lz-prio__detail { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lz-prio__what { font-size: var(--lz-type-component-size); line-height: var(--lz-type-component-line); font-weight: 600; color: rgb(var(--v-theme-on-surface)); }
.lz-prio__count { margin-inline-start: .5rem; font-weight: 500; font-variant-numeric: tabular-nums; color: rgb(var(--v-theme-muted)); }
.lz-prio__detail { font-size: var(--lz-type-secondary-size); line-height: var(--lz-type-secondary-line); color: rgb(var(--v-theme-muted)); }
.lz-prio__action { flex: none; }
/* the sketch's neutral « Traiter → » : ink on the surface, a hairline border (the brand colour stays rare) */
.lz-prio__action.v-btn--variant-outlined { border-color: rgba(var(--v-border-color), .22); }
.lz-prio__state { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .75rem; min-block-size: calc(3 * 4.5rem); color: rgb(var(--v-theme-muted)); text-align: center; }
.lz-prio__ok { color: rgb(var(--v-theme-success)); }
.lz-prio__partial { margin: 0; padding-block: .5rem; font-size: var(--lz-type-caption-size); color: rgb(var(--v-theme-muted)); }
.lz-prio__row--skeleton { flex-direction: column; align-items: flex-start; justify-content: center; gap: .5rem; }
.lz-prio__sk { display: block; block-size: .875rem; border-radius: 6px; background: rgba(var(--v-theme-on-surface), .08); }
.lz-prio__sk--title { inline-size: 40%; }
.lz-prio__sk--detail { inline-size: 60%; }
@media (max-width: 599px) {
  .lz-prio__box { padding-inline: 1rem; }
  .lz-prio__row { gap: .625rem; }
  .lz-prio__action { padding-inline: 10px; }
}
</style>
