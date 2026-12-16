// LEEZR ONE — static high-fidelity mock generator (design only, no app code).
// Tokens are derived from the canonical theme engine (resources/js/core/theme/palette.js) so the mock is implementable.
import fs from 'node:fs'
import * as P from '/Users/djamel/Sites/leezr/resources/js/core/theme/palette.js'

const OUT = '/Users/djamel/Sites/leezr-pc/docs/bmad/product-completion/R2-leezr-one'
const TABLER = JSON.parse(fs.readFileSync('/Users/djamel/Sites/leezr/node_modules/@iconify-json/tabler/icons.json'))
const FONT = '../../../../resources/fonts/poppins' // OFL 1.1 Poppins, shipped by the app

// ───────────────────────── tokens ─────────────────────────
export function tokens(mode, brand) {
  const p = P.buildPalette(mode, brand)
  const dark = mode === 'dark'
  const darkPrimary = P.buildPalette('dark', brand).primary
  const t = {
    mode,
    brand: brand.toUpperCase(),
    primary: p.primary,
    primaryHover: p['primary-darken-1'],
    onPrimary: p['on-primary'],
    canvas: p.background,
    panel: p.surface,
    inset: dark ? P.mix(p.background, '#000000', 0.14) : P.mix(p.background, p['on-surface'], 0.04),
    text: p['on-surface'],
    strong: dark ? '#FFFFFF' : '#1B1830',
    line: P.mix(p.surface, p['on-surface'], dark ? 0.14 : 0.12),
    lineSoft: P.mix(p.surface, p['on-surface'], dark ? 0.09 : 0.07),
    rail: p.contrast,
    onRail: '#FFFFFF',
    railActive: P.mix(p.contrast, '#FFFFFF', 0.1),
    railHover: P.mix(p.contrast, '#FFFFFF', 0.06),
    railLine: P.mix(p.contrast, '#FFFFFF', 0.14),
    railCard: P.mix(p.contrast, '#FFFFFF', 0.07),
    success: p.success, info: p.info, warning: p.warning, error: p.error,
  }
  t.muted = P.mix(t.text, t.panel, dark ? 0.28 : 0.3)
  // muted must read on the inset too (the lowest of the three surfaces)
  t.muted = P.ensureContrast(t.muted, dark ? t.panel : t.inset, 4.5)
  t.railText = P.mix('#FFFFFF', t.rail, 0.18)
  t.railMuted = P.ensureContrast(P.mix('#FFFFFF', t.rail, 0.42), t.railActive, 4.5)
  t.railAccent = P.ensureContrast(darkPrimary, t.railActive, 4.5)
  t.brandTint = P.mix(t.panel, t.primary, dark ? 0.16 : 0.07)
  t.brandTintLine = P.mix(t.panel, t.primary, dark ? 0.32 : 0.2)
  t.primaryOnTint = P.ensureContrast(t.primary, t.brandTint, 4.5)
  t.bandMuted = P.ensureContrast(P.mix('#FFFFFF', t.rail, 0.36), t.rail, 4.5)
  for (const k of ['success', 'info', 'warning', 'error']) t[k + 'Tint'] = P.mix(t.panel, t[k], dark ? 0.16 : 0.1)
  t.onError = P.onColor(t.error)
  t.live = P.ensureContrast(P.buildPalette('dark', brand).success, t.rail, 4.5)
  // module identity hues (icon tiles): non-text graphics, ≥ 3:1 on their tint, from the status / brand family
  t.idBlue = dark ? '#8AB4FF' : '#2F5FD0'
  t.idGreen = t.success
  t.idViolet = t.primary
  t.idTeal = t.info
  t.idAmber = t.warning
  return t
}

export function checks(t) {
  const c = P.contrast
  const rows = [
    ['Texte / canevas', t.text, t.canvas], ['Texte / panneau', t.text, t.panel], ['Texte / creux (inset)', t.text, t.inset],
    ['Titre / canevas', t.strong, t.canvas], ['Secondaire / panneau', t.muted, t.panel], ['Secondaire / canevas', t.muted, t.canvas], ['Secondaire / creux', t.muted, t.inset],
    ['Primaire (lien, bouton) / panneau', t.primary, t.panel], ['Primaire / canevas', t.primary, t.canvas], ['Texte sur primaire', t.onPrimary, t.primary],
    ['Primaire / teinte marque', t.primaryOnTint, t.brandTint], ['Texte / teinte marque', t.text, t.brandTint],
    ['Rail : libellé', t.railText, t.rail], ['Rail : libellé / survol actif', t.railText, t.railActive], ['Rail : actif (blanc) / actif', t.onRail, t.railActive],
    ['Rail : secondaire', t.railMuted, t.rail], ['Rail : secondaire / carte société', t.railMuted, t.railCard], ['Rail : accent (Modules)', t.railAccent, t.rail],
    ['Bandeau : chiffres', '#FFFFFF', t.rail], ['Bandeau : libellés', t.bandMuted, t.rail], ['Bandeau : « en direct »', t.live, t.rail],
    ['Succès / panneau', t.success, t.panel], ['Succès / sa teinte', t.success, t.successTint],
    ['Info / panneau', t.info, t.panel], ['Info / sa teinte', t.info, t.infoTint],
    ['Alerte / panneau', t.warning, t.panel], ['Alerte / sa teinte', t.warning, t.warningTint],
    ['Erreur / panneau', t.error, t.panel], ['Erreur / sa teinte', t.error, t.errorTint],
    ['Pastille notifications', t.onError, t.error], ['Étiquette (tag) / creux', t.text, t.inset], ['Filtre actif', t.canvas, t.strong], ['Barre mobile : actif', t.onRail, t.railActive], ['Encart offre : texte secondaire', t.text, t.brandTint],
  ]
  return rows.map(([k, fg, bg]) => ({ k, fg, bg, r: c(fg, bg), pass: c(fg, bg) >= 4.5 }))
}

// ───────────────────────── icons ─────────────────────────
const ic = (name, cls = 'i') => {
  const b = TABLER.icons[name]?.body
  if (!b) throw new Error('icon ' + name)
  return `<svg class="${cls}" viewBox="0 0 24 24" aria-hidden="true" focusable="false">${b}</svg>`
}

