// LEEZR ONE — comparative visual study boards (architect request, 2026-12-16). Local files only, no network.
import fs from 'node:fs'
import * as P from '/Users/djamel/Sites/leezr/resources/js/core/theme/palette.js'
import { css, ic, doc, tokens, TOK } from './gen.mjs'
const DIR = '/Users/djamel/Sites/leezr-pc/docs/bmad/product-completion/R2-leezr-one'
const OUT = DIR + '/etude'
// Fonts actually present on this machine (checked 2026-12-16) :
//  Poppins  — resources/fonts/poppins/*.ttf (OFL, shipped by the app ; 300–700, TTF ~150 KB each)
//  Inter    — fontsource variable woff2 found inside an installed app bundle (OFL) : read in place for this study only, not copied
//  Manrope, Plus Jakarta Sans — NOT available locally (no node_modules/@fontsource*, not in resources/fonts, not installed) : not compared
const INTER = '/Applications/VoiceStudio.app/Contents/Resources/frontend/dist/assets/inter-latin-wght-normal-Dx4kXJAl.woff2'
const INTER_EXT = '/Applications/VoiceStudio.app/Contents/Resources/frontend/dist/assets/inter-latin-ext-wght-normal-DO1Apj_S.woff2'
const FACES = `@font-face{font-family:"InterLocal";font-weight:100 900;src:url("file://${INTER}") format("woff2")}
@font-face{font-family:"InterLocal";font-weight:100 900;src:url("file://${INTER_EXT}") format("woff2");unicode-range:U+0100-024F,U+20A0-20AB,U+20AD-20CF}`
const FONTS = [['Poppins', "'Poppins'"], ['Inter', "'InterLocal'"]]

const board = `
.b{padding:40px 48px 64px}
.b h1{font:600 28px/36px "Poppins";color:var(--strong)} .b .sub{color:var(--muted);margin-top:4px;max-width:110ch}
.cols{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-top:24px}
.col{background:var(--panel);border-radius:var(--r-lg);box-shadow:var(--e1);overflow:hidden}
.col>header{display:flex;justify-content:space-between;align-items:baseline;padding:14px 20px;border-bottom:1px solid var(--line-soft);font:600 15px/22px "Poppins";color:var(--strong)}
.col>header span{font:400 12px/18px "Poppins";color:var(--muted)}
.spec-tbl{width:100%;border-collapse:collapse;font-size:13px}.spec-tbl td,.spec-tbl th{padding:8px 12px;border-bottom:1px solid var(--line-soft);text-align:left;vertical-align:top}
.spec-tbl th{font-weight:600;color:var(--muted);font-size:12px}
.sw8{display:inline-block;width:18px;height:18px;border-radius:5px;vertical-align:middle;box-shadow:inset 0 0 0 1px rgba(0,0,0,.08);margin-right:8px}
.pass{color:var(--success);font-weight:600}.fail{color:var(--error);font-weight:600}
`

