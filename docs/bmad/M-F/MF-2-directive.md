# MF-2 : libre-service salarié, directive

**Origine :** GO de ChatGPT du 14/12/2026, après la validation de MF-1. Texte repris tel quel.

**Objectif :** rendre le salarié réellement autonome dans Leezr, sans exposer la complexité administrative de Company.

## 1. Profil personnel (J-02)

- Aligner la validation des champs avec leurs droits d'écriture.
- Ne jamais bloquer l'enregistrement des informations personnelles à cause d'un champ réservé aux RH.
- Afficher les informations administratives non modifiables en lecture seule lorsque leur consultation est autorisée.
- Signaler les informations RH manquantes aux personnes habilitées.
- Préserver la confidentialité et les contrôles backend.

## 2. Mes heures (J-09)

Créer une expérience personnelle cohérente dans Mon espace, en réutilisant les moteurs et composants existants.

Le salarié doit pouvoir consulter :
- ses heures planifiées ;
- ses heures réellement travaillées ;
- ses pointages ;
- ses pauses ;
- ses écarts ;
- ses heures supplémentaires ou complémentaires, lorsqu'elles sont établies par le moteur applicable ;
- le statut de validation de ses heures ;
- avec des filtres temporels simples.

Contraintes :
- ne pas réutiliser une interface manager inadaptée ;
- aucun nouveau moteur de calcul ;
- aucune valeur réglementaire inventée.

## 3. Congés et absences (J-03)

- Afficher clairement les droits et soldes disponibles.
- Expliquer les indisponibilités avec des messages adaptés au salarié.
- Ne pas proposer une action impossible.
- Ouvrir directement le formulaire depuis le raccourci de demande.
- Préserver les workflows de validation existants.
- Distinguer congés, absences et demandes de justification.
- Pour les contrats antidatés, prévoir la reprise explicite des droits par les RH, selon l'arbitrage précédent.
- Aucune acquisition rétroactive automatique.

## 4. Demandes personnelles (J-04)

- Rendre les demandes accessibles directement depuis l'accueil.
- Rediriger vers la demande concernée dans Mon espace.
- Éviter les compteurs sans destination.
- Réutiliser les workflows existants.

## 5. Cohérence de Mon espace

Vérifier la cohérence entre :
- les informations personnelles ;
- le planning ;
- Mes heures ;
- les congés et absences ;
- les documents ;
- les demandes.

Contraintes :
- réutiliser les pages existantes ;
- ne pas créer de doublons ni anticiper la refonte générale de navigation MF-6 ;
- interface simple, responsive et adaptée à l'utilisation mobile.

## 6. Recette

Tester au minimum :
- un salarié avec contrat actif ;
- un salarié sans contrat ;
- un salarié à temps partiel ;
- un salarié avec, et un salarié sans, solde de congés ;
- un salarié avec des champs RH obligatoires manquants ;
- un salarié qui a aussi des responsabilités de management.

Vérifier aussi :
- les accès directs ;
- l'isolation entre sociétés (tenants) ;
- l'impossibilité de consulter les données d'un autre salarié.

Utiliser le filet MF-1. Modern Web Guidance officiel obligatoire. Composants Vuexy et Vuetify existants.

## 7. Livraison

- Traiter MF-2 comme un lot fonctionnel cohérent.
- Fournir des preuves ciblées, une recette navigateur et une qualification cumulative, puis pousser et déployer sur
  DEV.

Interdits :
- aucune refonte RBAC anticipée ;
- aucun changement commercial ;
- aucune intervention en PROD ;
- ne pas ouvrir de chantier parallèle.

OD-01, OD-02 et OD-05 restent préparés pour MF-3A.
