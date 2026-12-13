# P3 — Cycle de vie universel des modules : cadrage (lecture seule)

**Date** : 2026-12-13 · **Statut** : proposition, soumise à la revue de ChatGPT et à la décision du propriétaire. Aucun code n'est écrit avant cette validation.
**Base** : `dev` 5285a77c. Ce cadrage repose sur un relevé de l'existant avec références `fichier:ligne`.

## 1. Ce qui existe déjà et sera réutilisé

| Besoin | Mécanisme existant |
|---|---|
| Activer ou désactiver | `ModuleActivationEngine::enable` (:39) et `disable` (:228). La source de vérité est `company_module_activation_reasons` (raisons `direct`, `plan`, `bundle`, `required`) ; `company_modules` n'en est qu'un cache. |
| Événements | `ModuleEnabled` (:199) et `ModuleDisabled` (:301). Ils sont écoutés par la facturation des addons et par `ModuleStateRecorder`. |
| Dépendances | `ModuleDependencyResolver`. Une désactivation est refusée en 409 `has_dependents`, sauf si la cascade est demandée explicitement ; les modules du socle ne sont jamais désactivés (422). |
| Impact d'une désactivation | Interface `ModuleDeactivationImpact` : décompte en lecture, avec la règle « rien n'est supprimé ». Trois modules l'implémentent (Signature, Documents, Shipments). Aperçu via `GET /modules/{key}/deactivation-impact`. |
| Facturation | `AddonBillingListener` facture au prorata à l'activation. `AddonCreditListener` applique `addon_deactivation_timing` : fin de période (par défaut, `deactivated_at` futur) ou immédiate (avoir au prorata). Une réactivation pendant la période de grâce n'émet aucune nouvelle facture. |
| Programmation | Modèle de la facturation : `plan_change_intents` (`timing`, `effective_at`, `status`), exécutés par `BillingRenewCommand` via `executeDueFor`. `SubscriptionCanceller` : fin de période et annulation possible. |
| Reprise après pause | `ModuleAutomationGuard` et `module_automation_states` : les automatismes sont mis en pause et reprennent sans rejouer l'arriéré (ADR-965.x). |
| Lecture seule | Le motif existe déjà au niveau de l'entreprise : `EnsureBusinessAccess` laisse passer GET, HEAD et OPTIONS et refuse les écritures. |
| Archive des données | Data Extract (P1/P2). Il sélectionne déjà les modules inactifs (`ExtractSelection`, état `inactive`). |

## 2. Anomalie existante constatée (hors P2, vérifiée dans le code)

En désactivation « fin de période » d'un addon :
- l'écran affiche « Cet addon reste actif jusqu'au {date} » (`companyModules.deactivateActiveUntil`) ;
- mais `disable()` retire tout de suite la raison `direct` (`ModuleActivationEngine.php:270`) ;
- or `ModuleGate::isActive` exige une raison (`ModuleGate.php:91`).

Résultat : l'entreprise paie jusqu'à la fin de la période, mais l'accès est coupé immédiatement. Le texte affiché est donc inexact.
**P3 corrige cela à la racine** (§3, désactivation programmée). Aucun correctif isolé n'est apporté entre-temps, ce qui serait un chantier secondaire, sauf décision contraire.

## 3. Proposition : une seule machine d'états, universelle

Aucun paramètre propre à chaque module. Un module n'a rien à déclarer pour bénéficier du cycle de vie. Il peut seulement compléter l'impact (`ModuleDeactivationImpact`, déjà facultatif).

**États affichés** (ajoutés aux `ModuleDisplayState` existants) :
- `ACTIVE` ;
- `DEACTIVATION_SCHEDULED` : actif jusqu'à une date ;
- `INACTIVE_READ_ONLY` : désactivé, données consultables ;
- `ACTIVATION_SCHEDULED`.

### 3.1 Programmation
- **Nouvelle table `module_lifecycle_intents`**, calquée sur `plan_change_intents` :
  - `company_id`, `module_key`, `action` (activate / deactivate), `effective_at`, `cascade`, `status` (scheduled / executed / cancelled / failed), `requested_by`, `failure_reason` ;
  - au plus une intention en attente par entreprise et par module.
- **Exécution** :
  - une commande planifiée et idempotente, `modules:execute-due`, appelle le moteur existant (`enable` / `disable`) ;
  - elle repasse par toutes les vérifications du moteur au moment de l'exécution : droits, dépendances, politique commerciale ;
  - elle prend un verrou par entreprise.
- **Annulation** : possible tant que l'intention n'a pas été exécutée.

