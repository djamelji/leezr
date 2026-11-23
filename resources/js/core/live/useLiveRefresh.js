// ADR-878 — one line to keep a screen alive: re-runs `refresh` (debounced) when an event whose type starts with one of
// `prefixes` reaches this user (the server already filtered it by rights and perimeter), and after a resync
// (« events missed while offline »). Unsubscribes when the component unmounts. Never a hidden polling loop.
import { onBeforeUnmount } from 'vue'
import { live } from './liveClient'

export function useLiveRefresh(prefixes, refresh, { delay = 400, filter = null } = {}) {
  let timer = null
  const run = evt => {
    if (filter && evt && !filter(evt)) return
    clearTimeout(timer)
    timer = setTimeout(() => { try { refresh(evt) } catch { /* the next event or resync retries */ } }, delay)
  }
  const offs = [...prefixes, 'live.resync_required'].map(p => live.on(p, run))
  onBeforeUnmount(() => { offs.forEach(o => o()); clearTimeout(timer) })
}
