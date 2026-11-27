<script setup>
// ADR-869 — « À valider »: count of the user's own inbox (scoped server-side: decision right + perimeter),
// refreshed live (leave / timesheet / shift_swap / amendment events). Never a company-wide counter.
import KpiShell from './_KpiShell.vue'
import { useDecisionsStore } from '@/core/stores/decisions'
import { useAuthStore } from '@/core/stores/auth'

defineProps({ data: { type: Object, default: null }, loading: { type: Boolean, default: false }, viewport: { type: Object, default: () => ({}) } })

const { t } = useI18n()
// ADR-912 (U1) — the same store as the menu badge and « À décider » (one source, live-refreshed there)
const decisions = useDecisionsStore()
onMounted(() => decisions.ensure(useAuthStore().currentCompanyId))
const counts = computed(() => (decisions.state === 'ready' ? decisions.counts : null))
const busy = computed(() => decisions.state === 'loading' || decisions.state === 'idle')
const failed = computed(() => decisions.state === 'error')
const load = () => decisions.load()
const total = computed(() => (counts.value ? decisions.total : null))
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
