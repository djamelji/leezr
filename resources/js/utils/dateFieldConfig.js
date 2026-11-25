// C3.1-UX (ADR-907) — one configuration for every date field built on the Vuexy flatpickr picker (@core untouched).
// Data stays ISO (dateFormat) ; what the person sees and types is a readable, localised format (altInput / altFormat) ;
// keyboard entry is allowed ; the calendar speaks the person's language and starts on Monday ; min / max bound it.
// Pure : no Vue, no DOM — unit-tested in tests/js/date-field-config.test.mjs.

export const DATA_FORMAT = { date: 'Y-m-d', datetime: 'Y-m-d H:i', month: 'Y-m' }
const READABLE = { date: 'd/m/Y', datetime: 'd/m/Y H:i', month: 'm/Y' }
const ARIA = { fr: 'j F Y', ar: 'j F Y', en: 'F j, Y' }

/**
 * @param {object} o
 * @param {'date'|'datetime'|'month'} [o.mode]
 * @param {string} [o.lang]      short UI language (fr, en, ar…)
 * @param {object} [o.l10n]      flatpickr locale object for that language (null → English)
 * @param {string} [o.min]       ISO lower bound (inclusive)
 * @param {string} [o.max]       ISO upper bound (inclusive)
 * @param {object} [o.extra]     screen-specific flatpickr options, applied last
 */
export function dateFieldConfig({ mode = 'date', lang = 'fr', l10n = null, min = null, max = null, extra = {} } = {}) {
  const m = DATA_FORMAT[mode] ? mode : 'date'

  return {
    dateFormat: DATA_FORMAT[m],
    altInput: true,
    altFormat: READABLE[m],
    altInputClass: 'flat-picker-custom-style h-100 w-100',
    allowInput: true,
    enableTime: m === 'datetime',
    time_24hr: true,
    ariaDateFormat: ARIA[lang] || ARIA.en,
    // flatpickr's month DROPDOWN is never built in native mobile mode, yet a programmatic date in another year rebuilds
    // it (buildMonthSwitch) → « Cannot set properties of undefined (tabIndex) » and the field stays empty on phones
    monthSelectorType: 'static',
    locale: { ...(l10n || {}), firstDayOfWeek: 1 },
    ...(min ? { minDate: min } : {}),
    ...(max ? { maxDate: max } : {}),
    ...extra,
  }
}

/** ISO comparison that ignores the time part when one side has none (« 2026-12-01 » vs « 2026-12-01 08:00 »). */
export function isoDateBefore(a, b) {
  if (!a || !b)
    return false
  const n = Math.min(a.length, b.length)

  return a.slice(0, n) < b.slice(0, n)
}

/** First and last day (ISO) of the period that follows `lastEnd` (whole month), or of the current month. */
export function nextMonthlyPeriod(lastEnd, today = new Date()) {
  const pad = v => String(v).padStart(2, '0')
  let y, mo
  if (lastEnd && /^\d{4}-\d{2}-\d{2}/.test(lastEnd)) {
    const [Y, M, D] = lastEnd.slice(0, 10).split('-').map(Number)
    const next = new Date(Date.UTC(Y, M - 1, D + 1))
    y = next.getUTCFullYear(); mo = next.getUTCMonth() + 1
    if (next.getUTCDate() !== 1) // the last period did not end on a month end : start the day after, end on that month's end
      return { start: `${y}-${pad(mo)}-${pad(next.getUTCDate())}`, end: `${y}-${pad(mo)}-${pad(new Date(Date.UTC(y, mo, 0)).getUTCDate())}` }
  }
  else {
    y = today.getFullYear(); mo = today.getMonth() + 1
  }

  return { start: `${y}-${pad(mo)}-01`, end: `${y}-${pad(mo)}-${pad(new Date(Date.UTC(y, mo, 0)).getUTCDate())}` }
}
