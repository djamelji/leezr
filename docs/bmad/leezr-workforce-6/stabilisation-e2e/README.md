# Stabilisation E2E — les 14 échecs historiques (ADR-905.2)

Point de départ : 14 échecs **antérieurs au P0** (rejoués à l'identique sur `b627a57b`, voir
`../p0-presence/04-tests-limites-commits.md`). Chacun rejoué dans le navigateur (Chromium piloté) sur un clone neuf marqué
`leezr_audit_st1`, serveur de recette isolé (cache et limiteur dans le clone). Aucune assertion retirée ni assouplie.

| # | Test | Verdict | Cause constatée dans le navigateur | Correction | Preuve |
|---|---|---|---|---|---|
| 1 | `ux4-planning-time` › UX4 responsable (glisser une plage) | **vrai défaut** | Vue Jour › Agenda : un créneau existant occupe **100 %** de la colonne (le preset Vuexy supprime la marge FullCalendar, mesuré 0 px) → un glisser sur ces heures ouvre le créneau au lieu de sélectionner une plage | bande libre de 28 px par colonne (style de la page, preset intact) ; test : glisser dans la bande | capture Playwright de l'échec (détail du créneau Djamel 08:45–17:30 ouvert) ; après : `captures/905-2-bande-libre.png`, `905-2-plage-preremplie.png` (09:00–12:00, 3 h 00) ; marge mesurée 0 px → 28 px |
| 2 | `workforce-m1b-editor` › éditeur visuel M1.b | **vrai défaut** (+ données) | après la vue Modèles, le menu « ⋯ » du planning **ne revient jamais** en vue Semaine (`computed` sur des slots non réactifs) → actions secondaires inaccessibles jusqu'au rechargement ; en plus, la confirmation de sureffectif restait ouverte sur la grille | `TimeSpaceHeader` : présence du slot lue à chaque rendu ; test : confirme le sureffectif par la vraie boîte | trace navigateur : `planning-actions-more` absent, en-tête dépliée ; après : `captures/905-2-menu-retour-semaine.png` + test de non-régression |
| 3 | `workforce-employee-lifecycle` | scénario obsolète | « Activer » est sur la carte « Contrat en préparation » (`contract-activate-current`, ADR-894) ; la liste est l'annuaire Personnes (recherche `people-search`) | sélecteurs actuels | capture : carte « Contrat en préparation · Activer » ; parcours complet vert |
| 4 | `workforce-contract` › bibliothèque | scénario obsolète | libellé « **E**xemples non validés » (majuscule) ; « Modifier » dans le menu nommé de la ligne (ADR-862), une action principale par ligne | regex insensible à la casse ; brouillon dupliqué ciblé **par son id** (menu ⋯ › Modifier, Publier de cette ligne) — plus strict que `.first()` | capture de la liste des modèles ; dupliquer → éditer → aperçu PDF → publier vert |
| 5 | `workforce-contract` › génération depuis la fiche | scénario obsolète | une ligne de l'annuaire ouvre l'**aperçu** (ADR-858) ; la fiche est derrière « Ouvrir la fiche complète » | clic `person-preview-open` | capture de l'aperçu ; génération + PDF valide verts |
| 6 | `workforce-e3a-after` › annuaire | script de capture obsolète | anciennes routes, attente d'URL d'API disparues (15 s × écran), dossier d'une ancienne session | routes `/company/people…`, attente du **contenu visible** (échoue si vide) | `test-results/e3a-after/*` (bureau, sombre, 390 px) |
| 7 | `workforce-e3a-after` › fiche | idem | idem | idem | `fiche-dark.png` : fiche correcte en sombre |
| 8 | `workforce-e3a-before` › annuaire | idem | attendait « Thomas Bernard » (absent des données) | contenu visible exigé | captures produites |
| 9 | `workforce-lot4b3-copy` | test dépendant des données | le collage déclenche « Dépassement du besoin » (règle « Présence (toutes catégories) » du clone) — produit correct | confirmation par la vraie boîte, 201 toujours exigé | capture de la boîte de sureffectif |
| 10 | `workforce-lot4b3b-undo` › copie de semaine | test dépendant des données | « 0 à créer, 10 bloquées » : la cible contient déjà des brouillons (la copie ne touche jamais l'existant) ; « sources intactes » supposait 1 seul créneau | case cible libérée avant ; mesure exacte avant/après + créneau source présent | aperçu API : `overlap` ×8, `published_collision` ×1 |
| 11 | (même spec, D, apparu au rejeu) | test dépendant des données | déplacement refusé : « repos quotidien 11 h » (règle correcte) | jour cible sondé par une vraie création | message 422 affiché par le test |
| 12 | `workforce-lotA-qualified-coverage` | test dépendant des données | salarié sans contrat ; sureffectif sur la règle du clone | acquittement réel du sureffectif, assez de salariés | règle prouvée : Route = exactement les créneaux Route |
| 13 | `workforce-wg1-forms` › montant du contrat | scénario obsolète | aperçu de l'annuaire (ADR-858) | `person-preview-open` | vert |
| 14 | `workforce-wg4b-operations` (2 tests) | scénario obsolète | « Jour » s'ouvre sur la **Frise** ; l'agenda est à un clic (ADR-893) | bascule « Agenda » | capture : Frise avec le brouillon 09:00–12:00 |

| 15 | `workforce-lot4b3-copy` › copier la semaine + `lot4b3b-undo` › C (campagne finale, clones **neufs**) | **vrai défaut** | l'aperçu annonçait « N à créer », puis l'application refusait **tout** : « La durée de travail de la semaine dépasse le maximum de 48 h » (aperçu non cumulatif, application cumulative) | classement cumulatif (même moteur de règles, lignes provisoires annulées) : l'application crée exactement ce que l'aperçu annonce | message 422 affiché par le test ; après : les deux tests verts sur clone neuf ; PHPUnit : 2 tests qui échouent sans le correctif |

(La ligne 11 est un 15ᵉ cas révélé en rendant le test C déterministe ; les 14 historiques sont les lignes 1-10, 12-14
— `workforce-wg4b-operations` compte 2 tests.)

## Résultats finaux (après le dernier changement)
| Suite | Résultat |
|---|---|
| E2E — 66 spécifications + test de non-régression 905-2 | **189 / 189 passés**, 0 échec, 4 fragments isolés sur clones neufs `leezr_audit_r1…r4`, **8 min 11 s**, aucune pause |
| PHPUnit complète | **5072 passés, 0 échec, 13 ignorés** (26 915 assertions) |
| JS | 70 / 70 |
| Build | OK |

Trois vrais défauts corrigés (lignes 1, 2, 15) ; les autres échecs étaient des scénarios devenus obsolètes ou des
tests dépendants des données du clone, adaptés sans retirer ni assouplir aucune assertion.

Clones conservés (aucun supprimé) : `leezr_audit_st1` (investigation), `leezr_audit_q1…q4` (1ʳᵉ campagne finale :
a révélé le défaut 15), `leezr_audit_r1…r4` (campagne finale verte), plus ceux du P0.
