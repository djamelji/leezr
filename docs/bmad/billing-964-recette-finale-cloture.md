# Billing — recette finale R01–R16 et rapport de clôture (ADR-964.5)

> Date : 2026-12-11 · Branche `dev` · `origin/main` = `d44a591e` (PROD, intact).
>
> **Aucun push sur `main`, aucun déploiement PROD, aucune écriture PROD, aucun prélèvement réel.**
>
> Environnement : clone MySQL marqué `leezr_recipe_storage5bis` (`127.0.0.1:8956`) et **Stripe TEST réel**, avec des webhooks réels relayés par `stripe listen`. Seuls le temps (fin de période) et les cartes de test sont mis en scène.

## 1. Synthèse pour le propriétaire

- **Le module Facturation est prêt pour le déploiement consolidé, sous deux conditions** : la décision du propriétaire, et la prise en compte des deux P1 ci-dessous.
- **La recette a trouvé et corrigé** :
  - 11 défauts réels, dont 1 d'exploitation ;
  - 3 trous de sécurité : clé LIVE utilisable hors production, dépense possible sans le droit Facturation, injection de formule dans l'export CSV.
- **Deux P1 bloquent l'ouverture commerciale** et partent dans le même déploiement :
  1. **Mois gratuit au renouvellement.**
     - **Présent en PROD** : le code déployé est identique à `main`.
     - Le planificateur PROD tourne chaque jour : le défaut a donc pu se produire.
     - Le correctif est sur `dev` (6bd474a5).
     - L'audit historique en lecture seule est prêt ; **son exécution en PROD reste votre décision**.
  2. **Paie : récursion infinie `nextActionOf`**, également en PROD. Correctif sur `dev` : 96fae9bd.
- **Aucune régularisation** (facture rétroactive, prélèvement) ne sera faite sans votre décision.

## 2. Matrice R01–R16

Rejeu groupé du 2026-12-11 sur le clone marqué, Stripe TEST réel : **26 fichiers, 75 tests E2E, plus la recette des gestes Platform (2 tests)**.
- Au premier passage : 72 réussis, 3 en échec.
- Les 3 échecs ont été analysés, puis relancés au vert : 2 venaient du jeu d'essai lot6a, 1 était un clic ponctuel dans le formulaire Stripe. Voir ADR-964.5.

