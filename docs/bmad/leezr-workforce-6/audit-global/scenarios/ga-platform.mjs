// Global audit — Platform governance pages (read only) : Markets FR / GB, rules (review status), JobDomains, Workforce
// module, referentials. Operator without super-admin (gov-mgr) and super-admin (clone only). No click that writes.
import { login, api, note, save, browser, BASE, metrics, shot } from './lib.mjs'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 200)}`) } }
for (const [who, email] of [['govmgr', 'gov-mgr@leezr.com'], ['superadmin', 'admin@leezr.com']]) {
  const p = await login(email, { platform: true })
  for (const path of ['/platform/markets/FR', '/platform/markets/GB', '/platform/jobdomains', '/platform/modules/workforce_planning', '/platform/modules/workforce_leave', '/platform/workforce/referentials']) {
    await step(`${who} ${path}`, async () => {
      await p.goto(BASE + path, { waitUntil: 'networkidle' }); await p.waitForTimeout(1800)
      const m = await metrics(p); const tabs = m.tabs; const out = { url: new URL(p.url()).pathname, h: m.h.slice(0, 3), tabs, alerts: m.alerts.slice(0, 3), raw: m.raw }
      if (who === 'govmgr') await shot(p, `plat-${who}-${path.replace(/[^a-z0-9]+/gi, '_')}`)
      for (const t of tabs.filter(t => /règle|rule|référ|convention|population|activ|compat/i.test(t)).slice(0, 3)) {
        await p.locator('.v-tab', { hasText: t }).first().click().catch(() => {}); await p.waitForTimeout(1500)
        const txt = (await p.locator('main').innerText()).replace(/\s+/g, ' ')
        out[`tab:${t}`] = (txt.match(/(à revoir|à valider|validée?s?|non vérifi|brouillon|revue juridique|essentiel|incomplet)[^.]{0,120}/gi) || []).slice(0, 6)
        if (who === 'govmgr') await shot(p, `plat-${who}-${path.replace(/[^a-z0-9]+/gi, '_')}-${t.replace(/[^a-z0-9]+/gi, '_').slice(0, 15)}`)
      }
      return out
    })
  }
  await step(`${who} règles FR (API) : statuts de revue`, async () => { const r = await api(p, 'GET', '/api/platform/markets/FR/rules'); const v = JSON.stringify(r.j ?? ''); return { s: r.s, validated: (v.match(/"review_status":"validated"/g) || []).length, to_review: (v.match(/"review_status":"to_review"/g) || []).length, draft: (v.match(/"review_status":"draft"/g) || []).length, legal: r.j?.can_legal_review } })
  await p.context().close()
}
save('platform'); await browser.close()
