// R2.2 LEEZR ONE — application shell : pure helpers shared by the side navigation, the top bar's context and the phone
// bottom bar. They never invent an entry : everything comes from the navigation the server built for this user
// (manifests, permissions, context — useCompanyNav / usePlatformNav). No import : unit-tested by node --test.

/** Top-level destinations of a navigation list (headings skipped ; a group is one destination). */
export function topLevelEntries(items = []) {
  return (items || []).filter(item => item && !item.heading)
}

/** A hub entry (Réglages : `hub` in the server's space registry, marked on its icon by useCompanyNav) sits at the foot. */
export function isHubEntry(item) {
  return !!(item?.hub || String(item?.icon?.class || '').split(/\s+/).includes('lz-nav-hub'))
}

/** The page a group's tab opens : its first child that is a page (the group's main entry). */
export function groupLanding(item) {
  return (item?.children || []).find(c => c && c.to && !c.children?.length) || null
}

/**
 * Phone bottom bar (iOS tab bar model, DESIGN-SYSTEM §3). The selection is the navigation's own priority : the first
 * `max` top-level destinations in the server's order — the order the module manifests and the space registry declare
 * (group priority, then item order), already filtered by permissions and context. A group is a destination like any
 * other : its tab opens its main entry (its first page, `groupLanding`) and is active on any of its pages ; its other
 * pages are listed in the « Plus » sheet under the group (`barGroups`). Hub entries (Réglages) never take a tab — they
 * are the menu's foot — and go to the sheet. When exactly `max + 1` destinations exist and nothing else, all five are
 * tabs (no sheet holding a single entry). Nothing is invented, nothing is lost : every top-level entry is a tab or in
 * the sheet, exactly once.
 */
export function splitForBottomBar(items = [], max = 4) {
  const list = (items || []).filter(Boolean)
  const destinations = list.filter(item => !item.heading && !isHubEntry(item) && (item.to || groupLanding(item)))
  const others = list.filter(item => !item.heading && !destinations.includes(item))
  const limit = (destinations.length === max + 1 && !others.length) ? max + 1 : max
  const chosen = destinations.slice(0, limit)

  const bar = chosen.map(item => item.children?.length
    ? { ...item, to: groupLanding(item).to, group: item }
    : item)

  const rest = list.filter(item => !chosen.includes(item))

  return {
    bar,
    more: dropOrphanHeadings(rest),
    barGroups: chosen.filter(item => item.children?.length > 1),
  }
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
