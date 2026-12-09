# Note de décision commerciale — options payantes et « droit historique » (H5.2, 2026-12-09)

**Pour le propriétaire.** Rien n'a été corrigé : aucune activation forcée, aucun remboursement, aucune suppression de droit, aucune modification rétroactive. Faits vérifiés en lecture seule sur la copie de recette DEV (entreprises fictives).

## Cas n°6 — « [RECETTE] Overdue Provisional » (starter, logistique) : options souscrites, aucune en service
- 3 souscriptions d'options actives depuis le 27/10/2026 : Documents (9 €), Absences (19 €), Planning (29 €) HT / mois.
- 3 factures **ouvertes**, impayées : 10,80 €, 22,80 €, 34,80 € TTC. **Aucun paiement enregistré.**
- Aucun module en service (aucune décision d'activation enregistrée) ; l'entreprise voit « Disponible / Activer ».
- **Origine : donnée de test.** L'entreprise est créée par `BillingRecetteSeeder` (scénario « facture en retard ») qui écrit les souscriptions **directement**, sans passer par l'activation. Le produit, lui, ne crée une souscription d'option qu'à l'activation du module (`AddonBillingListener` sur `ModuleEnabled`).
- **Conséquence réelle** : aucune en DEV (fictif). Le chemin produit ne produit pas cet état ; il n'est possible que par écriture directe en base.
- **Options** : (a) laisser tel quel (c'est un scénario de recette) ; (b) corriger le jeu de test pour qu'il active les modules qu'il facture ; (c) ajouter un contrôle de cohérence (alerte Platform « payé mais pas en service ») — prévu en H5.2a, en lecture seule.

## Cas n°5 — « Beta Services » (pro, beta-services) : « Inclus » à l'écran et facturé
- Planning (29 €) et Absences (19 €) HT / mois : souscriptions d'options actives depuis le 20/10/2026, 2 factures **ouvertes** (34,80 € et 22,80 € TTC), **aucun paiement enregistré**.
- À l'écran Company, ces deux modules sont affichés **« Inclus »**.
- **Origine : chemin produit réel.** L'entreprise a été préparée par la commande de recette E2E via le vrai moteur (`ModuleActivationEngine::enable`). Au moment de l'activation, ces modules du métier « beta-services » sont **payants** (ils ne sont pas inclus dans les offres) : le moteur les a facturés comme options. Ensuite, la ligne d'activation existe : le « droit historique » d'ADR-821 (`EntitlementResolver`, porte 4) donne la source « métier », et l'affichage (ADR-962.29 c) montre « Inclus ».
- **Conséquence réelle** : l'entreprise est facturée pour un module que l'écran lui présente comme inclus. Ce n'est pas une double facturation (une seule facture par module), c'est un **affichage contradictoire avec la facturation** — ou une facturation contradictoire avec le droit, selon la règle que vous retenez.

## Cas n°1 — « Leezr Logistics » (pro, logistique) : 7 modules Workforce en service sans aucune souscription
- **Origine : données de démonstration DEV.** Les modules sont activés par `DevSeeder` / `DevBootstrapSeeder`, que la PROD n'exécute jamais. Ces seeders passent par le vrai moteur d'activation, le lendemain de la création de l'entreprise, mais aucune souscription n'a été créée. Le droit tient seulement par ADR-734 : en l'absence de tout enregistrement commercial, le droit est conservé.
- Classement (affiché sur la fiche entreprise › Modules, en lecture seule) :
  - `workforce_signature` : **fonctionnalité accordée**. Prix nul volontaire de test DEV (ADR-652).
  - `workforce_planning`, `workforce_leave`, `workforce_documents` : options à **prix fixe**, en service sans souscription → alerte « Activation sans justification commerciale vérifiée ».
  - `workforce`, `workforce_payroll`, `workforce_contract` : tarif **par salarié** (voir ci-dessous).
- Rien n'est facturé rétroactivement ni désactivé.

## Tarifs par salarié jamais facturés (constat général, pas seulement n°1)
- La facturation ne sait calculer que les prix **fixes** (`flat`, `plan_flat`). `ModuleQuoteCalculator::computeAmount` renvoie 0 pour les autres modèles (commentaire « future: per_seat, usage, tiered »). `AddonBillingListener` ne facture donc rien dès que le montant vaut 0.
- Modules concernés sur le clone : `workforce`, `workforce_payroll`, `workforce_contract`, `logistics_fleet` (ce dernier est en préparation, donc jamais vendu).
- **Conséquence** : l'entreprise voit un prix par salarié (« N salariés inclus, puis X € par salarié »), mais aucune souscription ni facture n'est créée à l'activation. Ces modules sont donc **gratuits en pratique**.
- **Investigation (code, lecture seule) — priorité P1** (le hotfix sécurité reste P0) :
  - **Configuration PROD** : `ModuleProductConfigSeeder` (exécuté en PROD) déclare `workforce` (5 / 15 / 50 salariés inclus selon l'offre, puis 3 / 2 / 1 € par salarié) et `workforce_payroll` (5 / 15 / 50 inclus, puis 5 / 3 / 2 €) comme **listés et vendables**, au prix par salarié. `logistics_fleet` aussi, mais il est en préparation, donc jamais vendu. Ce prix est en place depuis au moins le 15/05/2026 (`047c5aa8`).
  - **Ce qui est affiché** : la page Fonctionnalités de l'entreprise (« N salariés inclus, puis X € par salarié ») et la page publique des options (`PublicAddonController::seatPricing`).
  - **Ce qui est généré** : rien. `ModuleQuoteCalculator::computeAmount` renvoie 0 pour `per_seat` ; `AddonBillingListener` s'arrête dès que le montant vaut 0 ; `PricingEngine` (changement d'offre, renouvellement) utilise le même calcul. **Aucun autre mécanisme ne prend le relais** : rien ne compte les sièges dans `BillingRun` ni dans la couverture de facturation.
  - **Montant contractuellement attendu** : il dépend de l'effectif de chaque entreprise au-delà du quota inclus ; il ne peut s'établir qu'avec les données PROD et les conditions contractuelles. Ce n'est **pas une créance certaine**.
  - **Vérification PROD en lecture seule, à lancer par vous ou avec votre autorisation** — entreprises où ces modules sont en service, avec leur offre et leur effectif :
    ```
    php artisan tinker --execute='foreach (["workforce","workforce_payroll"] as $k) foreach (\App\Core\Modules\CompanyModule::withoutGlobalScopes()->where("module_key",$k)->where("is_enabled_for_company",true)->get() as $cm) { $c=\App\Core\Models\Company::find($cm->company_id); echo $k," #",$c->id," plan=",$c->plan_key," members=",$c->memberships()->count()," since=",$cm->created_at,"\n"; }'
    ```
  - **Interdits sans votre arbitrage** : facturation rétroactive, prélèvement de régularisation, modification silencieuse des prix, changement d'abonnement. Si des offres PROD se vendent avec ce prix non fonctionnel, la suspension temporaire des nouvelles souscriptions vous est soumise.
- Décision à prendre (recommandation ChatGPT : a, si la facturation par salarié fait bien partie de l'offre voulue) : (a) implémenter la facturation par salarié (nouveau chantier : comptage, proratisation, factures) ; (b) passer ces modules en prix fixe ; (c) les présenter comme inclus dans l'offre. Platform l'affiche déjà tel quel : « tarif par salarié affiché, jamais facturé aujourd'hui ».

## Le « droit historique » d'ADR-821
- Règle actuelle : un module de démarrage payant n'est pas offert, **sauf** si l'entreprise l'a déjà en service ; or la mise en service crée la ligne qui fonde ce droit → il s'auto-entretient.
- Trois lectures possibles, à trancher par vous :
  1. **Avantage acquis** : ce qui est en service reste gratuit → alors les souscriptions d'options de ces modules ne devraient pas être facturées (régularisation des factures ouvertes à décider).
  2. **Compatibilité temporaire** : le droit ne vaut que pour les entreprises antérieures à une date → l'affichage doit dire « Souscrit » pour les autres.
  3. **Anomalie de résolution** : le droit ne doit pas naître d'une activation payante → l'affichage doit dire « Souscrit » (le montant facturé est juste).
- Ne pas supprimer ce droit automatiquement : il pourrait retirer des fonctions à des entreprises existantes.

## Ce qui est sûr quelle que soit la décision
- Platform doit **voir** ces situations : le tableau H5.2a (fiche entreprise › Modules) les signale en lecture seule (« payé mais pas en service », « inclus à l'écran mais souscrit »), sans rien déclencher.

## Vérification PROD recommandée (lecture seule, par vous)
Lister les entreprises qui ont une souscription d'option active **et** une source de droit « métier » pour le même module, et les souscriptions d'options actives sans module en service :
```
php artisan tinker --execute='foreach (\App\Core\Billing\CompanyAddonSubscription::whereNull("deactivated_at")->get() as $s) { $c=$s->company; $e=\App\Core\Modules\EntitlementResolver::check($c,$s->module_key); $on=\App\Core\Modules\CompanyModule::where("company_id",$c->id)->where("module_key",$s->module_key)->value("is_enabled_for_company"); if (($e["source"]??null)==="jobdomain" || !$on) echo $c->id," ",$s->module_key," source=",$e["source"]??"-"," en_service=",(int)$on,"\n"; }'
```

## Décisions demandées
1. Quelle lecture du « droit historique » retenez-vous (1, 2 ou 3) ?
1bis. Tarifs par salarié jamais facturés : facturer (nouveau chantier), passer en prix fixe, ou présenter comme inclus ?
2. Factures ouvertes des cas de type n°5 en PROD (s'il y en a) : maintenir, annuler, ou avoir ?
3. Jeu de test n°6 : le laisser ou le corriger ?

---

## Accès — données financières visibles avec le seul droit « consulter les entreprises » (H5.3a, 2026-12-09)

**Constat (DEV, code).** L'onglet « Facturation » de la fiche entreprise s'ouvre avec `view_companies` (ADR-834, `companies/[id]/[[tab]].vue` `TAB_PERMISSION.billing`). Ses lectures sont sous `view_companies` côté serveur (`routes/platform.php`, groupe `view_companies`) :

| Endpoint | Données exposées |
|---|---|
| `GET /companies/{id}/billing` | abonnement, factures (montants, statuts), factures en relance, solde wallet, identifiant client prestataire, liens prestataire, dernier paiement (montant, statut, identifiant de paiement prestataire) |
| `GET /companies/{id}/wallet-history` | mouvements du wallet |
| `GET /companies/{id}/payment-methods` | cartes : marque, 4 derniers chiffres, expiration, pays, identifiant prestataire du moyen de paiement |
| `GET /companies/{id}/plan-preview` | simulation de changement de plan (montants) |

**Qui est concerné.** Les rôles seedés `super_admin` et `admin` détiennent déjà `view_billing` : pas d'écart pour eux. L'écart touche les rôles personnalisés construits avec les paquets **« Company Read-Only »** (`view_companies`, `view_company_users` ; libellé : « View companies and their users without modifying them ») ou **« Company Supervision »** sans paquet Finance : ils lisent les données ci-dessus sans aucun droit de facturation. Les actions, elles, sont refusées (serveur) et masquées depuis ADR-962.44.

**Orientation proposée (non appliquée).** Identité / activité / état = `view_companies` ; offre active = selon la politique de visibilité des abonnements ; factures, paiements, wallet = `view_billing` ; moyens de paiement = droit financier, données sensibles masquées ; opérations = `manage_billing` / droit existant.

**Risque d'une restriction.** Un opérateur « support » qui consulte aujourd'hui une facture depuis la fiche entreprise perdrait cette vue ; vérifier les rôles PROD réellement construits avec ces paquets (requête lecture seule, par le propriétaire ou avec son autorisation) avant de décider.

**Décision attendue du propriétaire.** Conserver ADR-834 tel quel, ou réserver ces lectures à `view_billing` (changement de droits + endpoints + recette des parcours support).
