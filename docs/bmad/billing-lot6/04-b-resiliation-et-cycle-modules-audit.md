# ADR-964.1 (B) — Résiliation : audit et écarts · Cycle de vie des modules et réversibilité des données (audit)

Date : 2026-12-11 · Statut : B livré DEV (commit 21883e77) ; cycle de vie des modules = **audit seul**, pas de refonte (consigne : ne pas interrompre Billing).

## 1. B — Résiliation (vérifié dans le code + tests)

| Règle (ADR-964.1 B) | État | Preuve |
|---|---|---|
| Effet à la fin de la période payée (mensuel et annuel) | **Corrigé** : `SubscriptionCanceller` suivait `downgrade_timing` (politique « immediate » = période payée coupée sans remboursement). Désormais toujours `cancel_at_period_end` | `SubscriptionMutationTest::test_cancel_is_at_period_end_even_with_an_immediate_downgrade_policy` |
| Droits maintenus jusqu'au terme | OK : statut `active` jusqu'à `billing:renew` | idem + `BillingLotATest` |
| Arrêt du renouvellement abonnement + modules | OK : `processCancellations` passe la souscription à `cancelled` et désactive les modules ; **ajout** : un changement d'offre programmé ou en attente de paiement est annulé | `BillingLot6bPlanChangeTest::test_b_a_cancellation_at_period_end_drops_the_scheduled_change` |
| Aucun remboursement automatique | OK : aucun chemin de remboursement dans la résiliation | lecture du code |
| Créances conservées | OK : le dunning est fondé sur les factures, pas sur l'état de la souscription | `DunningEngine::processOverdueInvoices` |
| Facture de clôture si un montant reste dû | Sans objet en V1 : tout est facturé au moment où il survient (ADR-964.1 A) ; aucune consommation différée à solder | ADR-964.1 |
| Remboursement commercial Platform | OK : remboursements / avoirs existants (`manage_billing`) | ADR-962.97 |
| Annulation de la résiliation programmée | OK : `SubscriptionCanceller::undoScheduled` (Company et Platform) | ADR-845 M8 |
| Aperçu Company | **Corrigé** : `cancel-preview` annonce toujours `end_of_period` | `SubscriptionMutationController::cancelPreview` |
| Résiliation ≠ suspension ≠ suppression | OK : la résiliation ne coupe pas l'accès opérationnel (`Adr845CompanyLifecycleTest`), la suspension administrative relève du dunning/Platform, la suppression des données n'est jamais automatique | ADR-845 |

PROD (lecture seule) : `downgrade_timing = end_of_period`, aucune résiliation en cours. Correctif ProrationCalculator (5647d37f) : 0 ligne de prorata et 0 changement immédiat exécuté en PROD → **aucune facture historique concernée**.

## 2. Cycle de vie des modules et réversibilité — existant vs règle (confirmée par le propriétaire, 2026-12-11)

| Exigence | Existant | Écart |
|---|---|---|
| La désactivation ne supprime jamais les données | OK : `ModuleActivationEngine` ne supprime que des raisons d'activation ; aucune suppression de données métier | — |
| Lecture seule + export après désactivation | **Non** : `EnsureModuleActive` renvoie 403 sur TOUTES les routes du module, lectures comprises | **É1** : un mode « lecture seule » par module (routes GET + exports autorisés, écritures/automatisations refusées) |
| Création/modification/automatisations coupées | OK (par le 403 global) ; automatisations : à vérifier module par module | É2 : inventaire des jobs planifiés filtrés par `ModuleGate::isActive` |
| Réactivation = récupération des données | OK de fait (données jamais supprimées) | — |
| Moteur d'extraction transversal à fournisseurs | **Partiel** : ADR-845 `CompanyDataExportBuilder` produit une archive Company complète (membres, salariés, contrats, temps, expéditions, facturation, audit, documents) mais par **liste codée en dur** dans `app/Modules/Core/DataExport`, y compris des tables métier (shipments) | **É3** : registre de fournisseurs déclarés par chaque module (manifest), orchestration centrale, Core sans métier (ADR-562) |
| Découverte automatique, modules anciennement actifs inclus | Partiel : l'archive exporte les tables indépendamment de l'activation actuelle, mais sans découverte | couvert par É3 |
| Export par module ou archive complète | Archive complète seulement | É4 |
| Sécurité, isolation, permissions, journalisation | OK : propriétaire + mot de passe + `billing.manage`, tenant, audit, révocation Platform, accès pendant suspension (ADR-845.1) | — |
| Accès post-contrat pendant une durée contractuelle | Partiel : archive conservée `COMPANY_EXPORT_TTL_DAYS` (7 j) ; l'accès au compte n'est pas coupé par la résiliation | É5 : durée contractuelle d'accès aux extractions (paramètre Platform) |
| Critère obligatoire des futurs modules | Non inscrit | É6 : ajouter « déclare ses données exportables + mode lecture seule » à la définition de fini des modules |

Ces écarts forment un chantier transversal (nouveau chantier : décision du propriétaire pour le lancer) ; ils ne bloquent pas la clôture Billing.
