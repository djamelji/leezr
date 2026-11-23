<script setup>
// ADR-868 — honest synchronisation indicator (docs/bmad/leezr-workforce-6/23 §6). Never says "live" unless the
// socket is connected AND the event sequence is intact; polling shows its real age; offline says data may be stale.
import { live } from '@/core/live/liveClient'

const props = defineProps({
  view: { type: String, default: '' }, // presence view key: shows who else is here
})

const { t } = useI18n()
const now = ref(Date.now())
let timer = null
onMounted(() => { timer = setInterval(() => { now.value = Date.now() }, 1000) })
onBeforeUnmount(() => clearInterval(timer))

const ago = computed(() => {
  const s = Math.max(0, Math.round((now.value - (live.state.lastSyncAt || now.value)) / 1000))

  return s < 60 ? t('live.secondsAgo', { n: s }) : t('live.minutesAgo', { n: Math.round(s / 60) })
})

const display = computed(() => ({
  live: { tone: 'success', label: t('live.status.live') },
  syncing: { tone: 'info', label: t('live.status.syncing') },
  degraded: { tone: 'warning', label: t('live.status.degraded', { ago: ago.value }) },
  offline: { tone: 'error', label: t('live.status.offline') },
})[live.state.status] || { tone: 'info', label: t('live.status.syncing') })

const others = computed(() => (props.view ? (live.state.presence[props.view] || []) : []))
</script>

<template>
  <div
    class="app-live d-flex align-center gap-2 flex-wrap"
    role="status"
    aria-live="polite"
    data-test="live-indicator"
    :data-status="live.state.status"
  >
    <span
      class="app-live__dot"
      :class="`app-live__dot--${display.tone}`"
      aria-hidden="true"
    />
    <span
      class="text-body-2 font-weight-medium"
      :class="`text-${display.tone}`"
    >{{ display.label }}</span>
    <template v-if="others.length">
      <span class="text-medium-emphasis">·</span>
      <span
        class="text-body-2"
        data-test="live-presence"
      >{{ t('live.othersHere', { names: others.map(o => o.name).join(', ') }, others.length) }}</span>
    </template>
  </div>
</template>

<style scoped>
.app-live__dot { inline-size: 9px; block-size: 9px; border-radius: 50%; display: inline-block; }
.app-live__dot--success { background: rgb(var(--v-theme-success)); box-shadow: 0 0 0 4px rgba(var(--v-theme-success), .18); }
.app-live__dot--info { background: rgb(var(--v-theme-info)); animation: app-live-pulse 1s infinite; }
.app-live__dot--warning { background: rgb(var(--v-theme-warning)); }
.app-live__dot--error { background: rgb(var(--v-theme-error)); }
@keyframes app-live-pulse { 50% { opacity: .3; } }
@media (prefers-reduced-motion: reduce) { .app-live__dot--info { animation: none; } }
</style>
