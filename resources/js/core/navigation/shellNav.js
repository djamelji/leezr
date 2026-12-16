// R2.2 LEEZR ONE — application shell : pure helpers shared by the side navigation, the top bar's context and the phone
// bottom bar. They never invent an entry : everything comes from the navigation the server built for this user
// (manifests, permissions, context — useCompanyNav / usePlatformNav). No import : unit-tested by node --test.

/** Top-level destinations of a navigation list (headings skipped ; a group is one destination). */
export function topLevelEntries(items = []) {
  return (items || []).filter(item => item && !item.heading)
}

/**
 * Phone bottom bar (iOS tab bar model, DESIGN-SYSTEM §3) : the first `max` top-level entries that are direct links,
 * in the server's order ; everything else goes to the « Plus » sheet, in order, headings kept. A group (an entry with
 * children) never sits in the bar — its pages would be one tap away from nowhere — it is listed in the sheet with its
 * pages. When every entry fits, there is no sheet (`more` is empty).
 */
export function splitForBottomBar(items = [], max = 4) {
  const list = (items || []).filter(Boolean)
  const links = list.filter(item => !item.heading && !item.children?.length && item.to)

  // 5 slots : when exactly max + 1 links and nothing else, the fifth is shown instead of a sheet holding one entry
  const others = list.filter(item => !item.heading && !links.includes(item))
  const limit = (links.length === max + 1 && !others.length) ? max + 1 : max
  const bar = links.slice(0, limit)
  const rest = list.filter(item => !bar.includes(item))

  return { bar, more: dropOrphanHeadings(rest) }
}

/** A heading followed by another heading (or by nothing) is dropped. */
export function dropOrphanHeadings(items = []) {
  return items.filter((item, i, arr) => !item.heading || (arr[i + 1] && !arr[i + 1].heading))
}

/**
 * The trail of the current page in the navigation : [entry] or [group, child]. `isActive(link)` tells whether a link is
 * the current page (the router's matching — isNavLinkActive — in the app ; a stub in tests). Empty when the page is
 * not in the navigation (a record, a hub page) : the top bar then shows only the context.
 */
export function activeTrail(items = [], isActive = () => false) {
  for (const item of topLevelEntries(items)) {
    if (item.children?.length) {
      const child = item.children.find(c => c.to && isActive(c))
      if (child)
        return [item, child]
    }
    else if (item.to && isActive(item)) {
      return [item]
    }
  }

  return []
}

/** Monogram of a name : « Transports Morel » → « TM », « leezr » → « L », « Jean-Luc Picard » → « JP ». */
export function monogram(name = '') {
  const words = String(name || '').trim().split(/[\s\-_.]+/).filter(w => /[\p{L}\p{N}]/u.test(w))
  if (!words.length)
    return ''
  const letters = words.length === 1 ? [words[0]] : [words[0], words[words.length - 1]]

  return letters.map(w => [...w.match(/[\p{L}\p{N}]/u)[0]][0].toLocaleUpperCase()).join('')
}
