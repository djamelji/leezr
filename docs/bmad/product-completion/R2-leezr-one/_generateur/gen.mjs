// LEEZR ONE — static high-fidelity mock generator (design only, no app code).
// Tokens are derived from the canonical theme engine (resources/js/core/theme/palette.js) so the mock is implementable.
import fs from 'node:fs'
import * as P from '/Users/djamel/Sites/leezr/resources/js/core/theme/palette.js'

const OUT = '/Users/djamel/Sites/leezr-pc/docs/bmad/product-completion/R2-leezr-one'
const TABLER = JSON.parse(fs.readFileSync('/Users/djamel/Sites/leezr/node_modules/@iconify-json/tabler/icons.json'))
const FONT = '../../../../resources/fonts/poppins' // OFL 1.1 Poppins, shipped by the app

// ───────────────────────── tokens ─────────────────────────
// D2 (2026-12-16) : proposed light canvas, one step stronger than the engine default #F8F7FA (panel/canvas 1.07 → 1.11).
// Passed as the EXISTING per-mode `background` override of buildPalette (PALETTE_TOKENS) — no new mechanism.
export const CANVAS_PROPOSAL = '#F3F2F7'

// nav : 'light' | 'dark' — what the EXISTING Platform › Paramètres › Thème settings produce :
//   theme light + semi_dark off → 'light' ; theme light + semi_dark on → 'dark' (Vuexy VThemeProvider, opposite theme) ;
//   theme dark → 'dark'. The nav colour is never chosen here : it is the `surface` of the nav's theme.
export function tokens(mode, brand, { nav = mode === 'dark' ? 'dark' : 'light', canvas = mode === 'light' ? CANVAS_PROPOSAL : undefined } = {}) {
  const p = P.buildPalette(mode, brand, canvas ? { background: canvas } : {})
  const dark = mode === 'dark'
  const darkPrimary = P.buildPalette('dark', brand).primary
  const t = {
    mode, navMode: nav,
    brand: brand.toUpperCase(),
    primary: p.primary,
    primaryHover: p['primary-darken-1'],
    onPrimary: p['on-primary'],
    canvas: p.background,
    panel: p.surface,
    inset: dark ? P.mix(p.background, '#000000', 0.14) : P.mix(p.background, p['on-surface'], 0.045),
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
  // ── navigation tokens : derived from the theme of the nav (light or dark), never hard-coded ──
  if (nav === 'light') {
    Object.assign(t, {
      nav: t.panel, navText: t.text, navStrong: t.strong, navMuted: t.muted, navLine: t.line,
      navHover: t.inset, navActive: P.mix(t.panel, t.primary, 0.1), navActiveText: P.ensureContrast(t.primary, P.mix(t.panel, t.primary, 0.1), 4.5),
      navCard: t.inset, navAccent: t.primary, navOnAccent: t.onPrimary, navDot: t.primary, navFocus: t.primary,
    })
  } else {
    const np = P.buildPalette('dark', brand)
    const bg = np.surface
    const active = P.mix(bg, '#FFFFFF', 0.1)
    Object.assign(t, {
      nav: bg, navText: P.mix('#FFFFFF', bg, 0.16), navStrong: '#FFFFFF', navLine: P.mix(bg, '#FFFFFF', 0.12),
      navHover: P.mix(bg, '#FFFFFF', 0.06), navActive: active, navActiveText: '#FFFFFF', navCard: P.mix(bg, '#FFFFFF', 0.05),
      navAccent: P.ensureContrast(np.primary, active, 4.5), navOnAccent: '#1B1830', navDot: '#FFFFFF',
    })
    t.navMuted = P.ensureContrast(P.mix('#FFFFFF', bg, 0.4), active, 4.5)
    t.navFocus = t.navAccent
  }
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
    ['Pastille notifications', t.onError, t.error], ['Étiquette (tag) / creux', t.text, t.inset], ['Filtre actif', t.canvas, t.strong], ['Encart offre : texte secondaire', t.text, t.brandTint],
    [`Nav ${t.navMode === 'light' ? 'claire' : 'sombre'} : libellé`, t.navText, t.nav], ['Nav : libellé / survol', t.navText, t.navHover], ['Nav : actif', t.navActiveText, t.navActive],
    ['Nav : secondaire', t.navMuted, t.nav], ['Nav : accent (Modules)', t.navAccent, t.nav], ['Nav : titre carte société', t.navStrong, t.navCard],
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
  --nav:${t.nav};--nav-text:${t.navText};--nav-strong:${t.navStrong};--nav-muted:${t.navMuted};--nav-line:${t.navLine};--nav-hover:${t.navHover};--nav-active:${t.navActive};--nav-active-text:${t.navActiveText};--nav-card:${t.navCard};--nav-accent:${t.navAccent};--nav-on-accent:${t.navOnAccent};--nav-dot:${t.navDot};--nav-focus:${t.navFocus};
  --safe-b:env(safe-area-inset-bottom,0px);--safe-t:env(safe-area-inset-top,0px);--safe-l:env(safe-area-inset-left,0px);--safe-r:env(safe-area-inset-right,0px);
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
.band :focus-visible,.select :focus-visible,.dark-pane :focus-visible{outline-color:var(--rail-accent)}
.rail :focus-visible,.tabbar :focus-visible,#plus :focus-visible{outline-color:var(--nav-focus)}
::selection{background:var(--brand-tint-line)}
.skip{position:absolute;left:8px;top:-80px;background:var(--panel);padding:8px 12px;border-radius:var(--r-md);box-shadow:var(--e2);z-index:9}
.skip:focus{top:8px}

/* ── shell ── */
.app{display:grid;grid-template-columns:264px 1fr;min-height:100vh}
.rail{background:var(--nav);color:var(--nav-text);box-shadow:inset -1px 0 0 var(--nav-line)}
.rail-in{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:28px 16px 20px}
.wordmark{font:700 34px/1 "Poppins";letter-spacing:-.035em;color:var(--on-rail);padding:0 8px;display:inline-flex}
.wordmark .dot{color:var(--brand-dot,currentColor)}
.rail .wordmark{color:var(--nav-strong)} .rail .wordmark .dot,#plus .wordmark .dot{color:var(--nav-dot)}
.on-light .wordmark{color:var(--strong)} .on-light .wordmark .dot{color:var(--primary)}
.switcher{margin:28px 0 20px;display:flex;align-items:center;gap:12px;width:100%;padding:10px 12px;border-radius:var(--r-lg);background:var(--nav-card);text-align:left;box-shadow:inset 0 0 0 1px var(--nav-line)}
.switcher:hover{background:var(--nav-hover)}
.mono{display:grid;place-items:center;width:36px;height:36px;border-radius:999px;background:var(--primary);color:var(--on-primary);font:600 13px/1 "Poppins";flex:none;letter-spacing:.02em}
.rail .mono,#plus .mono{background:var(--nav-accent);color:var(--nav-on-accent)}
.switcher b{display:block;color:var(--nav-strong);font-weight:600;font-size:14px;line-height:20px}
.switcher small{display:block;color:var(--nav-muted);font-size:12px;line-height:16px}
.switcher .i{margin-left:auto;color:var(--nav-muted)}
.nav ul{list-style:none;margin:0;padding:0;display:grid;gap:2px}
.nav a{display:flex;align-items:center;gap:12px;min-height:44px;padding:0 12px;border-radius:var(--r-md);font-weight:500;font-size:15px;color:var(--nav-text);transition:background .15s var(--ease),color .15s var(--ease)}
.nav a:hover{background:var(--nav-hover);color:var(--nav-strong)}
.nav a:active{background:var(--nav-active)}
.nav a[aria-current="page"]{background:var(--nav-active);color:var(--nav-active-text);font-weight:600}
.nav .sep{height:1px;background:var(--nav-line);margin:14px 8px}
.nav .badge-dot{margin-left:auto;width:8px;height:8px;border-radius:99px;background:var(--nav-accent)}
.nav .count{margin-left:auto;font-size:12px;font-weight:600;color:var(--nav-accent)}
.rail-foot{margin-top:auto}
.rail-label{font-size:12px;color:var(--nav-muted);padding:0 12px 6px}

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


/* ── nav modes from the EXISTING theme settings : nav_collapsed (rail 80 px) · layout horizontal ── */
.app.nav-collapsed{grid-template-columns:80px 1fr}
.nav-collapsed .rail-in{padding:24px 12px 16px;align-items:center}
.nav-collapsed .wordmark{font-size:30px;padding:0}
.nav-collapsed .switcher{width:auto;padding:6px;margin:22px 0 16px}
.nav-collapsed .switcher>span:not(.mono),.nav-collapsed .switcher>.i{display:none}
.nav-collapsed .nav a{justify-content:center;width:48px;padding:0;position:relative}
.nav-collapsed .nav .lbl{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.nav-collapsed .nav .badge-dot{position:absolute;top:10px;right:10px;margin:0}
.nav-collapsed .nav .sep{margin:12px 4px}
.tip{position:absolute;left:58px;top:50%;transform:translateY(-50%);background:var(--strong);color:var(--canvas);font-size:13px;font-weight:500;line-height:18px;padding:6px 10px;border-radius:var(--r-sm);white-space:nowrap;box-shadow:var(--e2);z-index:9;pointer-events:none}
.app.nav-horizontal{grid-template-columns:1fr}
.nav-horizontal .rail{display:none}
.hnav{display:flex;align-items:center;gap:4px;padding:8px 40px;background:var(--nav);box-shadow:0 1px 0 var(--nav-line);position:sticky;top:72px;z-index:4}
.hnav a{display:inline-flex;align-items:center;gap:8px;height:40px;padding:0 14px;border-radius:var(--r-md);font-weight:500;color:var(--nav-text)}
.hnav a:hover{background:var(--nav-hover);color:var(--nav-strong)}
.hnav a[aria-current="page"]{background:var(--nav-active);color:var(--nav-active-text);font-weight:600}
.hnav .badge-dot{width:8px;height:8px;border-radius:99px;background:var(--nav-accent)}
.hnav .sep{width:1px;height:24px;background:var(--nav-line);margin:0 8px}
.h-brand{display:flex;align-items:center;gap:14px;margin-right:8px}
.h-brand .m-co{display:inline-flex;align-items:center;gap:6px;height:32px;padding:0 10px;border-radius:99px;background:var(--inset);font-size:13px;font-weight:600;color:var(--strong);box-shadow:inset 0 0 0 1px var(--line-soft)}
.h-brand .wordmark{font-size:28px;padding:0;color:var(--strong)} .h-brand .wordmark .dot{color:var(--primary)}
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
.btn-primary:active{background:var(--primary-hover);box-shadow:inset 0 2px 0 rgba(0,0,0,.18)}
.btn-quiet{background:var(--panel);color:var(--strong);box-shadow:inset 0 0 0 1px var(--line)}
.btn-quiet:hover{background:var(--inset)}
.btn-quiet:active{background:var(--line-soft);box-shadow:inset 0 0 0 1px var(--muted)}
.btn:disabled,.btn[aria-disabled="true"]{background:var(--inset);color:var(--muted);box-shadow:inset 0 0 0 1px var(--line-soft);cursor:not-allowed}
.btn:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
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
.sol li{display:grid;grid-template-columns:56px minmax(0,1fr) 150px 190px 36px;align-items:center;gap:20px;padding:20px 0;border-top:1px solid var(--line-soft)}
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
  .page{padding:20px calc(16px + var(--safe-r)) calc(96px + var(--safe-b)) calc(16px + var(--safe-l))}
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
  /* iPhone : the bar is fixed, padded by the safe areas ; the page reserves its height + the home indicator, so it never hides content */
  .tabbar{display:grid;grid-template-columns:repeat(5,1fr);position:fixed;left:0;right:0;bottom:0;background:var(--nav);box-shadow:0 -1px 0 var(--nav-line);padding:6px calc(6px + var(--safe-r)) calc(6px + var(--safe-b)) calc(6px + var(--safe-l));z-index:6}
  .tabbar a{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:56px;border-radius:var(--r-md);font-size:11px;font-weight:500;color:var(--nav-text);position:relative}
  .tabbar a:active{background:var(--nav-hover)}
  .tabbar a[aria-current="page"]{background:var(--nav-active);color:var(--nav-active-text);font-weight:600}
  .tabbar .i{width:22px;height:22px}
  .tabbar .badge-dot{position:absolute;top:8px;right:calc(50% - 18px);width:8px;height:8px;border-radius:99px;background:var(--nav-accent)}
  html{scroll-padding-bottom:calc(80px + var(--safe-b));scroll-padding-top:calc(60px + var(--safe-t))}
  .topbar{padding-top:var(--safe-t);height:calc(60px + var(--safe-t));padding-left:calc(16px + var(--safe-l));padding-right:calc(12px + var(--safe-r))}
  /* commercial slot on a phone : one compact line, never a tall card above the work */
  .offer{display:grid!important;grid-template-columns:minmax(0,1fr) 36px;align-items:center;gap:0 8px;padding:12px 8px 12px 16px!important}
  .offer-col{margin-top:16px!important}
  .offer .kicker,.offer>div>p,.offer .meter,.offer>div>.meta{display:none}
  .offer h3{margin:0;font-size:14px;line-height:20px}
  .offer .m-sum{display:block!important;font-size:13px;line-height:18px;color:var(--text)}
  .offer .btn{grid-column:1/-1;justify-self:start;width:auto!important;margin:8px 0 0!important;min-height:36px;padding:0 12px;font-size:13px;background:transparent;color:var(--primary-on-tint);box-shadow:inset 0 0 0 1px var(--brand-tint-line)}
  .offer .close{position:static;grid-column:2;grid-row:1}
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

/* ── catalogue at scale : search + domains with counts + sort, 6 rows then “show more” ── */
.cat-tools{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.cat-search{margin-left:0;width:320px;background:var(--panel);box-shadow:inset 0 0 0 1px var(--line)}
.cat-search:focus-within{box-shadow:inset 0 0 0 2px var(--primary)}
.chip{gap:6px;transition:background .15s var(--ease)}
.chip:hover{background:var(--inset)}
.chip:active{box-shadow:inset 0 0 0 1px var(--muted)}
.chip[aria-pressed="true"]:hover{background:var(--strong)}
.chip-n{font-size:12px;color:var(--muted)}
.chip[aria-pressed="true"] .chip-n{color:inherit;opacity:.8}
.sort{margin-left:auto;display:inline-flex;align-items:center;gap:8px}
.sort select{font:inherit;color:var(--strong);font-weight:500;height:36px;padding:0 10px;border-radius:var(--r-md);border:0;background:var(--panel);box-shadow:inset 0 0 0 1px var(--line)}
.more{display:flex;align-items:center;justify-content:space-between;padding:14px 24px;border-top:1px solid var(--line-soft)}
.price .offer-k{display:block;font-size:12px;font-weight:500;color:var(--muted);line-height:18px}
.price.offer-included,.price.offer-quote,.price.offer-plan{font-weight:600}
.price.offer-included .offer-k{color:var(--success)}
.prep{margin-top:20px;padding:18px 24px;border-radius:var(--r-lg);box-shadow:inset 0 0 0 1px var(--line)}
.prep ul{list-style:none;margin:12px 0 0;padding:0;display:grid;grid-template-columns:1fr 1fr;gap:12px 24px}
.prep li{display:grid;grid-template-columns:40px minmax(0,1fr) auto;gap:12px;align-items:center}
.prep b{display:block;font-weight:600;color:var(--strong)} .prep li .meta{display:block}
.tile.sm{width:40px;height:40px;border-radius:var(--r-md)} .tile.sm .i{width:20px;height:20px}
.prep .tile{color:var(--muted)}
/* ── Mes modules : 3 dimensions, 3 visual languages ── */
.legend-sum{margin:0}
.legend{display:flex;gap:24px;flex-wrap:wrap;margin:-4px 0 12px}
.legend>span{display:inline-flex;align-items:center;gap:8px}
.tag-c{background:transparent;box-shadow:inset 0 0 0 1px var(--line)}
.tag-c.c-incl{color:var(--success);box-shadow:inset 0 0 0 1px currentColor}
.tag-c.c-opt{color:var(--strong)}
.tag-c.c-quote{color:var(--strong);box-shadow:none;border:1px dashed var(--muted)}
.sw-l{white-space:nowrap;display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:500;color:var(--strong)}
.sw{display:inline-block;width:28px;height:16px;border-radius:99px;background:var(--line);position:relative;flex:none}
.sw::after{content:"";position:absolute;top:2px;left:2px;width:12px;height:12px;border-radius:99px;background:var(--panel);box-shadow:0 1px 2px rgba(0,0,0,.25)}
.sw.on{background:var(--strong)} .sw.on::after{left:14px}
tr.is-off td .mname b{color:var(--text)}
td .feeds .m-inline{display:none}
tbody tr{transition:background .15s var(--ease)}
tbody tr:hover{background:var(--inset)}
/* ── register steps ── */
fieldset{border:0;margin:0;padding:0;min-width:0}
legend,.lbl-s{display:block;font-weight:500;color:var(--strong);margin:0 0 8px;padding:0}
.trade-card,.opt,.plan{display:grid;grid-template-columns:40px minmax(0,1fr) auto;align-items:center;gap:14px;padding:14px 16px;border-radius:var(--r-lg);background:var(--panel);box-shadow:inset 0 0 0 1px var(--line);cursor:pointer;transition:box-shadow .15s var(--ease)}
.trade-card:hover,.opt:hover,.plan:hover{box-shadow:inset 0 0 0 1px var(--muted)}
.trade-card.is-on,.plan.is-on{box-shadow:inset 0 0 0 2px var(--primary)}
.trade-card b,.opt b,.plan b{font-weight:600;color:var(--strong)} .trade-card .meta,.opt span>.meta{display:block}
.radio{width:20px;height:20px;border-radius:99px;box-shadow:inset 0 0 0 2px var(--line);flex:none}
.is-on .radio{box-shadow:inset 0 0 0 6px var(--primary)}
.opt{grid-template-columns:20px minmax(0,1fr) auto;margin-top:10px}
.input-row{display:flex;gap:10px}.input-row .input{flex:1 1 auto}
.form label.trade-card,.form label.opt,.form label.plan{display:grid;margin-bottom:0;font-weight:400;color:var(--text)}
.form label.check{display:flex;font-weight:400;color:var(--text)}
.hint.st{white-space:normal;align-items:flex-start}.hint.st::before{margin-top:5px}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
.input:hover{box-shadow:inset 0 0 0 1px var(--muted)}
.input.focus,.input:focus-within{box-shadow:inset 0 0 0 2px var(--primary)}
.input.invalid{box-shadow:inset 0 0 0 2px var(--error)}
.input .i{color:var(--muted)} .input.valid .i{color:var(--success)}
.disclose{display:inline-flex;align-items:center;gap:8px;margin-top:20px;min-height:44px;padding:0 4px;font-weight:500;color:var(--strong);border-radius:var(--r-sm)}
.disclose:hover{color:var(--primary)}
.seg{display:inline-flex;gap:4px;padding:4px;border-radius:var(--r-md);background:var(--inset);box-shadow:inset 0 0 0 1px var(--line-soft)}
.seg button{height:38px;padding:0 14px;border-radius:8px;font-weight:500}
.seg button:hover{background:var(--panel)}
.seg button[aria-checked="true"]{background:var(--panel);color:var(--strong);font-weight:600;box-shadow:var(--e1)}
.seg.sm button{height:32px;font-size:13px}
.prep-list{margin-top:20px;padding:4px 18px}
.pl{display:grid;grid-template-columns:40px minmax(0,1fr) auto;gap:12px;align-items:center;padding:12px 0;border-top:1px solid var(--line-soft)}
.pl:first-child{border-top:0} .pl b{font-weight:600;color:var(--strong)} .pl .meta{display:block} .pl .tile{color:var(--text)}
.row-b{display:flex;align-items:center;justify-content:space-between;margin-bottom:8px}
.plans{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}
.plan{grid-template-columns:20px 1fr;align-content:start;gap:4px 10px}
.plan .price,.plan .meta{grid-column:2;text-align:left}
.rules{list-style:none;margin:10px 0 0;padding:0;display:grid;grid-template-columns:1fr 1fr;gap:4px 16px;font-size:13px;color:var(--muted)}
.rules li{display:flex;gap:6px;align-items:center} .rules li.ok{color:var(--success)}
.recap{padding:8px 22px 18px}
.recap dl{margin:0}.recap dl div{display:flex;justify-content:space-between;padding:12px 0;border-bottom:1px solid var(--line-soft)}
.recap dt{color:var(--text)}.recap dd{margin:0;font-weight:600;color:var(--strong)}
.recap .tot dt,.recap .tot dd{font-weight:600;color:var(--strong);font-size:16px}.recap .tot{border-bottom:0}
.trial{display:flex;gap:8px;align-items:center;margin-top:12px;font-size:13px;color:var(--success);font-weight:500}
.trust{list-style:none;margin:16px 0 0;padding:0;display:flex;gap:20px;flex-wrap:wrap;font-size:13px;color:var(--muted)}
.trust li{display:inline-flex;gap:6px;align-items:center}
@media (max-width:1180px){.cap{grid-template-columns:1fr}.crumbs ol{white-space:nowrap}td .mname .tile{flex:none}.cat-search{width:100%}.sort{margin-left:0}.prep ul{grid-template-columns:1fr}.plans{grid-template-columns:1fr}
  .tablewrap .c-feeds{display:none} .tablewrap .tag-c{white-space:normal;height:auto;min-height:24px;padding:2px 10px;line-height:18px} .tablewrap td,.tablewrap th{padding-left:10px;padding-right:10px} .sol li{grid-template-columns:56px minmax(0,1fr) 170px 36px} }
@media (max-width:760px){
  .grid2{grid-template-columns:1fr}.rules{grid-template-columns:1fr}.input-row{flex-direction:column}
  .more{padding:12px 16px;flex-direction:column;gap:10px;align-items:stretch}.prep{padding:16px}
  .prep li{grid-template-columns:40px minmax(0,1fr)} .prep li .st{grid-column:2}
  .legend{gap:8px 16px}
  .tablewrap tr{grid-template-columns:1fr auto}
  .tablewrap td.c-com,.tablewrap td.c-on,.tablewrap td.c-state{grid-column:1}
  .tablewrap td.c-com{grid-row:2}.tablewrap td.c-on{grid-row:3}.tablewrap td.c-state{grid-row:3;grid-column:2;justify-self:end}
  .tablewrap td.c-act{grid-column:2;grid-row:1/3}
}
/* drawer (“Plus”) : pure CSS, opened with #plus */
.drawer{display:none}
#plus:target{display:block;position:fixed;inset:0;z-index:20}
#plus .scrim{position:absolute;inset:0;background:rgba(10,9,20,.55)}
#plus .sheet{position:absolute;left:0;right:0;bottom:0;background:var(--nav);border-radius:20px 20px 0 0;padding:12px calc(16px + var(--safe-r)) calc(20px + var(--safe-b)) calc(16px + var(--safe-l));color:var(--nav-text)}
#plus .grab{width:40px;height:4px;border-radius:99px;background:var(--nav-line);margin:0 auto 14px}
#plus .sheet .switcher{margin:0 0 12px}
/* render helper: the phone bar placed after the content for full-page captures */
.render-static .tabbar{position:static}
.render-static .page{padding-bottom:32px}
.m-sum{display:none}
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
function rail(d, { space = 'company', active = 'Accueil', collapsed = false } = {}) {
  const items = space === 'company' ? NAV_COMPANY : NAV_EMPLOYEE
  const li = ([label, icon]) => `<li><a href="#" ${label === active ? 'aria-current="page"' : ''} ${collapsed ? `title="${label}"` : ''}>${ic(icon)}<span class="lbl">${label}</span></a></li>`
  return `<aside class="rail" aria-label="Barre latérale"><div class="rail-in">
  <a class="wordmark" href="#" aria-label="leezr, accueil">${collapsed ? 'l' : 'leezr'}<span class="dot">.</span></a>
  <button class="switcher" type="button" aria-haspopup="listbox" aria-label="Changer d’entreprise : ${d.company}, ${space === 'company' ? 'espace entreprise' : 'espace collaborateur'}">
    <span class="mono" aria-hidden="true">${d.mono}</span>
    <span><b>${d.company}</b><small>${space === 'company' ? 'Espace entreprise' : 'Espace collaborateur'}</small></span>${ic('selector')}
  </button>
  <nav class="nav" aria-label="Navigation principale">
    <ul>${items.map(li).join('')}</ul>
    ${space === 'company' ? `<div class="sep" role="presentation"></div>
    <ul><li><a href="#" class="modules" ${active.startsWith('Modules') ? 'aria-current="page"' : ''}>${ic('layout-grid')}<span class="lbl">Modules</span><span class="badge-dot" aria-hidden="true"></span><span class="sr">, 1 module à configurer</span></a></li></ul>` : ''}
  </nav>
  <nav class="nav rail-foot" aria-label="Réglages">
    <ul><li><a href="#">${ic('settings')}<span class="lbl">${space === 'company' ? 'Paramètres' : 'Préférences'}</span></a></li></ul>
  </nav>
</div></aside>`
}

function topbar(d, crumbs, { space = 'company', horizontal = false } = {}) {
  return `<header class="topbar">${horizontal ? `<div class="h-brand"><a class="wordmark" href="#" aria-label="leezr, accueil">leezr<span class="dot">.</span></a><button class="m-co" type="button" style="display:inline-flex" aria-label="Changer d’entreprise">${d.mono}${ic('selector', 'i-sm')}</button></div>` : ''}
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

function hnav(d, active) {
  const items = [...NAV_COMPANY, ['Modules', 'layout-grid']]
  return `<nav class="hnav" aria-label="Navigation principale">${items.map(([l, i]) => `${l === 'Modules' ? '<span class="sep" role="presentation"></span>' : ''}<a href="#" ${l === active || (l === 'Modules' && active.startsWith('Modules')) ? 'aria-current="page"' : ''}>${ic(i, 'i-sm')}<span>${l}</span>${l === 'Modules' ? '<span class="badge-dot" aria-hidden="true"></span><span class="sr">, 1 module à configurer</span>' : ''}</a>`).join('')}</nav>`
}

function shell(t, d, { title, crumbs, active, body, space = 'company', tabActive, layout = {} }) {
  const cls = layout.collapsed ? ' nav-collapsed' : layout.horizontal ? ' nav-horizontal' : ''
  return doc(t, title, `<a class="skip" href="#main">Aller au contenu</a>
<div class="app${cls}" data-nav="${t.navMode}">
${rail(d, { space, active, collapsed: !!layout.collapsed })}
<div class="main">
${topbar(d, crumbs, { space, horizontal: !!layout.horizontal })}
${layout.horizontal ? hnav(d, active) : ''}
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
function home(t, dk = 'logistique', layout = {}) {
  const d = DOMAINS[dk]
  const body = `
<div class="greet"><div>
  <h1 class="h1">Bonjour, ${d.user}.</h1>
  <p class="lead">Mercredi 16 décembre. Voici ce qui se passe chez ${d.company} aujourd’hui.</p>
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
      <div><h3 id="offer">${d.offer[0]}</h3><span class="m-sum num">${d.offer[2]} sur ${d.offer[3]} collaborateurs inclus</span><p>${d.offer[1]}</p>
      <div class="meter" role="meter" aria-valuemin="0" aria-valuemax="${d.offer[3]}" aria-valuenow="${d.offer[2]}" aria-label="Collaborateurs inclus utilisés"><i style="width:${(d.offer[2] / d.offer[3] * 100).toFixed(1)}%"></i></div>
      <p class="meta">${d.offer[3] - d.offer[2]} places restantes dans votre offre actuelle.</p></div>
      <a class="btn btn-primary" href="#">Comparer les abonnements</a>
    </div>
  </section>
</div>

<section aria-labelledby="act">
  <div class="sec-head"><h2 class="h2" id="act">Activité de l’entreprise</h2><span class="meta">Aujourd’hui</span></div>
  <div class="panel tl"><ol style="--n:${d.tl.length}">${d.tl.map(([tm, l, s, cls, st]) => `
    <li class="${cls}" ${cls === 'now' ? 'aria-current="time"' : ''}><time>${cls === 'now' ? 'Maintenant' : tm}</time><span>${cls === 'now' ? tm + ' · ' + s : l}</span>${cls === 'now' ? '' : `<span>${s}</span>`}${st ? `<span class="st ${st[0]}">${st[1]}</span>` : ''}</li>`).join('')}
  </ol></div>
</section>`
  return shell(t, d, { title: 'Accueil', crumbs: [d.company, 'Accueil'], active: 'Accueil', body, layout })
}

function homeEmployee(t) {
  const d = DOMAINS.logistique
  const body = `
<h1 class="h1">Bonjour, Lucas.</h1>
<p class="lead">Mercredi 16 décembre. Votre journée chez Transports Morel.</p>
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

// Catalogue rows — the commercial dimension comes from the catalogue payload (ModuleCatalogReadModel :
// purchasable, pricing_mode, purchase_mode, is_included). A module that is not purchasable is NEVER shown with a price.
// [icon, hue, name, benefit, category, offer kind, price, unit, state]
//  offer kind : 'option' (addon, purchasable) · 'included' (in your plan, not activated) · 'quote' (contact_sales) · 'plan' (locked_plan)
const SOLUTIONS = [
  ['shield-check', 'id-blue', 'Incidents professionnels', 'Centralisez les déclarations et le traitement des incidents.', 'Conformité', 'option', '14,99 €', 'HT par mois'],
  ['user-heart', 'id-green', 'Parrainage', 'Transformez vos collaborateurs en ambassadeurs de recrutement.', 'Recrutement', 'included', 'Inclus', 'dans votre formule'],
  ['chart-dots-3', 'id-teal', 'Analyse logistique', 'Délais, retards et charge par tournée, semaine après semaine.', 'Logistique', 'plan', 'Formule Business', 'disponible à partir de'],
  ['building-warehouse', 'id-amber', 'Multi-sites', 'Plusieurs dépôts, une seule équipe et un seul planning.', 'Organisation', 'quote', 'Sur devis', 'selon vos sites'],
  ['receipt-tax', 'id-violet', 'Notes de frais', 'Justificatifs photographiés, validés puis transmis à la paie.', 'Finance', 'option', '4,99 €', 'HT par mois'],
  ['school', 'id-blue', 'Formations obligatoires', 'FIMO, FCO, habilitations : échéances suivies par personne.', 'Conformité', 'option', '9,99 €', 'HT par mois'],
]
const CATS = [['Toutes', 24], ['Ressources humaines', 7], ['Temps et planning', 4], ['Conformité', 5], ['Logistique', 4], ['Recrutement', 2], ['Finance', 2]]
const OFFER_LABEL = { option: 'En option', included: 'Inclus dans votre formule', quote: 'Sur devis', plan: 'Formule supérieure' }

function catalogue(t, dk = 'logistique') {
  const d = DOMAINS[dk]
  const rows = dk === 'restauration' ? [SOLUTIONS[1], SOLUTIONS[4], SOLUTIONS[0], SOLUTIONS[3]] : SOLUTIONS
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
  <div class="sec-head"><h2 class="h2" id="sols">Les solutions pour votre entreprise</h2><span class="meta num">24 solutions</span></div>
  <div class="cat-tools">
    <label class="search cat-search">${ic('search')}<span class="sr">Rechercher une solution</span><input type="search" placeholder="Rechercher une solution, un besoin…"></label>
    <div class="filters" role="group" aria-label="Filtrer par domaine">${CATS.map(([c, n], i) => `<button class="chip" aria-pressed="${i === 0}">${c}<span class="chip-n num">${n}</span></button>`).join('')}</div>
    <label class="sort meta">Trier <select><option>Recommandées</option><option>Nom</option><option>Prix</option></select></label>
  </div>
  <div class="panel"><ul class="sol">${rows.map(([i, hue, n, b, cat, kind, pr, unit]) => `
    <li><span class="tile" style="color:var(--${hue})">${ic(i)}</span>
      <div><h3><a href="#">${n}</a></h3><p>${b}</p></div>
      <span class="tag cat">${cat}</span>
      <p class="price offer-${kind}"><span class="offer-k">${OFFER_LABEL[kind]}</span>${kind === 'option' ? `${pr}<small>${unit}</small>` : kind === 'included' ? `<small>Activable sans surcoût</small>` : kind === 'quote' ? `<small>${unit}</small>` : `<small>Disponible avec la ${pr}</small>`}</p>
      <a class="go" href="#" aria-label="Découvrir ${n}">${ic('chevron-right')}</a></li>`).join('')}
  </ul>
  <div class="more"><span class="meta num">6 sur 24</span><button class="btn btn-quiet btn-sm" type="button">Afficher 6 solutions de plus</button></div></div>
  <div class="prep"><h3 class="h3">En préparation</h3><p class="meta">Pas encore proposées : aucune activation ni aucun prix tant qu’elles ne sont pas qualifiées.</p>
    <ul>${[['scale', 'Discipline', 'Procédures disciplinaires et leur traçabilité.'], ['route', 'Suivi de flotte', 'Véhicules, entretiens et affectations.']].map(([i, n, b]) => `<li><span class="tile sm">${ic(i)}</span><span><b>${n}</b><span class="meta">${b}</span></span><span class="st neutral ring">En préparation</span></li>`).join('')}</ul></div>
</section>
${d.soon.length ? `<section aria-labelledby="soon">
  <div class="sec-head"><h2 class="h2" id="soon">Futures intégrations professionnelles</h2><span class="meta">Pas encore disponibles</span></div>
  <div class="soon">${d.soon.map(([m, n, s]) => `<article><span class="mono" aria-hidden="true">${m}</span><h3>${n}</h3><p>${s}</p><span class="st neutral ring">À venir</span></article>`).join('')}</div>
</section>` : ''}
<p class="foot-note">Prix hors taxes, à titre indicatif. Le montant exact, au prorata, s’affiche au récapitulatif avant toute activation.</p>`
  return shell(t, d, { title: 'Modules', crumbs: [d.company, 'Modules', 'Découvrir'], active: 'Modules', tabActive: 'Modules', body })
}

function tabs(active) {
  return `<nav class="tabs" aria-label="Vues des modules">${[['Découvrir'], ['Mes modules', String(INSTALLED.length)], ['Intégrations'], ['Nouveautés']].map(([l, n]) => `<a href="#" ${l === active ? 'aria-current="page"' : ''}>${l}${n ? `<span class="n num">${n}</span>` : ''}</a>`).join('')}</nav>`
}

// Three dimensions, three visual languages (one source each, ModuleCatalogReadModel) :
//  commercial  → a tag            (is_included / purchase_mode addon / contact_sales)
//  activation  → a switch glyph   (is_active · activation_state)
//  operational → the Leezr dot    (setup_status ready / to_configure · market_not_ready / suspended)
// [icon, hue, name, commercial, activated, op, feeds, last, action]
const INSTALLED = [
  ['users', 'id-violet', 'Équipe', ['incl', 'Inclus dans votre formule'], true, ['ok', 'En service'], ['Planning', 'Paie', 'Documents'], 'Aujourd’hui, 09:12', 'Ouvrir'],
  ['calendar-time', 'id-blue', 'Planning', ['incl', 'Inclus dans votre formule'], true, ['ok', 'En service'], ['Paie'], 'Aujourd’hui, 11:30', 'Ouvrir'],
  ['beach', 'id-teal', 'Absences et congés', ['incl', 'Inclus dans votre formule'], true, ['ok', 'En service'], ['Planning', 'Paie'], 'Hier, 17:04', 'Ouvrir'],
  ['files', 'id-violet', 'Documents RH', ['incl', 'Inclus dans votre formule'], true, ['ok', 'En service'], ['Contrats', 'Signature'], 'Aujourd’hui, 08:02', 'Ouvrir'],
  ['writing-sign', 'id-amber', 'Contrats de travail', ['opt', 'En option · 14,99 €'], true, ['warn ring', 'À configurer'], ['Signature', 'Documents'], '2 modèles à préparer', 'Configurer'],
  ['signature', 'id-blue', 'Signature électronique', ['opt', 'En option · 9,99 €'], true, ['ok', 'En service'], ['Contrats'], 'Hier, 10:20', 'Ouvrir'],
  ['receipt', 'id-green', 'Préparation de la paie', ['quote', 'Sur devis'], true, ['err ring', 'Indisponible'], ['Finance'], 'Règles françaises en cours de validation', 'Détails'],
  ['truck', 'id-teal', 'Expéditions', ['opt', 'En option · 19,99 €'], true, ['ok', 'En service'], ['Activité'], 'Aujourd’hui, 11:41', 'Ouvrir'],
  ['user-heart', 'id-green', 'Parrainage', ['incl', 'Inclus dans votre formule'], false, ['neutral ring', 'Pas encore utilisé'], ['Recrutement'], 'Activable sans surcoût', 'Activer'],
]
function mesModules(t) {
  const d = DOMAINS.logistique
  const n = INSTALLED.length
  const cnt = k => INSTALLED.filter(r => r[5][1] === k).length
  const off = INSTALLED.filter(r => !r[4]).length
  const incl = INSTALLED.filter(r => r[3][0] === 'incl').length
  const body = `
<h1 class="h1-xl">Développez votre entreprise.</h1>
<p class="lead">Ce qui tourne dans votre espace, ce qu’il reste à configurer et votre capacité.</p>
${tabs('Mes modules')}
<div class="cap">
  <section class="panel todo" aria-labelledby="todo">
    <span class="st warn ring">1 module à configurer</span>
    <h2 class="h3" id="todo" style="margin-top:10px">Contrats de travail n’est pas encore prêt</h2>
    <p>Préparez vos 2 modèles de contrat (CDI, CDD) : les prochaines embauches les utiliseront, puis la signature électronique.</p>
    <a class="btn btn-primary" href="#">Préparer les modèles de contrat</a>
  </section>
  <section class="panel" aria-labelledby="cap">
    <div class="row"><h2 class="h3" id="cap">Votre capacité</h2><a class="link" href="#">Comparer les abonnements ${ic('arrow-right', 'i-sm')}</a></div>
    <div class="row" style="margin-top:12px"><p class="big num">42 <small>sur 45 collaborateurs</small></p><span class="st warn">Presque complet</span></div>
    <div class="meter" role="meter" aria-valuemin="0" aria-valuemax="45" aria-valuenow="42" aria-label="Collaborateurs actifs"><i style="width:93.3%"></i></div>
    <p class="meta num">Formule Pro (illustrative) · ${n} modules dans votre espace, dont ${incl} inclus dans votre formule.</p>
  </section>
</div>
<section aria-labelledby="inst">
  <div class="sec-head"><h2 class="h2" id="inst">Modules de votre espace <span class="meta num">· ${n}</span></h2>
    <p class="meta num legend-sum">${cnt('En service')} en service · ${cnt('À configurer')} à configurer · ${cnt('Indisponible')} indisponible · ${off} non activé</p></div>
  <p class="legend meta"><span><span class="tag tag-c">Formule</span> ce que prévoit votre abonnement</span><span><span class="sw on" aria-hidden="true"></span> activé ou non</span><span><span class="st ok">État</span> ce qu’il fait aujourd’hui</span></p>
  <div class="panel tablewrap"><table>
    <caption class="sr">Modules de votre espace : formule, activation, état et ce qu’ils alimentent</caption>
    <thead><tr><th scope="col">Module</th><th scope="col">Formule</th><th scope="col">Activation</th><th scope="col">État</th><th scope="col" class="c-feeds">Alimente</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
    <tbody>${INSTALLED.map(([i, h, name, com, on, st, feeds, last, act]) => `
      <tr class="${on ? '' : 'is-off'}"><td><div class="mname"><span class="tile" style="color:var(--${h})">${ic(i)}</span><span><b>${name}</b><span class="meta">${last}</span></span></div></td>
      <td class="c-com"><span class="tag tag-c c-${com[0]}">${com[1]}</span></td>
      <td class="c-on"><span class="sw-l"><span class="sw ${on ? 'on' : ''}" aria-hidden="true"></span>${on ? 'Activé' : 'Non activé'}</span></td>
      <td class="c-state">${on ? `<span class="st ${st[0]}">${st[1]}</span>` : `<span class="meta">—</span>`}</td>
      <td class="c-feeds"><div class="feeds"><span class="meta m-inline" style="margin-right:2px">Alimente</span>${feeds.map(f => `<span class="tag">${f}</span>`).join('')}</div></td>
      <td class="c-act" style="text-align:right"><a class="btn ${act === 'Configurer' || act === 'Activer' ? 'btn-quiet' : 'btn-quiet'} btn-sm" href="#">${act}<span class="sr"> ${name}</span></a></td></tr>`).join('')}
    </tbody></table></div>
</section>`
  return shell(t, d, { title: 'Mes modules', crumbs: [d.company, 'Modules', 'Mes modules'], active: 'Modules', tabActive: 'Modules', body })
}

// ───────────── register : the REAL flow (resources/js/pages/register/index.vue:87 stepKeys) ─────────────
// company → [convention if lookup.needs_choice] → [scope if scopeNeeded] → prepared → account → summary
const REG = {
  name: 'Transports Morel', mono: 'TM', where: 'Transport et logistique · Rungis', siret: '853 214 907 00026', naf: '49.41A · Transports routiers de fret interurbains',
  idcc: 'Transports routiers et activités auxiliaires du transport', idccN: 'IDCC 0016',
}
const REG_STEPS = ['Entreprise', 'Votre configuration', 'Compte', 'Récapitulatif']

function regShell(t, { step, file, title, lead, form, extraStep }) {
  const steps = extraStep ? ['Entreprise', extraStep, ...REG_STEPS.slice(1)] : REG_STEPS
  const cur = steps.indexOf(step)
  return doc(t, 'Créer votre espace', `<a class="skip" href="#main">Aller au formulaire</a>
<div class="reg">
  <aside class="dark-pane" aria-label="Votre fiche entreprise">
    <a class="wordmark" href="#" aria-label="leezr, retour au site">leezr<span class="dot">.</span></a>
    <div class="file" aria-live="polite">
      <div class="file-head"><span class="mono" aria-hidden="true">${REG.mono}</span><div><b>${REG.name}</b><small>${REG.where}</small></div></div>
      <dl>${file.map(([dot, dt, dd, pending]) => `<div><span class="d ${dot}" aria-hidden="true"></span><dt>${dt}</dt><dd class="${pending ? 'pending' : ''}">${dd}</dd></div>`).join('')}</dl>
    </div>
    <p class="src">Identité issue de l’annuaire public des entreprises. Rien n’est créé avant le récapitulatif.</p>
  </aside>
  <main id="main" class="form-pane" tabindex="-1">
    <div class="top"><span class="m-only m-brand"><span class="wordmark" style="font:700 26px/1 Poppins;letter-spacing:-.035em;color:var(--strong)">leezr<span class="dot" style="color:var(--primary)">.</span></span></span><span>Déjà un espace ? <a class="link" href="#">Se connecter</a></span></div>
    <ol class="steps" aria-label="Étapes de l’inscription">${steps.map((s, i) => `<li class="${i < cur ? 'done' : ''}" ${i === cur ? 'aria-current="step"' : ''}>${s}${s === extraStep ? '<span class="sr"> (étape ajoutée : un choix est nécessaire)</span>' : ''}</li>`).join('')}</ol>
    <p class="steps-m">Étape ${cur + 1} sur ${steps.length} · ${step}</p>
    <form class="form" onsubmit="return false">
      <h1 class="h1">${title}</h1>
      <p class="lead">${lead}</p>
      ${form}
    </form>
  </main>
</div>`)
}
const FILE_BASE = [['', 'SIRET · trouvé', `<span class="num">${REG.siret}</span>`], ['', 'Activité déclarée (NAF) · trouvée', REG.naf]]

function regStep1(t) {
  return regShell(t, {
    step: 'Entreprise', title: 'Votre entreprise', lead: 'Choisissez votre métier, puis saisissez votre SIRET : Leezr retrouve votre identité et prépare votre espace.',
    file: [['', 'Métier · choisi par vous', 'Transport et logistique'], ...FILE_BASE, ['ring', 'Convention collective · à confirmer à l’étape suivante', `${REG.idcc} <span style="color:var(--rail-muted);font-weight:400">· ${REG.idccN}</span>`], ['off', 'Ce que Leezr préparera · étape suivante', 'Équipe, planning, congés, contrats', true]],
    form: `
      <fieldset class="field trade"><legend>Votre métier</legend>
        <label class="trade-card is-on"><input type="radio" name="jd" checked class="sr"><span class="tile sm" style="color:var(--id-teal)">${ic('truck')}</span><span><b>Transport et logistique</b><span class="meta">Conducteurs, tournées, dépôts</span></span><span class="radio" aria-hidden="true"></span></label>
        <p class="meta hint">Le seul métier proposé aujourd’hui ; vous pourrez le changer. Le SIRET ne le choisit jamais à votre place.</p>
      </fieldset>
      <div class="field"><label for="siret">Numéro SIRET <span class="meta" style="display:inline">· facultatif</span></label>
        <div class="input-row"><div class="input valid"><input id="siret" value="${REG.siret}" inputmode="numeric" autocomplete="off" style="all:unset;flex:1" aria-describedby="siret-ok">${ic('circle-check')}</div><button class="btn btn-quiet" type="button">Rechercher</button></div>
        <p class="hint st ok" id="siret-ok">Entreprise trouvée : ${REG.name}. Les champs ci-dessous sont remplis, vous pouvez les modifier.</p></div>
      <div class="grid2">
        <div class="field"><label for="cn">Nom de l’entreprise</label><div class="input"><input id="cn" value="${REG.name}" style="all:unset;flex:1"></div></div>
        <div class="field"><label for="lf">Forme juridique</label><div class="input"><input id="lf" value="SAS" style="all:unset;flex:1">${ic('chevron-down')}</div></div>
      </div>
      <button class="disclose" type="button" aria-expanded="false">${ic('plus', 'i-sm')} Compléter (TVA, adresse de facturation, téléphone)</button>
      <div class="actions"><button class="btn btn-primary" type="submit">Continuer ${ic('arrow-right', 'i-sm')}</button><span class="meta">Environ 3 minutes au total</span></div>`,
  })
}

function regConvention(t) {
  return regShell(t, {
    step: 'Convention', extraStep: 'Convention', title: 'Votre convention collective', lead: 'Plusieurs conventions peuvent s’appliquer à votre activité. Choisissez la vôtre : Leezr règle congés, temps de travail et contrats en conséquence.',
    file: [['', 'Métier · choisi par vous', 'Transport et logistique'], ...FILE_BASE, ['ring', 'Convention collective · à choisir', '2 possibles', true]],
    form: `<fieldset class="field opts"><legend class="sr">Convention collective</legend>
      ${[['Transports routiers et activités auxiliaires du transport', 'IDCC 0016', 'Déclarée par votre siège dans l’annuaire public.', 'Correspond le mieux'], ['Commerce de gros', 'IDCC 0573', 'Fréquente pour les activités d’entreposage.', ''], ['Je ne sais pas', '', 'Les règles nationales s’appliquent ; l’accueil vous le redemandera.', '']].map(([n, id, why, best], i) => `<label class="opt ${i === 0 ? '' : ''}"><input type="radio" name="cc" class="sr"><span class="radio" aria-hidden="true"></span><span><b>${n}</b> ${id ? `<span class="meta" style="display:inline">· ${id}</span>` : ''}<span class="meta">${why}</span></span>${best ? `<span class="tag">${best}</span>` : ''}</label>`).join('')}
      </fieldset>
      <p class="meta" style="margin-top:12px">Rien n’est présélectionné : la recommandation reste une indication.</p>
      <div class="actions"><button class="btn btn-primary" type="submit" disabled aria-disabled="true">Continuer ${ic('arrow-right', 'i-sm')}</button><button class="btn btn-quiet" type="button">Retour</button></div>`,
  })
}

function regPrepared(t) {
  return regShell(t, {
    step: 'Votre configuration', title: 'Ce que Leezr a préparé', lead: 'Votre espace est réglé pour le transport routier. Vérifiez, confirmez votre convention, puis choisissez votre formule.',
    file: [['', 'Métier · choisi par vous', 'Transport et logistique'], ...FILE_BASE, ['ring', 'Convention collective · à confirmer', `${REG.idcc} <span style="color:var(--rail-muted);font-weight:400">· ${REG.idccN}</span>`], ['', 'Préparé · 38 réglages', 'Postes, absences, temps de travail, modèles']],
    form: `
      <div class="field"><p class="lbl-s">Votre équipe</p><div class="seg" role="radiogroup" aria-label="Taille de l’équipe">${['1 à 5', '6 à 20', '21 à 50', '51 et plus'].map((x, i) => `<button type="button" role="radio" aria-checked="${i === 2}">${x}</button>`).join('')}</div></div>
      <div class="found conv"><p class="meta">Convention collective proposée</p>
        <p class="h3" style="margin-top:2px">${REG.idcc} <span class="meta" style="display:inline">· ${REG.idccN}</span></p>
        <label class="check"><span class="box" aria-hidden="true">${ic('check')}</span><input type="checkbox" checked class="sr"><span>C’est bien ma convention.<span class="meta" style="display:block">Sans confirmation, Leezr applique les règles nationales et vous la redemande à l’accueil.</span></span></label></div>
      <div class="prep-list panel">${[['users', 'Postes', 'Conducteur, chef de quai, exploitant, administratif'], ['beach', 'Absences', '9 types, dont congés conventionnels'], ['clock', 'Temps de travail', '35 h, heures d’équivalence conducteurs'], ['writing-sign', 'Modèles de contrat', 'CDI, CDD conducteur'], ['alert-circle', 'À vérifier', '3 réglages à relire après création']].map(([i, h, p], k) => `<div class="pl"><span class="tile sm">${ic(i)}</span><span><b>${h}</b><span class="meta">${p}</span></span>${k === 4 ? '<span class="st warn ring">3 à relire</span>' : '<span class="st ok">Prêt</span>'}</div>`).join('')}</div>
      <div class="field"><div class="row-b"><p class="lbl-s">Votre formule</p><div class="seg sm" role="radiogroup" aria-label="Facturation">${['Mensuel', 'Annuel'].map((x, i) => `<button type="button" role="radio" aria-checked="${i === 0}">${x}</button>`).join('')}</div></div>
        <div class="plans">${[['Starter', '29 €', 'Jusqu’à 5 collaborateurs'], ['Pro', '79 €', 'Collaborateurs illimités'], ['Business', '149 €', 'Analyse, multi-sites']].map(([n, p, s], i) => `<label class="plan ${i === 1 ? 'is-on' : ''}"><input type="radio" name="plan" class="sr" ${i === 1 ? 'checked' : ''}><span class="radio" aria-hidden="true"></span><b>${n}</b><span class="price num">${p}<small>HT par mois</small></span><span class="meta">${s}</span></label>`).join('')}</div></div>
      <button class="disclose" type="button" aria-expanded="false">${ic('plus', 'i-sm')} Ajouter des options <span class="meta" style="display:inline">· 4 disponibles, aucune cochée</span></button>
      <div class="actions"><button class="btn btn-primary" type="submit">Continuer ${ic('arrow-right', 'i-sm')}</button><button class="btn btn-quiet" type="button">Retour</button></div>`,
  })
}

function regAccount(t) {
  return regShell(t, {
    step: 'Compte', title: 'Votre compte', lead: 'Vous serez l’administrateur de l’espace Transports Morel.',
    file: [['', 'Métier', 'Transport et logistique'], ...FILE_BASE, ['', 'Convention collective · confirmée', `${REG.idcc} <span style="color:var(--rail-muted);font-weight:400">· ${REG.idccN}</span>`], ['', 'Formule', 'Pro · mensuel']],
    form: `
      <div class="grid2"><div class="field"><label for="fn">Prénom</label><div class="input"><input id="fn" value="Nicolas" autocomplete="given-name" style="all:unset;flex:1"></div></div>
      <div class="field"><label for="ln">Nom</label><div class="input"><input id="ln" value="Morel" autocomplete="family-name" style="all:unset;flex:1"></div></div></div>
      <div class="field"><label for="em">Adresse e-mail professionnelle</label><div class="input invalid"><input id="em" value="nicolas@transports-morel.fr" type="email" autocomplete="email" aria-invalid="true" aria-describedby="em-err" style="all:unset;flex:1"></div>
        <p class="hint st err" id="em-err">Un compte existe déjà avec cette adresse. <a class="link" href="#">Se connecter</a></p></div>
      <div class="field"><label for="pw">Mot de passe</label><div class="input focus"><input id="pw" type="password" value="Morel-2027" autocomplete="new-password" aria-describedby="pw-rules" style="all:unset;flex:1">${ic('eye')}</div>
        <ul class="rules" id="pw-rules">${[['8 caractères au moins', 1], ['Majuscule et minuscule', 1], ['Un chiffre', 1], ['Un symbole', 1], ['Absent des fuites connues (vérifié à l’envoi)', 0]].map(([r, ok]) => `<li class="${ok ? 'ok' : ''}">${ic(ok ? 'circle-check' : 'circle', 'i-sm')}${r}</li>`).join('')}</ul></div>
      <div class="actions"><button class="btn btn-primary" type="submit">Continuer ${ic('arrow-right', 'i-sm')}</button><button class="btn btn-quiet" type="button">Retour</button></div>`,
  })
}

function regSummary(t) {
  return regShell(t, {
    step: 'Récapitulatif', title: 'Récapitulatif', lead: 'Vérifiez avant de créer votre espace. Le montant est calculé par Leezr au moment de l’envoi.',
    file: [['', 'Métier', 'Transport et logistique'], ...FILE_BASE, ['', 'Convention collective · confirmée', `${REG.idcc} <span style="color:var(--rail-muted);font-weight:400">· ${REG.idccN}</span>`], ['', 'Administrateur', 'Nicolas Morel']],
    form: `
      <div class="panel recap"><dl>
        <div><dt>Formule Pro · mensuel</dt><dd class="num">79,00 €</dd></div>
        <div><dt>Options</dt><dd class="meta">Aucune</dd></div>
        <div class="sub"><dt>Total HT par mois</dt><dd class="num">79,00 €</dd></div>
        <div><dt>TVA (20 %)</dt><dd class="num">15,80 €</dd></div>
        <div class="tot"><dt>Total TTC par mois</dt><dd class="num">94,80 €</dd></div>
      </dl>
      <p class="trial">${ic('calendar-check', 'i-sm')} Essai gratuit : aucun prélèvement aujourd’hui. Premier paiement à la fin de l’essai.</p></div>
      <button class="disclose" type="button" aria-expanded="false">${ic('ticket', 'i-sm')} J’ai un code promo</button>
      <ul class="trust">${[['lock', 'Paiement sécurisé'], ['shield-check', 'Données hébergées en France'], ['door-exit', 'Sans engagement']].map(([i, l]) => `<li>${ic(i, 'i-sm')}${l}</li>`).join('')}</ul>
      <div class="actions"><button class="btn btn-primary" type="submit">Démarrer l’essai gratuit</button><button class="btn btn-quiet" type="button">Retour</button></div>`,
  })
}

// ───────────────────────── build ─────────────────────────
export { css, ic, doc, shell, rail, topbar, DOMAINS, TABLER, FONT, home }
const LEEZR = P.LEEZR_BRAND, TEAL = '#0F766E'
// L = theme light + semi_dark ON (the validated LEEZR ONE look) ; LN = theme light + semi_dark OFF (Platform default) ; D = theme dark
const L = tokens('light', LEEZR, { nav: 'dark' }), LN = tokens('light', LEEZR, { nav: 'light' }), D = tokens('dark', LEEZR)
const L0 = tokens('light', LEEZR, { nav: 'dark', canvas: '#F8F7FA' })
const LT = tokens('light', TEAL, { nav: 'dark' }), DT = tokens('dark', TEAL)
export const TOK = { L, LN, D, L0, LT, DT }
const files = {
  'accueil-light.html': home(L), 'accueil-dark.html': home(D),
  'accueil-nav-claire.html': home(LN), 'accueil-nav-reduite.html': home(L, 'logistique', { collapsed: true }),
  'accueil-nav-reduite-claire.html': home(LN, 'logistique', { collapsed: true }),
  'accueil-nav-horizontale.html': home(LN, 'logistique', { horizontal: true }),
  'accueil-dark-nav-reduite.html': home(D, 'logistique', { collapsed: true }),
  'accueil-light-canevas-actuel.html': home(L0),
  'accueil-light-marque-teal.html': home(LT),
  'accueil-light-espace-collaborateur.html': homeEmployee(L),
  'accueil-light-restauration.html': home(L, 'restauration'),
  'catalogue-light.html': catalogue(L), 'catalogue-dark.html': catalogue(D),
  'catalogue-light-restauration.html': catalogue(L, 'restauration'),
  'votre-leezr-light.html': mesModules(L), 'votre-leezr-dark.html': mesModules(D),
  'inscription-light.html': regStep1(L), 'inscription-dark.html': regStep1(D),
  'inscription-convention-light.html': regConvention(L),
  'inscription-configuration-light.html': regPrepared(L), 'inscription-configuration-dark.html': regPrepared(D),
  'inscription-compte-light.html': regAccount(L), 'inscription-recapitulatif-light.html': regSummary(L),
}
if (process.argv[1] && import.meta.url.endsWith(process.argv[1].split('/').pop())) {
  for (const [f, h] of Object.entries(files)) fs.writeFileSync(`${OUT}/${f}`, h)
  const report = { light: checks(L), lightNavLight: checks(LN), dark: checks(D), tealLight: checks(LT), tealDark: checks(DT), tokens: { L, LN, D, LT, DT } }
  fs.writeFileSync(new URL('./contrast.json', import.meta.url), JSON.stringify(report, null, 1))
  for (const [k, rows] of Object.entries(report)) if (Array.isArray(rows)) { const bad = rows.filter(r => !r.pass); console.log(k, bad.length ? 'FAIL ' + bad.map(b => b.k + ' ' + b.r).join('; ') : 'all ≥ 4.5', 'min', Math.min(...rows.map(r => r.r)).toFixed(2)) }
  console.log('written', Object.keys(files).length)
}
