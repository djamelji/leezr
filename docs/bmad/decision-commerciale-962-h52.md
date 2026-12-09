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
- Décision à prendre : (a) implémenter la facturation par salarié (nouveau chantier : comptage, proratisation, factures) ; (b) passer ces modules en prix fixe ; (c) les présenter comme inclus dans l'offre. Platform l'affiche déjà tel quel : « tarif par salarié affiché, jamais facturé aujourd'hui ».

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
