<script setup>
// ADR-869 — « À valider »: count of the user's own inbox (scoped server-side: decision right + perimeter),
// refreshed live (leave / timesheet / shift_swap / amendment events). Never a company-wide counter.
import KpiShell from './_KpiShell.vue'
import { live } from '@/core/live/liveClient'
import { $api } from '@/utils/api'

defineProps({ data: { type: Object, default: null }, loading: { type: Boolean, default: false }, viewport: { type: Object, default: () => ({}) } })

const { t } = useI18n()
const counts = ref(null)
const busy = ref(true)
const failed = ref(false)

async function load() {
  try { counts.value = (await $api('/workforce/requests')).counts || {}; failed.value = false }
  catch { failed.value = true }
  finally { busy.value = false }
}

onMounted(load)
let timer = null
const offs = ['time.day', 'leave', 'timesheet', 'shift_swap', 'contract.amendment', 'live.resync_required']
  .map(p => live.on(p, () => { clearTimeout(timer); timer = setTimeout(load, 400) }))
onBeforeUnmount(() => { offs.forEach(o => o()); clearTimeout(timer) })

const total = computed(() => (counts.value ? Object.values(counts.value).reduce((a, b) => a + b, 0) : null))
const breakdown = computed(() => Object.entries(counts.value || {}).map(([k, v]) => ({ label: t(`requests.types.${k}`), value: v })))
</script>

<template>
  <KpiShell
    icon="tabler-inbox"
    :color="total > 0 ? 'warning' : 'success'"
    :label="t('requests.widget.label')"
    :value="total"
    :caption="total ? t('requests.widget.caption', { n: total }) : t('requests.widget.none')"
    :breakdown="breakdown"
    :loading="busy"
    :error="failed"
    :to="{ name: 'company-workforce-requests' }"
    :link-label="t('requests.widget.open')"
  />
</template>
