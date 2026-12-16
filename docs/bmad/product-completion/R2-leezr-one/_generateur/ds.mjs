// LEEZR ONE — canonical component sheet (D1). Evolves MF-DS (docs/bmad/M-F/MF-DS-design-system.md) : same patterns
// (AppPageHeader, AppStatStrip, AppDialog, AppEmptyState, AppFormSection, lz-rows…), drawn with the LEEZR ONE tokens.
import fs from 'node:fs'
import { css, ic, doc, tokens, TOK } from './gen.mjs'
const OUT = '/Users/djamel/Sites/leezr-pc/docs/bmad/product-completion/R2-leezr-one'

const extra = `
.sheet-page{padding:40px 48px 80px;max-width:1440px}
.ds-sec{margin-top:48px}
.ds-sec>h2{font:600 22px/30px "Poppins";color:var(--strong);letter-spacing:-.01em}
.ds-sec>p.meta{margin-top:4px;max-width:90ch}
.ds-grid{display:grid;gap:20px;margin-top:18px}
.g2{grid-template-columns:1fr 1fr}.g3{grid-template-columns:repeat(3,1fr)}.g4{grid-template-columns:repeat(4,1fr)}
.spec{font-size:12px;line-height:18px;color:var(--muted);margin-top:10px}
.spec code{font-family:ui-monospace,Menlo,monospace;font-size:11.5px;color:var(--text);background:var(--inset);padding:1px 5px;border-radius:4px}
.cap-t{font-size:12px;font-weight:600;color:var(--muted);margin-bottom:8px}
.frame{border-radius:var(--r-lg);box-shadow:inset 0 0 0 1px var(--line);overflow:hidden;background:var(--canvas)}
/* nav samples */
.navs{display:grid;grid-template-columns:240px 240px 80px 1fr;gap:20px;align-items:start}
.navs .rail{border-radius:var(--r-lg);overflow:hidden}
.navs .rail-in{position:static;height:auto;padding:20px 12px 16px}
.navs .wordmark{font-size:28px}
.navs .switcher{margin:18px 0 14px}
.n-light{--nav:var(--x-l-nav);--nav-text:var(--x-l-text);--nav-strong:var(--x-l-strong);--nav-muted:var(--x-l-muted);--nav-line:var(--x-l-line);--nav-hover:var(--x-l-hover);--nav-active:var(--x-l-active);--nav-active-text:var(--x-l-active-text);--nav-card:var(--x-l-card);--nav-accent:var(--x-l-accent);--nav-on-accent:var(--x-l-on-accent);--nav-dot:var(--x-l-dot)}
.navs .collapsed .rail-in{align-items:center;padding:18px 8px}
.navs .collapsed .nav a{width:48px;justify-content:center;padding:0;position:relative}
.navs .collapsed .lbl{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
.navs .collapsed .badge-dot{position:absolute;top:10px;right:10px;margin:0}
.navs .collapsed .tip{left:56px}
.tb{display:flex;align-items:center;gap:14px;height:64px;padding:0 20px;background:var(--panel);box-shadow:inset 0 -1px 0 var(--line-soft);border-radius:var(--r-lg) var(--r-lg) 0 0}
.tb .search{width:260px}
.nav a.is-hover{background:var(--nav-hover);color:var(--nav-strong)}
.nav a.is-focus{outline:2px solid var(--nav-focus,var(--primary));outline-offset:-2px}
/* buttons matrix */
.matrix{display:grid;grid-template-columns:150px repeat(6,1fr);gap:12px 16px;align-items:center}
.matrix .h{font-size:12px;font-weight:600;color:var(--muted)}
.btn.is-hover.btn-primary{background:var(--primary-hover)} .btn.is-hover.btn-quiet{background:var(--inset)}
.btn.is-focus{outline:2px solid var(--primary);outline-offset:2px}
.btn.is-active.btn-primary{background:var(--primary-hover);box-shadow:inset 0 2px 0 rgba(0,0,0,.18)} .btn.is-active.btn-quiet{background:var(--line-soft);box-shadow:inset 0 0 0 1px var(--muted)}
.btn-text{color:var(--strong);padding:0 10px}.btn-text.is-hover{background:var(--inset)}
.btn-danger{background:var(--error);color:var(--on-error)}.btn-danger.is-hover{box-shadow:inset 0 0 0 100px rgba(0,0,0,.12)}
.spin{width:16px;height:16px;border-radius:99px;border:2px solid currentColor;border-right-color:transparent;display:inline-block}
/* table */
.toolbar{display:flex;align-items:center;gap:10px;padding:14px 16px;border-bottom:1px solid var(--line-soft);flex-wrap:wrap}
.toolbar .search{margin-left:0;width:280px;background:var(--panel);box-shadow:inset 0 0 0 1px var(--line)}
.fchip{height:34px;padding:0 12px;border-radius:999px;font-size:13px;font-weight:500;display:inline-flex;align-items:center;gap:6px;box-shadow:inset 0 0 0 1px var(--line);background:var(--panel)}
.fchip.on{box-shadow:inset 0 0 0 1px var(--strong);color:var(--strong)}
.fchip .x{color:var(--muted)}
.dense th{padding:10px 14px;background:var(--canvas);font-size:12px}
.dense td{padding:10px 14px;font-size:13px;line-height:20px}
.dense td b{font-size:14px}
.dense tr.sel td{background:var(--brand-tint)}
.dense tr.sel .meta{color:var(--text)}
.btn-danger:disabled{background:var(--inset);color:var(--muted)}
.dense tr.hov td{background:var(--inset)}
.cb{width:18px;height:18px;border-radius:5px;box-shadow:inset 0 0 0 1.5px var(--muted);display:inline-grid;place-items:center;vertical-align:middle}
.cb.on{background:var(--primary);box-shadow:none;color:var(--on-primary)} .cb .i{width:14px;height:14px}
.bulk{display:flex;align-items:center;gap:12px;padding:10px 16px;background:var(--strong);color:var(--canvas);font-size:13px;font-weight:500}
.bulk .btn{min-height:32px;background:transparent;color:inherit;box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--canvas) 40%,transparent)}
.pager{display:flex;align-items:center;justify-content:space-between;padding:10px 16px;border-top:1px solid var(--line-soft);font-size:13px;color:var(--muted)}
.pager .pg{display:flex;gap:4px}.pager .pg button{min-width:32px;height:32px;border-radius:8px;font-weight:500;color:var(--text)}.pager .pg button[aria-current]{background:var(--inset);color:var(--strong);font-weight:600;box-shadow:inset 0 0 0 1px var(--line)}
.rowact{position:relative;display:inline-grid;place-items:center;width:32px;height:32px;border-radius:8px;color:var(--muted)}
.rowact.open{background:var(--inset);color:var(--strong)}
.menu{position:absolute;right:0;top:36px;z-index:3;min-width:220px;background:var(--panel);border-radius:var(--r-md);box-shadow:var(--e2);padding:6px;text-align:left}
.menu a{display:flex;align-items:center;gap:10px;height:38px;padding:0 10px;border-radius:8px;font-size:13px;font-weight:500;color:var(--text)}
.menu a:hover,.menu a.is-hover{background:var(--inset)} .menu hr{border:0;border-top:1px solid var(--line-soft);margin:6px 0}
.menu a.danger{color:var(--error)} .menu a[aria-disabled="true"]{color:var(--muted)} .menu a small{margin-left:auto;font-size:11px;color:var(--muted)}
/* forms */
.fsec{display:grid;grid-template-columns:260px 1fr;gap:32px;padding:24px;border-bottom:1px solid var(--line-soft)}
.fsec:last-child{border-bottom:0}
.fsec h3{font:600 15px/22px "Poppins";color:var(--strong)} .fsec p{font-size:13px;color:var(--muted);margin-top:4px}
.f{margin-bottom:18px}.f label,.f .l{display:flex;align-items:center;gap:6px;font-weight:500;color:var(--strong);margin-bottom:6px;font-size:14px}
.f .input{height:44px;font-size:14px}
.f .input.dis{background:var(--inset);color:var(--muted);box-shadow:inset 0 0 0 1px var(--line-soft)}
.qhelp{display:inline-grid;place-items:center;width:20px;height:20px;border-radius:99px;color:var(--muted)} .qhelp .i{width:16px;height:16px}
.pop{margin-top:8px;background:var(--inset);border-radius:var(--r-md);padding:10px 12px;font-size:13px;line-height:20px;color:var(--text);box-shadow:inset 3px 0 0 var(--info)}
.toggle{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:12px 0;border-top:1px solid var(--line-soft)}
.toggle b{font-weight:500;color:var(--strong);display:block}.toggle .meta{display:block}
.sw.big{width:40px;height:24px}.sw.big::after{width:18px;height:18px;top:3px;left:3px}.sw.big.on{background:var(--primary)}.sw.big.on::after{left:19px}
.savebar{display:flex;align-items:center;justify-content:flex-end;gap:12px;padding:14px 24px;background:var(--panel);box-shadow:0 -1px 0 var(--line-soft);border-radius:0 0 var(--r-lg) var(--r-lg)}
.savebar .meta{margin-right:auto}
/* dialog */
.scrimbox{position:relative;border-radius:var(--r-lg);background:rgba(15,13,30,.45);padding:32px;display:grid;place-items:center;min-height:300px}
.dlg{width:440px;background:var(--panel);border-radius:var(--r-xl);box-shadow:var(--e2);padding:24px}
.dlg h3{font:600 18px/26px "Poppins";color:var(--strong)} .dlg p{margin-top:6px;color:var(--text)}
.dlg .acts{display:flex;justify-content:flex-end;gap:10px;margin-top:22px}
.dlg .close{position:absolute}
/* notifications */
.toast{display:flex;gap:12px;align-items:flex-start;padding:14px 16px;border-radius:var(--r-md);background:var(--strong);color:var(--canvas);box-shadow:var(--e2);font-size:14px;max-width:420px}
.toast .i{flex:none;margin-top:1px}
.toast a{margin-left:auto;font-weight:600;text-decoration:underline;text-underline-offset:3px;white-space:nowrap}
.toast.ok .i{color:var(--x-live)} .toast.err .i{color:var(--x-err-on-ink)}
.notif{list-style:none;margin:0;padding:6px}
.notif li{display:grid;grid-template-columns:36px 1fr 10px;gap:12px;padding:12px;border-radius:var(--r-md)}
.notif li:hover,.notif li.is-hover{background:var(--inset)}
.notif .ic{width:36px;height:36px;border-radius:99px;display:grid;place-items:center;background:var(--inset);color:var(--text)}
.notif b{font-weight:600;color:var(--strong);font-size:14px} .notif p{font-size:13px;color:var(--text)} .notif time{font-size:12px;color:var(--muted)}
.unread{width:8px;height:8px;border-radius:99px;background:var(--primary);margin-top:6px}
/* empty / loading / error */
.state{padding:32px 24px;text-align:left}
.state .glyph{width:48px;height:48px;border-radius:var(--r-lg);display:grid;place-items:center;background:var(--inset);color:var(--text);box-shadow:inset 0 0 0 1px var(--line-soft)}
.state h3{font:600 16px/24px "Poppins";color:var(--strong);margin-top:14px} .state p{color:var(--text);margin-top:4px;max-width:46ch}
.state .acts{display:flex;gap:10px;margin-top:16px;flex-wrap:wrap}
.sk{display:block;border-radius:6px;background:linear-gradient(90deg,var(--inset) 0%,var(--line-soft) 50%,var(--inset) 100%);background-size:200% 100%}
.skrow{display:grid;grid-template-columns:40px 1fr 120px 90px;gap:14px;align-items:center;height:64px;padding:0 16px;border-top:1px solid var(--line-soft)}
.skrow:first-child{border-top:0}
.err-block{box-shadow:inset 3px 0 0 var(--error)}
.partial{display:flex;gap:10px;align-items:center;padding:10px 14px;border-radius:var(--r-md);background:var(--warning-tint);color:var(--text);font-size:13px}
.partial .i{color:var(--warning)}
/* commercial + limit + module sheet */
.limit{padding:20px 22px;border-radius:var(--r-lg);background:var(--panel);box-shadow:var(--e1)}
.limit .meter{background:var(--inset);box-shadow:inset 0 0 0 1px var(--line-soft)} .limit .meter i{background:var(--error)}
.msheet{display:grid;grid-template-columns:1fr 320px;gap:0}
.msheet .main-c{padding:28px 28px 24px}
.msheet aside{padding:24px;background:var(--inset);box-shadow:inset 1px 0 0 var(--line-soft)}
.mhead{display:flex;gap:16px;align-items:center}
.mhead .tile{width:56px;height:56px}
.dims{display:grid;gap:10px;margin-top:4px}
.dims div{display:flex;justify-content:space-between;align-items:center;gap:12px;font-size:13px}
.dims dt{color:var(--muted)} .dims dd{margin:0}
.facts{list-style:none;margin:16px 0 0;padding:0;display:grid;gap:10px}
.facts li{display:flex;gap:10px;align-items:flex-start}.facts .i{color:var(--success);flex:none;margin-top:1px}
.tokens{display:grid;grid-template-columns:repeat(6,1fr);gap:12px}
.tok{border-radius:var(--r-md);overflow:hidden;box-shadow:inset 0 0 0 1px var(--line)}
.tok i{display:block;height:56px}
.tok div{padding:8px 10px;font-size:12px;line-height:17px;background:var(--panel)}
.tok b{display:block;color:var(--strong);font-weight:600}.tok code{font-family:ui-monospace,Menlo,monospace;font-size:11px;color:var(--muted)}
.tok .new{font-size:10px;font-weight:600;color:var(--primary-on-tint);background:var(--brand-tint);padding:1px 6px;border-radius:99px;margin-left:4px}
`

