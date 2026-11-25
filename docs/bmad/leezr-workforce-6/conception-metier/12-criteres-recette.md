# 12 — Critères de recette de bout en bout [P]

Chaque lot est accepté sur clone marqué, horloge contrôlée, rôles réels, captures avant / après, suites complètes
(PHPUnit, JS, E2E isolée en fragments, build), et **les scénarios de la matrice qui le concernent** rejoués.

## 1. Invariants (vérifiés par tests automatisés et par la recette)
| ID | Critère | Preuve attendue |
|---|---|---|
| I1 | une absence partielle ne retire aucune minute travaillée | D03 : feuille « 5 h 30 travaillées + 2 h absence » ; minutes travaillées identiques avant / après |
| I2 | un remplacement laisse l'absence du titulaire et compte une personne sur le poste | F01 : titulaire « absent · remplacé » ; couverture 1/1 ; trou 09–10 visible (F02) |
| I3 | un fait reste visible après qualification | historique de la journée W2 |
| I4 | pas de validation avec du temps manquant non qualifié | refus 422 explicite (P0 étendu aux segments) |
| I5 | HS sur la période de décompte du régime | G01 : 35 h = 0 HS ; G07 : semaine coupée = même résultat |
| I6 | une journée validée ne change plus | J01 : régularisation sur la période suivante |
| I7 | toute variable se décompose en segments + règles | W7 : clic sur une variable → détail |
| I8 | aucune minute payée deux fois | somme des natures = travaillé + absences |
| R1 | aucune règle non validée appliquée | règle « à compléter » → variable bloquée avec message |
| R2 | une Company ne peut pas affaiblir une règle d'ordre public | M04 : refus expliqué |
| R3 | chaque valeur affichée a une origine | W5 : colonne origine |

## 2. Parcours de bout en bout (recette navigateur)
1. **Départ anticipé → absence partielle** (D03) : salarié part à 15:00 → incident → manager, depuis le créneau (W1),
   qualifie « absence partielle rendez-vous 15–17 » avec justificatif → couverture du poste 15–17 mise à jour → feuille
   → variable « absence (heures) » → reporting. Mobile : le salarié voit la décision.
2. **Absent remplacé** (F01/F02) : prévient à 8 h depuis le mobile (W4) → couverture rouverte → remplacement 10–17 →
   titulaire qualifié maladie → couverture réelle et prévue cohérentes sur Vue RH, planning, reporting.
3. **Semaine de 45 h** (G02) : feuille « 8 h à 125 % · 2 h à 150 % (origine : L3121-36) » ; contingent imputé ;
   variables de paie correspondantes ; changement d'accord d'entreprise à +10 % (G03) visible avec son origine.
4. **Temps partiel 24 h → 27 h** (G10) : 3 heures complémentaires, jamais « supplémentaires ».
5. **Préparateur de nuit, 1er mai** (H01, H04) : heures de nuit, 1er mai majoré, origine des règles.
6. **Conducteur roulant** (A04, G04) : régime affiché, règles « à valider » tant que la revue n'est pas faite — aucune
   valeur inventée.
7. **Correction après clôture** (J01) : régularisation proposée, période validée intacte.
8. **Company** : « Mes règles » (W5) compréhensible par un non-juriste ; tentative de réduire le repos → refus expliqué.
9. **Platform** : publier une version de règle conventionnelle → validation par un second opérateur → revue juridique
   → visible chez les Companies qui ont confirmé la convention, et seulement chez elles.

## 3. Rôles à utiliser
Responsable d'exploitation, responsable RH, manager de site (périmètre équipe), salarié mobile (clair et sombre),
administrateur Platform, opérateur Platform validateur ; et un compte **sans** droit pour vérifier les refus.

## 4. Mesures
- Nombre de clics : traiter un absent ≤ 4 depuis le créneau ; qualifier une absence partielle ≤ 4.
- Cohérence : mêmes chiffres sur Vue RH, Temps & pointages, Demandes, feuille, reporting, variables, au même instant.
- Explicabilité : 100 % des variables de paie détaillables jusqu'aux segments.
