# Bilan consolidé — Leezr Workforce (au 2026-11-26, après G.1)

> Bilan descriptif, sans nouveau développement. « Fonctionnel » = prouvé par les tests et par une recette navigateur sur un clone marqué.
> **Base locale `leezr`** : toutes les migrations sont appliquées (378, 0 en attente). Aucun push, aucun déploiement.

## État de clôture G.1
- PHPUnit complet : **5188 réussis, 0 échec**, 13 ignorés.
- E2E sur 4 clones neufs : **197 réussis, 0 échec, 1 ignoré** (`audit842-crawl`, réservé à la campagne d'audit 4.2).
- Build : OK.
- Processus de recette : aucun ; ports libres.
- **leezr.test** :
  - pages en 200, API en 401 sans connexion, fichiers compilés servis ;
  - compteurs métier inchangés ;
  - vérification sans connexion. Seule une ligne `sessions` technique a été créée par l'affichage anonyme de la page de connexion.

## Fonctionnalités livrées

### Socle et organisation
- Fiche personne : salarié avec ou sans compte, statut (salarié, indépendant, prestataire).
- Contrats, avenants, régimes (horaire, forfait jours, forfait heures).
- Fonctions multiples datées (poste principal + fonctions complémentaires, avec retrait programmé).
- Rôles d'accès RBAC distincts du poste. Un rôle d'accès ne modifie jamais un contrat ni un suivi.
- Mode de suivi résolu et daté, avec son origine : fiche individuelle > régime > poste > société. Les modes sont : pointage, déclaration d'heures ou de jours, substitut, actes (indépendants seulement).

### Planning et présence
- **Planning** :
  - vues semaine, jour (frise et agenda), postes, mois ;
  - modèles et tâches types, palette armée ;
  - copie de créneaux et de semaine, annulation globale ;
  - couverture et sureffectif confirmé ;
  - conformité à la publication (repos, durées), avec rapport des points non vérifiables.
- **Journée de travail** : prévu, réalisé, pauses, absences partielles ; segments « à qualifier » ; corrections motivées.
- **Détection de présence** (arrivée non constatée, retard) : commande isolée, jamais le planificateur global.
  - Alerte au manager direct et aux personnes qui peuvent décider.
  - Santé de la détection affichée sur le cockpit, Temps & pointages et Absences.
- **Feuilles de temps** : contrôle, validation (équipe ou tout le monde), verrouillage, régularisations.

### Absences et justificatifs (ADR-909)
- Types d'absence de la société, avec leur politique :
  - catégorie, durées, unité de décompte ;
  - justificatif obligatoire, facultatif ou non requis, avec un délai choisi par la société ;
  - prolongation, déclarants, valideurs, effet de paie, archivage.
  - Un plancher Market n'est jamais affaibli.
- Trois dimensions indépendantes par absence : nature, autorisation, justificatif.
  - Documents versionnés, antivirus bloquant.
  - Contenu lisible par la personne et la RH, jamais par le manager.
  - Demande exceptionnelle de justificatif motivée.
- Échéances : rappel, puis « en retard », jamais « injustifiée » automatiquement. Prolongation liée.
- Dossier d'arrêt de travail et d'AT/MP : administratif seulement, sans diagnostic. Aucune transmission à la CPAM ni via la DSN ; échéances « non déterminables » sans référentiel.
- Côté salarié, « Mes absences » sur mobile : attendus, dépôt, remplacement, complément, prolongation, historique.
- Absence partielle prouvée : 15 minutes ne retirent pas de temps travaillé, ne font pas une journée d'absence, ne débitent pas de compteur et ne faussent pas la pré-paie. Prouvé aussi la nuit et en multi-fonctions.
  - Un type décompté en jours refuse une absence à l'heure ; l'incompatibilité est expliquée et des types adaptés sont proposés.

### Congés (C5)
- Acquisition par jours réellement couverts (entrée et sortie en cours de mois).
- Suspensions appliquées seulement avec une règle validée.
- Soldes : acquis, en attente, pris, disponible.
- Ajustements audités.
- Clôture, report et expiration **bloqués** tant que la période de référence et la règle de report ne sont pas validées. Un aperçu **hypothétique** des conséquences est affiché ; aucun solde n'est modifié.

### Pré-paie (C6) et décompte (C4)
- Pré-paie :
  - feuilles verrouillées exigées ;
  - indépendants exclus (prestations à régler) ;
  - actes comptés une seule fois ;
  - heures sup qualifiées par C4 ;
  - décompte en jours.
- Anomalies bloquantes de ligne : journée à qualifier, absence sans décision d'autorisation.
- Variables d'absence, validation justifiée, export.
- Réouverture contrôlée (jamais une période exportée, jamais avec une DSN au-delà du brouillon), historique des décisions.
- C4 : moteur de décompte avec bascule datée après simulation. Les règles FR restent « à revoir ».

### Multi-métiers et multi-Market
- Logistique, Restauration, Coiffure : parcours prouvés.
- Market sans référentiels (GB) : Workforce est **indisponible pour raison réglementaire**. Cet état est distinct de « demandé » et « actif », l'activation est refusée et rien n'est forcé.

## Ce qui reste hors périmètre ou bloqué (décisions, pas des défauts)
- **Relecteur juridique** :
  - période de référence des congés, jours ouvrables ou ouvrés, report et expiration (avec preuve de l'information préalable du salarié, à construire), suspensions, fractionnement ;
  - délais CPAM / DSN / AT ;
  - règles FR du décompte C4.
- **Paie** : DSN non opérationnelle ; aucun catalogue de rubriques par logiciel de paie, faute de spécification.
- **Market GB** : référentiels à publier par la Plateforme avant toute activation.
