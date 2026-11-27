# v2 / 7 — Premier périmètre commercialisable

## 7.1 Définition
Le premier lancement vend une seule offre : **le logiciel d'une entreprise de logistique en France** (vertical
Logistique, DP-8). Il comprend :
- la gestion des personnes et des équipes ;
- le planning et le temps ;
- les absences et les documents ;
- la préparation de la paie, avec des **montants indicatifs** et un export ;
- l'activité Expéditions.

Le premier lancement repose sur trois conditions :
- un espace personnel pour chaque salarié ;
- une administration Platform par opérateurs aux permissions limitées ;
- un abonnement Leezr payé en ligne.

## 7.2 Contenu
| Domaine | Inclus | Conditions à remplir avant la vente | Limite annoncée au client |
|---|---|---|---|
| Accès | membres, invitations, rôles par capacités, délégation, journal | phase A (navigation par permission) | — |
| Personnes | annuaire, fiche unique, embauche avec dossier de la recrue, contrats et avenants (PDF), départ | antivirus (E) ; signature selon DP-13 | si la signature électronique est exclue : « contrat à signer hors ligne » |
| Planning | semaine, jour, mois, postes ; Aujourd'hui ; calques ; remplacement ; publication | B1 | **conformité aux règles légales non opposable** tant que G n'est pas fait (DP-3, DP-14) : présentée comme « contrôles indicatifs » ou retirée |
| Temps | pointage web et mobile, déclarations, feuilles de temps, validation groupée, exports de temps | planificateur pour la détection (E) | — |
| Absences | demandes, décisions, dossiers, justificatifs, prolongation, soldes | DP-11 ; antivirus et planificateur (E) | **acquisition et clôture automatiques des congés exclues** tant qu'aucune règle n'est validée (DP-3) : soldes tenus par ajustement |
| Paie | périodes, population, heures à décider, validation à quatre yeux, export générique | mention écrite (G) | « préparation de paie, **montants indicatifs** ; pas de DSN ; exports vers [logiciels DP-12] seulement après intégration testée » |
| Documents | coffre, demandes, campagnes, import de bulletins | antivirus, planificateur (relances) | bulletins scannés : sans OCR |
| Indépendants | statut, prestations, export « prestations à régler » | B5 / DP-15 | — |
| Logistique | expéditions, affectation, livraison par le chauffeur | rejouées en H | Flotte, Suivi et Analytique : selon DP-6 |
| Espace personnel | Aujourd'hui, Planning, Absences, Documents, Moi (téléphone) | phase C | — |
| Abonnement Leezr | offre, paiement en ligne, factures | Stripe (E), facturation V2 activée | — |
| Platform | opérateurs par domaine, création et mise en service d'entreprises, facturation, support | phase D (DP-5) | — |

## 7.3 Exclusions explicites du premier périmètre
- DSN (DP-7).
- Exports vers des logiciels de paie non testés (DP-7) : un export n'est annoncé qu'après sa preuve.
- Facturation des clients de la Company (DP-9).
- Second vertical (DP-8).
- Conformité légale opposable et acquisition automatique des congés, tant que les règles ne sont pas relues et validées
  (DP-3, DP-14).
- Signature électronique qualifiée. Une signature avancée seulement si DP-13 l'a retenue et que le fournisseur est
  intégré.
- Automatisations et intégrations, sauf usage prouvé (DP-16).
- Modules « preview » (DP-6).

## 7.4 Conditions indépendantes de toute fonctionnalité
- **Remédiation de sécurité ADR-900/901** exécutée (phase 0, C1). Elle est obligatoire, quel que soit l'état du produit.
- Code déployé sur DEV puis sur PROD, avec ses migrations et sa synchronisation appliquées (C2).
- Sauvegarde de production restaurée à blanc (C16).
- Planificateur et workers en production (C8), antivirus (C9).