// ───────────────────────── CSS ─────────────────────────
function css(t) {
  return `
@font-face{font-family:"Poppins";font-weight:400;font-display:swap;src:url("${FONT}/poppins-400.ttf") format("truetype")}
@font-face{font-family:"Poppins";font-weight:500;font-display:swap;src:url("${FONT}/poppins-500.ttf") format("truetype")}
@font-face{font-family:"Poppins";font-weight:600;font-display:swap;src:url("${FONT}/poppins-600.ttf") format("truetype")}
@font-face{font-family:"Poppins";font-weight:700;font-display:swap;src:url("${FONT}/poppins-700.ttf") format("truetype")}
:root{
  color-scheme:${t.mode};
  --brand:${t.brand};--primary:${t.primary};--primary-hover:${t.primaryHover};--on-primary:${t.onPrimary};
  --canvas:${t.canvas};--panel:${t.panel};--inset:${t.inset};--line:${t.line};--line-soft:${t.lineSoft};
  --text:${t.text};--strong:${t.strong};--muted:${t.muted};
  --rail:${t.rail};--on-rail:${t.onRail};--rail-text:${t.railText};--rail-muted:${t.railMuted};--rail-active:${t.railActive};--rail-hover:${t.railHover};--rail-line:${t.railLine};--rail-card:${t.railCard};--rail-accent:${t.railAccent};
  --band-muted:${t.bandMuted};--live:${t.live};
  --brand-tint:${t.brandTint};--brand-tint-line:${t.brandTintLine};--primary-on-tint:${t.primaryOnTint};
  --on-error:${t.onError};--success:${t.success};--info:${t.info};--warning:${t.warning};--error:${t.error};
  --success-tint:${t.successTint};--info-tint:${t.infoTint};--warning-tint:${t.warningTint};--error-tint:${t.errorTint};
  --id-blue:${t.idBlue};--id-green:${t.idGreen};--id-violet:${t.idViolet};--id-teal:${t.idTeal};--id-amber:${t.idAmber};
  --r-sm:6px;--r-md:10px;--r-lg:14px;--r-xl:20px;
  --s1:4px;--s2:8px;--s3:12px;--s4:16px;--s5:20px;--s6:24px;--s8:32px;--s10:40px;--s12:48px;--s16:64px;
  --e1:${t.mode === 'dark' ? '0 0 0 1px var(--line-soft)' : '0 1px 2px rgba(27,24,48,.05),0 0 0 1px var(--line-soft)'};
  --e2:${t.mode === 'dark' ? '0 16px 40px -20px rgba(0,0,0,.7),0 0 0 1px var(--line)' : '0 12px 32px -18px rgba(27,24,48,.28),0 0 0 1px var(--line-soft)'};
  --ease:cubic-bezier(.2,.7,.2,1);
}
*{box-sizing:border-box}
html,body{margin:0}
body{font:400 14px/22px "Poppins",system-ui,sans-serif;color:var(--text);background:var(--canvas);-webkit-font-smoothing:antialiased;font-feature-settings:"tnum" 1}
.num,.kpi b,.price,td.num{font-variant-numeric:tabular-nums}
a{color:inherit;text-decoration:none}
button{font:inherit;color:inherit;border:0;background:none;cursor:pointer}
h1,h2,h3,p{margin:0}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.i{width:20px;height:20px;flex:none}
.i-sm{width:16px;height:16px;flex:none}
:focus-visible{outline:2px solid var(--primary);outline-offset:2px;border-radius:var(--r-sm)}
.rail :focus-visible,.band :focus-visible,.select :focus-visible,.dark-pane :focus-visible{outline-color:var(--rail-accent)}
::selection{background:var(--brand-tint-line)}
.skip{position:absolute;left:8px;top:-40px;background:var(--panel);padding:8px 12px;border-radius:var(--r-md);box-shadow:var(--e2);z-index:9}
.skip:focus{top:8px}

/* ── shell ── */
.app{display:grid;grid-template-columns:264px 1fr;min-height:100vh}
.rail{background:var(--rail);color:var(--rail-text)}
.rail-in{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:28px 16px 20px}
.wordmark{font:700 34px/1 "Poppins";letter-spacing:-.035em;color:var(--on-rail);padding:0 8px;display:inline-flex}
.wordmark .dot{color:var(--brand-dot,currentColor)}
.on-light .wordmark{color:var(--strong)} .on-light .wordmark .dot{color:var(--primary)}
.switcher{margin:28px 0 20px;display:flex;align-items:center;gap:12px;width:100%;padding:10px 12px;border-radius:var(--r-lg);background:var(--rail-card);text-align:left;box-shadow:inset 0 0 0 1px var(--rail-line)}
.switcher:hover{background:var(--rail-hover)}
.mono{display:grid;place-items:center;width:36px;height:36px;border-radius:999px;background:var(--primary);color:var(--on-primary);font:600 13px/1 "Poppins";flex:none;letter-spacing:.02em}
.rail .mono{background:var(--rail-accent);color:#1B1830}
.switcher b{display:block;color:var(--on-rail);font-weight:600;font-size:14px;line-height:20px}
.switcher small{display:block;color:var(--rail-muted);font-size:12px;line-height:16px}
.switcher .i{margin-left:auto;color:var(--rail-muted)}
.nav ul{list-style:none;margin:0;padding:0;display:grid;gap:2px}
.nav a{display:flex;align-items:center;gap:12px;min-height:44px;padding:0 12px;border-radius:var(--r-md);font-weight:500;font-size:15px;color:var(--rail-text);transition:background .15s var(--ease),color .15s var(--ease)}
.nav a:hover{background:var(--rail-hover);color:var(--on-rail)}
.nav a[aria-current="page"]{background:var(--rail-active);color:var(--on-rail);font-weight:600}
.nav .sep{height:1px;background:var(--rail-line);margin:14px 8px}
.nav .modules{color:var(--on-rail)}
.nav .badge-dot{margin-left:auto;width:8px;height:8px;border-radius:99px;background:var(--rail-accent)}
.nav .count{margin-left:auto;font-size:12px;font-weight:600;color:var(--rail-accent)}
.rail-foot{margin-top:auto}
.rail-label{font-size:12px;color:var(--rail-muted);padding:0 12px 6px}

.main{min-width:0;display:flex;flex-direction:column}
.topbar{height:72px;display:flex;align-items:center;gap:16px;padding:0 40px;background:var(--panel);border-bottom:1px solid var(--line-soft);position:sticky;top:0;z-index:5}
.crumbs ol{display:flex;gap:8px;list-style:none;margin:0;padding:0;color:var(--muted);font-size:14px}
.crumbs li+li::before{content:"/";margin-right:8px;color:var(--muted)}
.crumbs [aria-current]{color:var(--text);font-weight:500}
.search{margin-left:auto;display:flex;align-items:center;gap:10px;width:340px;height:42px;padding:0 12px;border-radius:var(--r-md);background:var(--inset);color:var(--muted);box-shadow:inset 0 0 0 1px var(--line-soft)}
.search input{all:unset;flex:1;color:var(--text);font-size:14px}
.search input::placeholder{color:var(--muted)}
.kbd{font-size:12px;line-height:18px;padding:0 6px;border-radius:var(--r-sm);box-shadow:inset 0 0 0 1px var(--line);color:var(--muted)}
.iconbtn{position:relative;display:grid;place-items:center;width:44px;height:44px;border-radius:999px;color:var(--text)}
.iconbtn:hover{background:var(--inset)}
.iconbtn .pip{position:absolute;top:8px;right:8px;min-width:18px;height:18px;border-radius:99px;background:var(--error);color:var(--on-error);font:600 11px/18px "Poppins";text-align:center;padding:0 5px;box-shadow:0 0 0 2px var(--panel)}
.avatar{display:grid;place-items:center;width:40px;height:40px;border-radius:999px;background:var(--brand-tint);color:var(--primary-on-tint);font:600 13px/1 "Poppins";box-shadow:inset 0 0 0 1px var(--brand-tint-line)}
.page{padding:40px 40px 64px;max-width:1240px;width:100%}

/* ── type ── */
.h1{font:600 34px/42px "Poppins";letter-spacing:-.025em;color:var(--strong)}
.h1-xl{font:600 42px/50px "Poppins";letter-spacing:-.03em;color:var(--strong)}
.lead{font-size:16px;line-height:24px;color:var(--muted);margin-top:6px}
.h2{font:600 20px/28px "Poppins";letter-spacing:-.01em;color:var(--strong)}
.h3{font:600 16px/24px "Poppins";color:var(--strong)}
.meta{font-size:13px;line-height:20px;color:var(--muted)}
.sec-head{display:flex;align-items:baseline;justify-content:space-between;margin:40px 0 14px}
.link{color:var(--primary);font-weight:500;display:inline-flex;align-items:center;gap:6px;border-radius:var(--r-sm)}
.link.quiet{color:var(--strong)}
.link:hover{text-decoration:underline;text-underline-offset:3px}

/* ── buttons ── */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:0 18px;border-radius:var(--r-md);font-weight:600;font-size:14px;white-space:nowrap;transition:background .15s var(--ease),box-shadow .15s var(--ease)}
.btn-primary{background:var(--primary);color:var(--on-primary)}
.btn-primary:hover{background:var(--primary-hover)}
.btn-quiet{background:var(--panel);color:var(--strong);box-shadow:inset 0 0 0 1px var(--line)}
.btn-quiet:hover{background:var(--inset)}
.btn-on-dark{background:#FFFFFF;color:#1B1830}
.btn-sm{min-height:36px;padding:0 14px;font-size:13px}

/* ── status : the Leezr dot + a word, never colour alone ── */
.st{display:inline-flex;align-items:center;gap:8px;font-size:13px;line-height:20px;font-weight:500;white-space:nowrap}
.st::before{content:"";width:10px;height:10px;border-radius:99px;flex:none;background:currentColor}
.st.ring::before{background:transparent;box-shadow:inset 0 0 0 2px currentColor}
.st.ok{color:var(--success)} .st.info{color:var(--info)} .st.warn{color:var(--warning)} .st.err{color:var(--error)} .st.neutral{color:var(--muted)}
.tag{white-space:nowrap;justify-self:start;display:inline-flex;align-items:center;height:24px;padding:0 10px;border-radius:999px;font-size:12px;font-weight:500;background:var(--inset);color:var(--text);box-shadow:inset 0 0 0 1px var(--line-soft)}

/* ── home ── */
.greet{display:flex;align-items:flex-end;justify-content:space-between;gap:24px}
.band{margin-top:28px;background:var(--rail);color:#fff;border-radius:var(--r-xl);padding:24px 28px 26px}
.band-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:18px}
.band-head h2{font:600 16px/24px "Poppins";color:#fff}
.band-head .live{display:inline-flex;align-items:center;gap:8px;font-size:13px;color:var(--band-muted)}
.band-head .live::before{content:"";width:8px;height:8px;border-radius:99px;background:var(--live)}
.kpis{display:grid;grid-template-columns:repeat(4,1fr)}
.kpi{display:block;padding:2px 24px;border-left:1px solid var(--rail-line);border-radius:0}
.kpi:first-child{border-left:0;padding-left:0}
.kpi b{display:block;font:600 38px/44px "Poppins";letter-spacing:-.02em;color:#fff}
.kpi span{display:block;font-weight:500;font-size:14px;line-height:20px;color:#fff;margin-top:4px}
.kpi small{display:block;font-size:13px;line-height:20px;color:var(--band-muted)}
.kpi:hover b{text-decoration:underline;text-decoration-thickness:2px;text-underline-offset:6px}
.split{display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:24px;align-items:start}
.panel{background:var(--panel);border-radius:var(--r-lg);box-shadow:var(--e1)}
.prio{list-style:none;margin:0;padding:6px 24px}
.prio li{display:grid;grid-template-columns:14px minmax(0,1fr) auto auto;align-items:center;gap:0 16px;padding:18px 0;border-top:1px solid var(--line-soft)}
.prio li:first-child{border-top:0}
.prio .d{width:10px;height:10px;border-radius:99px;align-self:start;margin-top:7px}
.prio .d.ring{box-shadow:inset 0 0 0 2px currentColor}
.prio .d.fill{background:currentColor}
.prio h3{font:600 15px/22px "Poppins";color:var(--strong)}
.prio p{font-size:13px;line-height:20px;color:var(--muted)}
.prio .src{color:var(--muted);font-size:12px;line-height:18px;margin-top:2px}
.prio .st{min-width:120px;justify-content:flex-start}
.prio .st::before{display:none}
.offer{background:var(--brand-tint);border-radius:var(--r-lg);padding:22px 24px 24px;box-shadow:inset 0 0 0 1px var(--brand-tint-line);position:relative}
.offer .kicker{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:var(--primary-on-tint)}
.offer .kicker .tag{background:var(--panel);height:22px;font-size:11px;color:var(--text)}
.offer h3{font:600 20px/28px "Poppins";color:var(--strong);margin-top:14px;letter-spacing:-.01em}
.offer p{color:var(--text);margin-top:4px}
.meter{height:8px;border-radius:99px;background:var(--panel);box-shadow:inset 0 0 0 1px var(--brand-tint-line);margin:16px 0 8px;overflow:hidden}
.meter i{display:block;height:100%;background:var(--primary);border-radius:99px}
.offer .btn{width:100%;margin-top:18px}
.offer .meta{color:var(--text)}
.offer .close{position:absolute;top:12px;right:12px;width:36px;height:36px;display:grid;place-items:center;border-radius:99px;color:var(--muted)}
.offer .close:hover{background:var(--panel)}
.tl{padding:24px 28px 22px}
.tl ol{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(var(--n,6),1fr);position:relative}
.tl li{position:relative;padding-top:30px;padding-right:12px}
.tl li::before{content:"";position:absolute;top:8px;left:0;right:0;height:2px;background:var(--line)}
.tl li.past::before{background:var(--text)}
.tl li:last-child::before{right:auto;width:0}
.tl li::after{content:"";position:absolute;top:3px;left:0;width:12px;height:12px;border-radius:99px;background:var(--panel);box-shadow:inset 0 0 0 2px var(--line)}
.tl li.past::after{background:var(--text);box-shadow:none}
.tl li.now::after{width:16px;height:16px;top:1px;left:-2px;background:var(--panel);box-shadow:inset 0 0 0 4px var(--primary)}
.tl time{display:block;font-weight:600;font-size:14px;color:var(--strong)}
.tl li.now time{color:var(--primary)}
.tl span{display:block;font-size:13px;line-height:20px;color:var(--muted)}
.tl .st{margin-top:6px;display:inline-flex}

/* ── catalogue ── */
.tabs{display:inline-flex;gap:4px;padding:4px;border-radius:var(--r-md);background:var(--inset);box-shadow:inset 0 0 0 1px var(--line-soft);margin-top:24px}
.tabs a{display:inline-flex;align-items:center;gap:8px;height:38px;padding:0 16px;border-radius:8px;font-weight:500;color:var(--text)}
.tabs a:hover{background:var(--panel)}
.tabs a[aria-current="page"]{background:var(--panel);color:var(--strong);font-weight:600;box-shadow:var(--e1)}
.tabs .n{font-size:12px;color:var(--muted)}
.select{margin-top:28px;background:var(--rail);border-radius:var(--r-xl);color:#fff;display:grid;grid-template-columns:minmax(0,1fr) 380px;align-items:center;gap:32px;padding:36px 40px;overflow:hidden}
.select .lab{font-size:13px;font-weight:500;color:var(--rail-accent)}
.select h2{font:600 30px/38px "Poppins";letter-spacing:-.02em;color:#fff;margin-top:10px}
.select p{color:var(--band-muted);font-size:15px;line-height:24px;margin-top:10px;max-width:56ch}
.select .btn{margin-top:22px}
.hub{width:100%;height:auto;display:block}
.sol{list-style:none;margin:0;padding:0 24px}
.sol li{display:grid;grid-template-columns:56px minmax(0,1fr) 170px 150px 36px;align-items:center;gap:20px;padding:20px 0;border-top:1px solid var(--line-soft)}
.sol li:first-child{border-top:0}
.tile{width:56px;height:56px;border-radius:var(--r-lg);display:grid;place-items:center;background:var(--inset);box-shadow:inset 0 0 0 1px var(--line-soft)}
.tile .i{width:26px;height:26px}
.sol h3{font:600 16px/24px "Poppins";color:var(--strong)}
.sol p{color:var(--text)}
.sol .why{font-size:13px;color:var(--muted);margin-top:2px}
.price{font-weight:600;color:var(--strong);text-align:right}
.price small{display:block;font-weight:400;font-size:12px;color:var(--muted)}
.sol .go{width:36px;height:36px;display:grid;place-items:center;border-radius:99px;color:var(--muted)}
.sol li:hover .go{background:var(--inset);color:var(--strong)}
.filters{display:flex;gap:8px;flex-wrap:wrap}
.chip{height:36px;padding:0 14px;border-radius:999px;font-size:13px;font-weight:500;background:var(--panel);box-shadow:inset 0 0 0 1px var(--line);display:inline-flex;align-items:center}
.chip[aria-pressed="true"]{background:var(--strong);color:var(--canvas);box-shadow:none}
.soon{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}
.soon article{background:var(--panel);border-radius:var(--r-lg);box-shadow:var(--e1);padding:22px 22px 20px;display:grid;grid-template-columns:48px 1fr;gap:4px 14px;align-items:center}
.soon .mono{width:48px;height:48px;grid-row:span 2;background:var(--inset);color:var(--strong);box-shadow:inset 0 0 0 1px var(--line);font-size:14px}
.soon h3{font:600 16px/22px "Poppins";color:var(--strong)}
.soon p{font-size:13px;line-height:20px;color:var(--muted)}
.soon .st{grid-column:1/-1;margin-top:12px}
.foot-note{margin-top:28px;font-size:13px;color:var(--muted)}

/* ── mes modules ── */
.cap{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:24px;margin-top:28px}
.cap .panel{padding:22px 24px}
.cap .row{display:flex;align-items:baseline;justify-content:space-between;gap:12px}
.cap .big{font:600 28px/34px "Poppins";color:var(--strong)}
.cap .big small{font-size:16px;font-weight:500;color:var(--muted)}
.cap .meter{background:var(--inset);box-shadow:inset 0 0 0 1px var(--line-soft)}
.cap .meter i{background:var(--warning)}
.todo{}
.todo .btn{margin-top:16px}
table{width:100%;border-collapse:collapse}
th{text-align:left;font-size:13px;font-weight:500;color:var(--muted);padding:12px 16px;border-bottom:1px solid var(--line)}
td{padding:16px;border-bottom:1px solid var(--line-soft);vertical-align:middle}
tr:last-child td{border-bottom:0}
td .mname{display:flex;align-items:center;gap:14px}
td .tile{width:40px;height:40px;border-radius:var(--r-md)}
td .tile .i{width:20px;height:20px}
td b{font-weight:600;color:var(--strong);display:block}
td .meta{display:block}
.feeds{display:flex;gap:6px;flex-wrap:wrap}

/* ── register ── */
.reg{display:grid;grid-template-columns:520px 1fr;min-height:100vh}
.dark-pane{background:var(--rail);color:var(--rail-text);padding:40px 48px;display:flex;flex-direction:column}
.dark-pane .wordmark{font-size:40px;padding:0}
.file{margin-top:auto;background:var(--rail-card);border-radius:var(--r-xl);box-shadow:inset 0 0 0 1px var(--rail-line);padding:24px}
.file-head{display:flex;gap:14px;align-items:center;padding-bottom:18px;border-bottom:1px solid var(--rail-line)}
.file-head .mono{width:48px;height:48px;font-size:15px;background:var(--rail-accent);color:#1B1830}
.file-head b{display:block;color:#fff;font-size:18px;line-height:26px;font-weight:600}
.file-head small{color:var(--rail-muted);font-size:13px}
.file dl{margin:0;display:grid}
.file dl div{display:grid;grid-template-columns:18px 1fr;gap:2px 12px;padding:14px 0;border-bottom:1px solid var(--rail-line)}
.file dl div:last-child{border-bottom:0;padding-bottom:0}
.file dt{grid-column:2;font-size:12px;color:var(--rail-muted)}
.file dd{grid-column:2;margin:0;color:#fff;font-weight:500}
.file .d{grid-row:span 2;width:10px;height:10px;border-radius:99px;margin-top:5px;background:#fff}
.file .d.ring{background:transparent;box-shadow:inset 0 0 0 2px #fff}
.file .d.off{background:transparent;box-shadow:inset 0 0 0 2px var(--rail-muted)}
.file dd.pending{color:var(--rail-muted);font-weight:400}
.dark-pane .src{margin:16px 0 auto;font-size:13px;color:var(--rail-muted)}
.form-pane{padding:40px 64px;display:flex;flex-direction:column}
.form-pane .top{display:flex;justify-content:flex-end;font-size:14px;color:var(--muted);gap:6px}
.steps{list-style:none;margin:48px 0 0;padding:0;display:flex;gap:8px;counter-reset:s}
.steps li{flex:1;counter-increment:s;font-size:13px;color:var(--muted);padding-top:12px;position:relative;font-weight:500}
.steps li::before{content:"";position:absolute;top:0;left:0;right:0;height:4px;border-radius:99px;background:var(--line)}
.steps li[aria-current]{color:var(--strong);font-weight:600}
.steps li[aria-current]::before{background:var(--primary)}
.steps li.done::before{background:var(--text)}
.form{max-width:560px;margin-top:48px}
.field{margin-top:28px}
.field label{display:block;font-weight:500;color:var(--strong);margin-bottom:8px}
.input{display:flex;align-items:center;gap:10px;height:52px;padding:0 16px;border-radius:var(--r-md);background:var(--panel);box-shadow:inset 0 0 0 1px var(--line);font-size:16px;color:var(--strong)}
.input.valid{box-shadow:inset 0 0 0 2px var(--success)}
.input .i{color:var(--success);margin-left:auto}
.hint{margin-top:8px}
.found{margin-top:24px;background:var(--panel);border-radius:var(--r-lg);box-shadow:var(--e1);padding:20px 22px}
.check{display:flex;gap:12px;align-items:flex-start;margin-top:14px}
.box{width:22px;height:22px;border-radius:6px;background:var(--primary);color:var(--on-primary);display:grid;place-items:center;flex:none;margin-top:1px}
.box .i{width:16px;height:16px}
.actions{display:flex;align-items:center;gap:16px;margin-top:32px}
.actions .btn{min-width:180px}

/* ── responsive ── */
.tabbar{display:none}
.m-inline{display:none}
.m-only{display:none}
@media (max-width:1180px){
  .page{padding:32px 28px 56px}
  .topbar{padding:0 28px}
  .search{width:260px}
  .split{grid-template-columns:1fr}
  .offer-col .sec-head{display:none}
  .offer-col{margin-top:24px}
  .offer{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:0 40px;align-items:end}
  .offer .kicker{grid-column:1/-1}
  .offer>div{grid-column:1}
  .offer .btn{grid-column:2;width:auto;margin-top:0}
  .sec-head.has-filters{flex-direction:column;align-items:flex-start;gap:12px}
  .soon article{grid-template-columns:1fr}
  .soon .mono{grid-row:auto;margin-bottom:10px}
  .select{grid-template-columns:1fr 300px}
  .sol li{grid-template-columns:56px minmax(0,1fr) 130px 36px}
  .sol .cat{display:none}
  .reg{grid-template-columns:400px 1fr}
  .dark-pane{padding:32px}
  .form-pane{padding:32px 40px}
  .kpi b{font-size:32px;line-height:38px}
  .kpi{padding:2px 16px}
}
@media (max-width:760px){
  body{font-size:15px}
  .app{grid-template-columns:1fr}
  .rail{display:none}
  .topbar{height:60px;padding:0 12px 0 16px;gap:4px}
  .topbar .crumbs,.topbar .search{display:none}
  .m-only{display:flex}
  .m-inline{display:inline}
  .offer-col .sec-head{display:none}
  .select .hubwrap{display:none}
  .sec-head{flex-direction:column;align-items:flex-start;gap:10px}
  .sec-head .filters{width:100%}
  .m-brand{display:flex;align-items:center;gap:10px;margin-right:auto}
  .m-brand .wordmark{font-size:26px;padding:0;color:var(--strong)}
  .m-brand .wordmark .dot{color:var(--primary)}
  .m-co{display:inline-flex;align-items:center;gap:6px;height:32px;padding:0 10px;border-radius:99px;background:var(--inset);font-size:13px;font-weight:600;color:var(--strong);box-shadow:inset 0 0 0 1px var(--line-soft)}
  .page{padding:20px 16px 112px}
  .h1{font-size:26px;line-height:34px}
  .h1-xl{font-size:30px;line-height:38px}
  .lead{font-size:15px}
  .greet{display:block}
  .band{padding:18px 18px 20px;margin-top:20px;border-radius:var(--r-lg)}
  .kpis{grid-template-columns:1fr 1fr;gap:16px 0}
  .kpi{padding:0 0 0 16px}
  .kpi:nth-child(odd){border-left:0;padding-left:0}
  .kpi b{font-size:28px;line-height:34px}
  .sec-head{margin:28px 0 10px}
  .prio{padding:2px 16px}
  .prio li{grid-template-columns:14px minmax(0,1fr);gap:10px 12px}
  .prio .st{grid-column:2;grid-row:2;min-width:0;justify-self:start;align-self:center}
  .prio .btn{grid-column:2;grid-row:2;justify-self:end}
  .offer{display:block;padding:20px}
  .offer .btn{width:100%;margin-top:16px}
  .tl{padding:16px 18px}
  .tl ol{grid-template-columns:1fr;gap:0}
  .tl li{padding:0 0 16px 28px}
  .tl li::before{top:12px;bottom:-4px;left:5px;right:auto;width:2px;height:auto}
  .tl li:last-child::before{display:none}
  .tl li::after{top:4px}
  .tl li.now::after{top:2px;left:3px}
  .tabs{display:flex;overflow-x:auto;width:100%;margin-top:18px}
  .tabs a{padding:0 12px;flex:none}
  .select{grid-template-columns:1fr;padding:24px 20px;gap:12px;border-radius:var(--r-lg)}
  .select h2{font-size:24px;line-height:32px}
  .select .hubwrap{order:-1;max-width:220px}
  .select .btn{width:100%}
  .sol{padding:0 16px}
  .sol li{grid-template-columns:48px minmax(0,1fr) 24px;gap:4px 14px;padding:16px 0}
  .sol .tile{width:48px;height:48px;grid-row:span 2;align-self:start}
  .sol .price{grid-column:2;text-align:left}
  .sol .price small{display:inline;margin-left:6px}
  .sol .go{grid-column:3;grid-row:1/3;width:24px}
  .filters{overflow-x:auto;flex-wrap:nowrap}
  .chip{flex:none}
  .soon{grid-template-columns:1fr;gap:10px}
  .soon article{grid-template-columns:48px 1fr}
  .soon .mono{grid-row:span 2;margin-bottom:0}
  .cap{grid-template-columns:1fr;gap:12px}
  .cap .row{flex-wrap:wrap;row-gap:4px}
  .cap .big small{white-space:nowrap}
  .tablewrap thead{display:none}
  .tablewrap tr{display:grid;grid-template-columns:1fr auto;gap:6px 12px;padding:14px 16px;border-bottom:1px solid var(--line-soft)}
  .tablewrap td{padding:0;border:0}
  .tablewrap td.c-feeds,.tablewrap td.c-last{grid-column:1/-1}
  .tablewrap td.c-act{grid-column:2;grid-row:1}
  .tablewrap td.c-state{grid-column:1}
  .tablewrap td.c-last{display:none}
  .tabbar{display:grid;grid-template-columns:repeat(5,1fr);position:sticky;bottom:0;background:var(--rail);padding:6px 6px calc(6px + env(safe-area-inset-bottom));z-index:6}
  .tabbar a{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:56px;border-radius:var(--r-md);font-size:11px;font-weight:500;color:var(--rail-text);position:relative}
  .tabbar a[aria-current="page"]{background:var(--rail-active);color:#fff;font-weight:600}
  .tabbar .i{width:22px;height:22px}
  .tabbar .badge-dot{position:absolute;top:8px;right:calc(50% - 18px);width:8px;height:8px;border-radius:99px;background:var(--rail-accent)}
  .reg{grid-template-columns:1fr}
  .dark-pane{padding:20px 16px 24px;order:2}
  .dark-pane .wordmark{display:none}
  .dark-pane .file{margin-top:0}
  .form-pane{padding:16px 16px 32px}
  .form-pane .top{justify-content:space-between;align-items:center}
  .steps{margin-top:24px;gap:4px}
  .steps li{font-size:0;padding-top:4px}
  .steps-m{display:block;margin-top:12px;font-size:13px;color:var(--muted)}
  .form{margin-top:20px}
  .actions{flex-direction:column-reverse;align-items:stretch}
}
@media (min-width:761px){.steps-m{display:none}}
/* drawer (“Plus”) : pure CSS, opened with #plus */
.drawer{display:none}
#plus:target{display:block;position:fixed;inset:0;z-index:20}
#plus .scrim{position:absolute;inset:0;background:rgba(10,9,20,.55)}
#plus .sheet{position:absolute;left:0;right:0;bottom:0;background:var(--rail);border-radius:20px 20px 0 0;padding:12px 16px 28px;color:var(--rail-text)}
#plus .grab{width:40px;height:4px;border-radius:99px;background:var(--rail-line);margin:0 auto 14px}
#plus .sheet .switcher{margin:0 0 12px}
/* render helper: the phone bar placed after the content for full-page captures */
.render-static .tabbar{position:static}
.render-static .page{padding-bottom:32px}
@media (prefers-reduced-motion:reduce){*{transition:none!important}}
`
}

