/**
 * UI geometry guard — page-side checks (run with page.evaluate) shared by `ui-geometry-guard.spec.js`.
 *
 * Zero tolerance on the transverse components (buttons, button groups, tabs, chips, fields, selects, menus, table
 * heads, dialogs) : a label that leaves its control, siblings that overlap, a control whose content overflows, a
 * clipped placeholder, fields of one filter line at different heights, an icon off its control's centre line, mixed
 * font sizes inside one group. Every finding names the element and its text, so a failure reads as a defect list.
 */
export function geometryAudit() {
  const SKIP = 'svg, canvas, .apexcharts-canvas, [aria-hidden="true"], .v-calendar, .fc, [data-geometry-skip]'
  const shown = el => {
    if (el.closest(SKIP))
      return false
    const r = el.getBoundingClientRect()
    if (r.width < 1 || r.height < 1 || r.right <= 0 || r.left >= innerWidth)
      return false
    if (el.closest('.v-navigation-drawer:not(.v-navigation-drawer--active), .v-window-item:not(.v-window-item--active)'))
      return false
    const s = getComputedStyle(el)

    return s.visibility !== 'hidden' && s.display !== 'none' && Number(s.opacity) > 0.05
  }

  const name = el => {
    const cls = [...el.classList].filter(c => !c.startsWith('v-theme') && !c.includes('density')).slice(0, 2).join('.')
    const dt = el.getAttribute('data-test')

    return `${el.tagName.toLowerCase()}${cls ? `.${cls}` : ''}${dt ? `[${dt}]` : ''}`
  }

  const text = el => (el.innerText || el.textContent || el.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim().slice(0, 60)

  // the box actually painted by an element's own text (its text nodes, wherever they sit)
  const textBox = el => {
    const range = document.createRange()
    let box = null
    const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT)
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
      if (!n.textContent.trim() || !n.parentElement || !shown(n.parentElement))
        continue
      range.selectNodeContents(n)
      for (const r of range.getClientRects()) {
        if (r.width < 1)
          continue
        box = box ? { left: Math.min(box.left, r.left), right: Math.max(box.right, r.right), top: Math.min(box.top, r.top), bottom: Math.max(box.bottom, r.bottom) } : { left: r.left, right: r.right, top: r.top, bottom: r.bottom }
      }
    }

    return box
  }

  const ellipsis = el => {
    for (let e = el; e && e !== document.body; e = e.parentElement) {
      const s = getComputedStyle(e)
      if (s.textOverflow === 'ellipsis' || s.webkitLineClamp !== 'none' && s.webkitLineClamp)
        return e
      if (/^(BUTTON|A|TH|TD|LI)$/.test(e.tagName) || e.classList.contains('v-btn'))
        break
    }

    return null
  }

  const overlap = (a, b) => Math.max(0, Math.min(a.right, b.right) - Math.max(a.left, b.left)) * Math.max(0, Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top))

  const out = { spills: [], overlaps: [], truncated: [], placeholders: [], rows: [], icons: [], fonts: [] }

  // 1. a control's label stays inside the control ; its content does not overflow it
  const CONTROLS = '.v-btn, .v-chip, .v-tab, .app-seg__btn, .v-list-item, .v-field, .v-label, th, .v-selection-control, .v-badge__badge'
  for (const el of document.querySelectorAll(CONTROLS)) {
    if (!shown(el))
      continue
    const r = el.getBoundingClientRect()
    const t = textBox(el)
    if (!t)
      continue
    const spillX = Math.max(r.left - t.left, t.right - r.right)
    const spillY = Math.max(r.top - t.top, t.bottom - r.bottom)
    if (spillX > 1.5 || spillY > 1.5) {
      const clipper = ellipsis([...el.querySelectorAll('*')].find(c => c.scrollWidth > c.clientWidth + 1) || el)
      if (clipper) {
        if (!clipper.getAttribute('title') && !el.getAttribute('title') && !el.closest('[title]'))
          out.truncated.push({ el: name(el), text: text(el), over: Math.round(clipper.scrollWidth - clipper.clientWidth) })
      }
      else {
        out.spills.push({ el: name(el), text: text(el), x: Math.round(spillX), y: Math.round(spillY) })
      }
    }
  }

  // 2. siblings of one group never overlap (toggle buttons, tabs, chips, actions, the columns of a row)
  const GROUPS = '.v-btn-group, .v-slide-group__content, .v-chip-group, .v-card-actions, .v-toolbar__content, .v-row, .app-seg, .lz-topbar'
  for (const g of document.querySelectorAll(GROUPS)) {
    if (!shown(g))
      continue
    const kids = [...g.children].filter(k => shown(k) && !/^(fixed|absolute)$/.test(getComputedStyle(k).position))
    for (let i = 0; i < kids.length; i++) {
      for (let j = i + 1; j < kids.length; j++) {
        const a = kids[i].getBoundingClientRect()
        const b = kids[j].getBoundingClientRect()
        if (overlap(a, b) > 4)
          out.overlaps.push({ group: name(g), a: `${name(kids[i])} « ${text(kids[i])} »`, b: `${name(kids[j])} « ${text(kids[j])} »` })
      }
    }
  }

  // 3. a placeholder fits its field (a clipped hint reads as a broken word)
  const canvas = document.createElement('canvas').getContext('2d')
  for (const input of document.querySelectorAll('input[placeholder], textarea[placeholder]')) {
    if (!shown(input) || input.value || !input.placeholder)
      continue
    const s = getComputedStyle(input)
    canvas.font = `${s.fontStyle} ${s.fontWeight} ${s.fontSize} ${s.fontFamily}`
    const need = canvas.measureText(input.placeholder).width
    const room = input.clientWidth - parseFloat(s.paddingLeft) - parseFloat(s.paddingRight)
    if (need > room + 1)
      out.placeholders.push({ el: name(input.closest('.v-input') || input), text: input.placeholder, need: Math.round(need), room: Math.round(room) })
  }

  // 4. the fields of one visual line share their top and their height (a filter bar, a form row)
  const fields = [...document.querySelectorAll('.v-field')].filter(f => shown(f) && !f.closest('.v-overlay, .v-data-table-footer, .v-pagination, .v-navigation-drawer'))
  const lines = []
  for (const f of fields) {
    const r = f.getBoundingClientRect()
    const row = f.closest('.v-row, .d-flex, .app-filter-panel, form, .v-card-text') || document.body
    const line = lines.find(l => l.row === row && r.top < l.bottom && r.bottom > l.top)
    if (line) {
      line.items.push({ f, r })
      line.top = Math.min(line.top, r.top)
      line.bottom = Math.max(line.bottom, r.bottom)
    }
    else {
      lines.push({ row, top: r.top, bottom: r.bottom, items: [{ f, r }] })
    }
  }
  for (const l of lines) {
    if (l.items.length < 2)
      continue
    const tops = l.items.map(i => i.r.top)
    const hs = l.items.map(i => i.r.height)
    if (Math.max(...tops) - Math.min(...tops) > 1.5 || Math.max(...hs) - Math.min(...hs) > 1.5)
      out.rows.push({ row: name(l.row), fields: l.items.map(i => `${text(i.f.closest('.v-input') || i.f) || name(i.f)} @${Math.round(i.r.top)}/${Math.round(i.r.height)}`) })
  }

  // 5. an icon sits on its control's centre line
  for (const icon of document.querySelectorAll('.v-btn .v-icon, .v-field__prepend-inner .v-icon, .v-field__append-inner .v-icon, .v-chip .v-icon, .v-tab .v-icon')) {
    if (!shown(icon))
      continue
    const host = icon.closest('.v-btn, .v-field, .v-chip, .v-tab')
    if (!host || host.querySelector('.v-btn__loader .v-progress-circular'))
      continue
    const hr = host.getBoundingClientRect()
    const ir = icon.getBoundingClientRect()
    const field = host.classList.contains('v-field')
    const ref = field ? host.querySelector('input, .v-field__input, .v-select__selection') : host
    const rr = ref ? ref.getBoundingClientRect() : hr
    const off = Math.abs((ir.top + ir.bottom) / 2 - (rr.top + rr.bottom) / 2)
    if (off > 2.5 && !(field && host.classList.contains('v-field--variant-outlined') && host.closest('.v-textarea')))
      out.icons.push({ el: name(host), text: text(host), off: Math.round(off * 10) / 10 })
  }

  // 6. one group speaks one type size (toggle buttons, tabs, chips, the inputs of a filter line)
  for (const g of document.querySelectorAll('.v-btn-group, .v-slide-group__content, .v-chip-group, .app-seg')) {
    if (!shown(g))
      continue
    const labelSize = c => {
      const w = document.createTreeWalker(c, NodeFilter.SHOW_TEXT)
      for (let n = w.nextNode(); n; n = w.nextNode()) {
        if (n.textContent.trim() && n.parentElement && shown(n.parentElement))
          return getComputedStyle(n.parentElement).fontSize
      }

      return null
    }

    const sizes = new Set([...g.children].filter(shown).map(labelSize).filter(Boolean))
    if (sizes.size > 1)
      out.fonts.push({ group: name(g), sizes: [...sizes] })
  }
  for (const l of lines) {
    const sizes = new Set(l.items.map(i => getComputedStyle(i.f.querySelector('input, .v-select__selection-text, .v-field__input') || i.f).fontSize))
    if (l.items.length > 1 && sizes.size > 1)
      out.fonts.push({ group: `fields ${name(l.row)}`, sizes: [...sizes] })
  }

  return out
}

/** Long and dynamic content : every short label of the transverse controls gets a long, translated-length tail. */
export function stretchLabels() {
  const TAIL = ' — libellé allongé (traduction plus longue)'
  const targets = document.querySelectorAll('.v-btn-group .v-btn__content, .v-tab .v-btn__content, .app-seg__btn span, .v-chip-group .v-chip__content')
  let n = 0
  for (const el of targets) {
    const node = [...el.childNodes].reverse().find(c => c.nodeType === 3 && c.textContent.trim())
    if (!node)
      continue
    node.textContent = node.textContent.replace(/\s+$/, '') + TAIL
    n++
  }

  return n
}
