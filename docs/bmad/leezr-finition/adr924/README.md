# ADR-924 — Lot 1 de l'audit 923 : vérité réglementaire

Objectif : ne plus jamais confondre une règle juridiquement validée, une règle à vérifier et une valeur par défaut du
logiciel ; ne plus supposer de taux d'heures supplémentaires ; « appliqué » et « automatique » seulement quand c'est vrai.

## Modifications
| Sujet | Avant | Après |
|---|---|---|
| Taux HS à la création d'un contrat | 25 % (2500) inscrit silencieusement | aucun taux : `overtime_rate_bps = 0` + `metadata.overtime_rate.status = not_established` ; taux explicite (1–10000) = `explicit` ; API : 0 refusé |
| Plans existants | — | non modifiés, lus comme `legacy` (origine non vérifiable) ; un avenant conserve l'origine |
| Documents | variable `compensation.overtime_rate_bps` = 0/2500 | vide si aucun taux établi |
| Paie (ligne) | multiplicateur 1,25 affiché | `overtime_multiplier = null`, `overtime_rate_status` dans l'instantané ; montants inchangés (aucune HS n'était valorisée par ce taux — ADR-910) |
| Paie : nuit / dimanche / férié | minutes mesurées, ignorées sans mot | anomalie `premium_rate_not_established` (ou `premium_not_valued` si taux validé non encore reporté) |
| Configuration de référence | défauts logiciels comptés « appliqués » ; préavis, fonctions « appliqués » | statuts : `applied` (règle validée + contrôle), `provided` (validée, sans contrôle), `own`, `software_default`, `to_review`, `to_decide`, `not_set` |
| Origine des règles (Company) | « Valeur par défaut » | `legal_status` : validée / à vérifier / réglage société / pas une règle juridique |
| « Automatique » | « Métier prêt et entretenu automatiquement » dès 4 critères | `ConventionAutomationStatus` : `active` seulement si veille activée + aucune alerte d'échec ouverte + succès < 48 h ; sinon disabled / never_run / failing / stale, affiché tel quel (Platform) et « suivi automatique non en service » (Company) |

## Protections
- Aucune donnée historique réécrite : plans, lignes de paie, contrats signés inchangés (preuve clone : 21 plans identiques avant/après).
- Les heures non valorisées par une règle validée restent bloquantes jusqu'à décision (mécanisme existant ADR-910, inchangé).
- Nuit / dimanche / férié : avertissement, pas blocage — aucune règle validée ne dit encore si une majoration est due ; le blocage viendra avec les règles du lot 2.
- La Company ne voit que `automatic: true|false`, jamais l'état interne de la veille.
- Aucune migration (colonne inchangée, provenance dans `metadata`).

## Résultats
- Tests : `Adr924RegulatoryTruthTest` (7) + `WfLot5CountingTest` (paie C4, nuit sans taux) ; suite complète : voir ADR.
- Clone `leezr_clone_adr921` : IDCC 16 ouvrier 12 appliqués / 3 fournis / 7 réglages Leezr / 9 à vérifier (avant : 22 « appliqués ») ;
  2216, 1090, 2683 : 0 appliqué ; sociétés 116 et 126 : 1 appliqué (pause validée) au lieu de 8.
- leezr (lecture seule) : veille `disabled` → aucun libellé automatique ; société 1 : 0 appliqué, 6 réglages Leezr, 5 réglages propres, 8 à vérifier ; 4 plans à 2500 conservés (legacy).