// ───────────────────────── data ─────────────────────────
const NAV_COMPANY = [
  ['Accueil', 'home'], ['Équipe', 'users'], ['Planning et temps', 'calendar-time'], ['Opérations', 'clipboard-list'], ['Documents', 'files'], ['Finance', 'coin-euro'],
]
const NAV_EMPLOYEE = [
  ['Ma journée', 'home'], ['Mon planning', 'calendar-time'], ['Mes heures', 'clock'], ['Mes absences', 'beach'], ['Mes documents', 'files'], ['Mon profil', 'user'],
]

const DOMAINS = {
  logistique: {
    company: 'Transports Morel', mono: 'TM', user: 'Nicolas', userMono: 'NM',
    kpis: [['38', 'En activité', 'sur 42 salariés'], ['27', 'Tournées', '24 en cours, 3 terminées'], ['3', 'À traiter', 'dont 1 avant midi'], ['96 %', 'Couverture planning', '1 poste à pourvoir demain']],
    prio: [
      ['warn', 'fill', 'Contrat à préparer', 'Lucas Bernard, conducteur en CDD', 'Contrats · arrivée le 4 janvier', 'Échéance proche'],
      ['info', 'fill', '2 demandes de congés', 'Inès Caron et Malik Diallo', 'Congés · déposées hier', 'En attente'],
      ['neutral', 'ring', 'Planning de demain', 'Une affectation à compléter, tournée Rungis 06:00', 'Planning et temps', 'À compléter'],
    ],
    offer: ['Votre équipe grandit.', '42 collaborateurs actifs sur 45 inclus dans votre offre.', 42, 45],
    tl: [['06:00', 'Premiers départs', '12 tournées', 'past'], ['08:30', 'Prises de poste', '36 sur 38 prévues', 'past', ['warn', '1 retard']], ['09:00', 'Départs', '15 tournées', 'past'], ['11:42', 'Maintenant', '24 tournées en cours', 'now'], ['14:00', 'Relève', '9 personnes', ''], ['18:00', 'Retours prévus', '27 tournées', '']],
    sel: { lab: 'Sélection pour votre activité · Transport et logistique', h: 'Votre flotte. Votre équipe. Un seul espace.', p: '38 conducteurs sont sur la route chaque jour. Incidents professionnels centralise leurs déclarations et le traitement, au même endroit que l’équipe et le planning.', cta: 'Découvrir Incidents professionnels', nodes: [['Équipe', 'users'], ['Planning', 'calendar-time'], ['Flotte', 'truck'], ['Incidents', 'shield-check']] },
    soon: [['MO', 'Mobilic', 'Temps de conduite et de travail'], ['GE', 'Geotab', 'Télématique de flotte'], ['AZ', 'Amazon Logistics', 'Tournées de livraison AMZL']],
  },
  restauration: {
    company: 'Bistrot Lemaire', mono: 'BL', user: 'Camille', userMono: 'CL',
    kpis: [['12', 'En service', 'sur 16 salariés'], ['2', 'Absences du jour', '1 maladie, 1 congé'], ['3', 'À traiter', 'dont 1 avant le service'], ['92 %', 'Couverture planning', '2 postes à couvrir samedi soir']],
    prio: [
      ['warn', 'fill', 'Planning de samedi soir', 'Deux postes en salle à couvrir', 'Planning et temps · service de 19:00', 'Échéance proche'],
      ['info', 'fill', '1 demande de congés', 'Hugo Petit, commis de cuisine', 'Congés · déposée ce matin', 'En attente'],
      ['neutral', 'ring', 'Contrat d’extra à préparer', 'Sarah Benali, extra pour le 31 décembre', 'Contrats', 'À compléter'],
    ],
    offer: ['Votre équipe grandit.', '14 collaborateurs actifs sur 15 inclus dans votre offre.', 14, 15],
    tl: [['09:00', 'Mise en place', '5 personnes', 'past'], ['11:30', 'Service du midi', '12 en service', 'past', ['warn', '1 absence']], ['11:42', 'Maintenant', 'Service en cours', 'now'], ['15:00', 'Coupure', '', ''], ['18:30', 'Service du soir', '11 prévus', ''], ['23:30', 'Fermeture', '', '']],
    sel: { lab: 'Sélection pour votre activité · Restauration', h: 'Votre salle. Votre cuisine. Une seule équipe.', p: 'Vous recrutez des extras chaque mois. Parrainage transforme vos collaborateurs en ambassadeurs de recrutement.', cta: 'Découvrir Parrainage', nodes: [['Équipe', 'users'], ['Planning', 'calendar-time'], ['Contrats', 'writing-sign'], ['Parrainage', 'user-heart']] },
    soon: [],
  },
}