function typeSample(fam) {
  return `<div style="font-family:${fam},system-ui;padding:20px">
  <p style="font-size:34px;line-height:42px;font-weight:600;letter-spacing:-.025em;color:var(--strong)">Bonjour, Nicolas.</p>
  <p style="font-size:16px;line-height:24px;color:var(--muted)">Mercredi 16 décembre. Voici ce qui se passe chez Transports Morel.</p>
  <div style="margin-top:16px;background:var(--rail);border-radius:14px;padding:16px 20px;display:grid;grid-template-columns:repeat(4,1fr);color:#fff">
   ${[['38', 'En activité'], ['27', 'Tournées'], ['3', 'À traiter'], ['96 %', 'Couverture']].map(([n, l]) => `<div><b style="display:block;font-size:30px;line-height:36px;font-weight:600;font-variant-numeric:tabular-nums">${n}</b><span style="font-size:13px">${l}</span></div>`).join('')}</div>
  <table style="width:100%;border-collapse:collapse;margin-top:16px;font-size:13px;line-height:20px">
   <thead><tr>${['Personne', 'Contrat', 'Heures', 'Montant'].map((h, i) => `<th style="text-align:${i > 1 ? 'right' : 'left'};font-weight:500;color:var(--muted);padding:6px 8px;border-bottom:1px solid var(--line);font-size:12px">${h}</th>`).join('')}</tr></thead>
   <tbody>${[['Lucas Bernard', 'CDD · fin 30/06', '35,00', '2 148,60 €'], ['Inès Caron', 'CDI · cheffe de quai', '39,00', '2 911,11 €'], ['Malik Diallo', 'CDI · congé', '0,00', '−184,20 €'], ['Élodie Œuvray', 'Avenant n° 2', '151,67', '11 111,00 €']].map(r => `<tr>${r.map((c, i) => `<td style="padding:7px 8px;border-bottom:1px solid var(--line-soft);text-align:${i > 1 ? 'right' : 'left'};${i > 1 ? 'font-variant-numeric:tabular-nums;' : ''}${i === 0 ? 'font-weight:600;color:var(--strong)' : ''}${c.startsWith('−') ? ';color:var(--error)' : ''}">${c}</td>`).join('')}</tr>`).join('')}</tbody></table>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:16px;font-size:12px;line-height:18px;color:var(--text)">
   <p><b style="font-weight:600">12 px</b> — Échéance proche · déposée à 08:30 · 1 111 € · çàéèêëîïôœùûü ÀÉÈÇŒ «»</p>
   <p style="font-size:14px;line-height:22px"><b style="font-weight:600">14 px</b> — Signatures en attente : 8 · 0,00 € · 1 234 567,89 €</p></div>
  <p style="margin-top:12px;font-size:13px;color:var(--muted)">Graisses : ${[300, 400, 500, 600, 700].map(w => `<span style="font-weight:${w};color:var(--strong)">${w} Il1 0O</span>`).join(' · ')}</p>
  <p class="m" data-fam="${fam}" style="margin-top:8px;font-size:12px;color:var(--muted)"></p></div>`
}

function typo(t) {
  return doc(t, 'Étude typographique', `<main class="b"><h1>Typographie — même écran, même table, mêmes montants</h1>
<p class="sub">Poppins (police actuelle) et Inter, les deux disponibles en local (OFL). <b>Manrope et Plus Jakarta Sans ne sont pas disponibles sur cette machine</b> (ni @fontsource, ni resources/fonts, ni installées) : ils ne sont pas comparés, rien n’a été téléchargé. Mesures sous chaque colonne (chiffres tabulaires, couverture €/accents) calculées dans le navigateur.</p>
<div class="cols">${FONTS.map(([n, f]) => `<section class="col"><header>${n}<span>${n === 'Poppins' ? 'resources/fonts/poppins · TTF 300–700' : 'variable 100–900 · woff2 latin + latin-ext'}</span></header>${typeSample(f)}</section>`).join('')}</div>
<script>
document.fonts.ready.then(() => setTimeout(() => { for (const el of document.querySelectorAll('.m')) {
  const fam = el.dataset.fam
  const w = (s, f, feat) => { const sp = document.createElement('span'); sp.style.font = '400 40px ' + f; sp.style.fontVariantNumeric = feat || 'normal'; sp.style.position = 'absolute'; sp.textContent = s; document.body.appendChild(sp); const v = sp.getBoundingClientRect().width; sp.remove(); return v }
  const tn = Math.abs(w('1111', fam, 'tabular-nums') - w('0000', fam, 'tabular-nums')) < 0.5
  const cov = s => Math.abs(w(s, fam + ',monospace') - w(s, fam + ',serif')) < 0.01
  el.innerHTML = '<b style="color:' + (tn ? 'var(--success)' : 'var(--error)') + '">tnum : ' + (tn ? 'oui' : 'NON, « 1111 » = ' + w('1111', fam, 'tabular-nums').toFixed(0) + ' px contre « 0000 » = ' + w('0000', fam, 'tabular-nums').toFixed(0) + ' px à 40 px') + '</b> · € ' + (cov('€') ? 'oui' : 'non') + ' · œŒ ' + (cov('œŒ') ? 'oui' : 'non') + ' · − ' + (cov('−') ? 'oui' : 'non') + ' · ’ ' + (cov('’') ? 'oui' : 'non')
}}, 300))
</script></main>`).replace('</style>', board + FACES + '</style>')
}

