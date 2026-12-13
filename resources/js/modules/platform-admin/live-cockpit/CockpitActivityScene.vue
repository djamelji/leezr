<script setup>
/**
 * Mission 2 — scene 03 « Activité de la plateforme », reproduced from the owner's mock-up (reference-maquette, render(2)) :
 * the muted label, the monumental count of registered users (rising by the mock-up's 75 over 1.1 s), « UTILISATEURS
 * INSCRITS » in violet, rounded violet bars rising one after the other, and the hours scale in the status style with,
 * in green, the accounts recently active.
 * Each bar is ONE HOUR of successful sign-ins (users.logins_hourly_24h — connections, never distinct people) ; an hour
 * the history does not cover has no bar (never a zero passed off as measured). The recently active accounts are said
 * as what they are (a session used in the last 5 minutes), never a certain human presence ; a WebSocket is never a person.
 * Accessible : the hours exist as a visually hidden table.
 */
const props = defineProps({
  hourly: { type: Object, required: true }, // { key, unit: 'series', value: { labels: ['YYYY-MM-DDTHH:00', …], series: [n | null, …] } }
  hero: { type: Object, default: null }, // registered users (a count) or null
  active: { type: Object, default: null }, // recently active accounts (a count) or null
  animate: { type: Boolean, default: true },
})

const { t, locale } = useI18n()
const nf = computed(() => new Intl.NumberFormat(locale.value))

const series = computed(() => props.hourly.value?.series || [])
const labels = computed(() => props.hourly.value?.labels || [])
const peak = computed(() => Math.max(1, ...series.value.filter(v => typeof v === 'number')))
const bars = computed(() => series.value.map((v, i) => ({ i, measured: typeof v === 'number', h: typeof v === 'number' ? (v / peak.value) * 100 : 0, v, at: labels.value[i] })))

const hourOf = l => String(l || '').match(/T(\d{2}):/)?.[1] ?? null
const first = computed(() => hourOf(labels.value[0]) === null ? '' : `${hourOf(labels.value[0])}:00`)
const last = computed(() => hourOf(labels.value.at(-1)) === null ? '' : `${hourOf(labels.value.at(-1))}:59`)

// the hero rises to its real value (the mock-up's count(users - 75 → users), 1.1 s, cubic ease-out)
const rise = ref(1)
let frame = null

onMounted(() => {
  if (!props.hero || !props.animate || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches)
    return
  const t0 = performance.now()

  const step = now => {
    const p = Math.min(1, (now - t0) / 1100)

    rise.value = p >= 1 ? 1 : 1 - (1 - p) ** 3
    frame = p < 1 ? requestAnimationFrame(step) : null
  }

  rise.value = 0
  frame = requestAnimationFrame(step)
})
onBeforeUnmount(() => { if (frame !== null) cancelAnimationFrame(frame) })

const heroValue = computed(() => {
  if (!props.hero)
    return ''
  const to = props.hero.value
  const from = Math.max(0, to - 75)

  return nf.value.format(Math.round(from + (to - from) * rise.value))
})
</script>

<template>
  <article
    class="scene activity"
    data-test="cockpit-activity"
    :aria-label="t('liveCockpit.command.activity.title')"
  >
    <div class="muted">
      {{ t('liveCockpit.command.activity.title') }} · {{ t('liveCockpit.command.activity.bars') }}
    </div>
    <template v-if="hero">
      <div
        class="hero"
        data-test="cockpit-activity-users"
      >
        {{ heroValue }}
      </div>
      <div
        class="purple small"
        style="text-transform: uppercase;"
      >
        {{ t('liveCockpit.command.activity.registered') }}
      </div>
    </template>
    <div
      class="bars"
      aria-hidden="true"
    >
      <i
        v-for="b in bars"
        :key="b.i"
        :class="{ 'bar--zero': b.measured && b.v === 0 }"
        :style="{ height: `${b.h}%`, '--i': b.i, visibility: b.measured ? undefined : 'hidden' }"
      />
    </div>
    <div
      class="status"
      :style="{ marginTop: 'calc(7 * var(--u))' }"
    >
      <span>{{ first }}</span>
      <span
        v-if="active"
        class="green"
        data-test="cockpit-activity-active"
      >● {{ t('liveCockpit.command.activity.active', { n: nf.format(active.value) }, active.value) }}</span>
      <span>{{ last }}</span>
    </div>

    <table class="sr-only">
      <caption>{{ t('liveCockpit.command.activity.bars') }}</caption>
      <tbody>
        <tr
          v-for="b in bars"
          :key="b.i"
        >
          <th scope="row">
            {{ b.at }}
          </th>
          <td>{{ b.measured ? nf.format(b.v) : t('liveCockpit.value.unavailable') }}</td>
        </tr>
      </tbody>
    </table>
  </article>
</template>
