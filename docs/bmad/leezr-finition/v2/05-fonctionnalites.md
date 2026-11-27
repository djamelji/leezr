# v2 / 5 — Fonctionnalités réellement prêtes et non prêtes

## Les quatre statuts
- **Prête** : le parcours complet est prouvé dans le navigateur, avec le résultat métier contrôlé. Aucun prérequis externe
  ne manque. Il reste seulement le déploiement, qui est commun à tout (phase 0).
- **Prête sous condition** : le parcours est prouvé en local, mais un prérequis d'exploitation, de fournisseur ou
  juridique manque pour la production.
- **Non prête** : une partie du parcours manque, ou un défaut produit est ouvert.
- **Hors premier périmètre** : la fonction est exclue par décision, ou c'est une coquille.

**Point commun à toutes les fonctionnalités** : rien n'est déployé depuis 4.2, et le secret SSH n'est pas changé. Aucune
fonctionnalité n'est donc **commercialisable** avant la phase 0 (critères C1 et C2).

## 5.1 Prêtes
| Fonctionnalité | Preuve |
|---|---|
| Membres, invitations, rôles, permissions effectives, délégation | `adr786-rbac-recette`, matrice de 12 profils, `m10` (invitation, relance v2) |
| Isolation entre sociétés | `security-cross-tenant`, `two-company-isolation` |
| Fiche collaborateur unique (avec ou sans compte) | `workforce-employee-file`, `files859` (relance v2 : 5/5) |
| Contrats, avenants, PDF (hors signature électronique) | `workforce-contract`, `lot4-contracts` |
| Planning : création, modèles, semaine type, publication | `m3-week-templates`, `lot1-drawers-publish`, `planning-905-2` |
| Remplacement (candidats valides seulement) | `lot3-complement` B, recette ADR-912 |
| Absences : demande, décision, demi-journée et heures (absence partielle) | `leave-workflow`, `lot3-complement` A (relance v2) |
| Pointage web et mobile, correction motivée | `clock-workflow`, `eb2-cockpit` |
| Feuilles de temps : validation unitaire et groupée, refus motivés | `timesheet-workflow`, ADR-912 |
| Départ et fin de collaboration | `eb4-lifecycle`, `adr772` |
| Documents : coffre, demandes, campagnes, import de bulletins | DMS M0 à M5, `ux3-documents` |
| Expéditions : création, affectation, livraison | ADR-809 (à rejouer en H) |
| Platform : facturation en 5 groupes, rapprochement, gouvernance, support | `m5` (relance v2 : 5/5), `platform-*` |
| Création d'entreprise par Platform | ADR-834 |

## 5.2 Prêtes sous condition
| Fonctionnalité | Ce qui manque pour la production | Phase |
|---|---|---|
| Embauche avec dossier de la recrue (pièces) | **antivirus** sur les serveurs ; sans lui, les pièces restent en quarantaine. C'est le bon comportement : il est prouvé en v2 sur le serveur sans antivirus. | E |
| Justificatifs d'absence (dépôt et vérification) | antivirus ; **planificateur** pour les échéances et les relances | E |
| Détection de présence (retards, absences présumées) | planificateur par environnement | E |
| Relances documentaires et échéances | planificateur | E |
| Arrêt maladie et prolongation (scénarios 11 et 13) | **confirmation des politiques d'absence** dans chaque société (FA-32, DP-11) ; antivirus ; planificateur. L'effet de la prolongation sur le planning reste à vérifier. | B, E |
| Prestations d'un indépendant (scénario 18) | trois réglages séparés (FA-33, DP-15) ; absence de congés à vérifier | B, C |
| Abonnement Leezr payé en ligne | clés Stripe (sandbox puis production) ; facturation V2 désactivée par drapeaux | E |
| Signature électronique | fournisseur réel et niveau annoncé (DP-13) | E, G |
| Pré-paie (population, heures à décider, validation, export générique) | « **montants indicatifs** » écrit dans l'offre ; aucun barème de cotisations validé | G |

## 5.3 Non prêtes
| Fonctionnalité | Ce qui manque | Phase |
|---|---|---|
| Navigation conforme aux permissions | `workforce.view` ouvre les Contrats et Communication (FA-06) ; un salarié reçoit une page de gestion (FA-07) ; deux accueils (FA-08) ; barre d'espace (FA-13) | A |
| Vocabulaire Company sans terme interne | 26 textes, dont une clé de règle dans un message (FA-15, FA-31) | A |
| Planning comme espace de gestion du travail | vue Aujourd'hui, calques Disponibilités et Couverture, panneau de l'absence (§ 1.3) | B |
| Espace personnel unifié | « Mes feuilles de temps », redirection hors des pages de gestion, navigation basse (WIP à reprendre) | C |
| Activités déduites des fonctions | correctif présent dans le WIP seulement | B |
| Tableaux de bord Platform par opérateur | absents hors `view_dashboard` | D |
| Santé des tâches planifiées (Platform) | absente, sauf pour la détection | E |
| Recettes autonomes | 3 recettes dépendent d'un ancien clone ; un seul mode d'antivirus en recette (FA-34) | A |

## 5.4 Hors premier périmètre (par décision ou parce que ce sont des coquilles)
| Fonctionnalité | Motif |
|---|---|
| DSN | DP-7 |
| Exports vers des logiciels de paie | DP-7 : prévus, mais pas « prêts » sans intégration testée (DP-12) |
| Acquisition et clôture des congés, conformité opposable du planning, forfait jours | DP-3 : aucune règle juridiquement validée (0 sur 37) tant que DP-14 n'est pas fait |
| Facturation des clients de la Company (`invoicing`) | DP-9 : différée |
| Second vertical | DP-8 : non requis pour le premier lancement |
| Flotte, Suivi temps réel, Analytique | coquilles « preview » ; le mode d'affichage dépend de **DP-6** (ouverte) |
| Automatisations et intégrations | aucun usage prouvé ; visibilité selon **DP-16** |
| Parrainage | fonctionne, usage marginal : présent sans être mis en avant |
