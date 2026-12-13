// ADR-967.10 (LC-3) — animated counters of the Command Center : every number of a metric value (scalar value, amount
// per currency) moves from its previous to its new value with requestAnimationFrame (ease-out, ~1 s). The real value is
// never altered : at the end of the tween the displayed value IS the API value. `prefers-reduced-motion: reduce` →
// no tween, the new value is shown at once. A hidden page does not animate (rAF is paused by the browser).
import { onBeforeUnmount, ref, watch } from 'vue'

const DURATION = 1000

const reduced = () => typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

const ease = x => 1 - (1 - x) ** 3

const numbersOf = v => {
  const out = {}
  if (typeof v?.value === 'number')
    out.value = v.value
  for (const [c, n] of Object.entries(v?.by_currency || {})) {
    if (typeof n === 'number')
      out[`cur:${c}`] = n
  }

  return out
}

/**
 * @param {import('vue').Ref<object[]>} metrics  the API value objects
 * @returns {{ shown: import('vue').Ref<Record<string, object>>, moving: import('vue').Ref<Set<string>> }}
 */
export function useAnimatedValues(metrics, enabled = { value: true }) { // ADR-967.12 : `enabled` false = the screen's animations are off
  const shown = ref({}) // key → value object with tweened numbers
  const moving = ref(new Set()) // keys whose value just changed (for a visual pulse)
  let frame = null
  const tweens = new Map() // key → { from, to, start, target }

  const step = t => {
    const next = { ...shown.value }
    for (const [key, tw] of tweens) {
      const k = Math.min(1, (t - tw.start) / DURATION)
      const e = ease(k)
      const v = { ...tw.target }
      if ('value' in tw.to)
        v.value = k >= 1 ? tw.to.value : tw.from.value + (tw.to.value - tw.from.value) * e
      if (tw.target.by_currency) {
        v.by_currency = { ...tw.target.by_currency }
        for (const c of Object.keys(tw.target.by_currency)) {
          const id = `cur:${c}`
          if (id in tw.to && id in tw.from)
            v.by_currency[c] = k >= 1 ? tw.to[id] : Math.round(tw.from[id] + (tw.to[id] - tw.from[id]) * e)
        }
      }
      if (k < 1 && typeof v.value === 'number' && Number.isInteger(tw.to.value))
        v.value = Math.round(v.value)
      next[key] = v
      if (k >= 1) {
        tweens.delete(key)
        moving.value.delete(key)
      }
    }
    shown.value = next
    frame = tweens.size ? requestAnimationFrame(step) : null
    if (!tweens.size)
      moving.value = new Set(moving.value)
  }

  watch(metrics, list => {
    const next = { ...shown.value }
    const present = new Set()
    const now = performance.now()
    for (const m of list || []) {
      present.add(m.key)

      const before = shown.value[m.key]
      const from = numbersOf(before)
      const to = numbersOf(m)
      const changed = before && JSON.stringify(from) !== JSON.stringify(to)
      if (!changed || reduced() || !enabled.value || document.visibilityState !== 'visible') {
        tweens.delete(m.key)
        next[m.key] = m
        if (changed && !reduced() && enabled.value)
          moving.value.add(m.key)
        continue
      }

      // only numbers present on both sides move ; a new currency or a changed shape is shown at once
      const fromShared = {}
      for (const id of Object.keys(to)) {
        if (id in from)
          fromShared[id] = from[id]
      }
      tweens.set(m.key, { from: { ...to, ...fromShared }, to, start: now, target: m })
      moving.value.add(m.key)
      next[m.key] = { ...m, value: 'value' in fromShared ? fromShared.value : m.value, by_currency: m.by_currency ? Object.fromEntries(Object.entries(m.by_currency).map(([c, n]) => [c, before.by_currency?.[c] ?? n])) : m.by_currency }
    }
    for (const k of Object.keys(next)) {
      if (!present.has(k))
        delete next[k] // withdrawn : gone at once
    }
    shown.value = next
    moving.value = new Set(moving.value)
    if (tweens.size && frame === null)
      frame = requestAnimationFrame(step)
  }, { immediate: true, deep: true })

  onBeforeUnmount(() => {
    if (frame !== null)
      cancelAnimationFrame(frame)
  })

  return { shown, moving }
}
