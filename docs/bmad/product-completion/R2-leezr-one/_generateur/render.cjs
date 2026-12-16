const { chromium } = require('/Users/djamel/Sites/leezr/node_modules/playwright')
const path = require('path')
const DIR = '/Users/djamel/Sites/leezr-pc/docs/bmad/product-completion/R2-leezr-one'
const only = process.argv[2]
const jobs = []
const all = require('fs').readdirSync(DIR).filter(f => f.endsWith('.html') && !f.startsWith('composants') ).map(f => f.replace('.html', ''))
for (const f of all) jobs.push([f, 1440, ''])
for (const f of ['accueil-light', 'catalogue-light', 'votre-leezr-light', 'inscription-light', 'inscription-configuration-light', 'inscription-compte-light']) { jobs.push([f, 1024, '']); jobs.push([f, 390, '']) }
jobs.push(['accueil-light', 390, '#plus']); jobs.push(['accueil-light', 390, '#ecran']); jobs.push(['catalogue-light', 390, '#ecran']); jobs.push(['accueil-nav-claire', 390, '#ecran']); jobs.push(['accueil-dark', 390, '#ecran'])
;(async () => {
  const b = await chromium.launch({ channel: 'chrome' })
  const blocked = []
  for (const [f, w, hash] of jobs) {
    if (only && !f.includes(only)) continue
    const ctx = await b.newContext({ viewport: { width: w, height: w === 390 ? 844 : 900 }, deviceScaleFactor: 1 })
    const p = await ctx.newPage()
    await p.route(/^https?:/, r => { blocked.push(r.request().url()); r.abort() })
    await p.goto('file://' + path.join(DIR, f + '.html') + hash)
    if (w === 390 && !hash && !process.env.VIEW) await p.evaluate(() => document.documentElement.classList.add('render-static'))
    await p.evaluate(() => document.fonts.ready)
    const font = await p.evaluate(() => document.fonts.check('600 16px Poppins'))
    const ov = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
    const out = `${f}${w === 1440 ? '' : '-' + w}${hash === '#plus' ? '-menu' : hash ? '-ecran' : ''}.png`
    await p.screenshot({ path: path.join(DIR, out), fullPage: !hash })
    const h = await p.evaluate(() => document.documentElement.scrollHeight)
    console.log(out, 'h', h, 'overflowX', ov, 'poppins', font)
    await ctx.close()
  }
  console.log('blocked http requests:', blocked.length)
  await b.close()
})()