// ───────────────────────── components ─────────────────────────
function rail(d, { space = 'company', active = 'Accueil' } = {}) {
  const items = space === 'company' ? NAV_COMPANY : NAV_EMPLOYEE
  const li = ([label, icon]) => `<li><a href="#" ${label === active ? 'aria-current="page"' : ''}>${ic(icon)}<span>${label}</span></a></li>`
  return `<aside class="rail" aria-label="Barre latérale"><div class="rail-in">
  <a class="wordmark" href="#" aria-label="leezr, accueil">leezr<span class="dot">.</span></a>
  <button class="switcher" type="button" aria-haspopup="listbox" aria-label="Changer d’entreprise : ${d.company}, ${space === 'company' ? 'espace entreprise' : 'espace collaborateur'}">
    <span class="mono" aria-hidden="true">${d.mono}</span>
    <span><b>${d.company}</b><small>${space === 'company' ? 'Espace entreprise' : 'Espace collaborateur'}</small></span>${ic('selector')}
  </button>
  <nav class="nav" aria-label="Navigation principale">
    <ul>${items.map(li).join('')}</ul>
    ${space === 'company' ? `<div class="sep" role="presentation"></div>
    <ul><li><a href="#" class="modules" ${active.startsWith('Modules') ? 'aria-current="page"' : ''}>${ic('layout-grid')}<span>Modules</span><span class="badge-dot" aria-hidden="true"></span><span class="sr">, 1 module à configurer</span></a></li></ul>` : ''}
  </nav>
  <nav class="nav rail-foot" aria-label="Réglages">
    <ul><li><a href="#">${ic('settings')}<span>${space === 'company' ? 'Paramètres' : 'Préférences'}</span></a></li></ul>
  </nav>
</div></aside>`
}