### 3.2 Désactivation et facturation
- **Fin de période (cas par défaut)** :
  - la désactivation devient une intention dont `effective_at` vaut la fin de la période de l'addon (`periodEnd()`, déjà calculée) ;
  - l'accès est conservé jusqu'à cette date, ce qui corrige l'anomalie du §2 ;
  - l'addon reçoit son `deactivated_at` futur exactement comme aujourd'hui.
- **Désactivation immédiate** :
  - comportement inchangé : retrait immédiat de l'accès et avoir au prorata, selon la politique existante ;
  - un module inclus dans le plan, donc non facturé, se désactive immédiatement ou à la date choisie.
- **Aucune nouvelle règle de facturation.** La politique `addon_deactivation_timing` reste l'unique source.

### 3.3 Dépendances
- **Programmer** la désactivation d'un module qui a des dépendants exige la cascade explicite, comme aujourd'hui. La liste des dépendants affectés est montrée à l'avance.
- **À l'exécution**, si le graphe a changé (par exemple un nouveau dépendant), l'intention passe en échec (`failed`, avec sa raison). Rien n'est désactivé implicitement, et le propriétaire est notifié.

### 3.4 Données historiques et lecture seule
- **Rien n'est supprimé.** C'est la règle actuelle, et elle est maintenue.
- **Accès après désactivation** : le module passe en `INACTIVE_READ_ONLY` pendant une durée de consultation.
  - L'accès en lecture se fait par le motif `EnsureBusinessAccess` appliqué au module :
    - le middleware `module.active` accepte GET et HEAD lorsque le module a été actif auparavant (un historique d'activation existe) ;
    - il refuse toute écriture (403 `module_read_only`).
  - Côté interface, la navigation garde le module avec un badge « Lecture seule ». Les actions d'écriture sont masquées par une capacité exposée par le contexte.
  - Les automatismes restent en pause, sans rattrapage (ADR-965).
- **« Archivage »** : il ne s'agit pas de déplacer les données. Au moment de la désactivation, on propose une extraction Data Extract limitée à ce module (sélection personnalisée P2). Le moteur n'est pas reconstruit.
- **Décision propriétaire D-P3-1** : la durée de consultation en lecture seule.
  - Option A : illimitée.
  - Option B : 12 mois, puis accès seulement par extraction.

### 3.5 Réactivation
- La réactivation passe par `enable` : pas de nouvelle facture si l'addon est encore dans sa période de grâce (comportement existant), sinon facturation au prorata.
- Les données sont intactes, puisque rien n'a été supprimé. Les automatismes reprennent sans rejouer l'arriéré.
- Les droits dormants sont restitués (ADR-808).

### 3.6 Régularisation des opérations interrompues
- **Commande d'exécution relancée** : les intentions `scheduled` dont la date est passée sont exécutées à la passe suivante. L'opération est idempotente : un état déjà atteint fait passer l'intention en `executed` sans rien refaire.
- **Échec du moteur** : l'intention passe en `failed` avec sa raison ; une alerte Platform est levée et le propriétaire voit l'échec.
- **Rapprochement** : une vérification signale tout écart entre les raisons d'activation, le cache `company_modules` et l'état des addons. Elle passe par l'outil existant `syncCache` et n'est pas automatique sur les données de facturation.

## 4. Interfaces

### Company — Réglages › Modules
- Le dialogue de désactivation existant propose :
  - « À la fin de la période (jusqu'au {date}) » ou « Maintenant » (le choix est limité par la politique) ;
  - ou une date choisie, pour un module non facturé ;
  - un aperçu de l'impact et des dépendants, déjà présent ;
  - une proposition d'extraction du module.
- La carte du module affiche son état programmé, avec un bouton « Annuler la programmation ».
- Un module en lecture seule affiche un badge et un bouton « Réactiver ».

### Platform — fiche entreprise, onglet Modules
- Le simple interrupteur actuel est remplacé par les mêmes dialogues : confirmation, impact, cascade, programmation.
- Aujourd'hui, un module qui a des dépendants y renvoie toujours un 409, sans explication.
- Les actions de Platform sont auditées.

### Règles communes
Presets Vuexy et Modern Web Guidance officiel. Aucun nouveau composant si un composant existant convient.

## 5. Découpage proposé, sous réserve de validation

| Lot | Contenu |
|---|---|
| P3-a | Intentions programmées, désactivation en fin de période et correction de l'anomalie du §2, commande d'exécution, annulation, états affichés. |
| P3-b | Lecture seule par module : middleware, capacité, navigation, badge. |
| P3-c | Interfaces Company et Platform : dialogues, programmation, proposition d'extraction. |
| P3-d | Régularisation, alertes, E2E sur clone marqué, recette réelle. |

Chaque lot se termine avec la suite complète au vert sur SQLite et MySQL, la mise à niveau, des E2E sur clone et des captures.

## 6. Décisions demandées au propriétaire

| Décision | Question |
|---|---|
| D-P3-1 | Durée de consultation en lecture seule (A illimitée / B 12 mois). |
| D-P3-2 | Désactivation programmée à une date choisie, au-delà de la fin de période : autorisée pour les modules non facturés uniquement (proposé), ou jamais. |
| D-P3-3 | Activation programmée à une date future : utile, ou hors périmètre ? Proposition : l'inclure, puisque c'est le même mécanisme. |
| D-P3-4 | Faut-il corriger l'anomalie du §2 dans P3-a (proposé), ou plus tôt de façon isolée ? |

## 7. Revue architecturale de ChatGPT (2026-12-13) : cadrage accepté sous corrections

Ces corrections priment sur les sections ci-dessus lorsqu'elles s'en écartent.

### Source de vérité
- `ModuleActivationEngine` et les raisons canoniques restent la seule source de vérité.
- Les états affichés sont **dérivés** des raisons, des intentions programmées et de l'existence d'un historique. Il n'y a pas de seconde machine d'états commerciale.
- Un module jamais utilisé se distingue d'un module archivé.
- Retirer la raison `direct` ne rend pas forcément le module inactif : d'autres raisons (plan, bundle, required) peuvent subsister.

### Intentions programmées
- Les intentions reprennent les conventions de `plan_change_intents` : idempotence, annulation, verrou par entreprise, date effective, raison d'échec et audit.
- Une intention échue n'est **jamais rejouée aveuglément** si les conditions commerciales ou les dépendances ont changé.
- Une activation payante programmée ne vaut pas consentement illimité à un prix futur différent. Elle passe par les mécanismes canoniques de consentement et de facturation.

### Coupure prématurée
- **Correction obligatoire dans P3-a** : l'accès est conservé jusqu'à la date contractuelle.
- Points vérifiés conjointement : raisons, état de l'addon, date effective, renouvellement, facturation récurrente, dépendances, annulation de la désactivation.
- Un module programmé pour désactivation ne doit jamais être renouvelé.
- Aucune nouvelle règle tarifaire.

### Accès historique (remplace le §3.4)
- **L'autorisation générale des GET/HEAD est refusée.** La méthode HTTP n'est pas une politique de sécurité.
- Une **politique explicite des opérations historiques autorisées** s'applique, en échec fermé (fail closed).
- Conditions cumulatives : autorisation métier, isolation Company, périmètre utilisateur, confidentialité, état du compte Company, éligibilité historique.
- Les permissions dormantes ne sont pas réactivées de façon générale.
- On distingue la consultation historique, les opérations métier interdites et les finalisations légitimes : les obligations de sécurité, financières et légales ne sont pas bloquées aveuglément.

### UX
- Company › Réglages › Modules reste le point d'entrée.
- Les modules archivés n'encombrent pas la navigation opérationnelle.
- Depuis la gestion des modules, on peut :
  - consulter l'historique ;
  - extraire les données ;
  - réactiver ;
  - consulter ou annuler une désactivation programmée.
- Les écrans métier existants sont réutilisés en lecture seule. Aucun nouveau centre d'archivage indépendant.
- Côté Platform : mêmes dialogues, permissions Platform existantes.

### Data Extract
- P2 est réutilisé intégralement. L'extraction à la désactivation reste **facultative** : aucune archive volumineuse ou payante n'est générée sans demande explicite.

### Régularisation
- `ModuleAutomationGuard` et les régularisations existantes sont réutilisés, sans rejeu massif.
- Un point d'entrée cohérent mène aux régularisations métier existantes, sans nouveau module.

### Arbitrages proposés au propriétaire
| Décision | Arbitrage proposé |
|---|---|
| D-P3-1 | Consultation historique sans limite arbitraire de 12 mois tant que le compte est maintenu, sous réserve des règles de conservation. |
| D-P3-2 | Date personnalisée réservée aux modules non facturés individuellement. |
| D-P3-3 | Activation programmée facultative, avec revérification des conditions commerciales et techniques à l'échéance. |
| D-P3-4 | Correction dans P3-a. |

**Le GO d'implémentation reste soumis à la décision explicite du propriétaire.**

## 8. Arbitrages définitifs (2026-12-13)

Arbitrages délégués par le propriétaire à ChatGPT et rendus par celui-ci :
- **D-P3-1 A** : consultation historique sans limite arbitraire, sous réserve des règles de conservation.
- **D-P3-2 A** : date personnalisée réservée aux modules non facturés individuellement.
- **D-P3-3 A** : activation programmée incluse, avec revérification à l'échéance.
- **D-P3-4** : correction de la coupure prématurée dans P3-a.

**GO DEV de P3-a à P3-d**, lot par lot. Sans `main` et sans PROD.
