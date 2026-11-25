# Workforce — P1 (ADR-906) : écarts réels de l'audit, vérifiés puis corrigés

GO P1 du 2026-11-25 (local et clones uniquement). Point de départ : audit produit (`../audit-produit-reel/`, G06–G24) et
P0 livré (`../p0-presence/`). Recette navigateur finale sur un clone neuf marqué **`leezr_audit_p1h`**, horloge de
recette contrôlée (serveur + navigateur), scénario du jeudi 26/11 : Alice (admin@, salariée avec compte) arrive à 10:20,
Sophie part à 15:00, Recette B3 arrive à 09:06, Bob (bob@) ne vient pas ; besoin « Quai P1 » de 4 personnes.
Scripts : `scenarios/` (fixtures `p1-fixture-*.php`, recettes `p1-a-verify.mjs`, `p1-bcd-recipe.mjs`, `p1-ef-recipe.mjs`) ;
journaux bruts `p1-a.out`, `p1-bcd.out`, `p1-ef.out` et `*-log.json` ; captures `captures/`.

## 0. Ce que le P0 résolvait déjà (vérifié dans le navigateur, sans doublon)
| Audit | Constat P1 dans le navigateur | Verdict |
|---|---|---|
| P1-2 notifications (G10) | rappel à Alice et Bob, alerte au responsable et aux détenteurs `time_manage`, « justification reçue » | **déjà résolu (P0)** |
| P1-6 retard / départ nommés (G06/G07) | Temps : « Arrivée en retard · 1 h 20 », « Départ anticipé · 2 h », « Arrivée en retard · 6 min » | **déjà résolu (P0)** |
| P1-3 actions depuis la Vue RH (G11) | « Traiter » sur la ligne → panneau (prévu, rien de pointé, règle appliquée « tolérance 5 min »), demande de justification | **déjà résolu (P0)** |
| P1-5 libre-service mobile (G14) | Alice et Bob voient « À régulariser » et « Justifier » ; justifications reçues par le responsable | résolu (P0) **+ 1 correction** (ci-dessous) |
| P1-7 couverture réelle (G21) | « 5 affectés · 3 présents constatés » en vue Jour et infobulle | partiel (P0) **+ 1 correction** |

