<script setup>
// G.1 (ADR-909) — ONE warning, wherever automatic absences matter (cockpit, Temps & pointages, Absences) : the presence
// detection (late arrival, absence not seen) only works while it REALLY runs. Read only ; no green light without proof.
import { $api } from '@/utils/api'

const { t } = useI18n()
const detection = ref(null)
onMounted(async () => {
  try { detection.value = await $api('/workforce/planning/presence-detection/health') }
  catch { detection.value = null }
})
</script>

<template>
  <VAlert
    v-if="detection && detection.status !== 'active'"
    type="warning"
    variant="tonal"
    density="compact"
    class="mb-4"
    data-test="presence-detection-health"
  >
    {{ t(`presenceHealth.${detection.status}`, { minutes: detection.company?.last_run_minutes ?? '—' }) }}
  </VAlert>
</template>
