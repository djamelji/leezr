# Lot C1 — Moteur universel de règles (ADR-907)

GO du 2026-11-25, après les arbitrages C0 (Q1–Q8 retenus). **C1 uniquement** ; C3 non commencé. Local et clones
marqués uniquement ; aucune écriture sur `leezr.test`, DEV ou PROD.

## 1. Ce que C1 construit (sans nouvelle valeur réglementaire)
| Besoin | Réalisation | Où |
|---|---|---|
| **Dates d'effet** | versions datées existantes (`market_rule_sets`, ADR-880) conservées ; rien n'est modifié dans le passé | — |
| **Champ d'application** | `scope` d'une version : `national` ou une **subdivision** du Market ; contexte de résolution = lieu de travail du contrat → son **établissement** → sa subdivision (sinon établissement principal, sinon national) | `MarketRuleSet::applicable()`, `WorkforceRuleResolver::subdivisionFor()` |
| **Articulation juridique** | `articulation` portée par la **version** d'un Market, par clé de valeur (D46) : `public_order`, `supplementary`, `floor`, `ceiling`, `branch_locked`, `company_primacy`, `company_config`, `contract_favour` (+ sens favorable). `null` = comportement historique codé (« hérité, à revoir ») | `App\Core\Rules\ArticulationMode`, résolveur |
| **Sources** | référence obligatoire (existant) + note de revue juridique | proposition, revue |
| **Statuts** | **brouillon** (proposition) → **à revoir** (publiée à quatre yeux) → **validée** (revue juridique) ; une validation est liée à la valeur relue (si la valeur change, retour « à revoir ») | `App\Core\Rules\RuleReviewStatus` |
| **Quatre yeux** | auteur (`manage_markets`) ≠ publieur (`publish_market_rules`) — existant ADR-897, conservé | — |
| **Revue juridique** | permission `review_market_rules_legal` (rôle « Legal reviewer »), **attribution explicite uniquement** ; le contournement super-admin **ne compte pas** ; jamais l'auteur ni le publieur ; note obligatoire ; journalisée. **Aucun relecteur désigné : aucune revue simulée** | `MarketRuleLegalReviewController` |
| **Conventions** | une règle de convention ne s'applique **que validée** (temps de travail **et** paie) ; sinon listée « écartée : non validée » | résolveurs travail / paie |
| **Définitions** | registre des règles connues (structure seulement : clés, numériques) ; une **première version** n'est acceptée que pour une règle définie | `App\Core\Rules\RuleDefinitionRegistry` |
| **Multizone** | `markets.admitted_timezones` (fuseau par défaut toujours admis) ; `market_subdivisions` ; fériés par subdivision (`scope`) | `MarketGeographyController`, `PublicHolidays` |
| **Établissement / lieu** | `workforce_establishments` (entité légale, identifiant libre, subdivision, fuseau, principal, archivage) ; `workforce_work_locations.establishment_id` ; fuseau d'un créneau : lieu → établissement du lieu → établissement principal → Market | `EstablishmentController`, `ShiftTime::placeZone()` |
| **RBAC / tenant** | Platform : lecture (`view_markets`…), géographie (`manage_markets`), revue (`review_market_rules_legal`) ; Company : `workforce.view` / `workforce.manage`, établissements strictement par société | routes |

