# Recette Billing consolidée — Lots 3 à 5 (2026-12-11)

Cette recette réutilise les preuves existantes : rien n'a été rejoué sans nécessité.

## Légendes

**Environnements**
- **PHPUnit** : suite automatique, SQLite en mémoire.
- **Clone MySQL** : base de recette locale `leezr_recipe_billing2` / `billing3`, servie sur 127.0.0.1, avec Stripe **TEST** via Stripe CLI.
- **DEV** : dev.leezr.com, MySQL, Stripe TEST. Le secret webhook y est absent.

**Statuts**

| Statut | Sens |
|---|---|
| PASS | prouvé sur l'environnement indiqué |
| FAIL | défaut démontré, non corrigé |
| NOT TESTED | non prouvé sur cet environnement |

Les tableaux citent les commits par leur hash.

## Lot 3 — Tarifs et renouvellements

| Scénario | Statut | Environnement / moteur | Preuve | Commit | Réserve |
|---|---|---|---|---|---|
| Réconciliation tarifaire (`billing:reconcile-contracted-prices`, lecture seule par défaut, idempotente) | PASS | PHPUnit + clone MySQL | ADR-962.88, tests du rapport | 2ed719e1, 0081f2ec | — |
| Renouvellement bloqué puis rattrapage (Leezr Logistics) | PASS (clone) / **en attente (DEV)** | Clone MySQL : 01/12 → 01/01, 34,80 € payés, idempotent | ADR-962.88 | 92b70974, 16b96746 | DEV : contrôle prévu au passage du 12/12 00:00 UTC |
| Unicité des factures de renouvellement | PASS | PHPUnit + clone MySQL (rejeu) | ADR-962.88 | ab33b578 | — |
| Idempotence du wallet (priorité au wallet, une seule primitive) | PASS | PHPUnit | `WalletLedger::applicableCredit` partagé par la facturation et la projection | fe84e774 | — |
| Migration tarifaire programmée (préavis, notification, application unique) | PASS | PHPUnit + DEV (aperçu seulement) | ADR-962.88, recette DEV de l'assistant | 8f1dde63 | Migration DEV **non confirmée** (pas de courriels envoyés) |
| `plan_price_source` VARCHAR trop court | PASS (corrigé) | Clone MySQL (SQLite ne le voyait pas) | ADR-962.88 §4 | 92b70974 | — |

## Lot 4 — Cycle de vie des abonnements

| Scénario | Statut | Environnement / moteur | Preuve | Commit | Réserve |
|---|---|---|---|---|---|
| Abonnement remplacé : il se termine, l'historique est conservé | PASS | PHPUnit | ADR-962.89 | b258655c | — |
| Essai non converti : pas d'accès pendant le dunning | PASS | PHPUnit | ADR-962.89 | 641d1e11 | — |
| Réactivation après paiement, avec les add-ons rétablis | PASS | PHPUnit | ADR-962.91 | b2175d30 | — |
| Un paiement ne lève pas une suspension décidée par la Platform | PASS | PHPUnit | ADR-962.92 | dd68606b | — |
| Ancien changement d'offre gratuit fermé ; aucun changement d'offre pendant une suspension | PASS | PHPUnit | ADR-962.93 | 746d3563 | — |
| Idempotence du system-sync | PASS | PHPUnit (20 passages sur 20) | ADR-962.90 | b2175d30 | — |

## Lot 5a — Projection et changements différés

| Scénario | Statut | Environnement / moteur | Preuve | Commit | Réserve |
|---|---|---|---|---|---|
| Projection canonique = ce que `billing:renew` facture (Company, carte Platform, liste Platform) | PASS | PHPUnit | ADR-962.94 | 7011691d | — |
| Changement d'offre programmé réellement exécuté, sans période gratuite | PASS | PHPUnit | `Adr96294ScheduledPlanChangeRenewalTest` | 7011691d | MySQL NOT TESTED (aucun verrou nouveau) |
| Mensuel / annuel avec add-ons, coupons, proratas, taxe | PASS | PHPUnit | ADR-962.94 | 7011691d, fe84e774 | — |
| Wallet vide, partiel, total | PASS | PHPUnit | ADR-962.94 | fe84e774 | — |
| Carte « prochaine échéance » Platform (Leezr Logistics) | PASS | DEV | ADR-962.94 | 16b96746 | — |

