// P3-b — the read-only consultation of an archived module's history. A page declares `meta.moduleHistory: true` (its
// reads are declared historical on the server, module.history) ; it then opens for an archived module, read-only.
// The server stays the authority : every write is refused there (403) ; this only keeps write controls out of sight.
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useModuleStore } from '@/core/stores/module'

/** this route is the read-only history of its (deactivated) module */
export const isHistoryReadOnly = route => {
  const meta = route?.meta || {}
  if (!meta.moduleHistory || !meta.module) return false

  return !useModuleStore().isActive(meta.module)
}

export function useModuleHistory() {
  const route = useRoute()
  const readOnly = computed(() => isHistoryReadOnly(route))

  return { readOnly }
}
