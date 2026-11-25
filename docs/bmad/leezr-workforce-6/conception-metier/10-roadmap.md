# 10 — Roadmap fondée sur les dépendances métier [P]

> Aucun lot n'est lancé sans GO explicite. Chaque lot se termine par : scénarios de la matrice couverts (tests),
> recette navigateur sur clone, suites complètes, ADR. Migrations **additives** et réversibles ; aucune
> réinterprétation silencieuse de l'historique (les périodes validées ne sont jamais recalculées).

## Graphe de dépendances
```
CU Universalité du noyau (doc 13 §7 : fuseau Paris forcé, `if 'FR'`, replis 'FR', profil logistique codé,
   constantes de paie, types d'absence nationaux semés par défaut, DSN en extension Market) ── prérequis de tout
C0 Décisions & validation juridique ───────────────┐
        │                                          │
C1 Moteur de règles v2 (modes, scopes, barèmes, accords, catalogue FR validé)
        │                    │
C2 Contrat : régime, classification, établissement │
        │                    │                     │
C3 Journée canonique + absences partielles + interruptions + W1/W2   (indépendant de C2 pour l'essentiel)
        │                    │
C4 Décompte : périodes, HS/HC par tranche, contingent, COR/RCR, nuit/dimanche/férié valorisés
        │                    │
C5 Congés : acquisition par règle, période, maladie, événements familiaux, reports (après D20/D21)
        │
C6 Clôture, variables de paie, régularisations (W7)
        │
C7 Conventions transport / logistique (IDCC 0016, roulants)  ← C1–C4 + revue juridique
C8 UX transverses : W4 mobile, W5 « Mes règles », W6 contrat, W8 Platform (livrées avec C1–C6)
```

## Lots
| Lot | Contenu | Dépend de | Scénarios clés | Risque principal | Taille |
|---|---|---|---|---|---|
| **CU** | corrections d'universalité du noyau (doc 13 §7) ; Market sans règle testé (P01, P02) ; stratégies de calcul déclarées comme points d'extension | — | P01–P08 | régression FR | M |
| **C0** | Décisions D01–D50 ; revue juridique du catalogue FR (doc 05 §1) ; choix de la/des conventions à couvrir | — | tous | décider vite sans juriste | — |
| **C1** | `RuleDefinition` / `RuleVersion` (mode, scope, source, statut, revue), `CollectiveAgreement`, barèmes, périodes ; extension de `WorkforceRuleResolver` ; « Mes règles » en lecture (W5) | C0 | M01–M06, G03, H07 | régression des contrôles existants | L |
| **C2** | régime de travail, classification, établissement sur contrat / avenant ; reprise lecture seule des contrats existants (régime déduit du modèle, à confirmer par la RH, jamais imposé) | C1 | A01–A08 | données existantes incomplètes | M |
| **C3** | `WorkDay` (partition des minutes), absences partielles depuis créneau / incident / mobile, interruptions, panneau W2, menu W1, remplacement avec trou (W3), couverture I2 | C1 (pauses) | D01–D14, E03, F01–F06, C03, K04 | double source de vérité pendant la transition | L |
| **C4** | stratégies universelles (`daily_threshold`, `period_threshold`, `averaging`, `contractual_part_time`, `fixed_days`, `fixed_hours`, `equivalence`, `counted_events`) ; compteurs de période ; **remplacement** du calcul HS journalier par le décompte de période + barème validé ; HC ; contingent ; COR / RCR ; valorisation nuit / dimanche / férié ; simulation comparée sur l'historique (lecture seule) avant bascule | C1, C2, C3 | G01–G14, H01–H08, I01–I06 | écarts visibles avec les paies passées → régularisation documentée, jamais rétroactive sans décision | L |
| **C5** | congés : jours ouvrables / ouvrés, période de référence, acquisition maladie, événements familiaux, fractionnement, reports | C1, C2, D20/D21 | E01–E16 | décision juridique | M |
| **C6** | clôture mensuelle, variables de paie (catalogue), correspondances de rubriques, régularisations datées | C3, C4, C5 | L01–L08, J01–J08 | intégration cabinets | M |
| **C7** | **extension** `transport.driving` (contrat d'extension, doc 13 §4) + données IDCC 0016 : classifications, règles de temps sédentaires ; régime roulant (temps de service, équivalences, décompte mensuel, contingent, taux de branche) ; import tachygraphe à étudier | C1–C4, revue juridique | A04, G04 | complexité juridique | L |
| **C8** | W4 mobile, W6, W7, W8 (livrés au fil des lots) | — | N01–N12, O01–O06 | — | — |

## Ordre recommandé et premier incrément utile
0. **CU** (universalité) — indépendant des décisions juridiques ; corrige un défaut réel (fuseau Paris forcé).
1. **C0** (décisions) — sans elles, C4/C5/C7 inventeraient des règles.
2. **C1 + C3 en parallèle** : C3 apporte immédiatement les absences partielles et le remplacement propre (les deux
   exemples de la demande), sans attendre le nouveau décompte.
3. **C2 puis C4** : correction du calcul des heures supplémentaires (risque R1 le plus élevé, défaut confirmé par le
   code) avec simulation comparative avant bascule.
4. **C5, C6**, puis **C7**.

## Stratégie de transition
- Nouveaux objets à côté des anciens ; lecture des anciens tant que la bascule n'est pas décidée par Company / période.
- Pour C4 : calcul **en double** (ancien / nouveau) sur les périodes ouvertes, écarts affichés à la RH, bascule à une
  date (D45) ; périodes validées intactes.
- Aucune donnée RH historique modifiée ; les écarts passés font l'objet d'une note, pas d'une réécriture.
