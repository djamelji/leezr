# Finalisation Workforce — Lot 1 : statut, suivi et rémunération à l'acte (ADR-907)

## Business
- Une Company emploie des personnes aux méthodes de travail et de rémunération différentes : un livreur salarié qui pointe, une RH qui déclare ses heures, un cadre au forfait jours, un livreur indépendant payé à la livraison, une coiffeuse payée à la coupe, un collaborateur au fixe plus des primes à l'acte.

## Domain : quatre dimensions distinctes, jamais une seule valeur
| Dimension | Où | Valeurs |
|---|---|---|
| Statut du collaborateur | `workforce_employees.worker_status` | salarié (vide = historique), indépendant, prestataire |
| Régime contractuel | contrat (C2) | horaire, temps partiel, forfait heures, forfait jours |
| Suivi de l'activité | politique de suivi (C2.3) + `acts_tracking` | pointage, déclaration d'heures, jours ; **+ prestations** (mixte) ; **mode D** « prestations seules » |
| Rémunération | plan de rémunération | mensuelle, horaire, journalière, **à l'acte** (`piece`), **mixte** (fixe + actes) |

Règles :
- **Le mode D n'est admis que pour un indépendant ou un prestataire.** Pour un salarié, le moteur le signale (`acts_only_for_salaried`) et le pointage s'applique : suivre des actes ne supprime jamais une obligation de suivi du temps ou de repos.
- **Le rôle RBAC n'intervient pas.** Les valeurs par défaut viennent de la politique : personne → régime du contrat → poste → entreprise. Le tarif d'un acte se résout de même : personne → poste → entreprise, daté.
- **Un indépendant n'est jamais une ligne de paie** (anomalie d'information `not_salaried`). Ses prestations validées sont exportées comme **prestations à régler**, et jamais mélangées aux variables des salariés.
- **Rémunération à l'acte d'un salarié** : le minimum applicable n'est pas publié par le Market ; il est signalé « non vérifié », jamais supposé respecté.

## Moteur universel (`app/Modules/Workforce/Acts`)
- **Catalogue** : types d'actes par Company. Les préréglages proposés par le JobDomain portent des noms et des unités, **jamais un prix**.
- **Tarifs datés** : un nouveau tarif clôt la veille le tarif ouvert du même périmètre. Il est refusé s'il chevauche un tarif existant ; un tarif ne se réécrit jamais.
- **Prestation** : quantité un jour donné, valorisée au tarif de **sa** date.
  - Doublons : la même référence est refusée ; à défaut de référence, une même quantité le même jour est signalée comme « doublon possible ».
  - Refusée si elle est future, ou si les prestations ne sont pas suivies pour la personne.
- **Décisions** : validation ou refus, **jamais sur ses propres prestations**.
  - La personne conteste.
  - La rectification crée une nouvelle ligne ; l'ancienne est conservée avec l'état `rectified`.
  - L'annulation suit les droits.
  - Tout est journalisé (`workforce.act_*`).
- **Pré-paie** : les actes validés de la période entrent comme variable de rémunération (`acts_cents`, détail par type).
  - Une rémunération à l'acte n'a pas de base fixe ; une rémunération mixte ajoute les actes à la base.
  - Les prestations en attente ou contestées ne sont pas intégrées et sont signalées.
- **Export CSV** (Réglages › Suivi du temps › Prestations) : variables de paie des salariés, ou prestations à régler des indépendants.

## UI (stock Vuexy, aucune nouvelle page)
- **Réglages › Suivi du temps** :
  - mode D et option « Suivre aussi des prestations » dans la politique ;
  - section « Prestations » : catalogue, préréglages, tarifs datés, exports.
- **Fiche › Temps & absences** : carte « Statut, rémunération et prestations ».
- **Mon activité** : « Mes prestations » (déclarer, annuler, contester), affichée seulement si les prestations sont suivies.
- **Contrat** : rémunération « À l'acte » ou « Fixe + actes ».
- **Préparation de paie** : libellés des nouvelles anomalies.

## Défaut trouvé en recette et corrigé
La fiche utilisait un `VLazy` (`transition="none"`) qui n'affiche que son **premier** enfant. Depuis C2.3, l'ajout du panneau « Suivi du temps » masquait la section des pointages de la fiche. Les panneaux sont désormais regroupés dans un seul élément.

## Recette (clone `leezr_audit_wfl1`, données fictives, tout dans l'interface)
Scénario `scenarios/l1-recipe.mjs`, journal `captures/l1-recipe-log.json`, captures `captures/` (ordinateur, mobile, thème sombre).

| Étape | Résultat |
|---|---|
| Réglages | préréglage « Livraison » importé, type « Coupe » créé, tarifs 3 € et 5 € ; politiques « Pointage + prestations » (A + actes) et « Prestations (indépendants) » (D) |
| Fiches | Ilyes → statut Indépendant + mode D ; Nina et Thomas → pointage + prestations |
| Salarié en mode D | conflit affiché, le pointage s'applique |
| Ilyes (mobile) | pas de bouton de pointage ; 12 livraisons déclarées avec la référence TOURNEE-2611 ; le **doublon** est refusé |
| Nina (mobile, sombre) | 6 coupes déclarées, 30 € |
| Thomas | 3 livraisons saisies par la RH (tracé) |
| Décisions | validées par l'owner ; Ilyes **conteste** ; l'owner **rectifie** 12 → 14 (42 €, l'ancienne ligne conservée « rectifiée ») |
| Exports | variables de paie : Thomas 9 € et Nina 30 € ; prestations à régler : Ilyes 42 € ; aucun mélange |

## Tests
- `WfLot1ActsTest` (4 tests : quatre dimensions ; tarifs datés et priorité ; doublons, décisions, contestation, rectification, annulation, audit ; exports et isolation entre sociétés).
- `WfLot1PayrollActsTest` : à l'acte, mixte, en attente, indépendant hors paie.
