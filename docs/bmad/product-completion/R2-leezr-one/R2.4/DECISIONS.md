# R2.4 — Décisions (ChatGPT, 2026-12-17)

- Source : ChatGPT (pilote produit), relayé par le coordinateur le 2026-12-17. **GO IMPLÉMENTATION.**
- Cadrage : `FRAMING.md` (commit `213c64ce`), questions Q1 → Q7 du §8.
- Règle de continuité : tout nouvel arbitrage est ajouté ici, daté. L'historique de conversation ne fait pas foi.
- Contraintes rappelées : respecter les SVG d'origine, les deux onglets « Découvrir » et « Mes modules », l'entrée de navigation principale dédiée aux modules ; backend additif et testé.

| # | Décision | Application dans cette branche |
|---|---|---|
| Q1 | Fusionner `origin/fix/com-fix-01` et `origin/fix/bill-seat-01` dans `leezr-one/r2.4-prep` maintenant, sans toucher ces branches ; résoudre les conflits et vérifier leurs interactions, sans attendre `dev`. | Deux merges sans conflit textuel. Deux interactions trouvées et corrigées (voir « Interactions »). |
| Q2 | Prix calculé côté serveur. Un module par collaborateur n'est achetable que si métrique, tarif, devis et consentement sont qualifiés. Fleet reste non vendable tant que sa métrique est indéterminée. | `list_price` dans `ModuleCatalogReadModel` = `ModuleQuoteCalculator::price` (même autorité que le devis et la facture) ; `null` si non achetable ou prix indéterminé, jamais « gratuit ». L'achetabilité par collaborateur est celle de BILL-SEAT-01 (`blockReason` → `pricing_undetermined`). Fleet : `preview` + métrique `users` non enregistrée → jamais proposé. |
| Q3 | « En préparation » = statut `preview` + visibilité éditoriale configurable par Platform + pertinence JobDomain. Ni prix ni achat. | Colonne `platform_modules.show_as_upcoming` (défaut `false`), interrupteur dans Platform › Modules ; `GET /modules` → `upcoming[]` (`key`, `name`, `domain`, `icon_*` seulement), servi aux seuls lecteurs commerciaux. |
| Q4 | Le Product Analyst écrit les phrases de bénéfice FR/EN, sans promesse fictive. RTL et traductions AR existantes conservés ; la traduction arabe complète est un chantier ultérieur. | `moduleCatalog.<key>.benefit` FR/EN pour les 14 modules, tirés des capacités réelles. AR : `dir=rtl` respecté, repli sur l'anglais pour les nouvelles clés. |
| Q5 | Recommandations fondées sur les modules réellement disponibles, le métier, les droits de l'utilisateur et les dépendances. Pas de bandeau arbitraire. | `recommendation()` : module non actif, activable ou inclus, toutes ses dépendances en service, recommandé par le métier ou relié à un module en service, action possible pour ce lecteur. Aucun candidat → aucun bandeau. Phrase = bénéfice + modules réellement en service, sans chiffre inventé. |
| Q6 | « Alimente » seulement pour de vraies relations entre modules ; retirer « Dernière activité ». | « Alimente » = modules actifs qui requièrent ce module (`requires`). Pas de colonne ni de texte d'activité. |
| Q7 | `billing.manage` seul : consultation commerciale et demande de devis sans engagement ; ni activation, ni configuration, ni achat sans les permissions correspondantes. | `GET /modules/quote` ouvert à `modules.manage` **ou** `billing.manage` (lecture seule) ; activation toujours `modules.manage` (+ `billing.manage` si payante) ; bouton « Voir le devis », dialogue sans confirmation. |

## Interactions COM-FIX-01 × BILL-SEAT-01 (vérifiées à la fusion)

1. **`ModuleActivationEngine::enableRefusal`** : COM-FIX-01 a remplacé la lecture `$pm` par `saleRefusal()`, et BILL-SEAT-01 relisait `$pm` dans sa boucle de prix indéterminé. Après la fusion : `Undefined variable $pm`, donc toute activation tombait en erreur (13 tests rouges). Correction : relecture explicite du `PlatformModule` de chaque clé.
2. **Workforce devient un add-on contracté par collaborateur** (BILL-SEAT D1 : zéro déterminé enregistré à l'activation). Sa désactivation suit donc la règle des add-ons : maintien jusqu'à la fin de période. Les modules accordés par le profil métier (Incidents, Discipline) suivent **la même cascade programmée** ; il n'y a pas de coupure immédiate. Le test COM-FIX qui attendait une coupure immédiate vérifie maintenant la cascade programmée.

## Écarts assumés par rapport aux maquettes

- Onglets « Intégrations » et « Nouveautés » absents (D-4), ainsi que le bloc « Futures intégrations » (D-2).
- Aucun prix, module ou chiffre illustratif (FRAMING §1).
- La phrase de bannière ne contient aucun fait chiffré (« 38 conducteurs » relève de R3).
- Bloc capacité affiché seulement avec `billing.manage` et une vraie limite de collaborateurs.

## Test COM-FIX modifié — soumis à l'arbitrage ChatGPT (2026-12-17)

`tests/Feature/ComFix01CommercialExposureTest.php::test_buying_workforce_through_the_company_endpoint_switches_on_the_granted_modules` (fin du test).

**Avant** (COM-FIX-01 seul) : coupure immédiate.

```php
$this->api($this->owner)->putJson('/api/modules/workforce/disable', ['cascade' => true])->assertOk();
foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
    $this->assertFalse(ModuleGate::isActive($c->fresh(), $k), $k);
}
```

**Après** (COM-FIX-01 + BILL-SEAT-01) : désactivation programmée à la fin de période, avec la cascade.

```php
$r = $this->api($this->owner)->putJson('/api/modules/workforce/disable', ['cascade' => true])->assertOk();
$this->assertSame('deactivate', $r->json('scheduled.action'));
$this->assertTrue((bool) $r->json('scheduled.cascade'));
$this->assertEqualsCanonicalizing(['workforce_incidents', 'workforce_discipline'], $r->json('scheduled.dependents'));
```

**Justification.**
- BILL-SEAT-01 (D1) fait de Workforce un add-on contracté par collaborateur : son activation enregistre un abonnement `company_addon_subscriptions`, même à montant déterminé nul.
- La politique existante des add-ons s'applique donc : la période payée est conservée jusqu'à son terme, donc pas de coupure immédiate.
- Incidents et Discipline, accordés par le profil métier, suivent **la même** cascade programmée. Aucun module ne reste orphelin et aucun n'est coupé avant Workforce.
- Le test continue de vérifier les dépendants, la cascade et l'absence de vente (assertion `never sold` inchangée).
- Seul le moment de la coupure change : fin de période au lieu d'immédiat.

**Arbitrage demandé.** Garder la fin de période pour Workforce par collaborateur (comportement actuel) **ou** exiger une coupure immédiate quand le montant contracté est nul.
