// Global audit — person files (owner) for the personas : hourly, days package, multi-function, independent. Every tab of the
// file is opened ; what a non-technical manager reads about status, contract, regime, tracking mode and its origin is
// recorded. Then self-service screens (mobile light / dark). Clone only, read only (no write).
import { login, api, shot, note, save, browser, BASE, metrics } from './lib.mjs'

const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 200)}`) } }
const o = await login('owner@leezr.test')
const KW = /mode de suivi|suivi du temps|pointage|déclar|forfait|régime|catégorie|convention|statut|indépendant|salarié|prestataire|fonction|cadre de travail|origine|à vérifier|non vérifi/i
for (const [who, name, eid] of [['horaire', 'Sal Arie', 1237], ['forfait', 'Lucie Durand290594', 1220], ['multi', 'Collab Interne', 1218], ['indep', 'Ilyes', 1818]]) {
  await step(`F ${who} fiche`, async () => {
    await o.goto(BASE + `/company/people/employee-${eid}`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2200)
    const url = new URL(o.url()).pathname
    await shot(o, `people-${who}-0`)
    const tabs = (await o.locator('.v-tab').allInnerTexts()).map(t => t.trim()).filter(Boolean)
    const out = { url, tabs, sections: {} }
    for (const t of tabs.slice(0, 10)) {
      await o.locator('.v-tab', { hasText: t }).first().click().catch(() => {}); await o.waitForLoadState('networkidle').catch(() => {}); await o.waitForTimeout(1200)
      const lines = (await o.locator('main').innerText()).split('\n').map(s => s.trim()).filter(s => s && KW.test(s) && s.length < 160)
      out.sections[t] = [...new Set(lines)].slice(0, 14)
      await shot(o, `people-${who}-${t.replace(/[^a-z0-9]+/gi, '_').slice(0, 20)}`)
    }
    out.metrics = await metrics(o)
    return out
  })
}
await step('G time-policy des personas (mode effectif et origine, API de la fiche)', async () => { const out = {}; for (const e of [1237, 1220, 1218, 1818]) { const r = await api(o, 'GET', `/api/workforce/employees/${e}/time-policy`); out[e] = `${r.s} ${JSON.stringify(r.j?.effective ?? r.j?.mode ?? r.j).slice(0, 260)}` } return out })
// self-service : employee (mobile light + dark), days package (mobile), independent (desktop)
for (const [email, label, opt] of (process.env.SKIP_ME ? [] : [['salarie@leezr.test', 'salarie-mobile', { mobile: true }], ['salarie@leezr.test', 'salarie-mobile-dark', { mobile: true, dark: true }], ['lucie.290594@leezr-test.invalid', 'forfait-mobile', { mobile: true }], ['ilyes.l1@leezr-test.invalid', 'indep', {}], ['collab99150@test.leezr', 'multi', {}]])) {
  await step(`H ${label} « Mon activité »`, async () => {
    const p = await login(email, opt)
    await p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
    await shot(p, `me-${label}`)
    const m = await metrics(p); const text = (await p.locator('main').innerText().catch(() => '')).replace(/\s+/g, ' ')
    await p.context().close()
    return { url: new URL(p.url()).pathname, h: m.h, overflowX: m.overflowX, trunc: m.trunc, alerts: m.alerts, actions: m.actions.slice(0, 14), extrait: text.slice(0, 500) }
  })
}
save('people')
await browser.close()
