# Correspondance de la recette navigateur : B3 « 65 » et R0 « 61 »

**Conclusion : aucune couverture n'a disparu.** Les déclarations de tests des 16 specs de référence de B3 sont **identiques** entre le SHA de B3 (`a53fc0db`) et le candidat. Comparaison de chaque fichier `tests/e2e/*.spec.js` à `a53fc0db` : seule différence, un nouveau fichier. Aucun test retiré, aucun `skip` ou `fixme` ajouté.

## Ce qu'était le « 65 » de B3
Ce n'était pas un inventaire unique. C'était la somme des tests réussis sur plusieurs vagues successives :
- deux clones différents (`md1`, base de recette historique, et `b3`, clone frais de la base locale) ;
- des relances après correction d'infrastructure ;
- des specs lancées hors du périmètre de référence.

Les journaux de ces vagues (`b3-wave1/2/2b`, `b3-fresh`, `b3-mf2`, `b3-dm`) ne gardent que des totaux, pas les titres des tests. Dans le même rapport, le tableau du §3 additionne lui-même **56** tests, plus 4 contrôles du garde-fou (smoke) : 60.

## Ce qu'est le « 61 » de R0
Un **inventaire unique** : 17 specs, lancées en une seule campagne sur un environnement bâti à vide, puis relancées, et cela sur deux environnements indépendants. Chaque campagne donne 61 réussis, 0 sauté.

| Spec | Tests (`--list`) | Présente dans B3 |
|---|---|---|
| smoke-critical-recipe | 10 | oui (10/10) |
| audit842-isolation | 1 | oui |
| auth-identity | 2 | oui |
| auth-identity-switch | 1 | oui (isolation et identité : 4 = 4) |
| mf6-register-captures | 8 | oui (B3 annonçait 7/7 ; 8 tests sont déclarés **dès `a53fc0db`**, nombre inchangé : écart de comptage dans le rapport B3, pas de couverture) |
| company-billing-pay | 3 | oui |
| company-module-toggle | 1 | oui |
| company-member-lifecycle | 1 | oui |
| mf5-document-editor-recipe | 3 | oui |
| mf5-person-generate-document-recipe | 1 | oui |
| mf5-roles-recipe | 1 | oui (MF-5 : 5 = 5) |
| adr982-p2-recipe | 3 | oui |
| planning-smoke-recipe | 3 | oui |
| mf2-self-service-recipe | 7 | **5 seulement dans B3** : les 2 parcours de reprise des droits n'avaient pas pu tourner (profil consommé). Ils tournent désormais grâce à la fixture idempotente. **Couverture en hausse.** |
| adr9675-device-manager | 10 | oui |
| adr9676-live-cockpit | 4 | oui |
| status-colours-compare-recipe | 2 | **nouvelle** (audit des couleurs d'état, RELEASE-FIX B) |
| **Total** | **61** | |

## Restent hors navigateur, comme dans B3
- **Parcours payant Stripe** : bloqué par B1, le webhook manquant sur DEV. Il sera ajouté à la recette dès que le webhook sera en place.
