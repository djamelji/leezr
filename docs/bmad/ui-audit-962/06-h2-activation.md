# H2 — Activation Company : avant / après (ADR-962.7)

Mesures prises sur le clone de recette avec le même parcours automatique (`tests/e2e/ui962-h2-baseline.spec.js`,
`UI962_H2_LABEL=before|after`) : société de transport fictive, SIRET de démonstration, aucune option payante cochée.
Captures : `captures/h2-before/`, `captures/h2-after/`, `captures/h2-after-home/`.

| Mesure | Avant | Après |
|---|---|---|
| Écrans d'inscription | 6 | 5 |
| Champs saisis | 15 | 14 (SIRET une seule fois) |
| Clics | 10 | 9 |
| Écran « Ce que Leezr a préparé » (ordinateur) | 3 169 px | 2 343 px |
| Même écran (téléphone 390 px) | 5 862 px | 4 511 px |
| Logo sur téléphone | recouvre l'étapier | défile avec la page |
| Mises en service affichées sur l'accueil | 3 (anneau, liste, « Terminer la mise en service ») | 1 liste, comptée pareil par l'anneau et la phrase |
| Étapes de remplissage | « Compte créé », « Activer un module » | supprimées |
| Premier collaborateur / première opération | absents | étapes directes (déclarées par les modules actifs) |
| Achat implicite | aucun | aucun (options repliées, « 0 choisie(s) ») |

## Ce qui reste

- Cible « 3 écrans » non forcée : fusionner le compte dans le récapitulatif déplacerait l'étape de paiement.
- L'écran « préparé » reste long sur téléphone (offres) : à reprendre avec les fiches d'offre (H4).
- Société sans RH ni Planning : la liste ne propose que ce que ses modules actifs déclarent (test `Adr9627FirstUseOnboardingTest`, cas sans première utilisation).
