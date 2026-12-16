# D3 — Contrats fonctionnels du cockpit d'accueil Company (LEEZR ONE)

Pour chaque élément montré par `accueil-*.html`, ce tableau donne la source canonique **existante** (code cité), la permission, le module fournisseur, le comportement sans donnée, le mécanisme d'actualisation et le statut (existe / futur).

Recherche en lecture seule dans `/Users/djamel/Sites/leezr`, le 2026-12-16. Aucune donnée fictive en production : chaque chiffre de la maquette est illustratif et ne s'affiche que s'il a une source.

**Point d'entrée.** `resources/js/pages/home.vue:17-33` :
- `auth.workspace !== 'home'` (droits de gestion) → `components/home/CompanyHome.vue`, avec `PersonalHome` dans l'emplacement `#personal` si l'utilisateur est aussi salarié ;
- sinon → `PersonalHome` (cf. `accueil-light-espace-collaborateur`).

## Règles transverses (non négociables)

1. **« En direct » seulement si le temps réel fonctionne vraiment.**
   - Le transport se négocie avec `GET /live/config` (`app/Modules/Core/Live/Http/LiveController.php:21-50`). Il renvoie `reverb` seulement si `broadcasting.default === 'reverb'` et qu'une clé existe. Sinon il renvoie `polling` (`poll_interval_ms` 15000), ou `unavailable` si le schéma n'est pas migré.
   - Le client `resources/js/core/live/liveClient.js` expose les statuts `live`, `syncing`, `degraded` et `offline`.
   - Le libellé de la maquette suit le statut de `LiveIndicator.vue` :

     | Statut | Libellé |
     |---|---|
     | `live` | « En direct » |
     | polling ou `degraded` | « Actualisé à HH:MM » |
     | `offline` | « Hors ligne, dernière mise à jour HH:MM » |

   - Aujourd'hui `.env` et `.env.example` fixent `BROADCAST_CONNECTION=log` : la valeur par défaut est donc le **polling**, et le libellé « En direct » ne doit pas s'afficher.
2. **L'emplacement commercial disparaît sans offre pertinente.** Il faut un fait réel (quota, usage) et une offre compatible avec la formule. Sinon le bloc n'est pas rendu du tout : ni place vide, ni contenu de remplacement. Il est masquable, une fois par offre.
3. **Frise : jamais d'arrêt inventé.**
   - La frise n'affiche que les événements disponibles pour le JobDomain et les modules actifs.
   - Sans module fournisseur, la section n'est pas rendue.
4. **Le bandeau « Votre journée » ne montre que les chiffres dont la source est active et permise.**
   - Avec 1 à 3 chiffres, la grille s'adapte (`--n`).
   - Avec 0 chiffre, le bandeau n'est pas rendu.
5. **JobDomain.**
   - `app/Core/Jobdomains/JobdomainRegistry.php:38` ne déclare que `logistique`.
   - Aujourd'hui, l'adaptation passe par les dispositions de widgets par rôle (`JobdomainGate.php:340-352`) et par `workspaceFocus()` (`core/surface-engine/workspaceSituation.js:15-21`).
   - Les variantes Restauration sont **futures**.

## Tableau des contrats

