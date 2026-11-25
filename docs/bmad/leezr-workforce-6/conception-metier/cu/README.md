# Lot CU — Universalité du socle Workforce (ADR-907, amendement 1)

GO du 2026-11-25 pour **CU uniquement**. Aucun nouveau calcul réglementaire, aucune convention inventée, aucune
activation automatique de Market ou de JobDomain. Local et clones marqués uniquement.

1. [Inventaire des dépendances codées en dur et de leurs consommateurs](00-inventaire.md)
2. [Audit du couplage de la DSN au Core (extraction préparée)](01-audit-dsn.md)
Recette : `scenarios/` (`cu-fixture*.php`, `cu-recipe.mjs`), journaux `cu-platform-log.json`, `cu-companies-log.json`,
`fixture-out.json`, captures `captures/`.

## Ce qui a changé
| Priorité | Correction | Preuve |
|---|---|---|
| 1 Fuseau | `ShiftTime::placeZone` (lieu → Market de la société → refus explicite) dans : application d'une semaine type, application d'un modèle à une sélection, création en série, rétablissement d'une création | GB : créneaux `Europe/London` 09:00–17:00 (`gb-2-grille-apres.jpg`) ; FR inchangé `Europe/Paris` |
| 1 bis (défaut révélé) | la création en série convertissait les heures du modèle en UTC et les stockait comme heures murales ; masqué tant que le fuseau stocké était UTC (colonne `companies.timezone` inexistante) | heures du modèle conservées ; test `WorkforceScheduleTemplateCompositionM1Test` (pause / activité) vert |
| 2 Replis `FR` | résolveur unique `CompanyMarket` (Market de la société → Market **déclaré par défaut** par Platform → aucun) ; disponibilité Workforce, types d'absence, signature, préparation de paie, semis des absences ; semaine réglementaire = règle de Market `weekly_reference_period` (FR : L3121-35) au lieu de `if 'FR'` | GB : « aucun type, Workforce non activable, aucune règle d'un autre pays » (`p1-referentiels-gb.jpg`) ; contrôle hebdomadaire GB « non vérifiable », FR « pass » |
| 2 bis Devise | `MarketCurrency` (devise du Market) : contrats, avenants, paies, notes de frais (la colonne `companies.currency` n'existait pas : tout était en EUR) | contrat GB en **GBP**, FR en EUR |
| 3 Presets | profils d'organisation = `jobdomains.workforce_presets.org_profiles` (données Platform) ; le module Workforce ne connaît plus la logistique | Logistique : 3 profils ; Restauration / Coiffure / GB : aucun |
| 4 DSN | audit + contrat d'extension + plan (non réécrite) | `01-audit-dsn.md` |
| 5 Contournement / rétroactivité | une valeur Company ne peut pas affaiblir un minimum légal ; la semaine réglementaire n'est pas un réglage Company ; avenants rétroactifs déjà soumis à un droit dédié + motif ; règles Company datées au jour de l'enregistrement | test `a_company_setting_cannot_weaken_a_legal_minimum_nor_reach_a_market_rule` |
| Front Platform | création de Market : plus de préremplissage français (EUR / fr-FR / Paris / +33) | — |

## Décision produit conservée (pas d'activation automatique)
Workforce reste **non activable** pour un Market sans référentiel validé (doc 40, RC) : la recette le montre
(« Workforce is not available yet for the GB market… », `market_not_ready`). Pour éprouver le noyau sur une société
britannique, les lignes d'activation ont été écrites **par une fixture de clone**, hors du parcours produit
(`cu-fixture-gb-modules.php`, documentée comme telle).

## Recette navigateur (clone `leezr_audit_cu`)
| Cas | Résultat |
|---|---|
| Platform | référentiels GB : alerte « pas de référentiel » (plus de liste française) ; JobDomains **Restauration** et **Coiffure** créés depuis le catalogue (200), sans profils |
| Logistique FR | profils lus depuis le JobDomain ; application en série 09:00–17:00 `Europe/Paris` ; **nuit du changement d'heure** 24→25 oct. 22:00–06:00 = **9 h** réelles (20:00Z → 05:00Z) ; contrat historique de Bob intact ; manager : planning accessible, API 200 |
| Restauration FR | création par le moteur Platform ; 2 régimes (35 h / 24 h) ; 09:00–17:00 `Europe/Paris` ; 6 types d'absence FR ; contrôle hebdomadaire contrôlé |
| Coiffure FR | idem |
| Services GB (sans règle) | création : Workforce refusé (explicite) ; noyau éprouvé : 09:00–17:00 `Europe/London` ; contrat en GBP ; contrôle hebdomadaire « non vérifiable » ; cadre « contrôle juridique indisponible » ; aucun profil |

## Incompatibilités historiques (mesurées avant toute migration — aucune migration nécessaire)
Mesure sur une copie de `leezr` (clone, lecture) : 23 sociétés, **toutes FR** ; 1 061 créneaux `Europe/Paris`,
9 `Africa/Casablanca` (lieu de travail dans ce fuseau, P0, légitimes) ; **0** créneau en UTC (le chemin de création en
série défectueux n'a laissé aucune donnée) ; 0 écart lieu / créneau. Conséquences documentées :
- un JobDomain dont Platform a **modifié** les presets en base garde sa valeur (synchronisation non destructive) : ses
  profils n'apparaissent qu'après adoption ;
- l'écran « Règles légales du marché FR » compte une règle de plus (`weekly_reference_period`) ;
- les tests dont les sociétés n'avaient **aucun Market** reposaient sur le repli français : leurs fixtures déclarent
  désormais le Market par défaut, comme les données de référence (trait `EnsuresDefaultMarket`, aucune assertion changée).

## Tests
| Suite | Résultat |
|---|---|
| PHPUnit complète (après le dernier changement de code) | **5087 passés, 0 échec, 13 ignorés** (dont 7 tests CU `CuWorkforceUniversalityTest`) |
| JS · build | 70 / 70 · OK |
| E2E — 69 spécifications (67 habituelles + réglages Platform internationaux + crawl de toutes les pages), 4 fragments sur clones neufs `leezr_audit_x1…x4` | **191 passés, 2 échecs, 1 ignoré**, 8 min 23 |

Qualification des 2 échecs E2E (aucun n'est causé par CU) :
- `audit842-harmony860-recipe` › en-têtes de familles : la page Contrats porte la famille « Équipe » depuis **ADR-888
  (23/11)**, avant CU (fichier inchangé depuis l'audit) ; la spécification, jamais rejouée dans les campagnes
  précédentes, n'a pas été mise à jour → **antérieur**, hors périmètre CU, laissé tel quel ;
- `workforce-owner-identity-members` : la capture montre la bonne session (« Bonjour, Djamel ») ; le menu de la barre
  de navigation ne s'est pas ouvert à temps pour la lecture du nom → **aléa de test** (rejoué isolément : 1 échec sur
  3, puis vert), CU ne touche ni la session ni la barre de navigation.

## Dette laissée (voir inventaire §5)
Taux HS 25 % par défaut au contrat, seuil 8 h et taux unique en paie, catalogue d'absences FR dans le code, politiques
non datées, DSN dans le Core.
