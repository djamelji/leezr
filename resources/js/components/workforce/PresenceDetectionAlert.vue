<script setup>
// G.1 (ADR-909) — ONE warning, wherever automatic absences matter (cockpit, Temps & pointages, Absences) : the presence
// detection (late arrival, absence not seen) only works while it REALLY runs. Read only ; no green light without proof.
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'
import { useModuleStore } from '@/core/stores/module'

const { t } = useI18n()
const { can } = useCan()
const modules = useModuleStore()
const detection = ref(null)
// only the people who act on presence see it — the same rights as the endpoint (never a 403 for an employee)
const RIGHTS = ['workforce.time_manage', 'workforce.timesheet_approve', 'workforce.timesheet_approve_team', 'workforce.presence_qualify']
onMounted(async () => {
  if (!RIGHTS.some(r => can(r))) return
  // ADR-962.8 (H3) — the endpoint lives in the Planning feature : without it, no call (it answered 403 to an owner)
  if (!modules.isActive('workforce_planning')) return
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
