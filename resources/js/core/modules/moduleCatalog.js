// R2.4 LEEZR ONE — Catalogue (« Découvrir ») and « Mes modules » : pure rules over the ONE payload of GET /modules
// (ModuleCatalogReadModel). No price is computed here : amounts come from the server's `list_price` (ModuleQuoteCalculator),
// the exact charge from the quote. Contract : docs/bmad/product-completion/R2-leezr-one/R2.4/FRAMING.md + DECISIONS.md.

export const DOMAINS = ['hr', 'time', 'compliance', 'logistics', 'recruitment', 'finance']
export const PAGE_STEP = 6

const TO_CONFIGURE = ['to_configure', 'needs_review']

const isToConfigure = m => !!m?.is_active && TO_CONFIGURE.includes(m?.setup_status)
const isUnavailable = m => !m?.is_active && (m?.display_state === 'market_not_ready' || m?.activation_state === 'market_not_ready')

/** Commercial availability of an offer : included | option | upgrade | quote | null (never read from is_entitled). */
export function availability(m) {
  if (!m) return null
  if (m.is_included || m.display_state === 'included') return 'included'
  if (m.display_state === 'locked_plan') return 'upgrade'
  if (m.display_state === 'contact_sales') return 'quote'
  if (m.is_subscribed) return 'option'
  if (['available', 'locked_addon', 'active'].includes(m.display_state) && m.purchasable && m.list_price) return 'option'

  return null
}

/** The server price parts, or null : never derived from addon_pricing, never « 0 » for an undetermined price. */
export function priceParts(m) {
  const p = m?.list_price
  if (!m?.purchasable || !p || !p.currency || !Number.isFinite(p.amount_cents)) return null
  if (p.model === 'per_seat') {
    if (!Number.isFinite(p.unit_cents)) return null

    return { cents: p.unit_cents, currency: p.currency, unit: 'seat_month', included: p.included ?? 0, monthlyCents: p.amount_cents }
  }
  if (p.amount_cents <= 0) return null

  return { cents: p.amount_cents, currency: p.currency, unit: 'month', included: null, monthlyCents: p.amount_cents }
}

export function formatAmount(cents, currency, locale) {
  return new Intl.NumberFormat(locale, { style: 'currency', currency, minimumFractionDigits: 2 }).format(cents / 100)
}

/** The formatted server amount (per month, or per collaborator above the included ones), or null. */
export function priceLabel(m, locale) {
  const parts = priceParts(m)

  return parts ? formatAmount(parts.cents, parts.currency, locale) : null
}

/** A contracted (historical) price is shown as such, never recomputed. */
export function contractedLabel(m, locale, currency) {
  if (!m?.is_subscribed || m.contracted_amount_cents == null || !currency) return null

  return formatAmount(m.contracted_amount_cents, currency, locale)
}

const isPaid = m => {
  const p = m?.list_price

  return !!p && (p.model === 'per_seat' || p.amount_cents > 0)
}

const allowed = (key, ok, reason) => (ok ? { key, disabled: false } : { key, disabled: true, reason })

/**
 * One primary action per module and per viewer (D-5 : consult ≠ configure ≠ spend). Null : no action at all
 * (non purchasable, upcoming, no commercial right).
 */
export function primaryAction(m, can) {
  const modules = can('modules.manage')
  const billing = can('billing.manage')
  if (!m || m.upcoming || (!modules && !billing)) return null

  if (m.lifecycle) return allowed('cancel_schedule', modules, 'modules_permission_required')
  if (m.is_active) {
    if (isToConfigure(m)) return allowed('configure', modules, 'modules_permission_required')

    return { key: 'open', disabled: false }
  }
  if (isUnavailable(m)) return { key: 'details', disabled: false }
  if (m.display_state === 'locked_plan') return allowed('upgrade', billing, 'billing_permission_required')
  if (m.display_state === 'contact_sales') return { key: 'request', disabled: false }

  const free = m.reactivatable || m.is_included || m.display_state === 'included'
  if (free) return allowed('activate', modules, 'modules_permission_required')

  // an entitled module (`available` : a right already held — historical grant, dev entitlement) is put in service by the
  // activation engine without a sale ; a module still to BUY needs the server's purchasability (never a preview)
  const entitled = m.display_state === 'available' && m.commercial_status !== 'preview'
  if (!entitled && !m.purchasable) return null
  if (!modules) return allowed('activate', false, 'modules_permission_required')
  if (isPaid(m) && !billing) return allowed('activate', false, 'billing_permission_required')

  return { key: 'activate', disabled: false }
}

/** Domain chips with their counts, in the closed order, on the SAME list the rows come from. */
export function domainFacets(rows) {
  return DOMAINS.map(key => ({ key, count: rows.filter(r => r.domain === key).length })).filter(f => f.count > 0)
}