function topbar(d, crumbs, { space = 'company' } = {}) {
  return `<header class="topbar">
  <div class="m-only m-brand"><a class="wordmark" href="#" aria-label="leezr, accueil">leezr<span class="dot">.</span></a><a class="m-co" href="#plus" aria-label="Changer d’entreprise">${space === 'company' ? d.mono : 'LB'}${ic('selector', 'i-sm')}</a></div>
  <nav class="crumbs" aria-label="Fil d’Ariane"><ol>${crumbs.map((c, i) => `<li ${i === crumbs.length - 1 ? 'aria-current="page"' : ''}>${c}</li>`).join('')}</ol></nav>
  <label class="search">${ic('search')}<span class="sr">Rechercher dans Leezr</span><input type="search" placeholder="Rechercher"><span class="kbd" aria-hidden="true">⌘ K</span></label>
  <button class="iconbtn m-only" type="button" aria-label="Rechercher">${ic('search')}</button>
  <button class="iconbtn" type="button" aria-label="Notifications, 2 non lues">${ic('bell')}<span class="pip" aria-hidden="true">2</span></button>
  <button class="avatar" type="button" aria-label="Votre compte">${space === 'company' ? d.userMono : 'LB'}</button>
</header>`
}

function tabbar(space = 'company', active = 'Accueil') {
  const items = space === 'company'
    ? [['Accueil', 'home'], ['Équipe', 'users'], ['Planning', 'calendar-time'], ['Modules', 'layout-grid'], ['Plus', 'menu-2']]
    : [['Ma journée', 'home'], ['Planning', 'calendar-time'], ['Heures', 'clock'], ['Documents', 'files'], ['Plus', 'menu-2']]
  return `<nav class="tabbar" aria-label="Navigation principale">${items.map(([l, i]) => `<a href="${l === 'Plus' ? '#plus' : '#'}" ${l === active ? 'aria-current="page"' : ''}>${ic(i)}<span>${l}</span>${l === 'Modules' ? '<span class="badge-dot" aria-hidden="true"></span><span class="sr">, 1 module à configurer</span>' : ''}</a>`).join('')}</nav>`
}

