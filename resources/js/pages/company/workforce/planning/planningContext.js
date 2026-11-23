// ADR-893 (Lot 3) — shared context of the Planning page : the page owns the state (store, filters, drag, undo, selection)
// and provides it once ; its sub-components inject it. Refs stay refs (templates unwrap them).
import { inject } from 'vue'

export const PLANNING_CTX = Symbol('planning')

export function usePlanningCtx() {
  const ctx = inject(PLANNING_CTX, null)
  if (!ctx) throw new Error('usePlanningCtx() used outside the Planning page')

  return ctx
}
