/**
 * Mission 2 — immersive Command Center : the celebrations waiting to be staged. The live layer (useCockpitLive) only
 * hands over facts marked `celebrate` — never one caught up after a cut or a resynchronisation. Here :
 *  - no duplicate : a fact id is staged at most once (a fact delivered twice by the socket and the feed is one fact) ;
 *  - bursts are grouped : a fact of the same type as one still WAITING joins it (« +3 clients », the payments of a same
 *    currency summed — never two currencies added together) ;
 *  - bounded : at most MAX scenes wait ; beyond, the oldest waiting ones are dropped (the strip still lists every fact) ;
 *  - purgeable : a scene keeps the indicators its facts concern ; when a permission is withdrawn, `retain` drops every
 *    waiting scene this screen may no longer show (nothing revoked is ever staged later) ;
 *  - details (Mission 2, opt-in) : the trade name / plan the server added for THIS screen ride with a single fact only —
 *    a grouped scene names nobody ; `forgetDetails` strips them from every waiting scene (a capability withdrawn).
 * Pure state machine (tested in tests/js/cockpit-trend.test.mjs) ; the component drives the timing.
 */
export const MAX_WAITING = 4

const amountOf = e => (Number.isInteger(e.payload?.amount_cents) && typeof e.payload?.currency === 'string')
  ? { cents: e.payload.amount_cents, currency: e.payload.currency }
  : null

export function createCelebrationQueue(max = MAX_WAITING) {
  const seen = new Set()
  const waiting = []

  return {
    /** Adds a fact ; returns false when it was a duplicate. */
    push(e) {
      if (!e?.id || seen.has(e.id))
        return false
      seen.add(e.id)
      if (seen.size > 500) // memory stays bounded on a screen running for weeks
        seen.delete(seen.values().next().value)
      const amount = amountOf(e)
      const same = waiting.find(s => s.type === e.type && (!amount || !s.amount || s.amount.currency === amount.currency))
      if (same) {
        same.count += 1
        same.ids.push(e.id)
        delete same.details // several customers : the scene names none
        if (amount && same.amount)
          same.amount = { ...same.amount, cents: same.amount.cents + amount.cents }

        return true
      }
      const details = e.details && typeof e.details === 'object' ? { ...e.details } : null

      waiting.push({ type: e.type, count: 1, ids: [e.id], amount, at: e.occurred_at || null, metrics: Array.isArray(e.metrics) ? [...e.metrics] : [], ...(details ? { details } : {}) })
      while (waiting.length > max)
        waiting.shift()

      return true
    },

    /** Keeps only the waiting scenes `allowed(scene)` accepts ; returns how many were dropped. */
    retain(allowed) {
      const before = waiting.length
      for (let i = waiting.length - 1; i >= 0; i--) {
        if (!allowed(waiting[i]))
          waiting.splice(i, 1)
      }

      return before - waiting.length
    },

    /** Strips the identifying details from every waiting scene ; returns how many carried some. */
    forgetDetails() {
      let n = 0
      for (const s of waiting) {
        if (s.details) {
          delete s.details
          n++
        }
      }

      return n
    },

    /** The next scene to stage, removed from the queue ; null when none waits. */
    next() {
      return waiting.shift() || null
    },

    get size() {
      return waiting.length
    },
  }
}
