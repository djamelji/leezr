// usage: node shot.cjs <file.html> <out.png> <width> [dpr] [height] [fullPage=1]
const { chromium } = require('/Users/djamel/Sites/leezr/node_modules/playwright')
const [, , f, out, w, dpr = 1, h = 900, full = '1'] = process.argv
;(async () => {
  const b = await chromium.launch({ channel: 'chrome' })
  const p = await (await b.newContext({ viewport: { width: +w, height: +h }, deviceScaleFactor: +dpr })).newPage()
  let blocked = 0; await p.route(/^https?:/, r => { blocked++; r.abort() })
  await p.goto('file://' + f); await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(900)
  const ov = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth)
  await p.screenshot({ path: out, fullPage: full === '1' })
  console.log(out.split('/').pop(), 'overflowX', ov, 'blocked', blocked); await b.close()
})()
