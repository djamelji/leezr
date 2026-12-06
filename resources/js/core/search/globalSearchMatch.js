// ADR-935 — matching of the global search ENTRIES (pages / actions already authorised by the server).
// Pure functions (no Vue) : accent / case folding, business synonyms, small typos, relevance score.

/** lower case, no diacritics, punctuation → space */
export const fold = s => String(s ?? '')
  .normalize('NFD').replace(/[̀-ͯ]/g, '')
  .toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()

export const words = s => fold(s).split(' ').filter(Boolean)

/** Damerau-Levenshtein distance, bounded (stops early above `max`). */
export function distance(a, b, max = 2) {
  if (Math.abs(a.length - b.length) > max) return max + 1
  const d = Array.from({ length: a.length + 1 }, (_, i) => [i, ...Array(b.length).fill(0)])
  for (let j = 1; j <= b.length; j++) d[0][j] = j
  for (let i = 1; i <= a.length; i++) {
    let rowMin = Infinity
    for (let j = 1; j <= b.length; j++) {
      const cost = a[i - 1] === b[j - 1] ? 0 : 1

      d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + cost)
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1])
        d[i][j] = Math.min(d[i][j], d[i - 2][j - 2] + 1)
      rowMin = Math.min(rowMin, d[i][j])
    }
    if (rowMin > max) return max + 1
  }

  return d[a.length][b.length]
}

/**
 * Alternatives of a typed token : itself + every word of a synonym group one of whose words starts with it
 * (from 3 letters) — « sala » → salarié, employé, collaborateur…
 * @param {string[][]} groups folded synonym groups
 */
export function alternatives(token, groups) {
  const out = new Set([token])
  if (token.length >= 3) {
    for (const g of groups) {
      if (g.some(w => w.startsWith(token))) // prefix only : « salarié » must not pull « salaire » (typos are handled on labels)
        g.forEach(w => out.add(w))
    }
  }

  return [...out]
}

/** score of ONE token against the words of a text : 3 prefix · 2 inside · 1 typo · 0 none */
function tokenScore(alts, textWords, fuzzy = true) {
  let best = 0
  for (const a of alts) {
    for (const w of textWords) {
      if (w.startsWith(a)) return 3
      if (a.length >= 3 && w.includes(a)) best = Math.max(best, 2)
      else if (fuzzy && a.length >= 4 && best < 1 && distance(a, w.slice(0, a.length), a.length >= 7 ? 2 : 1) <= (a.length >= 7 ? 2 : 1)) best = 1
    }
  }

  return best
}

/**
 * Relevance of an entry : every typed token must match the label, the keywords or the module (AND).
 * The label weighs more than the keywords ; actions get a small bonus when the query names a verb of action.
 * @param {{label: string, keywords?: string, module?: string, kind?: string}} entry
 * @returns {number} 0 = not found
 */
export function scoreEntry(entry, query, groups = [], verbs = []) {
  const tokens = words(query)
  if (!tokens.length) return 0
  const label = words(entry.label)
  const extra = words(`${entry.keywords || ''} ${entry.module || ''}`)
  let total = 0
  for (const t of tokens) {
    const alts = alternatives(t, groups)
    const s = Math.max(tokenScore(alts, label) * 2, tokenScore(alts, extra, false)) // typos tolerated on the label only
    if (!s) return 0
    total += s
  }
  if (fold(entry.label).startsWith(fold(query))) total += 4
  if (entry.kind === 'action' && tokens.some(t => verbs.some(v => v.startsWith(t) && t.length >= 3))) total += 3

  return total
}

/** entries sorted by relevance (stable for equal scores), only those found */
export function rankEntries(entries, query, groups = [], verbs = []) {
  return entries
    .map((e, i) => ({ e, i, s: scoreEntry(e, query, groups, verbs) }))
    .filter(x => x.s > 0)
    .sort((x, y) => y.s - x.s || x.i - y.i)
    .map(x => ({ ...x.e, score: x.s }))
}

/** synonym groups from i18n strings « salarié, employé, collaborateur » → folded word lists */
export const parseGroups = list => (list || []).map(s => s.split(',').map(w => fold(w)).filter(Boolean)).filter(g => g.length > 1)
