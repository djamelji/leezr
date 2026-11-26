// ADR-910 R7 (GA-30) — accessible names the shared Vuexy components (in @core / @layouts, never modified) do not give :
//  - a date picker (AppDateTimePicker) : its label is drawn next to the field, not linked to the input → the input and
//    its field get the label's text (or the `aria-label` / placeholder given to the component) ;
//  - a progress bar without name (coverage, totals) gets the name of its `title` / `data-a11y-label` when present ;
//  - the menu « pin » and « close » icons (role=button without name) get a name ;
//  - on small screens the CLOSED overlay menu is `inert` : the keyboard no longer walks through a hidden menu.
// Attributes only : nothing visual changes, nothing is invented (a field without any label stays as it is).
const NAMED = new WeakSet()

function nameOf(picker) {
  const label = picker.querySelector(':scope > .v-label')?.textContent?.trim()
  const input = picker.querySelector('input.flat-picker-custom-style')

  return label || picker.getAttribute('aria-label') || input?.getAttribute('aria-label') || input?.getAttribute('placeholder') || ''
}

function apply(root) {
  root.querySelectorAll?.('.app-picker-field').forEach(picker => {
    const name = nameOf(picker)
    if (!name)
      return
    picker.querySelectorAll('input.flat-picker-custom-style, .v-field[role="textbox"]').forEach(el => {
      if (!el.getAttribute('aria-label') || NAMED.has(el)) {
        el.setAttribute('aria-label', name)
        NAMED.add(el)
      }
    })
  })
  root.querySelectorAll?.('.v-progress-linear[role="progressbar"]:not([aria-label])').forEach(bar => {
    const host = bar.closest('[data-a11y-label]') || bar.closest('[title]')
    const name = host?.getAttribute('data-a11y-label') || host?.getAttribute('title')
    if (name)
      bar.setAttribute('aria-label', name)
  })
  root.querySelectorAll?.('.v-tooltip[role="tooltip"]').forEach(tip => { // an EMPTY tooltip (pre-rendered, closed) says nothing
    if (!tip.textContent.trim())
      tip.setAttribute('aria-hidden', 'true')
    else if (tip.getAttribute('aria-hidden') === 'true')
      tip.removeAttribute('aria-hidden')
  })
  const fr = document.documentElement.lang?.startsWith('fr')
  root.querySelectorAll?.('.layout-vertical-nav .v-icon[role="button"]:not([aria-label])').forEach(el => {
    el.setAttribute('aria-label', el.classList.contains('nav-pin') ? (fr ? 'Épingler le menu' : 'Pin the menu') : (fr ? 'Fermer le menu' : 'Close the menu'))
  })
}

let watchedNav = null
function syncNav() {
  const nav = document.querySelector('.layout-vertical-nav')
  if (!nav)
    return
  const hidden = nav.classList.contains('overlay-nav') && !nav.classList.contains('visible')
  if (nav.inert !== hidden)
    nav.inert = hidden
  if (watchedNav !== nav) {
    watchedNav = nav
    new MutationObserver(syncNav).observe(nav, { attributes: true, attributeFilter: ['class'] })
  }
}

export default function registerA11y() {
  if (typeof window === 'undefined' || typeof MutationObserver === 'undefined')
    return
  let pending = false
  const run = () => { pending = false; apply(document.body); syncNav() }
  const schedule = () => { if (!pending) { pending = true; requestAnimationFrame(run) } }

  new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true })
  schedule()
}