function drawer(d, space = 'company') {
  const items = space === 'company' ? [['Opérations', 'clipboard-list'], ['Documents', 'files'], ['Finance', 'coin-euro'], ['Paramètres', 'settings']] : [['Mes absences', 'beach'], ['Mon profil', 'user'], ['Préférences', 'settings']]
  return `<div class="drawer" id="plus" role="dialog" aria-modal="true" aria-label="Plus de navigation"><a class="scrim" href="#" aria-label="Fermer"></a><div class="sheet"><div class="grab"></div>
  <button class="switcher" type="button"><span class="mono">${d.mono}</span><span><b>${d.company}</b><small>Espace entreprise · changer</small></span>${ic('selector')}</button>
  <nav class="nav" aria-label="Plus"><ul>${items.map(([l, i]) => `<li><a href="#">${ic(i)}<span>${l}</span></a></li>`).join('')}</ul></nav></div></div>`
}

function shell(t, d, { title, crumbs, active, body, space = 'company', tabActive }) {
  return doc(t, title, `<a class="skip" href="#main">Aller au contenu</a>
<div class="app">
${rail(d, { space, active })}
<div class="main">
${topbar(d, crumbs, { space })}
<main id="main" class="page" tabindex="-1">
${body}
</main>
${tabbar(space, tabActive || active)}
</div>
</div>
${drawer(d, space)}`)
}

function doc(t, title, inner) {
  return `<!DOCTYPE html>
<html lang="fr" data-theme="${t.mode}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${title} — LEEZR ONE (maquette)</title>
<!-- LEEZR ONE · maquette statique haute fidélité · aucune requête réseau · police Poppins (OFL 1.1) servie depuis resources/fonts/poppins · icônes Tabler (MIT) en ligne
     Tokens générés par buildPalette('${t.mode}', '${t.brand}') du moteur resources/js/core/theme/palette.js. Données fictives ; prix illustratifs. -->
<style>${css(t)}</style>
</head>
<body>
${inner}
</body>
</html>
`
}

// ───────────────────────── pages ─────────────────────────
function home(t, dk = 'logistique') {
  const d = DOMAINS[dk]
  const body = `
<div class="greet"><div>
  <h1 class="h1">Bonjour, ${d.user}.</h1>
  <p class="lead">Mardi 16 décembre. Voici ce qui se passe chez ${d.company} aujourd’hui.</p>
</div></div>

<section class="band" aria-labelledby="day">
  <div class="band-head"><h2 id="day">Votre journée</h2><span class="live">En direct · mis à jour à 11:42</span></div>
  <div class="kpis">${d.kpis.map(([n, l, s]) => `<a class="kpi" href="#"><b>${n}</b><span>${l}</span><small>${s}</small></a>`).join('')}</div>
</section>

<div class="split">
  <section aria-labelledby="prio">
    <div class="sec-head"><h2 class="h2" id="prio">Vos priorités</h2><a class="link quiet" href="#">Tout consulter ${ic('arrow-right', 'i-sm')}</a></div>
    <div class="panel"><ul class="prio">${d.prio.map(([tone, shape, h, p, src, st]) => `
      <li><span class="d ${shape}" style="color:var(--${tone === 'warn' ? 'warning' : tone === 'info' ? 'info' : 'muted'})" aria-hidden="true"></span>
        <div><h3>${h}</h3><p>${p}</p><p class="src">${src}</p></div>
        <span class="st ${tone}${shape === 'ring' ? ' ring' : ''}">${st}</span>
        <a class="btn btn-quiet btn-sm" href="#">Traiter<span class="sr"> : ${h}</span> ${ic('arrow-right', 'i-sm')}</a></li>`).join('')}
    </ul></div>
  </section>
  <section class="offer-col" aria-labelledby="offer">
    <div class="sec-head" aria-hidden="true" style="visibility:hidden"><span class="h2">.</span></div>
    <div class="offer">
      <div class="kicker">Leezr vous accompagne <span class="tag">Offre</span></div>
      <button class="close" type="button" aria-label="Masquer cette suggestion">${ic('x', 'i-sm')}</button>
      <div><h3 id="offer">${d.offer[0]}</h3><p>${d.offer[1]}</p>
      <div class="meter" role="meter" aria-valuemin="0" aria-valuemax="${d.offer[3]}" aria-valuenow="${d.offer[2]}" aria-label="Collaborateurs inclus utilisés"><i style="width:${(d.offer[2] / d.offer[3] * 100).toFixed(1)}%"></i></div>
      <p class="meta">${d.offer[3] - d.offer[2]} places restantes dans votre offre actuelle.</p></div>
      <a class="btn btn-primary" href="#">Comparer les solutions</a>
    </div>
  </section>
</div>

<section aria-labelledby="act">
  <div class="sec-head"><h2 class="h2" id="act">Activité de l’entreprise</h2><span class="meta">Aujourd’hui</span></div>
  <div class="panel tl"><ol style="--n:${d.tl.length}">${d.tl.map(([tm, l, s, cls, st]) => `
    <li class="${cls}" ${cls === 'now' ? 'aria-current="time"' : ''}><time>${cls === 'now' ? 'Maintenant' : tm}</time><span>${cls === 'now' ? tm + ' · ' + s : l}</span>${cls === 'now' ? '' : `<span>${s}</span>`}${st ? `<span class="st ${st[0]}">${st[1]}</span>` : ''}</li>`).join('')}
  </ol></div>
</section>`
  return shell(t, d, { title: 'Accueil', crumbs: [d.company, 'Accueil'], active: 'Accueil', body })
}

function homeEmployee(t) {
  const d = DOMAINS.logistique
  const body = `
<h1 class="h1">Bonjour, Lucas.</h1>
<p class="lead">Mardi 16 décembre. Votre journée chez Transports Morel.</p>
<section class="band" aria-labelledby="day">
  <div class="band-head"><h2 id="day">Votre journée</h2><span class="live">En direct · mis à jour à 11:42</span></div>
  <div class="kpis">
    <a class="kpi" href="#"><b>06:00</b><span>Prise de poste</span><small>Pointée à 05:56</small></a>
    <a class="kpi" href="#"><b>5 h 46</b><span>Temps de travail</span><small>Fin prévue à 13:30</small></a>
    <a class="kpi" href="#"><b>12 j</b><span>Congés restants</span><small>Au 31 mai 2027</small></a>
    <a class="kpi" href="#"><b>2</b><span>À faire</span><small>dont 1 signature</small></a>
  </div>
</section>
<section aria-labelledby="prio">
  <div class="sec-head"><h2 class="h2" id="prio">À faire</h2></div>
  <div class="panel"><ul class="prio">
    <li><span class="d fill" style="color:var(--warning)" aria-hidden="true"></span><div><h3>Signer votre contrat</h3><p>CDD conducteur, à signer avant le 4 janvier</p><p class="src">Envoyé par Transports Morel hier</p></div><span class="st warn">Échéance proche</span><a class="btn btn-quiet btn-sm" href="#">Signer ${ic('arrow-right', 'i-sm')}</a></li>
    <li><span class="d ring" style="color:var(--muted)" aria-hidden="true"></span><div><h3>Fournir votre permis de conduire</h3><p>Copie recto verso demandée</p><p class="src">Mes documents</p></div><span class="st neutral ring">À fournir</span><a class="btn btn-quiet btn-sm" href="#">Envoyer ${ic('arrow-right', 'i-sm')}</a></li>
  </ul></div>
</section>
<section aria-labelledby="act">
  <div class="sec-head"><h2 class="h2" id="act">Votre service</h2><span class="meta">Aujourd’hui</span></div>
  <div class="panel tl"><ol style="--n:4">
    <li class="past"><time>06:00</time><span>Prise de poste</span><span>Dépôt de Rungis</span></li>
    <li class="now" aria-current="time"><time>Maintenant</time><span>11:42 · En tournée, Rungis 2</span></li>
    <li><time>13:30</time><span>Fin de service</span><span>Retour au dépôt</span></li>
    <li><time>Demain</time><span>Repos</span><span>Prochain poste jeudi 06:00</span></li>
  </ol></div>
</section>`
  return shell(t, d, { title: 'Ma journée', crumbs: ['Transports Morel', 'Ma journée'], active: 'Ma journée', body, space: 'employee' })
}

