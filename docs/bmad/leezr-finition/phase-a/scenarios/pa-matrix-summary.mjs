// ADR-914 phase A — compact reading of a navigation matrix (pa-nav-matrix.mjs output), or of two (before / after).
//   node pa-matrix-summary.mjs <matrix.json> [<matrix-after.json>]
import fs from 'node:fs'

const read = f => JSON.parse(fs.readFileSync(f, 'utf8'))
const short = s => (s || '').replace('/company/', '/').replace('/workforce/', '/wf/')
const pageCode = p => (p.final.includes('403') ? '403' : p.final.includes('module-unavailable') ? 'MOD' : p.final === p.path || p.final.startsWith(p.path) ? 'ok' : `→${short(p.final)}`)

function summary(m) {
  const out = {}
  for (const [name, r] of Object.entries(m.company)) {
    if (r.login) { out[name] = { login: r.login }; continue }
    out[name] = {
      menu: r.rendered.map(x => x.text).join(' · '),
      errors: r.entries.filter(e => e.api4xx.length || e.js.length).map(e => `${e.key}: ${[...e.api4xx, ...e.js].join(', ')}`),
      pages: Object.fromEntries(r.pages.map(p => [short(p.path), pageCode(p) + (p.api4xx.length ? ` [${p.api4xx.join(',')}]` : '')])),
      apis: r.apis,
      home: r.home,
    }
  }
  for (const [name, r] of Object.entries(m.platform)) {
    if (r.login) { out[name] = { login: r.login }; continue }
    out[name] = { menu: r.navItems.filter(i => !i.children).map(i => i.key).join(' · '), errors: r.entries.filter(e => e.api4xx.length || e.js.length).map(e => `${e.key}: ${[...e.api4xx, ...e.js].join(', ')}`) }
  }

  return out
}

const [a, b] = process.argv.slice(2)
const before = summary(read(a))
if (!b) {
  for (const [k, v] of Object.entries(before)) console.log(`\n## ${k}\n${JSON.stringify(v, null, 1)}`)
  process.exit(0)
}
const after = summary(read(b))
for (const k of Object.keys({ ...before, ...after })) {
  const x = before[k] || {}, y = after[k] || {}
  console.log(`\n## ${k}`)
  console.log(`  menu avant : ${x.menu}\n  menu après : ${y.menu}`)
  if (y.errors?.length) console.log(`  ERREURS après : ${y.errors.join(' | ')}`)
  for (const p of Object.keys({ ...(x.pages || {}), ...(y.pages || {}) })) if ((x.pages || {})[p] !== (y.pages || {})[p]) console.log(`  page ${p} : ${(x.pages || {})[p]} → ${(y.pages || {})[p]}`)
  for (const p of Object.keys({ ...(x.apis || {}), ...(y.apis || {}) })) if ((x.apis || {})[p] !== (y.apis || {})[p]) console.log(`  api ${p} : ${(x.apis || {})[p]} → ${(y.apis || {})[p]}`)
  if (JSON.stringify(x.home) !== JSON.stringify(y.home)) console.log(`  accueil : ${JSON.stringify(x.home)} → ${JSON.stringify(y.home)}`)
}
