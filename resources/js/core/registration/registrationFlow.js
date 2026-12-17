// R2.5 LEEZR ONE — the registration flow's pure rules (no Vue, no I/O). Contract : R2.5/FRAMING.md §6 + DECISIONS.md.
// Everything shown comes from what the visitor typed or what the server returned (lookup, preview, plans, estimate) :
// nothing is invented here — no total of « réglages », no NAF label the server did not give, no amount without a
// currency, no client-side « leak » verdict.

/** The steps of the flow : 4 base steps ; the convention step only when the lookup needs a choice, the sub-sector step
 *  only when the chosen convention requires one (validated provisions depend on it). */
export function flowSteps({ lookup = null, scopeProbe = null, conventionId = null } = {}) {
  const scope = !!conventionId && !!scopeProbe?.scope?.required && (scopeProbe?.scope?.options || []).length > 0

  return ['company', ...(lookup?.needs_choice ? ['convention'] : []), ...(scope ? ['scope'] : []), 'prepared', 'account', 'summary']
}

/** « Étape n sur N » for the step at `index` of `steps` (the count follows the dynamic steps). */
export function stepLabel(t, index, steps) {
  return t('register.dossier.stepOf', { n: index + 1, total: steps.length })
}

const REGISTRY = { found: 'found', not_found: 'not_found', unavailable: 'unavailable' }

/** The company file of the rail. The JobDomain is ALWAYS the visitor's choice (the lookup never sets it) ; the SIRET
 *  and NAF say what the official registry returned ; the convention says where the visitor stands. */
export function railFacts({ jobdomain = null, lookup = null, conventionConfirmed = false, conventionChoice = null, siret = '' } = {}) {
  const registry = REGISTRY[lookup?.registry] ?? 'empty'
  const identity = registry === 'found' ? (lookup?.identity ?? null) : null
  const digits = String(identity?.siret || siret || '').replace(/\D/g, '')
  const candidates = lookup?.candidates || []

  let convention = 'pending'
  if (conventionConfirmed)
    convention = 'confirmed'
  else if (lookup?.needs_choice)
    convention = conventionChoice === 'none' ? 'unknown' : 'to_choose'
  else if (lookup?.suggested)
    convention = 'to_confirm'
  else if (lookup)
    convention = 'none'

  const chosen = lookup?.needs_choice
    ? candidates.find(c => String(c.id) === String(conventionChoice)) ?? null
    : candidates.find(c => c.id === lookup?.suggested) ?? null

  return {
    jobdomain: { value: jobdomain, origin: 'user' },
    siret: { status: registry, value: digits || null },
    naf: { code: lookup?.activity_code || null, label: lookup?.activity_label || null }, // Q5 : a label only if the server gives one
    convention: { status: convention, candidate: chosen, count: candidates.length },
    identity,
  }
}

/** The convention choice : every candidate unchecked on arrival, « je ne sais pas » last ; the « best match » tag only
 *  for a convention an establishment of the company declares (never a score invented by the client). */
export function conventionOptions(lookup, choice = null) {
  const declared = new Set(lookup?.establishments || [])

  return [
    ...(lookup?.candidates || []).map(c => ({
      value: String(c.id), label: c.name, idcc: c.idcc ?? null, explanation: c.explanation ?? null,
      checked: choice != null && String(choice) === String(c.id), bestMatch: declared.has(c.name),
    })),
    { value: 'none', label: null, idcc: null, explanation: null, checked: choice === 'none', bestMatch: false },
  ]
}

const workFlagged = work => Object.values(work || {}).some(w => w?.flagged || w?.verified === false)

/** « Ce que Leezr a préparé » : one row per family the preview really holds, its status derived from the preview.
 *  Q4 : per-row status and the server's « à vérifier » count only — never a total of settings. */
export function preparedRows(preview, { contractsIncluded = false } = {}) {
  if (!preview)
    return { rows: [], toVerify: 0 }
  const rows = []
  const functions = preview.functions || []
  const leaves = preview.leave_types || []
  const work = preview.work || {}
  const contracts = preview.contracts || []

  if (functions.length)
    rows.push({ key: 'functions', status: 'ready', count: functions.length, items: functions.map(f => f.title) })
  if (leaves.length)
    rows.push({ key: 'leave_types', status: 'ready', count: leaves.length, items: leaves.map(l => l.label) })
  if (Object.keys(work).length)
    rows.push({ key: 'work', status: workFlagged(work) ? 'to_verify' : 'ready', count: Object.keys(work).length, items: Object.keys(work) })
  if (contracts.length)
    rows.push({ key: 'contracts', status: contractsIncluded ? 'ready' : 'with_option', count: contracts.length, items: contracts })

  return { rows, toVerify: Number(preview.to_verify) || 0 }
}

const intlLocale = locale => {
  const l = String(locale || 'fr').slice(0, 2)

  return l === 'ar' ? 'ar-u-nu-latn' : l // amounts keep Latin digits (read LTR inside an RTL page)
}

/** A server amount in the server's currency ; nothing to show (null) when the amount or the currency is missing. */
export function amountLabel(amount, locale) {
  if (!amount || typeof amount.amount_cents !== 'number' || !Number.isFinite(amount.amount_cents) || !amount.currency)
    return null

  return new Intl.NumberFormat(intlLocale(locale), { style: 'currency', currency: amount.currency }).format(amount.amount_cents / 100)
}

/** The password checklist mirrors the server's PasswordPolicy (min 8, mixed case, digit, symbol). The leak check
 *  (« uncompromised ») is the server's alone : it is said « checked on sending », never green in the browser. */
export function passwordChecks(password) {
  const p = String(password || '')

  return {
    length: p.length >= 8,
    mixedCase: /[a-z]/.test(p) && /[A-Z]/.test(p),
    digit: /\d/.test(p),
    symbol: /[^A-Za-z0-9]/.test(p),
    leak: 'server',
  }
}

/** Initials of the company name for the rail's mark (two letters at most). */
export function initials(name) {
  const words = String(name || '').trim().split(/\s+/).filter(Boolean)

  return words.slice(0, 2).map(w => w[0]).join('').toUpperCase()
}

/** Q7 (ChatGPT, final) — a failed preview BLOCKS when what it carries can no longer be guaranteed : a convention is at stake
 *  (its confirmation, the provisions it brings, the options it needs and their price). Without a convention the preview
 *  only describes the national rules : the failure is informative and the visitor may continue (the creation re-checks
 *  everything server-side). null when nothing failed. */
export function previewFailureMode({ failed = false, conventionId = null } = {}) {
  if (!failed)
    return null

  return conventionId ? 'blocking' : 'informative'
}