PHPUnit, suite complète : **5929 réussis, 13 ignorés** (environnement : Redis, phases d'accès différées, clone MySQL ; aucun ne porte sur la logique financière). L'unique échec venait d'un test de code source, mis à jour.

| # | Scénario | Résultat | Preuves |
|---|---|---|---|
| R01 | Inscription mensuelle avec modules et code promo | **PASS** (module et code promo prouvés séparément) | registration : carte 3DS, module au 1er terme, code promo |
| R02 | Inscription annuelle payée d'avance | **PASS** | registration R02 : un prélèvement de l'année, terme à un an |
| R03 | Essai, conversion, annulation | **PASS** | conversion avec carte gardée (vert à la relance), carte refusée à la conversion puis reprise, essai annulé sans facture |
| R04 | Renouvellement mensuel et annuel | **PASS mensuel** (R08, R09, R11, R15, renouvellement automatique de la carte gardée) · **annuel : PHPUnit seulement**, NOT TESTED en navigateur | `Adr952BillingMatrixTest`, `SubscriptionPriceProtectionTest` |
| R05 | Modules avec dépendances et prorata | **PASS** (prorata en navigateur ; dépendances en PHPUnit) | lot6b immediate-settlement, `Adr952*`, `Adr96229IncludedModulesTest` |
| R06 | Paiement différé autorisé, refusé, plafonné | **PASS** | lot6a (plafond : un seul accepté sur deux en concurrence), dérogation Platform (refus, autorisation, retrait) |
| R07 | Carte, SEPA, portefeuille, mixte | **PASS** | registration carte et SEPA, mixte 6/6 (concurrence MySQL comprise), portefeuille (course, R09) |
| R08 | Surclassement ou déclassement, immédiat ou programmé | **PASS** | lot6b plan-change (3), surclassement retenu (2), déclassement programmé R08 |
| R09 | Geste commercial et dérogation Platform | **PASS** | crédit 10 € (double-clic), avoir de 10 € (double-clic), dérogation de paiement différé |
| R10 | Remboursement total, partiel, mixte ; avoir | **PASS total, partiel et avoir** · **remboursement d'un paiement mixte : PHPUnit seulement** | refund, refund-platform-ui, avoir |
| R11 | Impayé, relances, suspension, réactivation | **PASS** | R11a (repli sur une autre carte), R11b (suspension puis réactivation) |
| R12 | Résiliation mensuelle et annuelle, droits jusqu'au terme | **PASS mensuel** · **annuel : PHPUnit seulement** | cancellation R12, `BillingLotJTest` |
| R13 | Export | **PASS après correctif** (injection de formule CSV) | `test_r13_*` ; PDF V2 (y compris multipage) en navigateur |
| R14 | Quotas de stockage | **PASS** (pas de facturation de dépassement, par décision) | storage-recipe |
| R15 | Prix contractés et migration tarifaire | **PASS** | price-migration R15 |
| R16 | Droits, isolation, sécurité financière | **PASS après correctif** (activation payante = droit Facturation) | `test_r16_*`, cockpit (isolation entre sociétés), garde LIVE |

**Réserves levées** :
- concurrence MySQL : course de renouvellement 4/4, mixte, lot6a, crédit manuel à 4 processus ;
- webhooks dupliqués, tardifs ou désordonnés : 2 recettes réelles ;
- reprise après interruption : SIGKILL à deux points (fc3c5cd6) ;
- rappel perdu après un échec d'envoi : `BillingNotificationDeliveryResumeTest` ;
- planificateurs et workers réels : vérifiés en lecture seule en PROD et sur DEV.


## 3. Défauts trouvés et corrigés pendant la recette

| # | Défaut | Gravité | Correctif | Preuve |
|---|---|---|---|---|
| 1 | Course au renouvellement : une activation de module facturée juste avant le renouvellement était prise pour « le renouvellement », la période avançait **sans facturer le forfait** (mois gratuit) | **P1** (présent en PROD) | 6bd474a5 | 3 tests PHPUnit + recette de course 4/4 |
| 2 | Double prélèvement automatique possible d'une même facture (deux exécutions simultanées) | P1 | 6bd474a5 (verrou `billing:autocharge:invoice:{id}`) | recette de course |
| 3 | Inscription annuelle : le bouton annonçait le prix mensuel | P2 | 9575f7f0 | R02 |
| 4 | Changement de formule différé : alerte sans le nom de la formule, et affichée en double | P3 | fcba8784 | R08 |
| 5 | Platform : montant de la facture confondu avec le restant dû ; toast du portefeuille non traduit | P3 | 62e75722 | R09 |
| 6 | Platform : « Rembourser » proposé alors que plus rien n'était remboursable | P2 | 13b7894f | R10 |
| 7 | « Paiement échoué » envoyé à chaque tentative, puis rien quand la facture était finalement payée | P2 | 05e17185 / d14b79ce / 26b5b0f9 | R11 + test |
| 8 | Double crédit manuel du portefeuille (double clic ou nouvelle tentative) | P1 (exigence de clôture) | 6f143be7 | R09 (double-clic) + test |
| 9 | Clé Stripe **LIVE** utilisable hors production (clé de configuration ou base copiée) | **Sécurité** | 94effc01 | `StripeLiveSafeguardTest` |
| 10 | Activation d'un module payant avec le seul droit `modules.manage` : dépense possible sans le droit Facturation | **Sécurité** | d2d44685 | R16 (`test_r16_*`) |
| 11 | Retour arrière sans redémarrage des workers : les jobs de facturation gardaient jusqu'à 1 h le code abandonné | Exploitation | 5fc315e3 | relecture `rollback.sh` / `deploy_release.sh` |
| 12 | Crédit manuel du portefeuille sous vraie concurrence : 3 requêtes sur 4 en erreur 500 (un seul crédit, mais réponse fausse) | P2 | b56caa2e | sonde MySQL à 4 processus |
| 13 | Avoir Platform : saisi en centimes (« 10 » = 0,10 €), clé régénérée à chaque tentative | P2 | f4bdd9f6 | recette avoir (double-clic) |
| 14 | Activation en paiement différé sans carte : prélèvement tenté aussitôt, facture en retard un mois trop tôt, « Paiement échoué » envoyé | **P1** | f4bdd9f6 | recette dérogation + test |
| 15 | Export CSV des factures : injection de formule par le nom de société | **Sécurité** | 1f06252e | `test_r13_*` |
| 16 | Activation différée avec une carte refusée à l'émission : facture en retard et relances, donc suspension possible avant l'échéance | P1 | d7bfbd1d | test (échoue sans le correctif) |
| 17 | Injection de formule dans les 5 autres exports CSV (Workforce, Documents, export des données) | **Sécurité** | b7abc270 | `CsvCellTest` (invariant) |

## 4. Résilience prouvée (Stripe TEST réel)

- **Webhooks dans le désordre et en double** : 16 envois réels rejoués à l'envers puis en double ; l'état est identique (6d4d3281).
- **Webhooks tardifs et contradictoires** : les échecs réels d'une facture déjà payée sont relivrés en retard et en double.
  - La facture reste payée.
  - Rien d'autre ne bouge : ni paiement, ni avis, ni portefeuille.
- **Reprise après interruption brutale** : SIGKILL réel à deux points, avant et après le paiement Stripe. La tâche `billing:reconcile-spend-intents` reprend sans double prélèvement (fc3c5cd6).
- **Concurrence** : une seule facture et un seul prélèvement par renouvellement et par facture.

## 4 bis. Renouvellement réel de « Leezr Logistics » sur DEV (observation, aucune donnée modifiée)

Lecture seule le 2026-12-11 (DEV, `staging`, Stripe en mode test), puis rapprochement avec ADR-962.86 à 962.88 :
- **Abonnement #1** : Pro mensuel, 29,00 € HT, fournisseur `internal`, souscrit le 29/10. La période s'est terminée le **30/11**. Aucune facture, une carte enregistrée.
- **Chaque nuit jusqu'au 11/12 à 00:00**, `billing:renew` a **différé** ce renouvellement (motif `no_billing_history`, source de prix vide) : c'est la règle ADR-593.
- **Origine de l'écart avec ADR-962.86 / 962.88** (prix de 29 € HT jugé fiable, rattrapage répété sur clone : 01/12 → 01/01, 34,80 €) : la preuve « prix publié le jour de la souscription » (`catalog_at_subscription`) a été commitée le **11/12 à 03:49 UTC** (0081f2ec), donc **après** le passage du 11/12 à 00:00. Ce passage tournait encore avec l'ancien code.
- Avec le code aujourd'hui déployé sur DEV (`06bc42e`), l'évaluation en lecture seule donne `proven: true`, source `catalog_at_subscription`, 2900 cents. Aucun changement du prix Pro n'est journalisé depuis la souscription.
- **Attendu au passage du 12/12 à 00:00 UTC**, sans aucune intervention :
  1. promotion auditée (`subscription.contracted_price_reconstructed`) ;
  2. facture de renouvellement 01/12 → 01/01 de **34,80 € TTC**, unique grâce à sa clé de renouvellement ;
  3. prélèvement par la carte enregistrée en **Stripe TEST**.
  - À constater le 12/12 en lecture seule. Le blocage protecteur reste la règle pour tout prix non prouvable.
- **Constaté le 12/12 à 00:06 UTC (lecture seule, release `c6df278`)** :
  - promotion auditée `subscription.contracted_price_reconstructed`, source `catalog_at_subscription`, 2900 cents, revue de prix levée ;
  - facture **INV-2026-000005** de 34,80 € TTC, période 01/12 → 01/01, `renewal:1:2026-12-01:2027-01-01`, **payée** à 00:00:05 (paiement Stripe TEST `succeeded`) ;
  - une seule facture pour la période, 5 écritures au grand livre ;
  - aucune intervention manuelle. **Contrôle opérationnel : PASS.**
- Autre abonnement échu (société #4) : son essai a pris fin le 06/12. Il a **une seule** facture ouverte (34,80 €) et aucun prélèvement, faute de moyen de paiement. Le passage nocturne la retrouve sans la dupliquer ; la relance s'en charge.

## 5. Réserves connues (non bloquantes, consignées)

- Platform : quelques statuts bruts et libellés du portefeuille en anglais.
- Interruption au point (a) : la ligne d'audit `billing.spend_intent_paid` n'est pas réécrite par la reprise. L'argent et l'état restent justes.
- L'activation directe d'un module (`enable`) n'est pas liée au devis affiché. Le montant est recalculé sous verrou et le paiement passe par le portefeuille ou un paiement différé autorisé.
- R12 : écart entre l'indicateur du module et les droits effectifs → projet « cycle de vie des modules » (non ouvert).
- R14 : pas de facturation de dépassement, par décision.
- Non testés en navigateur, couverts par PHPUnit : renouvellement annuel, résiliation annuelle, remboursement d'un paiement mixte.
- Paiement différé (règle arrêtée) :
  - prélèvement à l'émission quand un moyen utilisable existe ;
  - sans moyen, ou si la carte est refusée, la facture reste ouverte jusqu'à son échéance ; pas de retard ni de suspension avant (d7bfbd1d).
- Injection de formule CSV : **levée** sur les 7 exports de l'application, avec un test invariant (b7abc270).
- DEV : le renouvellement de Leezr Logistics du 12/12 est constaté conforme (voir §4 bis).

## 6. Procédure de déploiement consolidé (décision du propriétaire)

1. **Sauvegarde** : `deploy/deploy_release.sh` refuse de continuer sans **sauvegarde vérifiée**.
   - La sauvegarde est faite avant les migrations, dans `shared/backups`, et contrôlée : gzip, structure SQL, marqueur de fin.
   - `deploy:preflight` contrôle la base attendue.
   - Un refus laisse `current` et la base intacts.
   - Recommandé en plus : un dump manuel horodaté juste avant la fusion.
2. **Garde-fous Stripe** :
   - PROD utilise ses clés LIVE, et seule la production peut le faire (94effc01) ;
   - le secret du webhook PROD est en place ;
   - l'endpoint Stripe pointe vers `https://leezr.com/api/webhooks/payments/stripe` ;
   - aucune copie de la base PROD vers DEV ne peut prélever.
3. **Fusion** `dev` → `main` et push. Le workflow `deploy.yml` (environnement « production », relecture requise) exécute `deploy_release.sh` :
   - nouvelle release ;
   - preflight, sauvegarde vérifiée, `migrate --force`, `system:sync` ;
   - caches et contrôle de santé **avant** la bascule ;
   - bascule atomique de `current`, rechargement de PHP-FPM ;
   - **redémarrage des workers systemd** `leezr-queue-ai-web2` et `leezr-queue-default-web2`.
4. **Migrations nouvelles** (additives, sans suppression ni réécriture de données) :
   - `2026_12_11_*` : source du prix, `renewal_key`, préavis de prix, motif de désactivation ;
   - `2026_12_31_*` : remboursements, rapprochement du stockage, paiement différé, intentions de dépense ;
   - `2027_01_02_000100` : `wallet_amount` ;
   - `2027_01_03_000100` : jours de rappel d'échéance.
5. **Planificateur** : la crontab web2 lance déjà `schedule:run`. Nouvelles tâches qui deviennent actives :
   - `billing:reconcile-spend-intents` (toutes les 5 min) ;
   - `billing:refunds-resume` (10 min) ;
   - `billing:send-reminders` (08:00) ;
   - `storage:reconcile` (03:30) ;
   - `storage:reservations-recover` (15 min).
6. **Workers** : `leezr-queue-default-web2` (systemd, actif en PROD) exécute les jobs de facturation. Le déploiement le redémarre, donc le nouveau code s'applique immédiatement, y compris le correctif « mois gratuit ». La ligne de crontab `pgrep … || nohup queue:work` reste un filet de secours.
7. **Vérifications après déploiement** (lecture seule) :
   - `scheduler:heartbeat` est récent ;
   - aucune erreur `[billing]` ;
   - un webhook Stripe de test « ping » est reçu.
8. **Audit « mois gratuit »** (sur votre décision) : `php scripts/ops/billing-free-month-audit-readonly.php`. Il ne fait que des SELECT et n'affiche que des identifiants et des montants. Chaque candidat s'examine au cas par cas ; aucune régularisation automatique.
9. **Retour arrière** :
   - `deploy/rollback.sh` remet `current` sur la release précédente et redémarre les workers ;
   - les migrations, additives, restent en place sans gêner l'ancien code ;
   - ne restaurer la sauvegarde vérifiée qu'en dernier recours.