const AVAILABILITY_RANK = { included: 0, option: 1, upgrade: 2, quote: 3 }
const byName = (a, b) => String(a.name || a.key).localeCompare(String(b.name || b.key))

/** recommended (default) | name | price — price on the server amount, rows without a comparable price last. */
export function sortModules(rows, mode = 'recommended') {
  const list = [...rows]
  if (mode === 'name') return list.sort(byName)
  if (mode === 'price') {
    const cents = r => {
      const p = r.list_price

      return p && p.model !== 'per_seat' && p.amount_cents > 0 && r.purchasable ? p.amount_cents : null
    }

    return list.sort((a, b) => {
      const ca = cents(a)
      const cb = cents(b)
      if (ca === null && cb === null) return byName(a, b)
      if (ca === null) return 1
      if (cb === null) return -1

      return ca - cb || byName(a, b)
    })
  }

  return list.sort((a, b) => Number(!!b.recommended_for_jobdomain) - Number(!!a.recommended_for_jobdomain)
    || (AVAILABILITY_RANK[availability(a)] ?? 9) - (AVAILABILITY_RANK[availability(b)] ?? 9)
    || byName(a, b))
}

/** « Afficher 6 solutions de plus » : `pages` pages of PAGE_STEP rows. */
export function paginate(rows, pages = 1, step = PAGE_STEP) {
  const visible = rows.slice(0, Math.max(1, pages) * step)

  return { visible, shown: visible.length, total: rows.length, more: visible.length < rows.length }
}

/** Mes modules : the four operational dimensions, summing to the row count (one projection). */
export function mineCounters(rows) {
  const c = { in_service: 0, to_configure: 0, unavailable: 0, not_activated: 0, total: rows.length }
  for (const r of rows) {
    if (isToConfigure(r)) c.to_configure++
    else if (r.is_active) c.in_service++
    else if (isUnavailable(r)) c.unavailable++
    else c.not_activated++
  }

  return c
}

/** The operational state of a row (État column) : in_service | to_configure | unavailable | null (not activated). */
export function operationalState(m) {
  if (isToConfigure(m)) return 'to_configure'
  if (m?.is_active) return 'in_service'
  if (isUnavailable(m)) return 'unavailable'

  return null
}

/** Rows of « Mes modules » : the offers this company has (in service, included, subscribed, held, archived, scheduled). */
export function mineRows(modules) {
  return (modules || []).filter(m => m.type !== 'core' && (m.is_active || m.is_included || m.is_subscribed || m.reactivatable
    || m.lifecycle || m.lifecycle_state === 'archived'))
}

/** Rows of « Découvrir » : the offers not in service yet that this company may be shown. */
export function catalogueRows(modules) {
  return (modules || []).filter(m => m.type !== 'core' && !m.is_active && (m.presentable !== false || m.reactivatable))
}

/** « Alimente » : only REAL relations — the active modules that require this one (ChatGPT Q6). */
export function feeds(m, modules) {
  return (modules || []).filter(r => r.is_active && r.key !== m.key && (r.requires || []).includes(m.key))
}

/**
 * The recommendation of the banner (ChatGPT Q5) : a module really available to this company (not active, activatable or
 * included, every requirement in service), relevant to its trade (`recommended_for_jobdomain`) or tied to what already runs
 * (an active requirement). Ranked trade first, then dependency strength, included before paid. None → no banner.
 */
export function recommendation(modules, can) {
  const list = modules || []
  const active = new Set(list.filter(m => m.is_active).map(m => m.key))

  const candidates = list.filter(m => {
    if (m.type === 'core' || m.is_active || m.upcoming) return false
    if (!['included', 'option'].includes(availability(m))) return false
    const req = m.requires || []
    if (!req.every(k => active.has(k))) return false
    if (!m.recommended_for_jobdomain && !req.length) return false
    const action = primaryAction(m, can)

    return !!action
  })

  if (!candidates.length) return null
  const strength = m => (m.requires || []).length

  const [module] = candidates.sort((a, b) => Number(!!b.recommended_for_jobdomain) - Number(!!a.recommended_for_jobdomain)
    || strength(b) - strength(a)
    || (AVAILABILITY_RANK[availability(a)] ?? 9) - (AVAILABILITY_RANK[availability(b)] ?? 9)
    || byName(a, b))

  const requires = list.filter(m => (module.requires || []).includes(m.key))

  const others = list.filter(m => m.is_active && m.type !== 'core' && !(module.requires || []).includes(m.key))
    .sort(byName)

  return { module, hub: [...requires, ...others].slice(0, 3) }
}

/** The « Modules » entry indicator (D-3) : only for modules.manage, only when a module in service waits for configuration. */
export function navIndicator(rows, can) {
  if (!can('modules.manage')) return null
  const count = (rows || []).filter(isToConfigure).length

  return count ? { count, labelKey: 'modules.nav.to_configure' } : null
}
