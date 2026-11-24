import { useWorldStore } from '@/core/stores/world'
import { getI18n } from '@/plugins/i18n'

/**
 * ADR-823 — locale used to format dates : the market locale (fr-FR, en-GB…) gives the regional conventions,
 * but the LANGUAGE follows the interface. A user who chose English in a French company reads « Nov 18, 2026 »,
 * not « 18 nov. 2026 ». Same i18n source as the rest of the interface (no third localisation logic).
 */
export function displayLocale() {
  const world = useWorldStore()
  const market = world.locale || 'en-US'
  let ui = null
  try { ui = String(getI18n().global.locale.value || '').slice(0, 2) }
  catch { ui = null }
  if (!ui || market.toLowerCase().startsWith(ui))
    return market
  const region = market.split('-')[1]

  return region ? `${ui}-${region}` : ui
}

/**
 * Format an ISO date string to a human-readable date/time string.
 * Defaults are read from the world store (platform-wide settings).
 *
 * @param {string} isoString - ISO 8601 date string
 * @param {object} options
 * @param {string} options.locale - BCP 47 locale tag (falls back to world store)
 * @param {string} options.timeZone - IANA timezone (falls back to world store)
 * @returns {string} Formatted date string (e.g. "Feb 21, 2026, 3:30 PM")
 */
export function formatDateTime(isoString, { locale, timeZone } = {}) {
  if (!isoString) return ''

  const world = useWorldStore()

  return new Intl.DateTimeFormat(locale || displayLocale(), {
    timeZone: timeZone || world.timezone,
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(new Date(isoString))
}

/**
 * Format an ISO date string to a date-only string (no time).
 * Defaults are read from the world store (platform-wide settings).
 *
 * @param {string} isoString - ISO 8601 date string
 * @param {object} options
 * @param {string} options.locale - BCP 47 locale tag (falls back to world store)
 * @param {string} options.timeZone - IANA timezone (falls back to world store)
 * @returns {string} Formatted date string (e.g. "Feb 21, 2026")
 */
export function formatDate(isoString, { locale, timeZone } = {}) {
  if (!isoString) return ''

  const world = useWorldStore()

  return new Intl.DateTimeFormat(locale || displayLocale(), {
    timeZone: timeZone || world.timezone,
    dateStyle: 'medium',
  }).format(new Date(isoString))
}

/**
 * ADR-893 — LOCAL calendar day of a Date as 'YYYY-MM-DD' (default : today). Never `d.toISOString().slice(0, 10)` on a
 * local date : it is the UTC day, i.e. the previous day east of UTC for a local midnight (the planning week was shifted
 * by one day in France) and the wrong « today » between 00:00 and 01:00/02:00.
 */
export function localIsoDate(d = new Date()) {
  const x = d instanceof Date ? d : new Date(d)

  return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`
}

/*
 * P0 présence — THE two time renderings of Workforce (ADR-893 convention, now applied on every screen) :
 *  - a SHIFT time is the wall clock of the place of work, stored and served without offset (« 2026-11-24T09:00:00 ») :
 *    shown as is, never converted by the browser (`wallHm`) ;
 *  - a PUNCH is a real instant (UTC) : shown in the zone of the PLACE OF WORK (`instantHm(iso, zone)`), not the browser's,
 *    so a manager in Casablanca and one in Paris read the same 10:20 for the same punch of a Paris site.
 * `zoneHint(zone)` returns the zone's short name only when the browser's zone differs (say it, don't convert).
 */
export function wallHm(wall) {
  const m = String(wall || '').match(/(?:T|\s|^)(\d{2}):(\d{2})/)

  return m ? `${m[1]}:${m[2]}` : ''
}

export function browserZone() {
  try { return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC' }
  catch { return 'UTC' }
}

/** Zone of the place of work when none is given : the company's market zone (world store, applied on company switch). */
export function workplaceZone(timeZone) {
  if (timeZone) return timeZone
  try { return useWorldStore().timezone || browserZone() }
  catch { return browserZone() }
}

export function instantHm(iso, timeZone) {
  if (!iso) return ''
  try {
    return new Intl.DateTimeFormat(displayLocale(), { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: workplaceZone(timeZone) }).format(new Date(iso))
  }
  catch { return '' }
}

/** Wall clock 'YYYY-MM-DDTHH:mm:ss' of an instant in a zone (to place an instant on a wall-clock axis). */
export function wallOf(iso, timeZone) {
  if (!iso) return ''
  try {
    const p = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone: workplaceZone(timeZone) })
      .formatToParts(new Date(iso)).map(x => [x.type, x.value]))

    return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}:${p.second}`
  }
  catch { return '' }
}

export function zoneHint(timeZone) {
  const zone = workplaceZone(timeZone)
  if (!zone || zone === browserZone()) return ''
  const city = String(zone).split('/').pop().replace(/_/g, ' ')

  return city
}

/**
 * P0 présence — wall clock 'YYYY-MM-DDTHH:mm[:ss]' of a zone → ISO instant with offset (for forms that edit a punch
 * in the workplace time : the server stores what is sent, an instant, whatever the browser zone). Two passes cover a
 * daylight-saving change ; a non-existent local time (spring gap) resolves forward, as the server does.
 */
export function instantFromWall(wall, timeZone) {
  const m = String(wall || '').match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/)
  if (!m) return null
  const asUtc = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0))
  const offsetAt = ts => {
    const w = wallOf(new Date(ts).toISOString(), timeZone).match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})/)

    return Date.UTC(+w[1], +w[2] - 1, +w[3], +w[4], +w[5], +w[6]) - ts
  }
  let ts = asUtc - offsetAt(asUtc)
  ts = asUtc - offsetAt(ts)

  return new Date(ts).toISOString()
}
