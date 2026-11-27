# v2 / 2 — Parcours cibles Company, Employee et Platform

Ce document remplace le § 5 de la v1 pour les points d'entrée et les écrans.

**Colonnes**
- **Preuve aujourd'hui** : le statut après la vérification v2 (§ 4).
- **Reste à faire** : ce qu'il faut terminer pour que le parcours soit fini.

**Les nombres de gestes** sont des objectifs mesurés en recette. Ce ne sont jamais des résultats acquis.

## 2.1 Company
| # | Parcours | Qui (permissions) | Point d'entrée cible | Déroulé cible | Automatismes et conséquences | Refus attendus | Preuve aujourd'hui | Reste à faire (phase) |
|---|---|---|---|---|---|---|---|---|
| 1 | Inscription et mise en service | visiteur, puis propriétaire | page publique, puis l'Accueil | inscription (activité, pays, SIRET), puis l'assistant de mise en service sur l'Accueil : temps de travail et convention, **politiques d'absence à confirmer** (DP-11), fonctionnalités par défaut | modules par défaut de l'activité | SIRET manquant | ◐ | assistant complet, avec les politiques d'absence (B) |
| 2 | Activer une fonctionnalité | `modules.manage` | Administration › Fonctionnalités | choisir, voir les dépendances, activer, puis « où régler » | facture si option payante ; droits dormants à confirmer | sans droit : l'entrée n'existe pas | ✔ | familles disjointes et compteurs justes (A) |
| 3 | Créer un administrateur limité | `roles.manage`, `members.invite` | Administration › Accès et rôles | rôle par capacités, invitation, puis menu composé seul | politique de délégation | s'attribuer une permission sensible : refus | ✔ | crawl de 12 profils après A (A) |
| 4 | Recruter | `workforce.manage` | Embauches › Embaucher, ou Personnes › Embaucher | assistant sur place ; dossier envoyé ; la recrue remplit les champs **demandés par le poste** et dépose ses pièces ; vérification RH ; contrat ; signature (DP-13) ; finalisation | antivirus ; notification ; décision « pièces à vérifier » | sans droit contrat : pas d'étape contrat | ◐ (✔ local) | antivirus réel (E) ; assistant sur place sans changer de page (B) |
| 5 | Contrat et mode de suivi | `workforce.contracts` | fiche › Contrat, ou Contrats | contrat pré-rempli par le poste ; mode de suivi hérité ; exception tracée | feuilles et paie selon le mode | — | ✔ | signature réelle (E, DP-13) |
| 6 | Plusieurs fonctions | `workforce.manage` | fiche › en-tête « Fonctions » | fonction datée, dont on déduit activités et exigences | compatibilité au planning ; documents exigés | — | ◐ | reprise de `FunctionActivity` (WIP) (B) |
| 7 | Planning de la semaine | `planning_manage` (+ `publish`) | Planning › Semaine | « Préparer la semaine » pré-remplie, ajuster, publier | notifications ; conformité (non opposable avant G) | publier sans droit : bouton absent, réponse 403 | ✔ | préparation pré-remplie ; densité (B) |
| 8 | Retard | détection automatique, puis manager | **Planning › Aujourd'hui** (et résumé sur l'Accueil) | incident signalé, qualifier | **planificateur requis** ; la feuille reste bloquée tant que l'incident n'est pas qualifié | hors équipe : invisible | ✔ (local) | planificateur en production (E) ; vue Aujourd'hui (B) |
| 9 | Absence | salarié, puis manager | salarié : Absences de son espace ; manager : **widget Décisions** ; RH : Absences | demande, décision depuis le widget ou la liste, effet visible dans le Planning, « à couvrir » | soldes, feuille, paie | — | ✔ | lien de la décision vers le créneau impacté (B) |
| 10 | Remplacement | `planning_publish(_team)` | Planning (alerte « à couvrir ») | Remplacer, candidat valide, confirmer | notification du remplaçant ; couverture mise à jour | le titulaire n'est jamais candidat | ✔ | alerte « à couvrir » (WIP, avec revue visuelle) (B) |
| 11 | Arrêt maladie | RH ; salarié | Absences › Déclarer, ou fiche ; salarié : son espace | déclarer ; justificatif exigé **selon la politique confirmée** | antivirus ; échéance (planificateur) ; confidentialité santé | sans habilitation santé : pièce masquée | ✔ (local, type confirmé) | FA-32 / DP-11 (B) ; antivirus et planificateur (E) |
| 12 | Justificatif transmis et vérifié | salarié, puis RH | notification, puis Documents ; RH : widget ou Absences › Dossiers | transmettre, puis vérifier ou refuser avec motif | notification de la décision | — | ◐ | antivirus (E) |
| 13 | Absence prolongée | RH ; salarié (déclaration) | dossier d'absence | Prolonger (date, motif), absence liée, nouvelle échéance, **puis effet sur le Planning et la couverture** | « à couvrir » sur les jours ajoutés | — | ◐ | vérifier l'effet sur le Planning (B) |
| 14 | Erreur de pointage | `time_manage` | widget Décisions → **ce** pointage (Temps) ; ou Planning › Aujourd'hui | correction motivée | feuille à régénérer | pour soi-même : refus | ✔ | — |
| 15 | Feuilles approuvées | manager ou paie | Temps › Feuilles | « Valider les feuilles prêtes » ; refus motivés traités un par un | verrouillage pour la paie | hors équipe : refus sans nom | ✔ | — |
| 16 | Pré-paie et export | `payroll_prepare` ; `validate` et `export` séparés | **Paie** › Périodes | calculer, corriger chaque cause (lien vers **la** feuille), heures à décider, valider à quatre yeux, exporter | export générique ; **exports spécialisés après intégration testée** (DP-7) | préparer sans droit de valider : bouton absent, réponse 403 | ◐ | exports spécialisés (E, DP-12) ; mention « montants indicatifs » (G) |
| 17 | Contrat modifié en cours de période | `workforce.contracts` | fiche › Contrat | avenant daté, signature, période « à recalculer » | bandeau en paie (livré) | — | ◐ | E2E de bout en bout (B) |
| 18 | Prestations d'un indépendant | RH ; indépendant | RH : statut et prestations dans la fiche ; indépendant : Aujourd'hui › Déclarer une prestation | statut « indépendant » **qui propose** le suivi « prestations » (DP-15) ; déclaration ; validation ; export « prestations à régler », séparé de la paie | jamais de congés, jamais de bulletin | statut à confirmer : paie bloquée | ✔ (local, 3 réglages) | FA-33 / DP-15 (B, C) ; vérifier l'absence de congés (C) |
| 19 | Départ | RH | fiche › Fin de collaboration | date, motif, documents de fin, accès coupés, export | planning futur retiré ; soldes ; paie | — | ✔ | — |
| T1 | Abonnement payé | `billing.*` | Administration › Abonnement et factures | choisir, payer, recevoir la facture | Stripe | — | ◐ | Stripe réel (E) |
| T2 | Campagne documentaire | `documents.manage` | Documents | demander une pièce à tous, suivre | relances (planificateur) | — | ✔ | relances planifiées (E) |
| T3 | Expédition livrée | `shipments.*` ; chauffeur | Expéditions ; chauffeur : son espace | créer, affecter, livrer | notification | — | ○ (repris d'ADR-809) | rejouer (H) |
| T4 | Utilisateur de plusieurs sociétés | — | sélecteur de société | changer de société : le menu, le widget et les compteurs se rechargent | — | aucune donnée de l'autre société | ✔ (isolation) ; ○ (badge) | rejouer le badge (F) |
| T6 | Export de fin de relation | propriétaire | Administration › Entreprise | export complet | — | — | ○ (repris d'ADR-845) | rejouer (H) |

## 2.2 Employee (espace personnel, téléphone d'abord)
| # | Parcours | Point d'entrée | Déroulé | Preuve aujourd'hui | Reste à faire |
|---|---|---|---|---|---|
| E1 | Pointer ma journée | Aujourd'hui | pointer, puis voir ma journée | ✔ (`lot4c1-mobile`) | espace personnel unifié (C) |
| E2 | Déclarer mes heures (sans pointage) | Aujourd'hui | déclarer ma semaine, puis l'envoyer | ✔ (vu en relance `run5`) | — |
| E3 | Confirmer ma journée (forfait) | Aujourd'hui | confirmer | ◐ (éligibilité non opposable sans règle validée) | G |
| E4 | Demander une absence | Absences | demande, soldes, suivi de la décision | ✔ | — |
| E5 | Justifier, prolonger | notification, puis Absences | transmettre la pièce ; déclarer une prolongation | ◐ | antivirus (E) |
| E6 | Mes feuilles de temps | Moi | voir et envoyer ma feuille (jamais la page de gestion) | ✘ sur `dev` (fait dans le WIP) | reprise (C) |
| E7 | Mes documents, signer | Documents | à fournir, à signer, bulletins | ✔ (sauf signature réelle) | E, DP-13 |
| E8 | Déclarer une prestation (indépendant) | Aujourd'hui | déclarer, puis suivre le statut et le prix | ✔ (`run7`) | DP-15 (C) |
| E9 | Salarié qui gère aussi | avatar | passer de l'espace personnel à la gestion, sans fusion | ◐ | C |

**Refus à prouver en phase C**
- Aucune page ni aucune API de gestion n'est atteignable par un salarié, ni par l'URL, ni par l'API, ni par la
  recherche.
- Un indépendant n'a ni entrée Absences ni bulletin.

## 2.3 Platform
| # | Parcours | Qui | Point d'entrée | Déroulé | Preuve aujourd'hui | Reste à faire |
|---|---|---|---|---|---|---|
| P1 | Opérateur limité (scénario 20) | permissions précises | Cockpit (tableau de bord selon ses droits) | voir sa file, puis agir dans son domaine | ◐ (menus filtrés et refus serveur ; pas de tableau de bord) | tableau de bord par profil (D) ; DP-5 |
| P2 | Créer et mettre en service une entreprise | `create_companies` | Clients › Entreprises | assistant, puis mise en service | ✔ (ADR-834) | — |
| P3 | Suspendre une entreprise (T5) | permission cycle de vie (DP-5) | fiche entreprise | suspendre ; la société passe en lecture seule | ○ (repris d'ADR-845 et 846) | rejouer (D) |
| P4 | Facturation, encaissements, rapprochement | finance | Finance | 5 groupes, rapprochement | ✔ (`m5` relancé : 5/5) | Stripe réel (E) |
| P5 | Relire et publier les règles d'un marché | relecteur juridique (explicite) | Réglementation | relire, puis publier une version | ◐ (outillage présent, 0 règle relue) | DP-14 (G) |
| P6 | Surveiller l'exécution réelle | `view_system_health` | Système › Tâches | dernière exécution de chaque tâche, antivirus, files | ✘ (détection seule) | E |
| P7 | Gouvernance de l'offre | gouvernance | Offre | modules, plans et prix, activités | ✔ (`m5` gouvernance) | DP-6 (catalogue) |