function scale(t) {
  const rows = [['Mot-symbole', 34, 34, 700, '-0.035em', 'rail ; 26 mobile'], ['Vitrine (catalogue)', 42, 50, 600, '-0.03em', 'une par page, mobile 30/38'], ['Titre de page', 32, 40, 600, '-0.025em', 'mobile 26/34'], ['Chiffre clé', 36, 44, 600, '-0.02em', 'tabulaire ; 1024 : 32 ; mobile 28'], ['Titre de bannière', 28, 36, 600, '-0.02em', 'mobile 24/32'], ['Titre de section', 20, 28, 600, '-0.01em', ''], ['Titre de bloc / ligne', 16, 24, 600, '0', '15/22 dans une liste dense'], ['Corps', 14, 22, 400, '0', 'mobile 15/24 ; jamais d’opacité'], ['Corps accentué', 14, 22, 500, '0', 'libellés, boutons'], ['Méta', 13, 20, 400, '0', 'couleur --muted'], ['Légende', 12, 18, 400, '0.005em', 'jamais sous 12 px']]
  return doc(t, 'Échelle typographique', `<main class="b"><h1>Échelle typographique canonique</h1><p class="sub">Dix tailles, trois graisses (400 corps, 500 libellés, 600 titres ; 700 réservé au mot-symbole), interlignage sur la grille de 4 px (2 px pour 13/12). Aucune taille fractionnaire (pas de <code>clamp()</code> en vw sur les titres), aucune graisse intermédiaire (550, 650).</p>
<div class="col" style="margin-top:24px"><table class="spec-tbl"><thead><tr><th>Rôle</th><th>Taille / interligne</th><th>Graisse</th><th>Approche</th><th>Note</th><th style="width:48%">Rendu</th></tr></thead><tbody>
${rows.map(([r, s, lh, w, ls, n]) => `<tr><td>${r}</td><td class="num">${s} / ${lh}</td><td>${w}</td><td>${ls}</td><td class="meta">${n}</td><td><span style="font:${w} ${s}px/${lh}px Poppins;letter-spacing:${ls};color:var(--strong);white-space:nowrap">${r === 'Chiffre clé' ? '1 234,56 €' : 'Contrat à préparer'}</span></td></tr>`).join('')}</tbody></table></div></main>`).replace('</style>', board + '</style>')
}

function colours() {
  const sets = [['Clair (canevas actuel #F8F7FA)', TOK.L0], ['Clair (canevas proposé #F3F2F7)', TOK.L], ['Sombre', TOK.D]]
  const t = TOK.L
  let swc = 'var(--muted)'
  const sw = (hex, n) => `<div style="text-align:center;font-size:11px;color:${swc}"><div style="height:44px;border-radius:8px;background:${hex};box-shadow:inset 0 0 0 1px rgba(0,0,0,.06)"></div>${n}<br><code>${hex}</code></div>`
  return doc(t, 'Colorimétrie', `<main class="b"><h1>Colorimétrie — surfaces, harmonie, contrastes</h1><p class="sub">Toutes les valeurs sortent de <code>buildPalette()</code> ; le canevas proposé est passé par la surcharge <code>background</code> existante (aucun mécanisme nouveau). Le pas panneau/canevas passe de 1,07 à 1,11 ; texte et primaire restent ≥ 4,5:1.</p>
${sets.map(([n, k]) => (swc = k.muted, `<section class="col" style="margin-top:20px"><header>${n}<span>buildPalette('${k.mode}', '#5D50E6'${k.mode === 'light' ? `, { background: '${k.canvas}' }` : ''})</span></header>
<div style="padding:18px 20px;background:${k.canvas}"><div style="display:grid;grid-template-columns:repeat(10,1fr);gap:10px">${sw(k.canvas, 'canevas')}${sw(k.panel, 'panneau')}${sw(k.inset, 'creux')}${sw(k.line, 'filet')}${sw(k.text, 'texte')}${sw(k.muted, 'secondaire')}${sw(k.primary, 'primaire')}${sw(k.brandTint, 'teinte')}${sw(k.rail, 'encre')}${sw(k.nav, 'nav sombre')}</div>
<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;margin-top:16px">${['Panneau', 'Panneau', 'Creux'].map((x, i) => `<div style="background:${i === 2 ? k.inset : k.panel};border-radius:14px;padding:16px;box-shadow:${k.mode === 'dark' ? `0 0 0 1px ${k.lineSoft}` : `0 1px 2px rgba(27,24,48,.05),0 0 0 1px ${k.lineSoft}`}"><b style="color:${k.strong};font-weight:600">Contrat à préparer</b><p style="color:${k.muted};font-size:13px">Lucas Bernard · arrivée le 4 janvier</p></div>`).join('')}</div></div>
<table class="spec-tbl"><tbody><tr>${[['panneau / canevas', k.panel, k.canvas, 0], ['texte / canevas', k.text, k.canvas, 4.5], ['secondaire / canevas', k.muted, k.canvas, 4.5], ['secondaire / creux', k.muted, k.inset, 4.5], ['primaire / canevas', k.primary, k.canvas, 4.5], ['filet / panneau', k.line, k.panel, 0]].map(([l, a, b, min]) => { const r = P.contrast(a, b); return `<td>${l}<br><b class="${min && r < min ? 'fail' : 'pass'} num">${r.toFixed(2)}:1</b></td>` }).join('')}</tr></tbody></table></section>`)).join('')}
</main>`).replace('</style>', board + '</style>')
}

