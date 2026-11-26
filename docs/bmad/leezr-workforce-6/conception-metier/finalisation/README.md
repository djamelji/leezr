# Finalisation fonctionnelle de Workforce — bilan consolidé (ADR-908)

Inventaire préalable : [00-inventaire.md](00-inventaire.md). Ordre suivi : **Lot 1 → Lot 2 → Lot 4 → Lot 3 → Lot 5 → Lot 6**. Le Lot 4 est passé avant le Lot 3, car la période et les compteurs du forfait sont lus par la journée et la pré-paie.

| Lot | Commit | État | Détail |
|---|---|---|---|
| 1 — Statut, suivi, rémunération à l'acte | `ed670b39` | **terminé** | [lot1/README.md](lot1/README.md) |
| 2 — Fonctions complémentaires | `f3a3f02a` | **terminé** | [lot2/README.md](lot2/README.md) |
| 4 — Forfaits jours et heures | `a21caea1` | **terminé**, sauf deux points juridiques (fréquence des entretiens, qualification du dépassement en heures) | [lot4/README.md](lot4/README.md) |
| 3 — Absences totales, partielles, incidents | `70434369` | **terminé** | [lot3/README.md](lot3/README.md) |
| 5 — C4, décompte et variables | `7d78143d` | **moteur terminé ; résultats « non vérifiables » en France** tant que les barèmes ne sont pas validés | [lot5/README.md](lot5/README.md) |
| 6 — Cohérence, gardes, campagne | ce commit | **terminé** pour le périmètre listé ci-dessous | ce document |

## Lot 6 — finition transverse
- **Dégradation sans erreur.** Tant que les migrations 000009 à 000011 manquent (leezr.test), les panneaux Prestations et Fonctions se masquent et les API répondent normalement (`SchemaGate` : `acts`, `functions`, `forfaits`). Un avenant portant les nouveaux termes de forfait est refusé proprement. C'est vérifié sur leezr.test en lecture seule : 14 API et 28 écrans en 200, 0 écriture, 0 erreur.
- **Droits.** La matrice a été vérifiée en navigateur sur clone :
  - salarié : 403 sur toutes les actions de gestion ; ses propres prestations restent accessibles ;
  - manager : son équipe visible ; 403 sur les fonctions, les tarifs, la bascule et la simulation ;
  - propriétaire : accès complet ;
  - autre société : 404.
- **Correctifs trouvés en recette :**
  - le `VLazy` de la fiche n'affichait que son premier enfant, ce qui masquait les pointages depuis C2.3 ;
  - une absence à heures sur la feuille de temps comptait toute la journée en congé, avec 0 minute ;
  - la route de remplacement renvoyait 500 sur un identifiant non numérique ;
  - un libellé de paie était obsolète ;
  - les champs de date de l'export étaient écrasés ;
  - le test du référentiel Platform n'attendait pas le mode D.
- **Thème sombre, mobile et ordinateur** contrôlés sur les nouveaux écrans (captures dans `lot*/captures` et `final/captures`).

## Hors du périmètre de cette mission
Ces points sont documentés, et non présentés comme livrés :
- **C5, congés.** Acquisition par règle, reports et fractionnement dépendent des décisions juridiques D20 et D21 ; l'acquisition mensuelle existante (`leave:accrue`) est inchangée, les reports restent inertes.
- **C6, variables de paie.** Le catalogue de rubriques par logiciel (D37) et la clôture mensuelle (`payroll.period_close`, D44) ne sont pas faits. Les exports livrés sont les variables d'actes et les prestations à régler.
- **C7, conventions transport** (IDCC 0016, personnel roulant). Une revue juridique est requise.
- **Correspondance DSN des tranches C4.** C'est une extension du Market, à configurer ; d'ici là, la DSN refuse les heures supplémentaires du nouveau décompte.

## Validation finale
- PHPUnit : **5174 réussis**, 13 ignorés, 0 échec. Le seul écart de la première passe était l'attendu du mode D dans le test du référentiel Platform, aligné.
- JS : 75/75.
- Build : OK.
- E2E : **197 réussis, 1 ignoré** (le crawl d'audit, ignoré volontairement), **0 échec**, sur 4 clones neufs portant les 3 migrations.
- Recettes navigateur rejouées d'un trait sur un clone neuf : Lots 1, 2, 3, 4 et 5 (Platform, 3 métiers, décompte) et droits. Journal dans `final-recipes` ; captures par lot.