## Lot 5b — Historique financier Company

| Scénario | Statut | Environnement / moteur | Preuve | Commit | Réserve |
|---|---|---|---|---|---|
| Historique avec données, filtres type / statut / période, pagination, ordre stable | PASS | PHPUnit + clone MySQL (navigateur) | ADR-962.95, `company-history.png` | 1ce181a9 | — |
| Tiroir de détail et opérations liées ; navigation facture ↔ paiement ↔ avoir ↔ wallet | PASS | Clone MySQL (navigateur) | `company-history-drawer.png` | 1ce181a9, de522e4d | — |
| Isolation multi-tenant (IDOR sur les quatre sources) | PASS | PHPUnit | `Adr96295CompanyFinancialHistoryTest` | 1ce181a9 | — |
| Aucune donnée interne (provider id, clés, motif opérateur) | PASS | PHPUnit + navigateur (texte de la page) | ADR-962.95, 962.97 | 1ce181a9 | — |

## Lot 5c — Remboursements

| Scénario | Statut | Environnement / moteur | Preuve | Commit | Réserve |
|---|---|---|---|---|---|
| Remboursement bancaire partiel | PASS | Clone MySQL + **Stripe TEST réel** (10 €) | 2 webhooks traités, avoir, grand livre | 4ee77735 | — |
| Remboursement bancaire complet (solde) | PASS | Clone MySQL + Stripe TEST réel (24,80 €) | paiement `refunded` au solde seulement | 4ee77735 | — |
| Plusieurs remboursements du même montant | PASS | PHPUnit | `Adr96297PaymentRefundTest` | 4ee77735 | — |
| Concurrence réelle MySQL (7 scénarios) | PASS (70/70) | Clone MySQL, processus parallèles | `scripts/recipes/refund-concurrency/run.php` | de522e4d | 2 défauts trouvés et corrigés |
| Pending puis échec | PASS | PHPUnit | `Adr96297PaymentRefundTest` | 4ee77735 | Stripe TEST réel NOT TESTED |
| Reprise après interruption (même clé, moins de 23 h, puis anomalie) | PASS | PHPUnit + clone MySQL (S4) | ADR-962.97 | 4ee77735 | — |
| Remboursement fait depuis le dashboard Stripe | PASS | Clone MySQL + Stripe TEST réel (5 €) | origine `provider`, avoir dans la langue du marché | de522e4d | — |
| Contradictions du prestataire (succès après échec, retour après succès) | PASS | PHPUnit | addenda 1 et 2 de l'ADR-962.97 | de522e4d + ce lot | Clôture navigateur NOT TESTED (testée par l'API) |
| Paiement après annulation (partiel puis total, facture restant annulée) | PASS | PHPUnit | ADR-962.96 / 962.97 | 4ee77735 | — |
| Réconciliation des écritures (`refund_issued` une fois par avoir) | PASS | Clone MySQL + PHPUnit | 2 lignes par avoir, aucun doublon | 4ee77735 | — |
| Permissions (`manage_billing`, lecteur refusé) | PASS | PHPUnit | `Adr96297PaymentRefundTest` | 4ee77735 | — |
| UI Platform : boîte Rembourser | PASS | Clone MySQL (navigateur) | `platform-refund-dialog*.png` | 4ee77735 | — |
| Endpoint webhook DEV réel | **NOT TESTED** | DEV | `config_status=webhook_missing`, 0 événement en 30 jours | — | Secret Stripe TEST : décision du propriétaire |

## Bilan

- Aucun scénario en FAIL ouvert.
- Les défauts trouvés pendant les recettes ont été corrigés :
  - `plan_price_source` ;
  - violation d'unicité sur un double clic ;
  - instantané REPEATABLE READ figé entre deux verrous ;
  - libellé « Flux encaissé » affiché pour un remboursement ;
  - langue de l'avoir fixée par le webhook ;
  - clôture par note d'un écart réel.
- **Réserves d'environnement**
  - Endpoint webhook DEV : il manque le secret, qui relève du propriétaire.
  - Renouvellement réel de Leezr Logistics sur DEV : contrôle au 12/12.