function hub(nodes) {
  const pos = [[60, 52], [320, 52], [60, 228], [320, 228]]
  return `<svg class="hub" viewBox="0 0 380 280" role="img" aria-label="Leezr relie ${nodes.map(n => n[0]).join(', ')}">
  ${pos.map(([x, y]) => `<line x1="190" y1="140" x2="${x}" y2="${y}" stroke="${'var(--rail-line)'}" stroke-width="2"/>`).join('')}
  <line x1="190" y1="140" x2="320" y2="228" stroke="var(--rail-accent)" stroke-width="2" stroke-dasharray="5 6"/>
  ${nodes.map(([l, i], k) => { const [x, y] = pos[k]; const last = k === 3; return `<g transform="translate(${x - 28} ${y - 28})">
    <rect width="56" height="56" rx="14" fill="${last ? 'var(--rail)' : 'var(--rail-card)'}" stroke="${last ? 'var(--rail-accent)' : 'var(--rail-line)'}" stroke-width="${last ? 2 : 1}" ${last ? 'stroke-dasharray="5 5"' : ''}/>
    <g transform="translate(16 16)" style="color:${last ? 'var(--rail-accent)' : 'var(--rail-text)'}"><svg width="24" height="24" viewBox="0 0 24 24">${TABLER.icons[i].body}</svg></g>
    <text x="28" y="${y < 140 ? -10 : 76}" text-anchor="middle" fill="${last ? 'var(--rail-accent)' : 'var(--band-muted)'}" font-family="Poppins" font-size="15" font-weight="500">${l}</text></g>` }).join('')}
  <g transform="translate(152 102)"><rect width="76" height="76" rx="20" fill="var(--primary)"/><text x="38" y="50" text-anchor="middle" fill="var(--on-primary)" font-family="Poppins" font-weight="700" font-size="34" letter-spacing="-1">l.</text></g>
</svg>`
}

const SOLUTIONS = [
  ['shield-check', 'idBlue', 'Incidents professionnels', 'Centralisez les déclarations et le traitement des incidents.', 'Conformité', ['14,99 €', 'HT par mois']],
  ['user-heart', 'idGreen', 'Parrainage', 'Transformez vos collaborateurs en ambassadeurs de recrutement.', 'Recrutement', ['Sur devis', 'selon votre effectif']],
  ['scale', 'idViolet', 'Discipline', 'Structurez vos procédures et leur traçabilité.', 'Ressources humaines', ['Sur devis', 'selon votre effectif']],
]

function catalogue(t, dk = 'logistique') {
  const d = DOMAINS[dk]
  const body = `
<h1 class="h1-xl">Développez votre entreprise.</h1>
<p class="lead">Découvrez les services qui enrichissent votre espace Leezr.</p>
${tabs('Découvrir')}
<section class="select" aria-labelledby="sel">
  <div><p class="lab">${d.sel.lab}</p><h2 id="sel">${d.sel.h}</h2><p>${d.sel.p}</p>
  <a class="btn btn-on-dark" href="#">${d.sel.cta} ${ic('arrow-right', 'i-sm')}</a></div>
  <div class="hubwrap">${hub(d.sel.nodes)}</div>
</section>
<section aria-labelledby="sols">
  <div class="sec-head has-filters"><h2 class="h2" id="sols">Les solutions pour votre entreprise</h2>
  <div class="filters" role="group" aria-label="Filtrer par domaine"><button class="chip" aria-pressed="true">Toutes · 3</button><button class="chip" aria-pressed="false">Ressources humaines</button><button class="chip" aria-pressed="false">Conformité</button><button class="chip" aria-pressed="false">Recrutement</button></div></div>
  <div class="panel"><ul class="sol">${(dk === 'restauration' ? [SOLUTIONS[1], SOLUTIONS[2], SOLUTIONS[0]] : SOLUTIONS).map(([i, hue, n, b, cat, pr]) => `
    <li><span class="tile" style="color:var(--${hue === 'idBlue' ? 'id-blue' : hue === 'idGreen' ? 'id-green' : 'id-violet'})">${ic(i)}</span>
      <div><h3><a href="#">${n}</a></h3><p>${b}</p></div>
      <span class="tag cat">${cat}</span>
      <p class="price">${pr[0]}<small>${pr[1]}</small></p>
      <a class="go" href="#" aria-label="Découvrir ${n}">${ic('chevron-right')}</a></li>`).join('')}
  </ul></div>
</section>
${d.soon.length ? `<section aria-labelledby="soon">
  <div class="sec-head"><h2 class="h2" id="soon">Futures intégrations professionnelles</h2><span class="meta">Pas encore disponibles</span></div>
  <div class="soon">${d.soon.map(([m, n, s]) => `<article><span class="mono" aria-hidden="true">${m}</span><h3>${n}</h3><p>${s}</p><span class="st neutral ring">À venir</span></article>`).join('')}</div>
</section>` : ''}
<p class="foot-note">Prix hors taxes, à titre indicatif. Le montant exact, au prorata, s’affiche au récapitulatif avant toute activation.</p>`
  return shell(t, d, { title: 'Modules', crumbs: [d.company, 'Modules', 'Découvrir'], active: 'Modules', tabActive: 'Modules', body })
}

function tabs(active) {
  return `<nav class="tabs" aria-label="Vues des modules">${[['Découvrir'], ['Mes modules', '9'], ['Intégrations'], ['Nouveautés']].map(([l, n]) => `<a href="#" ${l === active ? 'aria-current="page"' : ''}>${l}${n ? `<span class="n">${n}</span>` : ''}</a>`).join('')}</nav>`
}

