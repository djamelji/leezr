// ADR-967.12 (Mission 2, LC-4) — the Command Center settings as the screen reads them (the server normalises ; this
// only fills what an older server would not send) and the night range, computed in its OWN time zone.
export const VIEW_KEYS = ['overview', 'trends', 'commercial', 'finance', 'activity', 'systems']

export const DEFAULT_SETTINGS = Object.freeze({
  display: { order: [], hidden: [] },
  views: { order: VIEW_KEYS, hidden: [] },
  rotation: { enabled: true, seconds: 20 },
  animations: { enabled: true },
  sounds: { enabled: false, volume: 60 },
  night: { enabled: false, start: '22:00', end: '07:00', timezone: 'Europe/Paris', dim: 60, animations: false, sounds: false },
  wake_lock: { enabled: true },
  orientation: { mode: 'auto', rotate: false }, // auto | portrait | landscape ; rotate : quarter turn where no lock (explicit)
  celebrations: { types: ['company_created', 'payment_succeeded', 'subscription_activated'], seconds: 6 }, // staged events, s
  currencies: { selected: [] }, // ISO 4217 codes shown — empty : all ; each currency on its own, never summed
})

export const ORIENTATIONS = ['auto', 'portrait', 'landscape']

export const CELEBRATION_TYPES = ['company_created', 'payment_succeeded', 'subscription_activated']

// the event types each celebration setting stages (as the server names the facts)
export const CELEBRATION_OF = { 'company.created': 'company_created', 'payment.succeeded': 'payment_succeeded', 'subscription.activated': 'subscription_activated', 'trial.converted': 'subscription_activated' }

export function withDefaults(config = {}) {
  const out = {}
  for (const [group, values] of Object.entries(DEFAULT_SETTINGS))
    out[group] = { ...values, ...((config && typeof config[group] === 'object' && config[group]) || {}) }

  return out
}

const minutes = hhmm => {
  const [h, m] = String(hhmm || '').split(':').map(Number)

  return Number.isFinite(h) && Number.isFinite(m) ? h * 60 + m : null
}

/** Minutes since midnight at `now` (ms) in `timeZone` ; null when the zone is unknown to this browser. */
export function minutesIn(now, timeZone) {
  try {
    const parts = new Intl.DateTimeFormat('en-GB', { timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(now)
    const h = Number(parts.find(p => p.type === 'hour')?.value)
    const m = Number(parts.find(p => p.type === 'minute')?.value)

    return h * 60 + m
  }
  catch {
    return null
  }
}

/** Whether `now` falls in the night range [start, end) of `night`, in its time zone ; a range may cross midnight. */
export function isNight(night, now) {
  if (!night?.enabled)
    return false
  const start = minutes(night.start)
  const end = minutes(night.end)
  const at = minutesIn(now, night.timezone)
  if (start === null || end === null || at === null || start === end)
    return false

  return start < end ? at >= start && at < end : at >= start || at < end
}