## 1. Corrections P1 (écarts réels confirmés)
| # | Écart constaté | Cause | Correction | Preuve navigateur |
|---|---|---|---|---|
| 1 | Régler la tolérance → **422** (« Nouvelle politique » au nom vide) | la politique intégrée n'a pas de nom stocké | nom prérempli (« Pointage horaire (par défaut) ») | `a1-reglage-tolerance.jpg` ; enregistrement **201**, Bob/Alice « En retard » à 09:10 |
| 2 | Tolérance réglée **ignorée par les feuilles** (seuil double G09) | feuilles lues dans la règle société seule | feuilles = `PresenceRules` (employé → poste → politique → règle → défaut), départ = tolérance de départ | test `the_tolerance_set_in_settings_reaches_the_timesheets` |
| 3 | « Anomalies » **5 / 2 / 5** (Vue RH / Temps / Demandes) ; Temps comptait les gens **au travail** | trois définitions (12 h, journée, ouvert) | **une** définition `PunchAnomalies` (échéance de sortie du moteur : fin de créneau + délai, sinon 12 h) partout, libellé unique « Pointages à corriger » ; Temps : cartes canoniques (En retard, Absence présumée, Pointages à corriger, Durées à vérifier) ; Demandes : la sortie oubliée est un pointage à corriger | 09:10 : **5 / 5 / 5** ; 17:30 : **5 / 5 / 5** (`a2-*`, `d1-*`, `d2-*`, `d3-*`) |
| 4 | Bob « **Anomalie** » (vieux pointage) en Vue RH, « Attendu » dans Temps | l'ancienne anomalie remplaçait l'état du jour | l'état du jour d'abord, l'ancienne anomalie à côté | « En retard 10 min · pointage ouvert depuis le 21 oct. » |
| 5 | Vue RH **sans** « Absence présumée » ; **2** vs **3** dans Temps ; Bob « prévu – » | carte absente ; créneau remplacé exclu de la Vue RH | carte ajoutée ; le créneau remplacé reste lu (titulaire toujours attendu), ligne « remplacé(e) » | 17:30 : Vue RH **3** = Temps **3**, Attendus 6 |
| 6 | **Remplacer un absent impossible** : « Overstaffing requires confirmation. » (anglais, sans issue) | le titulaire absent comptait comme affecté ; pas de confirmation possible | le créneau remplacé est exclu du calcul ; au-delà du besoin, la **même** confirmation signée que toute affectation | `b3-sureffectif.jpg` (5 pour 4 requis, réel) → **201**, Nadia remplaçante publiée |
| 7 | Retard justifié sur mobile : motif proposé « J'ai oublié de pointer » | défaut unique quel que soit le fait | retard / départ / hors planning → « Autre explication » | `c2-alice-declaration.jpg` |
| 8 | Couverture réelle invisible dans la grille Semaine (infobulle seulement) | — | ligne « N présent(s) » sous « affectés/requis » (aujourd'hui et passé), rouge si en-dessous | `d5-planning-semaine.jpg` |
| 9 | **Nuit / dimanche / fériés invisibles** (G17) ; aucun calendrier de fériés | métadonnées non exposées ; pas de donnée | calendrier des jours fériés **par Market** (donnée, art. L3133-1, 2025-2027, sans Alsace-Moselle) ; feuille (totaux + colonne), reporting (3 lignes + CSV), export journalier (4 colonnes), sources de l'export de paie ; « calendrier non configuré » / « plage de nuit non définie » plutôt qu'un 0 | `f-f1-*` (Férié Armistice 4 h, nuit « non définie »), `f-f4-*` (Nuit 3 h + 2 h), `f4-reporting.jpg` (nuit 5, dimanche 3, férié 4), CSV ci-dessous |
| 10 | Nuit **comptée deux fois** (21:00→02:00 = 10 h) | le pointage entier compté sur chacun de ses deux jours | part du pointage du jour local seulement | 27/11 : 180 min, 28/11 : 120 min (total 5 h) |
| 11 | Plage de nuit réglée **ignorée** sur une période qui chevauche sa date d'effet | résolue au premier jour de période | résolue jour par jour (jamais rétroactive) | test `the_night_window_applies_from_its_effective_date_day_by_day` |
| 12 | « Copier la semaine » : ni total/partiel, ni motifs, dépassement « — 3 », pas de motif possible, résultat fugace | — | portée annoncée, motifs groupés, détail du dépassement, motif exigé si la politique le demande, bouton explicite, résultat affiché (brouillons non publiés) | `e1-copie-apercu.jpg`, `e2-copie-resultat.jpg` : 6 sur 9, 13 publiés inchangés |

CSV journalier (Recette B3, téléchargé) — date · nuit · dimanche · férié · jour férié :
`2026-11-11 · (vide : plage non définie) · 0 · 240 · Armistice 1918` · `2026-11-22 · (vide) · 180 · 0` ·
`2026-11-27 · 180 · 0 · 0` · `2026-11-28 · 120 · 0 · 0`.

## 2. Non traité (volontairement)
- **Reports / plafonds de congés (P1-9)** : non modifiés, arbitrage juridique requis.
- **Montants** : aucune majoration ni règle de paie calculée (heures mesurées seulement).
- **Fériés régionaux** (Alsace-Moselle) et années au-delà de 2027 : non saisis → « calendrier non configuré ».
- **Remplacement en ≤ 4 clics** : 4 clics (Traiter → Trouver un remplaçant → candidat → confirmer) ; 6 dans la recette
  car elle demande aussi une justification et confirme un dépassement réel.
- Les deux lignes « Retards » du reporting restent distinctes (feuilles validées / constats du jour) mais utilisent le
  **même seuil**.

## 3. Tests
| Suite | Résultat |
|---|---|
| PHPUnit P1 (`P1WorkforceTest`, 8 tests) | verts : une définition du pointage à corriger (API Vue RH / Temps / Demandes), tolérance jusqu'aux feuilles, remplacement sans compter l'absent + confirmation au-delà, nuit/dimanche/férié mesurés (« missing » sans calendrier), plage de nuit datée jour par jour, nuit à cheval sur minuit comptée une fois, seeder idempotent |
| E2E — 67 spécifications, 4 fragments isolés (clones neufs `leezr_audit_w1…w4`) | **189 / 189**, 7 min 50 |
| PHPUnit complète (après le dernier changement) | **5080 passés, 0 échec, 13 ignorés** (26 944 assertions) |
| JS · build | 70 / 70 · OK |

Trouvé par la 1ʳᵉ campagne E2E (clones `u1…u4`) et corrigé :
- **régression P1** : le résultat de « Copier la semaine » restant affiché, le tiroir masquait l'« Annuler » du planning →
  le résultat propose « Annuler cette copie » (même annulation serveur) et « Fermer » (`lot4b3b-undo` C : vert) ;
- `wg5-time-cockpit` attendait le libellé « Anomalies » → « Pointages à corriger » + vérification des nouvelles cartes ;
- `lot4c1-mobile` (annuler un déplacement) et `ux4` mobile (absence de Bob « chevauche une autre absence ») : verts en
  isolement et lors de la 2ᵉ campagne complète → aléas d'ordre / de données entre spécifications, non reproduits.

## 4. Clones (aucun supprimé)
Recettes : `leezr_audit_p1` → `p1h` (la recette de référence est `p1h`) ; isolement : `leezr_audit_v1` ; campagnes E2E :
`leezr_audit_u1…u4`, `leezr_audit_w1…w4`.
