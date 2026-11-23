# Workforce 6.0 · 25 — Correction des écarts et refonte Company (rapport de recette)

> 2026-11-23 · ADR-874 → ADR-881 · local, non poussé, non déployé. Suite complète : 5014 réussis, 0 échec, 13 ignorés ; build propre. Recette sur le clone marqué `leezr_audit842`, avec Reverb (WebSocket).

## A. Pourquoi rien n'était visible sur `leezr.test`

| Cas | Constat | Correction |
|---|---|---|
| A — invisible | `leezr.test` sert **le même dépôt** (Valet `~/sites` → `Sites.noindex`, HEAD `dev`, assets compilés), mais sa base `leezr` a **8 migrations en attente** (2026_12_21 → 2026_12_27), `system:sync` n'y a jamais tourné, et `BROADCAST_CONNECTION=log` (pas de temps réel). | Non modifié sans autorisation. Pour voir le produit : `php artisan migrate`, `php artisan system:sync`, puis les variables Reverb (après validation de l'infra). |
| B — inaccessible | Les nouveaux droits (`integrations.manage`, `workforce.expenses_approve`…) n'existent pas dans le catalogue de la base non synchronisée ; seul le propriétaire (bypass) voyait les menus. | Même procédure que A. Le RBAC n'a pas été contourné. |
| C — peu refondu | Les phases 3 à 7 ajoutaient surtout des moteurs et des panneaux dans des pages existantes ; la « Vue RH » était une redirection vers l'annuaire ; le planning repliait tout au-delà de 60 personnes ; le portail empilait les blocs. | Lots 1 à 8 ci-dessous. |
| D — inachevé | Écrans qui n'écoutaient pas le bus temps réel ; doublon « Statut » ; politique de temps invisible sur la fiche ; dates et mobile du planning ; règles de marché sans éditeur. | Corrigé (lots 2, 3, 5, 7). |

## B. Corrections (commits)

| Lot | Commit | Écran |
|---|---|---|
| 1 | `ccb26f54` | Vue RH (cockpit en direct) |
| 2 | `a39020fe` | Fiche collaborateur (sources uniques) |
| 3 | `16a2a343` | Planning (semaine réelle, mobile sur aujourd'hui) |
| 4 | `85ea6ff7` | Portail salarié (« Mon aujourd'hui ») |
| 5 | `f7b53cae` | Temps réel dans les vrais écrans |
| — | `6a7a78ad` | Régression traductions du cockpit Platform corrigée |
| 6 | `99349c92` | API & intégrations (aperçu), statuts de pointage |
| 7 | `d280ded2` | Platform : règles de marché, bus d'événements |
| 8 | `76526acb` | Demandes & validations complètes |

## C. Recette visuelle

Captures : `captures/ux-before/` (état réel avant) et `captures/ux-after/` (bureau, 390 px, sombre). Chaque capture « après » : 0 erreur JS ou serveur, aucun débordement horizontal.

## D. Recette métier temps réel (vrais écrans, WebSocket, 4 navigateurs)

| Scénario | Résultat |
|---|---|
| A. Deux managers sur le planning | créneau visible chez l'autre en 503 ms ; deux modifications concurrentes → 200 / 409 |
| B. Un salarié pointe | « Au travail » du cockpit 3 → 2 en 586 ms, retour en 618 ms |
| C. Demande de congé | visible au cockpit en 632 ms ; validée depuis le cockpit → décision chez le salarié en 229 ms, absences du planning rechargées en 329 ms |
| D. Avenant signé | fiche ouverte à jour en 852 ms |
| E. Système externe (API publique) | absence visible au cockpit en 606 ms |
| F. Coupure / reconnexion | l'écran quitte « En direct » ; le changement fait entre-temps n'est pas affiché, puis récupéré 620 ms après reconnexion |

## E. Conformité

| Fonctionnalité | Implémentée | Visible | Utilisable | Testée | Reste à faire |
|---|---|---|---|---|---|
| Cockpit RH en direct | oui | oui (Équipe › Vue RH) | oui | test + recette | suggestions IA réelles (aucun fournisseur) |
| Planning grille + mobile | oui | oui | oui | recette | génération par IA ; vue « Par postes » non retouchée |
| Fiche : source unique, politique, avenants | oui | oui | oui | tests | rémunération dans la synthèse du Temps |
| Contrats et avenants | oui (ADR-867) | oui (Documents & contrats) | oui | tests + recette D | signature électronique de l'avenant (flux existant) |
| Politiques de pointage A/B/C | oui | oui (Réglages RH › Suivi du temps, fiche) | oui | tests + recette | borne, WhatsApp/Telegram (pas de fournisseur) |
| Demandes & validations | oui (8 types) | oui | oui | tests | escalade visible côté demandeur |
| Portail salarié mobile | oui | oui | oui | recette | PWA installable (manifest) non vérifiée |
| Échanges de créneaux | oui | oui | oui | tests + recette | — |
| Intégrations (aperçu, API, webhooks, connexions) | oui | oui | oui | tests + recette | OAuth, SFTP, partenaires (accès requis) |
| IA | oui | état « non configuré » honnête | non (pas de fournisseur) | tests (fournisseur simulé) | configuration d'un fournisseur réel |
| Notes de frais, annonces, reporting | oui | oui | oui | tests + recette | justificatifs (pipeline antivirus) |
| Platform : règles de marché, bus, intégrations | oui | oui (opérateur limité de recette) | oui | tests + navigateur | référentiels Workforce, budgets IA, canaux de communication |
| Temps réel dans les écrans | oui | indicateur « En direct » | oui | recette A–F | Reverb sur DEV (infra à valider) |
