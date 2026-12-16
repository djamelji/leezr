const { chromium } = require('/Users/djamel/Sites/leezr/node_modules/playwright')
const DIR = '/Users/djamel/Sites/leezr-pc/docs/bmad/product-completion/R2-leezr-one/'
const files = require('fs').readdirSync(DIR).filter(f => f.endsWith('.html'))
;(async () => {
  const b = await chromium.launch({ channel: 'chrome' })
  for (const f of files) for (const w of [1440, 390]) {
    const p = await (await b.newContext({ viewport: { width: w, height: 900 } })).newPage()
    await p.route(/^https?:/, r => r.abort())
    await p.goto('file://' + DIR + f)
    const res = await p.evaluate(() => {
      const parse = c => { const m = c.match(/[\d.]+/g).map(Number); return { r: m[0], g: m[1], b: m[2], a: m[3] ?? 1 } }
      const lum = ({ r, g, b }) => [r, g, b].map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }).reduce((a, v, i) => a + v * [0.2126, 0.7152, 0.0722][i], 0)
      const bgOf = el => { for (let e = el; e; e = e.parentElement) { const c = parse(getComputedStyle(e).backgroundColor); if (c.a > 0.5) return c } return { r: 255, g: 255, b: 255 } }
      const out = []
      for (const el of document.querySelectorAll('body *')) {
        if (!el.offsetParent && getComputedStyle(el).position !== 'fixed') continue
        const txt = [...el.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent.trim()).join('')
        if (!txt) continue
        const cs = getComputedStyle(el); if (cs.visibility === 'hidden' || el.closest('.sr,[aria-hidden="true"]')) continue
        const fg = parse(cs.color), bg = bgOf(el)
        const [l1, l2] = [lum(fg), lum(bg)].sort((a, b) => b - a); const r = (l1 + 0.05) / (l2 + 0.05)
        if (r < 4.5) out.push(txt.slice(0, 30) + ' ' + r.toFixed(2))
      }
      return out
    })
    console.log(f, w, res.length ? res.join(' | ') : 'OK')
  }
  await b.close()
})()