Migration unique, **additive** : `2026_11_25_120000_c1_rule_engine_governance.php` (colonnes nullables / par défaut,
deux tables, index d'unicité élargi à la portée ; `down()` complet).

## 2. Garanties demandées
| Exigence | Preuve |
|---|---|
| Aucun taux, seuil, pays ou JobDomain codé dans le noyau | `app/Core/Rules/*` = mécanique et structures ; aucune valeur ; les modes des 12 règles historiques ne sont **pas** inventés (`articulation` nulle = comportement codé, affiché « hérité, à revoir ») |
| Aucune règle conventionnelle non validée activée silencieusement | résolveurs ; test `test_an_unvalidated_convention_rule_is_discarded_never_applied_silently` ; écran Platform « Non appliquée » |
| 12 règles FR historiques fonctionnellement inchangées, « à revoir » | **instantané avant / après sur le même clone : 6 642 règles résolues, 2 différences**, toutes deux voulues (convention de test 9999, non validée, écartée — société 5) : `preuves/snapshot-*.json` |
| Aucun changement rétroactif | aucune donnée historique modifiée ; versions passées intactes ; rattacher un contrat existant à un établissement = avenant (C2), non fait |
| Market multizone, établissement, lieu | fuseaux admis, subdivisions, résolution par lieu → établissement ; test `test_subdivision_versions_and_holidays_apply_only_to_places_of_that_subdivision` |
| RBAC Platform, isolation multi-tenant | tests `test_four_eyes_then_legal_review_by_a_designated_reviewer_only`, `test_establishments_are_tenant_isolated_and_zones_checked`, `test_market_geography_is_platform_data_with_rights` |
| Préparation de paie maintenue, sans calcul de cotisations ajouté | aucune cotisation ajoutée ; seule une règle de convention **non validée** n'est plus appliquée (en base `leezr`, seule la société 5 (JobDomain `beta-services`, convention de test 9999) est concernée) |
| Relecteur juridique non simulé | 0 relecteur désigné dans les données ; bandeau « aucun relecteur » ; super-admin refusé (403) |

## 3. Recette navigateur (clone `leezr_audit_cu`, journaux `c1-*-log.json`, captures `captures/`)
| Cas | Résultat |
|---|---|
| Platform · Market FR › Règles | bandeau « aucun relecteur juridique désigné » ; chaque règle (temps **et** paie) « En vigueur · À revoir · mode hérité du code » (`p1-regles-fr-a-revoir.jpg`) |
| Géographie | fuseau admis `Indian/Reunion` ajouté, subdivision « Territoire de recette » déclarée (`p2-geographie-fr.jpg`) |
| Revue par le super-admin | **403** (aucun relecteur désigné : 0 ; `can_legal_review` faux) — aucune revue simulée |
| Quatre yeux | auteur : proposition 201, auto-validation **403** ; second opérateur (rôle de publication, fixture de clone) : 200 → version « Programmée · À revoir », mode « Plafond » explicite, auteur et validateur tracés (`p4-quatre-yeux-a-revoir.jpg`) — valeur inchangée, référence « Recette C1 (clone) » |
| Market GB | 12 règles définies « non configurées », aucune valeur préremplie (`p5-gb-non-configure.jpg`) |
| Conventions | 3248 Métallurgie et 9999 test : toutes les règles « À revoir · Non appliquée » (`p6-conventions-non-appliquees.jpg`) |
| Logistique FR | durée quotidienne 10 h `market_law` « à revoir », mode plafond (hérité) ; cadre : « 9 règles s'appliquent avec le statut à revoir » ; établissement principal ; établissement hors fuseau admis → avertissement ; **multizone** : établissement « Entrepôt territoire de recette » (subdivision + `Indian/Reunion`), lieu rattaché → fuseau d'un créneau à ce lieu = `Indian/Reunion`, sans lieu = `Europe/Paris` |
| Restauration FR, Coiffure FR | mêmes règles et statuts, établissements créés, avertissement hors fuseau |
| Services GB | durée quotidienne `to_complete` (aucune règle), « contrôle juridique indisponible », établissement principal `Europe/London`, avertissement hors fuseau |
| Société 5 | règle 9999 `break_min_minutes` « to_review » : écartée, le minimum légal s'applique (instantané) |

**Défaut corrigé pendant la recette** : l'assistant « Temps de travail » annonçait « Règles légales du marché FR
**vérifiées** et utilisées pour les contrôles » alors qu'aucune n'a été revue juridiquement → « utilisées pour les
contrôles » + mention « N règle(s) s'appliquent avec le statut à revoir ».

## 4. Tests
| Suite | Résultat |
|---|---|
| PHPUnit complète | **5 095 passés, 0 échec, 13 ignorés** (dont 8 tests `C1RuleEngineTest`) |
| JS · build | 70 / 70 · OK |
| Instantané des règles résolues (même clone, avant / après) | 6 642 règles, 2 différences voulues |
| E2E — 70 spécifications (dont `c1-rule-engine.spec.js`), 4 clones neufs migrés avec C1 | **195 passés, 0 échec, 1 ignoré** (8 min 47) |

Deux tests E2E instables stabilisés pendant le lot (côté test, produit inchangé) :
- `workforce-owner-identity-members` : le menu du compte n'est pas rendu dans `.v-overlay-container` ; le test lit
  désormais l'en-tête du menu (nom de session) avec des lectures bornées (10/10 en rejeu) ;
- `openPlanningTemplates` (helper) : le menu « Plus » ouvert dès `domcontentloaded` pouvait être refermé par un
  re-rendu de l'en-tête pendant le chargement (1 échec sur 5) → attente du chargement et réouverture si l'entrée
  disparaît (8/8 en rejeu, 23/23 sur toutes les spécifications qui l'utilisent).

Adaptations de tests existants (aucune assertion affaiblie) : quatre classes qui éprouvent **l'application** d'une
règle de convention déclarent désormais leurs fixtures « validées » (trait `ValidatedConventionRules`) — le refus des
règles non validées est prouvé par `C1RuleEngineTest` ; `Adr852` : la liste des permissions à attribution explicite
compte la nouvelle permission (et vérifie qu'elle n'est pas offerte au rôle admin).

## 5. Laissé hors C1 (aucune décision prise ici)
- **Accords d'entreprise** (dépôt, thèmes activables, D25) et permission `rules.agreements_manage` : les modes
  `supplementary` / `company_primacy` refusent donc tout réglage unilatéral et le signalent (« exige un accord »).
- **Rattachement d'un contrat existant à un établissement** : avenant (C2).
- **Jour d'un pointage dans le fuseau du lieu** (12 consommateurs de `companyZone`) : C3, non commencé.
- **Fériés locaux, règles régionales, règles GB** : aucune valeur saisie ; le circuit existe (proposition → quatre yeux
  → revue juridique).
- Les modes des 12 règles historiques restent « hérités du code » jusqu'à une version revue par un relecteur.