function sheet(t) {
  const L = TOK.LN
  const xl = `--x-l-nav:${L.nav};--x-l-text:${L.navText};--x-l-strong:${L.navStrong};--x-l-muted:${L.navMuted};--x-l-line:${L.navLine};--x-l-hover:${L.navHover};--x-l-active:${L.navActive};--x-l-active-text:${L.navActiveText};--x-l-card:${L.navCard};--x-l-accent:${L.navAccent};--x-l-on-accent:${L.navOnAccent};--x-l-dot:${L.navDot};--x-live:${t.live};--x-err-on-ink:${tokens('dark', t.brand).error}`
  const navItems = (collapsed, hoverIdx = 2, focusIdx = -1) => `<ul>${[['Accueil', 'home'], ['Équipe', 'users'], ['Planning et temps', 'calendar-time'], ['Opérations', 'clipboard-list'], ['Documents', 'files']].map(([l, i], k) => `<li><a href="#" ${k === 0 ? 'aria-current="page"' : ''} class="${k === hoverIdx ? 'is-hover' : ''} ${k === focusIdx ? 'is-focus' : ''}">${ic(i)}<span class="lbl">${l}</span>${collapsed && k === hoverIdx ? `<span class="tip" aria-hidden="true">${l}</span>` : ''}</a></li>`).join('')}</ul><div class="sep"></div><ul><li><a href="#">${ic('layout-grid')}<span class="lbl">Modules</span><span class="badge-dot"></span></a></li></ul>`
  const railBox = (cls, collapsed) => `<aside class="rail ${cls}"><div class="rail-in"><span class="wordmark">${collapsed ? 'l' : 'leezr'}<span class="dot">.</span></span>
    <button class="switcher" type="button"><span class="mono">TM</span>${collapsed ? '' : `<span><b>Transports Morel</b><small>Espace entreprise</small></span>${ic('selector')}`}</button>
    <nav class="nav">${navItems(collapsed, 2, collapsed ? -1 : 3)}</nav></div></aside>`
  const btnRow = (cls, label, extra = '') => `<span class="h">${label}</span>${['', 'is-hover', 'is-focus', 'is-active', 'dis', 'load'].map(s => s === 'dis' ? `<button class="btn ${cls}" disabled>${label}</button>` : s === 'load' ? `<button class="btn ${cls}" aria-busy="true"><span class="spin" aria-hidden="true"></span>${label}</button>` : `<button class="btn ${cls} ${s}">${extra}${label}</button>`).join('')}`
  const body = `<main class="sheet-page" style="${xl}">
<p class="meta">LEEZR ONE · feuille de composants canoniques · ${t.mode === 'dark' ? 'thème sombre' : 'thème clair'} · évolution de MF-DS (pas de système concurrent) · ${t.mode === 'light' ? `canevas proposé ${t.canvas}` : `canevas ${t.canvas}`}</p>
<h1 class="h1" style="margin-top:6px">Composants</h1>

<section class="ds-sec"><h2>Jetons</h2><p class="meta">Tous issus de <code>buildPalette(mode, marque)</code> ; « nouveau » = dérivé pur à ajouter au moteur et à <code>paletteChecks</code>.</p>
<div class="tokens ds-grid" style="grid-template-columns:repeat(6,1fr)">${[
  ['Canevas', '--canvas', t.canvas, 'background'], ['Panneau', '--panel', t.panel, 'surface'], ['Creux', '--inset', t.inset, 'nouveau'], ['Filet', '--line', t.line, 'nouveau'], ['Texte', '--text', t.text, 'on-surface'], ['Secondaire', '--muted', t.muted, 'nouveau'],
  ['Primaire', '--primary', t.primary, 'primary'], ['Teinte marque', '--brand-tint', t.brandTint, 'nouveau'], ['Encre', '--ink', t.rail, 'contrast'], ['Nav', '--nav', t.nav, 'surface du thème de la nav'], ['Succès', '--success', t.success, 'success'], ['Erreur', '--error', t.error, 'error'],
].map(([n, v, hex, src]) => `<div class="tok"><i style="background:${hex}"></i><div><b>${n}${src === 'nouveau' ? '<span class="new">nouveau</span>' : ''}</b><code>${v} ${hex}</code><br><code>${src}</code></div></div>`).join('')}</div></section>

<section class="ds-sec"><h2>Navigation et barre haute</h2><p class="meta">La couleur de la navigation n’est jamais choisie ici : elle suit Plateforme › Paramètres › Thème (clair, semi-sombre = thème opposé, sombre ; réduite = rail 80 px ; horizontale). Survol, focus visible et page active sont montrés.</p>
<div class="navs ds-grid">
  <div><p class="cap-t">Nav claire (semi_dark off)</p>${railBox('n-light', false)}</div>
  <div><p class="cap-t">Nav sombre (semi_dark on / thème sombre)</p>${railBox('', false)}</div>
  <div><p class="cap-t">Réduite</p>${railBox('collapsed', true)}</div>
  <div><p class="cap-t">Barre haute · 64 px · fil d’Ariane, recherche, notifications, compte</p>
    <div class="frame"><div class="tb"><nav class="crumbs"><ol><li>Transports Morel</li><li aria-current="page">Équipe</li></ol></nav><label class="search">${ic('search')}<input placeholder="Rechercher"><span class="kbd">⌘ K</span></label><button class="iconbtn" aria-label="Notifications">${ic('bell')}<span class="pip">2</span></button><span class="avatar">NM</span></div>
    <div style="padding:16px 20px" class="spec">Fixe en haut, <b>opaque</b> (pas de <code>backdrop-filter</code>) ; filet au défilement ; 7 icônes max → 3 (recherche, notifications, compte), le reste dans le menu du compte. Barre basse mobile : 5 entrées, <code>env(safe-area-inset-*)</code>.</div></div></div>
</div></section>

<section class="ds-sec"><h2>Boutons et états</h2><p class="meta">Un seul bouton principal par bloc. États : repos, survol, focus visible (anneau 2 px décalé de 2 px), actif (enfoncé), désactivé, chargement (largeur conservée).</p>
<div class="panel" style="padding:20px 24px;margin-top:18px"><div class="matrix"><span></span>${['Repos', 'Survol', 'Focus', 'Actif', 'Désactivé', 'Chargement'].map(h => `<span class="h">${h}</span>`).join('')}
${btnRow('btn-primary', 'Enregistrer')}${btnRow('btn-quiet', 'Annuler')}${btnRow('btn-text', 'Voir plus')}${btnRow('btn-danger', 'Supprimer')}</div></div></section>

<section class="ds-sec"><h2>Tableau, filtres et actions contextuelles</h2><p class="meta">Dense mais lisible : lignes de 56 px (40 px de contenu), 13–14 px, chiffres tabulaires alignés à droite, en-tête en casse de phrase. Outils sur une ligne (recherche à gauche, filtres actifs en puces retirables). Actions : principale selon l’état dans la ligne, les autres dans un menu ; sélection multiple → barre d’actions groupées.</p>
<div class="panel tablewrap" style="margin-top:18px;overflow:visible">
  <div class="toolbar"><label class="search">${ic('search')}<input placeholder="Rechercher une personne"></label>
    <span class="fchip on">Statut : actif <span class="x">${ic('x', 'i-sm')}</span></span><span class="fchip on">Site : Rungis <span class="x">${ic('x', 'i-sm')}</span></span><button class="fchip">${ic('adjustments-horizontal', 'i-sm')} Filtres</button>
    <span class="meta" style="margin-left:auto">42 personnes</span><button class="btn btn-primary btn-sm">${ic('plus', 'i-sm')} Ajouter une personne</button></div>
  <div class="bulk"><span class="cb on">${ic('check')}</span> 2 sélectionnées <button class="btn btn-sm">Exporter</button><button class="btn btn-sm">Envoyer un document</button><span style="margin-left:auto">Tout désélectionner</span></div>
  <table class="dense"><thead><tr><th style="width:44px"><span class="cb"></span></th><th>Personne</th><th>Poste</th><th>Contrat</th><th>État</th><th style="text-align:right">Heures sem.</th><th></th></tr></thead><tbody>
  ${[['Lucas Bernard', 'Conducteur PL', 'CDD · fin 30/06', ['warn ring', 'À compléter'], '35,00', 'sel', 'Préparer le contrat'], ['Inès Caron', 'Cheffe de quai', 'CDI', ['ok', 'Actif'], '39,00', 'sel', ''], ['Malik Diallo', 'Conducteur SPL', 'CDI', ['info', 'En congé'], '0,00', 'hov', ''], ['Sarah Benali', 'Exploitante', 'CDI', ['ok', 'Actif'], '37,50', '', '']].map(([n, p, c, st, h, cls, act], k) => `<tr class="${cls}"><td><span class="cb ${cls === 'sel' ? 'on' : ''}">${cls === 'sel' ? ic('check') : ''}</span></td><td><b>${n}</b><span class="meta">Rungis</span></td><td>${p}</td><td>${c}</td><td><span class="st ${st[0]}">${st[1]}</span></td><td class="num" style="text-align:right">${h} h</td><td style="text-align:right;white-space:nowrap">${act ? `<a class="btn btn-quiet btn-sm" href="#">${act}</a> ` : ''}<span class="rowact ${k === 2 ? 'open' : ''}" aria-label="Plus d’actions">${ic('dots-vertical')}${k === 2 ? `<span class="menu" role="menu"><a class="is-hover" href="#">${ic('eye', 'i-sm')} Ouvrir la fiche</a><a href="#">${ic('calendar-time', 'i-sm')} Voir le planning</a><a href="#" aria-disabled="true">${ic('file-text', 'i-sm')} Avenant <small>Contrats requis</small></a><hr><a class="danger" href="#">${ic('logout', 'i-sm')} Mettre fin au contrat…</a></span>` : ''}</span></td></tr>`).join('')}
  </tbody></table>
  <div class="pager"><span class="num">1–4 sur 42</span><div class="pg"><button>${ic('chevron-left', 'i-sm')}</button><button aria-current="page">1</button><button>2</button><button>3</button><button>…</button><button>11</button><button>${ic('chevron-right', 'i-sm')}</button></div></div>
</div></section>

<section class="ds-sec"><h2>Formulaire en sections, aide contextuelle</h2><p class="meta">Sections à deux colonnes (titre + phrase à gauche, champs à droite ; une colonne sous 760 px). L’aide est au plus près du champ (phrase sous le champ, détail dépliable « ? »), jamais un bandeau en tête de page. Barre d’enregistrement fixe uniquement quand il y a des modifications.</p>
<div class="panel" style="margin-top:18px">
  <div class="fsec"><div><h3>Identité</h3><p>Ce qui apparaît sur les contrats et les bulletins.</p></div><div>
    <div class="grid2"><div class="f"><span class="l">Prénom</span><div class="input"><span>Lucas</span></div></div><div class="f"><span class="l">Nom</span><div class="input focus"><span>Bernard</span></div><p class="spec">Focus : anneau 2 px primaire.</p></div></div>
    <div class="f"><span class="l">Numéro de sécurité sociale <span class="qhelp" aria-label="Aide">${ic('help-circle')}</span></span><div class="input invalid"><span class="num">1 85 07 75 116 </span></div><p class="hint st err">13 chiffres, puis la clé (2 chiffres).</p>
      <p class="pop">Le numéro figure sur la carte Vitale. Il est chiffré et visible seulement des personnes autorisées.</p></div>
  </div></div>
  <div class="fsec"><div><h3>Contrat</h3><p>Repris de la convention IDCC 0016.</p></div><div>
    <div class="grid2"><div class="f"><span class="l">Type</span><div class="input"><span>CDD</span>${ic('chevron-down')}</div></div><div class="f"><span class="l">Coefficient</span><div class="input dis"><span>138 M · fixé par la convention</span></div></div></div>
    <div class="toggle"><span><b>Heures d’équivalence conducteur</b><span class="meta">Appliquées au calcul du temps de travail.</span></span><span class="sw big on" aria-hidden="true"></span></div>
  </div></div>
  <div class="savebar"><span class="meta">2 modifications non enregistrées</span><button class="btn btn-quiet">Annuler</button><button class="btn btn-primary">Enregistrer</button></div>
</div></section>

<section class="ds-sec"><h2>Dialogue, notifications</h2><p class="meta">Le dialogue est réservé aux interactions courtes et aux confirmations (une décision, au plus 3 champs) ; tout le reste est une page ou un panneau latéral (<code>AppDrawer</code>). Toasts : un fait + au plus une action, 6 s, pas pour les erreurs bloquantes.</p>
<div class="ds-grid g2">
  <div class="scrimbox"><div class="dlg" role="dialog" aria-labelledby="dt"><h3 id="dt">Mettre fin au contrat de Malik Diallo ?</h3><p>Le contrat se termine le 31 décembre. Ses accès à Leezr seront retirés le lendemain ; ses documents restent consultables.</p><div class="acts"><button class="btn btn-quiet">Annuler</button><button class="btn btn-danger">Mettre fin au contrat</button></div></div></div>
  <div><div style="display:grid;gap:12px"><div class="toast ok">${ic('circle-check')}<span>Contrat de Lucas Bernard envoyé pour signature.</span><a href="#">Voir</a></div><div class="toast err">${ic('alert-triangle')}<span>Le planning n’a pas pu être publié.</span><a href="#">Réessayer</a></div></div>
    <div class="panel" style="margin-top:16px"><div style="display:flex;justify-content:space-between;align-items:center;padding:14px 16px 6px"><b style="color:var(--strong)">Notifications</b><a class="link" href="#">Tout marquer comme lu</a></div><ul class="notif">
      <li class="is-hover"><span class="ic">${ic('beach', 'i-sm')}</span><span><b>2 demandes de congés</b><p>Inès Caron et Malik Diallo</p><time>il y a 12 min</time></span><span class="unread" aria-label="Non lue"></span></li>
      <li><span class="ic">${ic('writing-sign', 'i-sm')}</span><span><b>Contrat signé</b><p>Sarah Benali a signé son avenant</p><time>hier, 17:04</time></span><span></span></li></ul></div></div>
</div></section>

<section class="ds-sec"><h2>États vide, chargement, erreur</h2><p class="meta">Vide = ce qui manque + la première action utile. Chargement = squelette de la forme exacte du contenu (mêmes hauteurs : aucun décalage de mise en page). Erreur = ce qui ne marche pas, ce qui marche encore, une action.</p>
<div class="ds-grid g3">
  <div class="panel state"><span class="glyph">${ic('calendar-plus')}</span><h3>Aucun créneau cette semaine</h3><p>Le planning de Rungis est vide du 21 au 27 décembre. Partez de la semaine dernière pour gagner du temps.</p><div class="acts"><button class="btn btn-primary btn-sm">Copier la semaine dernière</button><button class="btn btn-quiet btn-sm">Créer un créneau</button></div></div>
  <div class="panel" aria-busy="true"><div class="skrow"><span class="sk" style="width:40px;height:40px;border-radius:10px"></span><span><span class="sk" style="height:12px;width:60%"></span><span class="sk" style="height:10px;width:40%;margin-top:8px"></span></span><span class="sk" style="height:12px"></span><span class="sk" style="height:28px;border-radius:8px"></span></div><div class="skrow"><span class="sk" style="width:40px;height:40px;border-radius:10px"></span><span><span class="sk" style="height:12px;width:70%"></span><span class="sk" style="height:10px;width:30%;margin-top:8px"></span></span><span class="sk" style="height:12px"></span><span class="sk" style="height:28px;border-radius:8px"></span></div><div class="skrow"><span class="sk" style="width:40px;height:40px;border-radius:10px"></span><span><span class="sk" style="height:12px;width:50%"></span><span class="sk" style="height:10px;width:45%;margin-top:8px"></span></span><span class="sk" style="height:12px"></span><span class="sk" style="height:28px;border-radius:8px"></span></div><p class="spec" style="padding:0 16px 12px">Lignes de 64 px = hauteur réelle ; animation coupée sous <code>prefers-reduced-motion</code>.</p></div>
  <div class="panel state err-block"><span class="glyph" style="color:var(--error)">${ic('plug-connected-x')}</span><h3>Le pointage ne répond pas</h3><p>Les présences affichées datent de 11:30. Le planning et les congés sont à jour.</p><div class="acts"><button class="btn btn-quiet btn-sm">${ic('refresh', 'i-sm')} Réessayer</button></div>
    <p class="partial" style="margin-top:16px">${ic('alert-triangle', 'i-sm')} 2 sources indisponibles sur 9 · le reste est à jour</p></div>
</div></section>

<section class="ds-sec"><h2>Emplacements commerciaux, limite atteinte, fiche module</h2><p class="meta">Un emplacement commercial n’apparaît que s’il existe une offre pertinente, adossée à un fait ; étiqueté « Offre », masquable, une action, jamais avant le travail du jour. La limite atteinte s’affiche à l’endroit du blocage, pas en bandeau global. Un module non qualifié (non <code>purchasable</code>) n’a ni prix ni action d’achat.</p>
<div class="ds-grid g3">
  <div class="offer"><div class="kicker">Leezr vous accompagne <span class="tag">Offre</span></div><button class="close" aria-label="Masquer">${ic('x', 'i-sm')}</button><div><h3>Vos conducteurs déclarent des incidents ?</h3><p>3 incidents saisis en commentaire de tournée ce mois-ci.</p></div><a class="btn btn-primary" href="#">Découvrir Incidents professionnels</a></div>
  <div class="limit"><span class="st err">Limite atteinte</span><h3 class="h3" style="margin-top:10px">Impossible d’ajouter Yanis Martin</h3><p style="margin-top:4px">Votre formule Starter inclut 5 collaborateurs : les 5 places sont prises.</p><div class="meter" role="meter" aria-valuenow="5" aria-valuemax="5" aria-label="Places utilisées"><i style="width:100%"></i></div><p class="meta num">5 sur 5 · la fiche de Yanis est gardée en brouillon</p><div style="display:flex;gap:10px;margin-top:14px"><a class="btn btn-primary btn-sm" href="#">Comparer les abonnements</a><a class="btn btn-quiet btn-sm" href="#">Garder en brouillon</a></div></div>
  <div class="panel" style="padding:20px 22px"><p class="cap-t">Ligne de catalogue · non qualifié</p><div style="display:grid;grid-template-columns:40px 1fr auto;gap:12px;align-items:center"><span class="tile sm" style="color:var(--muted)">${ic('scale')}</span><span><b style="color:var(--strong)">Discipline</b><span class="meta" style="display:block">Procédures et traçabilité</span></span><span class="st neutral ring">En préparation</span></div><p class="spec">Pas de prix, pas de chevron, pas d’« Activer » : le rendu dépend de <code>purchasable</code> (ModuleCommercialPolicy::isPurchasable), jamais d’une liste en dur.</p></div>
</div>
<div class="panel msheet" style="margin-top:20px"><div class="main-c"><div class="mhead"><span class="tile" style="color:var(--id-blue)">${ic('shield-check')}</span><div><h3 class="h2">Incidents professionnels</h3><p class="meta">Conformité · par Leezr</p></div></div>
  <p style="margin-top:16px;max-width:60ch">Centralisez les déclarations d’incident de vos conducteurs et leur traitement, au même endroit que l’équipe et le planning.</p>
  <ul class="facts">${['Déclaration depuis le téléphone, photo et lieu compris', 'Suivi jusqu’à la clôture, avec les personnes concernées', 'Alimente Discipline et Documents RH'].map(f => `<li>${ic('circle-check', 'i-sm')}${f}</li>`).join('')}</ul>
  <p class="meta" style="margin-top:16px">Nécessite : Équipe (en service). Données utilisées : personnes, tournées.</p></div>
  <aside><dl class="dims"><div><dt>Formule</dt><dd><span class="tag tag-c c-opt">En option · 14,99 € HT/mois</span></dd></div><div><dt>Activation</dt><dd><span class="sw-l"><span class="sw"></span>Non activé</span></dd></div><div><dt>État</dt><dd class="meta">—</dd></div></dl>
  <p class="meta" style="margin-top:16px">Montant exact au prorata affiché avant validation.</p><a class="btn btn-primary" style="width:100%;margin-top:14px" href="#">Ajouter à mon espace</a><a class="btn btn-quiet" style="width:100%;margin-top:8px" href="#">Voir une démonstration</a></aside></div>
</section>

<section class="ds-sec"><h2>Statuts</h2><p class="meta">Point Leezr + mot, jamais la couleur seule. Plein = fait / en service ; anneau = à faire ; anneau gris = non concerné.</p>
<div class="panel" style="padding:18px 24px;margin-top:18px;display:flex;gap:28px;flex-wrap:wrap"><span class="st ok">En service</span><span class="st warn ring">À configurer</span><span class="st err ring">Indisponible</span><span class="st info">En attente</span><span class="st neutral ring">À venir</span><span class="tag">Étiquette</span><span class="tag tag-c c-incl">Inclus dans votre formule</span><span class="tag tag-c c-quote">Sur devis</span></div></section>
</main>`
  return doc(t, 'Composants', body).replace('</style>', extra + '</style>')
}
fs.writeFileSync(`${OUT}/composants-light.html`, sheet(tokens('light', '#5D50E6', { nav: 'dark' })))
fs.writeFileSync(`${OUT}/composants-dark.html`, sheet(tokens('dark', '#5D50E6')))
console.log('ok')