| Élément montré | Source canonique existante | Permission | Module | Sans donnée | Actualisation | Statut |
|---|---|---|---|---|---|---|
| **Salutation + date** (« Mercredi 16 décembre ») | profil (`auth`) + date locale (fuseau société) | — | core | toujours | au chargement | existe |
| **Bandeau · En activité / présents** | `GET /workforce/cockpit` (`routes/company.php:910`) → `app/Modules/Workforce/Cockpit/HrCockpitController.php:11` → `HrCockpitReadModel::build` (`:135-170` : `expected`, `headcount`, `present[]`, `absent[]`, `late[]`, `anomalies[]`, `today[]`) ; affiché aujourd'hui par `WorkforceTodayBand.vue:17` | `workforce.view` + périmètre du lecteur | `workforce` | chiffre masqué ; bandeau masqué si erreur (`WorkforceTodayBand.vue:43`) ou si `!canModule('workforce') \|\| !can('workforce.view')` (`CompanyHome.vue:110`) | `useLiveRefresh(['time.','leave','shift','employee.'], …, {delay:600})` (`WorkforceTodayBand.vue:21`) | existe |
| **Bandeau · Tournées (en cours / terminées)** | widgets `shipments.in_transit` (`app/Modules/Dashboard/Widgets/ShipmentsInTransitWidget.php:80-90`), `shipments.today`, `shipments.late` | `shipments.view` | `logistics_shipments` (JobDomain logistique) | chiffre masqué | **aucun événement live d'expédition** (`LiveEvents` ne les émet pas) → polling du cockpit à prévoir | existe (chiffres) · temps réel **futur** |
| **Bandeau · À traiter** | total = `decisions.total` + priorités (`CompanyHome.vue:213-221`) | par fournisseur | — | « 0 » remplacé par « Rien à traiter » | décisions : live (`core/stores/decisions.js:11,73`) ; priorités : bouton Actualiser | existe |
| **Bandeau · Couverture planning (96 %)** | `GET /workforce/planning/coverage/summary?from&to` (`routes/company.php:1230`) → `CoverageReadModel::forRange` | `workforce.planning_view` | `workforce_planning` | chiffre masqué | événements `shift.*` (`WorkforceLive.php`) via `useLiveRefresh` | endpoint existe · **non appelé par l'accueil** (à brancher) |
| **Vos priorités** (contrat à préparer, échéances, signatures, paie à contrôler, documents, expéditions) | `GET /dashboard/priorities` (`routes/company.php:94`) → `HomePrioritiesController` → `app/Core/Home/HomePrioritiesBuilder.php:20-49`. Il agrège les `HomePriorityProvider` (`app/Core/Home/HomePriorityProvider.php:17`), garde `count > 0`, trie par gravité puis volume, et liste les échecs dans `unavailable`. Fournisseurs : `Workforce/Home/WorkforceHomePriorities.php` (`onboarding_incomplete` :96-111 = « contrat à préparer », `contract_deadlines`, `signatures_pending`, `payroll_to_control`), `DocumentsHomePriorities`, `ShipmentsHomePriorities` | `$home->can()` dans chaque fournisseur | `workforce`, `core.documents`, `logistics_shipments` | états chargement / erreur / liste / « tout est à jour » (`HomePrioritiesSection.vue`) ; bandeau partiel si `unavailable` | **manuel** (bouton, évènement `lzr-dashboard-retry`) ; à passer en `useLiveRefresh` | existe · temps réel **futur** |
| **Priorité « Planning de demain : affectation à compléter »** | aucun fournisseur « trou de planning » | `workforce.planning_view` | `workforce_planning` | — | — | **futur** (nouveau `HomePriorityProvider`, données de `CoverageReadModel`) |
| **Priorité « 2 demandes de congés »** (décision) | `GET /decisions` (`routes/company.php:96`) → `app/Core/Decisions/DecisionInboxBuilder.php:20`, fournisseurs `DecisionProvider` : `WorkforceDecisions` (congés `workforce.leave_approve` :43, feuilles de temps, notes de frais, échanges de créneaux, avenants, corrections), `AbsencePolicy/AbsenceFileDecisions`, `PayrollDecisions`, `DocumentsDecisions`, `PendingAccessDecisions`, `ConventionChangeDecisions` | par type | `workforce_leave`, `workforce`, `workforce_payroll`, `core.documents`, `roles` | ligne masquée | live : `presence.`, `expense.`, `request.`, `time.day`, `leave`, `timesheet`, `shift_swap`, `contract.amendment`, `document`, `role` | existe (`components/home/HomeDecisions.vue` est **orphelin** : ne pas le réutiliser) |
| **Recommandation** (« Leezr vous accompagne », sélection du catalogue) | pas de `NextBestAction`, `RecommendationProvider` ni `InsightProvider` ; le plus proche : `GET /dashboard/suggestions` (`routes/company.php:92`), `heroActions` / `QuickActionsBar` | `billing.manage` pour toute offre | `core.billing` | bloc non rendu | au chargement | **futur** (service de recommandation par faits) |
| **Emplacement commercial « 42 sur 45 collaborateurs »** | quota `app/Company/Security/MemberQuota.php:29-59` (`limit`, `used`, `isFull`) ; limite `CompanyEntitlements::memberLimit` (`app/Core/Billing/CompanyEntitlements.php:24`) ; exposé par `GET /company` → `member_quota` (`CompanyProfileReadModel.php:33-36`) ; formules `PlanRegistry.php:52,69,86` | `billing.manage` | `core.billing` | **non rendu si `limit = null`** (Pro et Business sont illimités aujourd'hui ; seul Starter = 5) ou si aucune formule supérieure | au chargement + évènement `employee.*` | données **existent** · tuile **future** · libellé existant : « Comparer les abonnements » (`companyPlan.comparePlans`, `fr.json:2730`) |
| **Badge de formule** (existant, non dessiné) | widget `billing.plan_badge` (`PlanBadgeWidget.php`, `pages/company/dashboard/_PlanBadgeWidget.vue:31,61`) | `billing.manage` | `core.billing` | masqué pour la formule Business | manuel | existe |
| **Frise « Activité de l'entreprise »** | pas de modèle de lecture « journée ». Matières premières : `HrCockpitReadModel.today[]` (créneaux), `present[].since` (pointages), outbox `domain_events` (`app/Core/Live/LiveEvents.php:27`, `GET /live/events?since=`, filtré par `LiveAudience::canSee`), `GET /audit` (`core.audit` + `audit.view`) | `workforce.view` (+ `shipments.view` pour les tournées) | `workforce`, `logistics_shipments` | section non rendue | `useLiveRefresh(['time.','shift.'])` | **futur** (read model `DayTimelineReadModel` par JobDomain) |
| **« Maintenant »** (repère de la frise) | horloge client | — | — | — | minute | futur (avec la frise) |
| **Indicateur « En direct · mis à jour à 11:42 »** | `LiveIndicator.vue` + `liveClient.js` (statut) | — | core | voir règle 1 | Reverb (`LiveEventBroadcast`, canaux `company.{id}`, `routes/channels.php`) ou polling 15 s, actif seulement si la page est visible (`liveClient.js:104-107`) | existe |
| **Point de « Modules »** (1 module à configurer) | `setup_status` (`app/Core/Modules/Setup/ModuleSetupService.php:48-62`) dans le catalogue `ModuleCatalogReadModel.php:189` | permission de gestion du module `modules` (clé exacte non vérifiée) | `modules` | point absent | au chargement | existe |
| **Notifications (2)** | centre de notifications (`notifications` core) | — | `notifications` | pastille absente | canal `user.{id}` | existe |

## Comportement par JobDomain

| | logistique (existe) | restauration (futur) |
|---|---|---|
| Bandeau | présence + tournées (si `logistics_shipments`) + à traiter + couverture | présence + absences du jour + à traiter + couverture (socle uniquement) |
| Frise | départs, prises de poste, retours (si `logistics_shipments`) | services du midi et du soir (créneaux uniquement) |
| Sélection du catalogue | un module `purchasable` compatible (`compatibleJobdomains`) | idem ; aucun module inventé |

## Ce qu'il faut construire (futur, par ordre de valeur)

1. Brancher `CoverageReadModel` sur le bandeau, avec un `HomePriorityProvider` « créneaux non pourvus ».
2. Passer `/dashboard/priorities` et les widgets en `useLiveRefresh`. Aujourd'hui, seuls le bandeau équipe et les décisions sont live.
3. Émettre des `LiveEvents` pour les expéditions.
4. Créer un `DayTimelineReadModel` (créneaux, pointages, expéditions) filtré par permission.
5. Créer un service de recommandation par faits (quota, usage, JobDomain), qui alimente l'encart de l'accueil et la bannière du catalogue. Il ne propose que des modules `purchasable` (`ModuleCommercialPolicy::isPurchasable`).