function metrics(t) {
  const sp = [4, 8, 12, 16, 20, 24, 32, 40, 48, 64]
  const comp = [['Bouton', '44 (36 compact)', '10', '600 14', 'icône 16'], ['Champ', '44 formulaire · 52 inscription', '10', '400 14–16', 'icône 20'], ['Ligne de tableau dense', '56', '—', '400 13 / 600 14', 'tuile 32–40'], ['Ligne de liste', '64–72', '—', '600 15 + 400 13', 'tuile 40'], ['Élément de nav', '44', '10', '500 15 (600 actif)', 'icône 20'], ['Barre haute', '64 (60 mobile)', '—', '', 'icônes 20, cible 44'], ['Barre basse mobile', '56 + safe-area', '10', '500 11', 'icône 22'], ['Puce de filtre', '34–36', 'pilule', '500 13', ''], ['Étiquette', '24', 'pilule', '500 12', ''], ['Panneau', '—', '14', '', 'filet 1 px + e1 (clair) / filet seul (sombre)'], ['Bandeau / bannière', '—', '20', '', ''], ['Dialogue', 'largeur 440–560', '20', '600 18 titre', 'plein écran < 600 px']]
  return doc(t, 'Espacements et mesures', `<main class="b"><h1>Espacements et mesures des composants</h1><p class="sub">Grille de 4 px. Marge de page 40 (1024 : 28 ; mobile 16 + zones sûres). Contenu borné à 1240 px (mode « boxed » existant) ; au-delà, la nav reste collée à gauche et le contenu s’aligne à gauche de la zone, il ne flotte pas au centre d’un 2560.</p>
<section class="col" style="margin-top:24px;padding:20px"><div style="display:flex;align-items:flex-end;gap:18px">${sp.map(s => `<div style="text-align:center;font-size:12px;color:var(--muted)"><div style="width:${s}px;height:${s}px;background:var(--primary);border-radius:3px;margin:0 auto 6px"></div>${s}</div>`).join('')}</div></section>
<section class="col" style="margin-top:20px"><table class="spec-tbl"><thead><tr><th>Composant</th><th>Hauteur (px)</th><th>Rayon</th><th>Texte</th><th>Icône / bord</th></tr></thead><tbody>${comp.map(r => `<tr>${r.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody></table></section>
<section class="col" style="margin-top:20px;padding:20px;display:flex;gap:20px;align-items:center;flex-wrap:wrap">
 <button class="btn btn-primary">Bouton 44</button><button class="btn btn-quiet btn-sm">Compact 36</button><span class="chip">Puce 36</span><span class="tag">Étiquette 24</span>
 <span style="display:inline-flex;gap:12px;color:var(--text)">${['home', 'users', 'calendar-time', 'bell'].map(i => ic(i)).join('')}</span><span class="meta">Icônes Tabler 20 px, trait 2, couleur du texte</span></section>
</main>`).replace('</style>', board + '</style>')
}

const files = { 'typographie-light': typo(TOK.L), 'typographie-dark': typo(TOK.D), 'echelle-typographique': scale(TOK.L), 'colorimetrie': colours(), 'espacements-mesures': metrics(TOK.L) }
for (const [f, h] of Object.entries(files)) fs.writeFileSync(`${OUT}/${f}.html`, h.replaceAll("../../../../resources/fonts", "../../../../../resources/fonts"))

// personalisation variants of the home, using only existing settings
const base = fs.readFileSync(`${DIR}/accueil-nav-claire.html`, 'utf8')
fs.writeFileSync(`${DIR}/accueil-skin-bordee.html`, base.replace('</style>', '.panel,.offer,.soon article{box-shadow:0 0 0 1px var(--line)!important}</style>'))
fs.writeFileSync(`${DIR}/accueil-largeur-fluide.html`, base.replace('</style>', '.page{max-width:none}</style>'))
console.log('ok', Object.keys(files))
