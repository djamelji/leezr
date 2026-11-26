# Finalisation Workforce — Lot 4 : forfaits jours et heures (ADR-907)

## Pourquoi avant le Lot 3
La période de référence et les compteurs sont lus par la journée et la pré-paie ; aucun parcours d'absence n'en dépend en sens inverse.

## Domain
- **Période de référence contractuelle.** Nouveaux termes du contrat, modifiables par avenant daté, toujours saisis par la RH depuis la convention de forfait et jamais pris pour des valeurs légales :
  - `forfait_reference_start` (« MM-JJ ») ;
  - `forfait_hours_volume` et `forfait_hours_period` (semaine, mois ou an).
- **Forfait jours.** Les jours et demi-journées déclarés sont comptés sur **la période du contrat**.
  - Le solde (« restant ») et le dépassement ne sont calculés que si la période est enregistrée **et** si le Market établit l'éligibilité au décompte en jours.
  - Sinon l'état est « non calculé » ou « éligibilité non vérifiable », jamais une estimation.
  - Les congés sont repris tels quels, et un jour déclaré pendant un congé est signalé en conflit.
- **Suivi de charge.**
  - Les entretiens restent ceux de C2.3. Leurs constats (charge lourde ou excessive, repos non respectés, équilibre à revoir) deviennent des **alertes**.
  - La **fréquence** est une donnée Market (`time.forfait_review_frequency`, en mois), ajoutée au registre pour que la Platform puisse la proposer. Faute de publication, l'échéance est « non déterminable » ; aucune valeur n'est inventée. Une fois publiée, le prochain entretien est calculé et un retard est alerté.
- **Forfait heures.**
  - Le compteur rapporte les heures réalisées (pointages, ou heures déclarées) au volume et à la période du contrat. L'année démarre au début de période contractuelle s'il est renseigné.
  - Le **dépassement** est un constat à qualifier : aucune heure supplémentaire n'est calculée ici (C4).
  - Sans volume renseigné, rien n'est calculé.
- **Pré-paie.** Les lignes refusées sont visibles avec leur motif dans la préparation de paie (groupes d'anomalies, noms et régime). Le libellé obsolète « suivi en jours non pris en charge » est corrigé.

## UI
- **Contrat.** Le forfait jours propose le début de période ; le forfait heures propose le volume et la période. Les avenants exposent les mêmes termes, datés.
- **Fiche et Mon activité.** Titre « Forfait jours — période de référence du contrat », période, restant, entretien de charge et alertes ; compteur du forfait heures avec le dépassement à qualifier.

## Recette (clone, données fictives) — `scenarios/l4-recipe.mjs`
| Étape | Résultat |
|---|---|
| Lucie (mobile) déclare 2,5 jours | « Restant : 215,5 · Période de référence du contrat : du 1 juin 2026 au 31 mai 2027 » |
| Fiche de Lucie, entretien « charge lourde, repos non respectés » saisi à l'écran | alertes affichées ; « fréquence non publiée par le Market : échéance non déterminable » |
| Testor (forfait heures, 20 h par mois) | 24 h réalisées, **dépassement de 4 h à qualifier** |
| Pré-paie de novembre (recalculée sur le clone) | exclusions groupées par motif avec les noms, dont « Forfait jours : relevé… » pour Lucie |

## Tests
`WfLot4ForfaitsTest` (3 tests) :
- solde calculé sur la période du contrat, puis non calculé sans éligibilité ;
- fréquence des entretiens issue du Market (valeur de test signalée comme fixture) et alertes ;
- compteur du forfait heures et dépassement ; volume absent, donc non calculé.
