<script setup>
/**
 * ADR-967.8 (LC-1.2) — what a device paired for the Live Cockpit shows : its granted metrics, read every 30 s while
 * the page is visible (polling until LC-2 : never called « live »), through the same cache as Platform › Indicators.
 * Rendered by the generic device shell, which owns authentication, heartbeat and wake lock ; this view only asks
 * `request(path)` (bearer, refresh and re-pairing handled by the shell — null when the shell took over).
 * Values live in memory only. 403 / 503 (other application, module off) empty the screen ; a lost connection keeps
 * the last authorised values, marked « not refreshed » ; unmounting (re-pairing, refusal) drops them.
 */
import CockpitMetricGrid from './CockpitMetricGrid.vue'
import { useCockpitFormat } from './useCockpitFormat'

const props = defineProps({
  request: { type: Function, required: true },
  connection: { type: String, required: true }, // connected | interrupted
  configVersion: { type: Number, default: null },
  now: { type: Number, required: true },
})

const { t } = useI18n()
const { ago } = useCockpitFormat()

const POLL_MS = 30000
const metrics = ref([])
const contentState = ref('loading') // loading | ready | empty | unavailable | error
const contentAt = ref(null)
let timer = null
let gone = false

const next = () => {
  clearTimeout(timer)
  if (!gone)
    timer = setTimeout(load, POLL_MS)
}

const load = async () => {
  if (gone)
    return
  if (document.visibilityState !== 'visible')
    return next() // hidden : no request, the screen is off anyway
  try {
    const r = await props.request('/cockpit/metrics')
    if (!r || gone) // the shell is re-pairing : this view is about to go
      return
    if (r.status === 403 || r.status === 503) { // not this application any more, or the module is off : nothing shown
      metrics.value = []
      contentState.value = 'unavailable'
    }
    else if (r.status !== 200) {
      contentState.value = metrics.value.length ? 'ready' : 'error'
    }
    else {
      metrics.value = r.data.metrics || []
      contentAt.value = Date.now()
      contentState.value = metrics.value.length ? 'ready' : 'empty'
    }
  }
  catch {
    // network : keep the last authorised values (shown as not refreshed while the connection is interrupted)
  }
  next()
}

const onVisible = () => {
  if (document.visibilityState === 'visible' && props.connection === 'connected')
    load()
}

// the operator changed the content (config version) or the connection came back : read again at once
watch(() => props.configVersion, (v, old) => { if (old !== undefined && v !== old) load() })
watch(() => props.connection, (v, old) => { if (v === 'connected' && old === 'interrupted') load() })

onMounted(() => {
  document.addEventListener('visibilitychange', onVisible)
  load()
})
onBeforeUnmount(() => {
  gone = true
  clearTimeout(timer)
  document.removeEventListener('visibilitychange', onVisible)
  metrics.value = []
})

const stale = computed(() => props.connection === 'interrupted')
</script>

<template>
  <section data-test="cockpit-display">
    <p
      class="text-body-2 text-medium-emphasis mb-4"
      data-test="display-refresh"
    >
      {{ stale ? t('devices.display.notRefreshed') : contentAt ? t('devices.display.refreshedAgo', { ago: ago(new Date(contentAt).toISOString(), now) }) : t('devices.display.state.connected') }}
    </p>

    <VAlert
      v-if="stale && metrics.length"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="display-stale"
    >
      {{ t('devices.display.staleBanner') }}
    </VAlert>

    <CockpitMetricGrid
      v-if="metrics.length"
      :metrics="metrics"
      :stale="stale"
    />
    <VProgressLinear
      v-else-if="contentState === 'loading'"
      indeterminate
    />
    <VAlert
      v-else-if="['empty', 'unavailable', 'error'].includes(contentState)"
      :type="contentState === 'empty' ? 'info' : 'warning'"
      variant="tonal"
      :data-test="`display-content-${contentState}`"
    >
      {{ t(`devices.display.content${contentState.charAt(0).toUpperCase()}${contentState.slice(1)}`) }}
    </VAlert>
  </section>
</template>
