import fs from 'node:fs'
import { test, expect } from './support/guarded.js'
import { loginPlatform, loginCompany, apiRequest } from './helpers.js'

// MF-5 — fidelity of the Core editor with the templates written before it : every contract template (Platform
// library and the Company's own) is opened in the editor and the body as the editor shows it is compared with the
// stored HTML — same text (fields read as their chips), same structure (headings, paragraphs, lists, tables and
// cells, bold / italic / underline, alignment). Report : E2E_OUT/mf5-editor-fidelity.json.
test.describe.configure({ timeout: 600000 })

const OUT = process.env.E2E_OUT || '/tmp'

// structure of a piece of HTML, computed in the browser for both sides the same way
const SHAPE = html => {
  const d = new DOMParser().parseFromString(`<div id="r">${html}</div>`, 'text/html').getElementById('r')
  // fields and clauses : {{ key }} in storage, chips (data-field / data-clause) in the editor — compared as key lists,
  // the text is compared without them
  const fields = []
  d.querySelectorAll('[data-field]').forEach(n => { fields.push(n.getAttribute('data-field')); n.replaceWith(' ') })
  d.querySelectorAll('[data-clause], .lz-doc-clause').forEach(n => n.replaceWith(' '))
  // a paragraph holding only clause markers is the editor's wrapper (removed before rendering : ConditionalClauses)
  d.querySelectorAll('p').forEach(p => { if (!p.textContent.replace(/\{\{\s*(#if[^}]*|else|\/if)\s*\}\}/g, '').trim() && !p.querySelector('[data-field], img:not(.ProseMirror-separator), table')) p.remove() })
  // block boundaries read as a space on both sides (storage keeps new lines, the editor does not)
  d.querySelectorAll('p, h1, h2, h3, h4, li, td, th, div').forEach(b => b.append(' '))
  const raw = d.textContent.replace(/\{\{\s*([#/]?[^}]*?)\s*\}\}/g, (m, k) => { if (!/^([#/]|else$)/.test(k.trim())) fields.push(k.trim().replace(/\s+/g, ' ')); return ' ' })
  const count = sel => d.querySelectorAll(sel).length

  return {
    text: raw.replace(/\s+/g, ' ').trim(),
    fields: fields.sort().join(','),
    h: count('h1,h2,h3,h4'), p: count('p'), li: count('li'), table: count('table'), td: count('td,th'),
    b: count('strong,b'), i: count('em,i'), u: count('u'),
    center: count('[style*="text-align: center"],[style*="text-align:center"],.text-center'),
    right: count('[style*="text-align: right"],[style*="text-align:right"],.text-right'),
  }
}

const compare = async (page, path, storedHtml) => {
  await page.goto(path, { waitUntil: 'load' })
  const body = page.locator('[data-test="doc-editor-body"] .ProseMirror')
  await expect(body).toBeVisible({ timeout: 20000 })
  await page.waitForTimeout(800)

  return page.evaluate(([shapeSrc, stored]) => {
    // eslint-disable-next-line no-new-func
    const shape = new Function(`return (${shapeSrc})`)()
    const ed = document.querySelector('[data-test="doc-editor-body"] .ProseMirror')

    return { stored: shape(stored), editor: shape(ed.innerHTML) }
  }, [SHAPE.toString(), storedHtml])
}

const diff = r => Object.keys(r.stored).filter(k => !['text', 'fields'].includes(k) && r.stored[k] !== r.editor[k])
  .map(k => `${k}: ${r.stored[k]} → ${r.editor[k]}`)
  .concat(r.stored.fields === r.editor.fields ? [] : ['fields differ'])
  .concat(r.stored.text === r.editor.text ? [] : ['text differs'])

test('every contract template keeps its text and structure in the Core editor', async ({ page, browser }) => {
  const report = []

  await page.setViewportSize({ width: 1440, height: 900 })
  await loginPlatform(page)
  const lib = (await apiRequest(page, { path: '/api/platform/contract-templates' })).json?.data || []
  for (const tpl of lib) {
    const full = (await apiRequest(page, { path: `/api/platform/contract-templates/${tpl.id}` })).json
    const r = await compare(page, `/platform/contract-templates/${tpl.id}`, full.body_html || '')
    report.push({ side: 'platform', id: tpl.id, name: tpl.name, diff: diff(r), stored: r.stored, editor: r.editor })
  }

  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const cpage = await ctx.newPage()
  await loginCompany(cpage)
  const own = (await apiRequest(cpage, { path: '/api/workforce/contract/templates' })).json?.data || []
  for (const tpl of own.filter(x => x.source === 'company' || x.company_id)) {
    const full = (await apiRequest(cpage, { path: `/api/workforce/contract/templates/${tpl.id}` })).json
    const r = await compare(cpage, `/company/documents/templates/contract/${tpl.id}`, (full.data || full).body_html || '')
    report.push({ side: 'company', id: tpl.id, name: tpl.name, diff: diff(r), stored: r.stored, editor: r.editor })
  }
  await ctx.close()

  fs.writeFileSync(`${OUT}/mf5-editor-fidelity.json`, JSON.stringify(report, null, 2))
  expect(report.length, 'templates were compared').toBeGreaterThan(0)
  expect(report.filter(r => r.diff.length).map(r => `${r.side} #${r.id} ${r.name}: ${r.diff.join(', ')}`)).toEqual([])
})