const INSTALLED = [
  ['users', 'idViolet', 'Équipe', 'Inclus', ['ok', 'En service'], ['Planning', 'Paie', 'Documents'], 'Aujourd’hui, 09:12', 'Ouvrir'],
  ['calendar-time', 'idBlue', 'Planning et temps', '', ['ok', 'En service'], ['Paie', 'Activité'], 'Aujourd’hui, 11:30', 'Ouvrir'],
  ['beach', 'idTeal', 'Congés', '', ['ok', 'En service'], ['Planning', 'Paie'], 'Hier, 17:04', 'Ouvrir'],
  ['writing-sign', 'idAmber', 'Contrats', '', ['warn ring', 'À configurer'], ['Signature', 'Documents'], '2 modèles à préparer', 'Configurer'],
  ['file-text', 'idBlue', 'Signature électronique', '', ['ok', 'En service'], ['Contrats', 'Documents'], 'Hier, 10:20', 'Ouvrir'],
  ['files', 'idViolet', 'Documents', 'Inclus', ['ok', 'En service'], ['Équipe'], 'Aujourd’hui, 08:02', 'Ouvrir'],
  ['receipt', 'idGreen', 'Paie', '', ['ok', 'En service'], ['Finance'], 'Clôture de décembre le 31', 'Ouvrir'],
  ['truck', 'idTeal', 'Expéditions', '', ['ok', 'En service'], ['Activité'], 'Aujourd’hui, 11:41', 'Ouvrir'],
  ['route', 'idAmber', 'Suivi de flotte', 'Inclus', ['neutral ring', 'Non activé'], ['Planning'], 'Inclus dans votre offre', 'Activer'],
]
function mesModules(t) {
  const d = DOMAINS.logistique
  const hueVar = h => ({ idViolet: 'id-violet', idBlue: 'id-blue', idTeal: 'id-teal', idAmber: 'id-amber', idGreen: 'id-green' }[h])
  const body = `
<h1 class="h1-xl">Développez votre entreprise.</h1>
<p class="lead">Ce qui tourne dans votre espace, ce qu’il reste à configurer et votre capacité.</p>
${tabs('Mes modules')}
<div class="cap">
  <section class="panel todo" aria-labelledby="todo">
    <span class="st warn ring">1 module à configurer</span>
    <h2 class="h3" id="todo" style="margin-top:10px">Contrats n’est pas encore prêt</h2>
    <p>Préparez vos 2 modèles de contrat (CDI, CDD) : les prochaines embauches les utiliseront, puis la signature électronique.</p>
    <a class="btn btn-primary" href="#">Préparer les modèles de contrat</a>
  </section>
  <section class="panel" aria-labelledby="cap">
    <div class="row"><h2 class="h3" id="cap">Votre capacité</h2><a class="link" href="#">Comparer les solutions ${ic('arrow-right', 'i-sm')}</a></div>
    <div class="row" style="margin-top:12px"><p class="big num">42 <small>sur 45 collaborateurs</small></p><span class="st warn">Presque complet</span></div>
    <div class="meter" role="meter" aria-valuemin="0" aria-valuemax="45" aria-valuenow="42" aria-label="Collaborateurs actifs"><i style="width:93.3%"></i></div>
    <p class="meta">Offre Pro (illustrative) · 9 modules dans votre espace, dont 3 inclus d’office.</p>
  </section>
</div>
<section aria-labelledby="inst">
  <div class="sec-head"><h2 class="h2" id="inst">Modules de votre espace</h2><span class="meta">8 en service · 1 à configurer · 1 inclus non activé</span></div>
  <div class="panel tablewrap"><table>
    <caption class="sr">Modules installés, leur état et ce qu’ils alimentent</caption>
    <thead><tr><th scope="col">Module</th><th scope="col">État</th><th scope="col">Alimente</th><th scope="col">Dernière activité</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
    <tbody>${INSTALLED.map(([i, h, n, inc, st, feeds, last, act]) => `
      <tr><td><div class="mname"><span class="tile" style="color:var(--${hueVar(h)})">${ic(i)}</span><span><b>${n}</b>${inc ? `<span class="meta">${inc === 'Inclus' ? 'Inclus dans votre offre' : inc}</span>` : ''}</span></div></td>
      <td class="c-state"><span class="st ${st[0]}">${st[1]}</span></td>
      <td class="c-feeds"><div class="feeds"><span class="meta m-inline" style="margin-right:2px">Alimente</span>${feeds.map(f => `<span class="tag">${f}</span>`).join('')}</div></td>
      <td class="c-last meta">${last}</td>
      <td class="c-act" style="text-align:right">${act === 'Configurer' ? `<a class="btn btn-quiet btn-sm" href="#">Configurer</a>` : `<a class="btn btn-quiet btn-sm" href="#">${act}<span class="sr"> ${n}</span></a>`}</td></tr>`).join('')}
    </tbody></table></div>
</section>`
  return shell(t, d, { title: 'Mes modules', crumbs: [d.company, 'Modules', 'Mes modules'], active: 'Modules', tabActive: 'Modules', body })
}

const REG = {
  salon: { name: 'Salon Hélène Martin', mono: 'HM', where: 'Coiffure · Lyon 3e', siret: '812 345 678 00021', naf: '96.02A · Coiffure', staff: '6 salariés', idcc: 'Coiffure et professions connexes', idccN: 'IDCC 2596', prep: 'Planning, congés, contrats' },
  bistrot: { name: 'Bistrot Lemaire', mono: 'BL', where: 'Restauration · Nantes', siret: '853 210 947 00018', naf: '56.10A · Restauration traditionnelle', staff: '16 salariés', idcc: 'Hôtels, cafés, restaurants (HCR)', idccN: 'IDCC 1979', prep: 'Planning, congés, contrats d’extra' },
}
function register(t, k) {
  const r = REG[k]
  const steps = ['Entreprise', 'Votre configuration', 'Compte', 'Récapitulatif']
  return doc(t, 'Créer votre espace', `<a class="skip" href="#main">Aller au formulaire</a>
<div class="reg">
  <aside class="dark-pane" aria-label="Votre fiche entreprise">
    <a class="wordmark" href="#" aria-label="leezr, retour au site">leezr<span class="dot">.</span></a>
    <div class="file" aria-live="polite">
      <div class="file-head"><span class="mono" aria-hidden="true">${r.mono}</span><div><b>${r.name}</b><small>${r.where}</small></div></div>
      <dl>
        <div><span class="d" aria-hidden="true"></span><dt>SIRET · trouvé</dt><dd class="num">${r.siret}</dd></div>
        <div><span class="d" aria-hidden="true"></span><dt>Activité · trouvée</dt><dd>${r.naf}</dd></div>
        <div><span class="d" aria-hidden="true"></span><dt>Effectif déclaré · trouvé</dt><dd>${r.staff}</dd></div>
        <div><span class="d ring" aria-hidden="true"></span><dt>Convention collective · à confirmer</dt><dd>${r.idcc} <span style="color:var(--rail-muted);font-weight:400">· ${r.idccN}</span></dd></div>
        <div><span class="d off" aria-hidden="true"></span><dt>Ce que Leezr préparera · étape suivante</dt><dd class="pending">${r.prep}, réglés selon votre convention</dd></div>
      </dl>
    </div>
    <p class="src">Identité issue du répertoire officiel des entreprises. Rien n’est créé avant le récapitulatif.</p>
  </aside>
  <main id="main" class="form-pane" tabindex="-1">
    <div class="top"><span class="m-only m-brand"><span class="wordmark" style="font:700 26px/1 Poppins;letter-spacing:-.035em;color:var(--strong)">leezr<span class="dot" style="color:var(--primary)">.</span></span></span><span>Déjà un espace ? <a class="link" href="#">Se connecter</a></span></div>
    <ol class="steps" aria-label="Étapes de l’inscription">${steps.map((s, i) => `<li ${i === 0 ? 'aria-current="step"' : ''}>${s}</li>`).join('')}</ol>
    <p class="steps-m">Étape 1 sur 4 · Entreprise</p>
    <form class="form" onsubmit="return false">
      <h1 class="h1">Votre entreprise</h1>
      <p class="lead">Saisissez votre SIRET : Leezr retrouve le reste et prépare votre espace selon votre métier.</p>
      <div class="field"><label for="siret">Numéro SIRET</label>
        <div class="input valid"><input id="siret" value="${r.siret}" inputmode="numeric" autocomplete="off" style="all:unset;flex:1" aria-describedby="siret-ok">${ic('circle-check')}</div>
        <p class="hint st ok" id="siret-ok">Entreprise trouvée : ${r.name}</p></div>
      <div class="found">
        <p class="meta">Convention collective proposée</p>
        <p class="h3" style="margin-top:2px">${r.idcc} <span class="meta" style="display:inline">· ${r.idccN}</span></p>
        <label class="check"><span class="box" aria-hidden="true">${ic('check')}</span><input type="checkbox" checked class="sr"><span>C’est bien la convention de mon entreprise.<span class="meta" style="display:block">Sinon, vous la choisirez à l’étape suivante.</span></span></label>
      </div>
      <div class="actions"><button class="btn btn-primary" type="submit">Continuer ${ic('arrow-right', 'i-sm')}</button><span class="meta">Environ 3 minutes au total</span></div>
    </form>
  </main>
</div>`)
}

// ───────────────────────── build ─────────────────────────
const LEEZR = P.LEEZR_BRAND, TEAL = '#0F766E'
const L = tokens('light', LEEZR), D = tokens('dark', LEEZR), LT = tokens('light', TEAL), DT = tokens('dark', TEAL)
const files = {
  'accueil-light.html': home(L), 'accueil-dark.html': home(D),
  'accueil-light-marque-teal.html': home(LT),
  'accueil-light-espace-collaborateur.html': homeEmployee(L),
  'accueil-light-restauration.html': home(L, 'restauration'),
  'catalogue-light.html': catalogue(L), 'catalogue-dark.html': catalogue(D),
  'catalogue-light-restauration.html': catalogue(L, 'restauration'),
  'votre-leezr-light.html': mesModules(L),
  'inscription-light.html': register(L, 'salon'), 'inscription-dark.html': register(D, 'bistrot'),
}
for (const [f, h] of Object.entries(files)) fs.writeFileSync(`${OUT}/${f}`, h)
const report = { light: checks(L), dark: checks(D), tealLight: checks(LT), tealDark: checks(DT), tokens: { L, D, LT, DT } }
fs.writeFileSync(new URL('./contrast.json', import.meta.url), JSON.stringify(report, null, 1))
for (const [k, rows] of Object.entries(report)) if (Array.isArray(rows)) { const bad = rows.filter(r => !r.pass); console.log(k, bad.length ? 'FAIL ' + bad.map(b => b.k + ' ' + b.r).join('; ') : 'all ≥ 4.5', 'min', Math.min(...rows.map(r => r.r))) }
