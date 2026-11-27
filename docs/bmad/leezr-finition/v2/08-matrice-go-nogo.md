# v2 / 8 — Matrice GO / NO-GO

## 8.1 Par fonctionnalité (état au 2026-11-27)
**Lecture des colonnes**
- **Fonctionnel** : le parcours est prouvé dans le navigateur. Valeurs :
  - ✔ : parcours prouvé ;
  - ✔ local : prouvé sur le poste, avec l'antivirus simulé ou une commande lancée à la main ;
  - ◐ : prouvé en partie ;
  - ✘ : non prouvé ;
  - — : non applicable.
- **Production** : les prérequis d'exploitation sont remplis.
- **Vente** : la fonctionnalité peut être vendue. Aucune ne l'est avant la phase 0, la phase H et la grille de G.

| Fonctionnalité | Fonctionnel | Production | Vente | Pour passer GO | Phase |
|---|---|---|---|---|---|
| Accès, rôles, délégation | ✔ | NO-GO (0) | NO-GO | navigation par permission ; déploiement | A, 0 |
| Isolation entre sociétés | ✔ | NO-GO (0) | NO-GO | audit F après les nouvelles routes | F |
| Navigation Company | ✘ (FA-06/07/08/13) | — | NO-GO | navigation v2 | A |
| Vocabulaire Company | ✘ (FA-15/31) | — | NO-GO | invariant de vocabulaire | A |
| Personnes, fiche | ✔ | NO-GO (0) | NO-GO | B3 ; déploiement | B |
| Embauche, dossier de la recrue | ✔ local | NO-GO (antivirus) | NO-GO | ClamAV ; assistant sur place | B, E |
| Contrats (PDF) | ✔ | NO-GO (0) | NO-GO | déploiement | 0 |
| Signature électronique | ✔ (dev seulement) | NO-GO | NO-GO, ou exclue | DP-13 et fournisseur | E, G |
| Planning (semaine, publication) | ✔ | NO-GO (0) | NO-GO | B1 ; déploiement | B |
| Planning › Aujourd'hui, calques | ✘ (à construire) | — | NO-GO | B1 | B |
| Remplacement | ✔ | NO-GO (0) | NO-GO | alerte « à couvrir » | B |
| Conformité du planning | ◐ (non opposable) | — | **exclue** jusqu'à G | DP-14, relecture | G |
| Détection de présence | ✔ local | NO-GO (planificateur) | NO-GO | planificateur | E |
| Pointage, déclarations | ✔ | NO-GO (0) | NO-GO | déploiement | 0 |
| Feuilles de temps | ✔ | NO-GO (0) | NO-GO | déploiement | 0 |
| Absences : demandes, décisions | ✔ | NO-GO (0) | NO-GO | déploiement | 0 |
| Arrêt maladie, prolongation | ✔ local / ◐ | NO-GO (antivirus, planificateur) | NO-GO | DP-11 ; effet sur le Planning ; E | B, E |
| Acquisition et clôture des congés | ✘ (règles non validées) | — | **exclue** jusqu'à G | DP-3, DP-14 | G |
| Pré-paie et export générique | ◐ | NO-GO (0) | NO-GO | mention « indicatif » ; liens de cause | B, G |
| Exports vers des logiciels de paie | ✘ | — | NO-GO | DP-12 ; intégration testée (C17) | E |
| DSN | — | — | **exclue** (DP-7) | — | — |
| Documents, campagnes, bulletins | ✔ | NO-GO (planificateur pour les relances) | NO-GO | planificateur | E |
| Prestations d'un indépendant | ✔ local (3 réglages) | NO-GO (0) | NO-GO | DP-15 | B, C |
| Espace personnel unifié | ◐ | — | NO-GO | phase C | C |
| Expéditions | ✔ (ADR-809, à rejouer) | NO-GO (0) | NO-GO | H | H |
| Flotte, Suivi, Analytique | ✘ (coquilles) | — | **exclue** ou vitrine (DP-6) | DP-6 | G |
| Abonnement Leezr payé | ◐ (sandbox absente) | NO-GO (Stripe) | NO-GO | clés Stripe ; facturation V2 | E |
| Facturation des clients de la Company | ✘ | — | **différée** (DP-9) | — | — |
| Automatisations, intégrations | ✘ (0 usage) | — | NO-GO, masquées (DP-16) | preuve d'un usage | E |
| Platform : opérateurs limités | ◐ | NO-GO (0) | NO-GO | tableaux de bord ; DP-5 | D |
| Platform : facturation, gouvernance | ✔ | NO-GO (0) | NO-GO | déploiement | 0 |
| Platform : santé des tâches | ✘ | — | NO-GO | E | E |

## 8.2 Par phase (conditions de GO pour démarrer et pour clore)
| Phase | GO pour démarrer | GO pour clore | État |
|---|---|---|---|
| 0 Sécurité | votre GO et vos actions sur les accès | C1 ; C2 pour DEV | **NO-GO** : à lancer, indépendamment |
| A Architecture | validation de la navigation v2 ; DP-2, DP-4, DP-10, DP-16 | sortie § 6 A ; C4 | **en attente de votre validation** |
| B Company | A close ; DP-6, DP-11, DP-15 | 19 parcours ✔ ; C5 (réserves E et G) | bloquée par A |
| C Employee | B close (politiques, statut indépendant) | C6 | bloquée par B |
| D Platform | A close ; DP-5 | C7 | bloquée par A et DP-5 |
| E Exploitation | phase 0 ; contrats fournisseurs ; DP-12, DP-13 | C8 à C11, C17 | prérequis externes à lancer |
| F Fiabilité | lot final : A à D closes | C3, C15, C16 | continu |
| G Conformité | DP-14 (relecteur) ; DP-6, DP-12, DP-13 | C12 ; grille signée | décisions à prendre |
| H Recette | 0 à G closes | C1 à C17 | — |

## 8.3 Critère ajouté
| # | Critère | Mesure |
|---|---|---|
| C17 | Exports de paie | chaque export annoncé a été importé dans le logiciel cible, avec une preuve écrite (DP-7, DP-12) |

C1 à C16 restent ceux du § 13 de la v1. C4 est reformulé : le seuil « ≤ 7 entrées » est retiré et remplacé par les
critères du § 1.1.
