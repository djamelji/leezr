# Workforce 6.0 · 39 — Lot 7 : finalisation, recette transverse et clôture

> 2026-11-24 · ADR-898 · local, non poussé, non déployé. Base : lot 6 (`79974159`). Écritures sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr` lue seulement. Serveur de recette local avec moteur antivirus **simulé**
> (variable de processus, jamais un `.env` ; refusé en production par le code).

## 1. Audit des fonctionnalités (état réel)

Légende : **OK** fonctionnelle et testée · **NA** fonctionnelle mais non accessible · **P** partielle · **S** simulée · **NI** non implémentée · **EXT** dépend d'un prestataire externe.

| Domaine | Capacité | État | Preuve / remarque |
|---|---|---|---|
| Notes de frais | déclaration, annulation, validation par la boîte, refus motivé, verrou de version | **OK** | ADR-873 + recette lot 7 |
| | **justificatif** (quarantaine, antivirus, conservé seulement si sain) | **OK (lot 7)** avec moteur ; **indisponible et annoncé** sans moteur | EICAR refusé et supprimé ; format refusé ; périmètre (salarié, valideur, autre société 403) |
| | moteur antivirus réel (ClamAV) | **EXT** | adaptateur présent ; aucun moteur sur DEV/PROD vérifié → justificatifs **indisponibles** tant que `DOCUMENT_SCANNER=clamav` et le démon ne sont pas installés |
| | reporting, export paie (colonne `frais`) | **OK** | 23,50 validés dans le fichier ; 7,80 en attente exclus ; séparateur décimal corrigé (lot 7) |
| Communications | annonce à tous / **un service / un poste** (lot 7 : choix dans l'écran, cible vérifiée dans la société) | **OK** | recette : poste « Planification » → Sal la reçoit, Bob non |
| | ciblage par **site** | **NI** | aucun site sur la fiche salarié (le site n'existe que sur les créneaux) |
| | accusé « J'ai lu » = **accusé technique**, jamais « certifié » | **OK** | ADR-873 |
| | recommandé électronique qualifié | **EXT / NI** | prestataire qualifié + validation juridique par Market |
| | SMS, WhatsApp, Telegram | **NI / EXT** | affichés « Indisponible » (Platform, lot 6) |
| Notifications | décisions (congé, journée, feuille), échanges, planning, annonces, relances 48 h, escalade 96 h | **OK** | relance planifiée toutes les heures ; prérequis de déploiement `notifications:check-topics` |
| | push mobile, hors connexion | **NI** | pas de service worker (lot 6) |
| Documents et signatures | coffre, demandes, échéances, bulletins (import, rapprochement), signature interne | **OK** | lots M0-M7, 4 |
| | signature électronique externe qualifiée | **EXT** | « Non configuré » (identifiants absents) |
| | OCR des bulletins scannés | **NI** | M5.2 : GO PROD M6 conditionné |
| Reporting RH | effectif, entrées / sorties, absences, heures, notes de frais | **OK** | |
| | **heures supplémentaires identifiées, retards, jours de présence ; heures par jour réel** ; période 3-24 mois | **OK (lot 7)** | lignes de feuilles validées / verrouillées ; une semaine à cheval sur deux mois est répartie |
| | absences réparties jour par jour sur deux mois | **P** | comptées dans le mois de leur premier jour (dit à l'écran) |
| Préparation de paie | variables (heures, HS, absences, frais) depuis les feuilles validées, export prestataire (fichier) | **OK** | recette : `RECETTE-BOB;2026-11;11,92;0,00;0;;23,50` |
| | moteur de cotisations, DSN | **inchangé** | non modifiés (contrainte) ; aucune conformité réglementaire revendiquée |
| | retour des bulletins | **OK** par import (rapprochement déterministe) | |
| API et intégrations | comptes de service, scopes, API v1, idempotence, problem+json, OpenAPI, révocation, journal, SSRF, isolation | **OK** | recette : 200 (aucun e-mail exposé, limite 300), rejeu identique, autre corps 422, sans clé 400, société contradictoire 400, révocation → 401, webhook vers 127.0.0.1 refusé |
| | webhooks sortants vers un vrai destinataire Internet | **S** | prouvés avec une couche HTTP simulée en test |
| | connecteur universel CSV, prestataire de paie (fichier) | **OK** | |
| | ADP, Silae, PayFit | **EXT** | « accès partenaire requis » ; aucun faux connecteur |
| | SFTP, OAuth 2, SSO / SCIM | **NI** | |
| Automatisations | relances documents, escalades, ordres permanents de l'assistant, garde SSRF | **OK** | |
| IA | gouvernance Platform, activation Company, budget mensuel, outils lecture (4) / brouillons (2), MCP lecture/brouillon, journal, minimisation | **OK** en code ; **non configurée** sur le clone (fournisseur local injoignable) | aucun appel réel, aucun service payant |
| | génération de planning par IA | **NI** | non revendiquée |
| Gouvernance Platform | règles Market proposées / validées (quatre yeux), référentiels en lecture, intégrations, notifications | **OK** (lot 6) | |
| | **Markets non validés signalés** (lot 7) | **OK** | GB : actif, 0 règle de temps de travail, types de congés FR réutilisés → « Règles Workforce non validées » |

## 2. Référentiels codés en dur (matrice de conversion future — rien n'est migré)

| Référentiel | Où | Consommateurs | Données liées | Besoin administrable prouvé ? | Compatibilité / préservation | Recommandation |
|---|---|---|---|---|---|---|
| Types de contrat (`cdi`, `cdd`, `stage`, `alternance`, `freelance`) | `EmploymentContract::CONTRACT_TYPES` | contrats, avenants, champs canoniques, DSN, exports | `employment_contracts.contract_type` (texte) | non (5 types couvrent FR) ; oui dès un 2ᵉ Market réel | valeurs stockées en clair : une table de référence avec les mêmes clés préserve tout | table + clés identiques, **au premier Market non-FR validé** |
| Modèles de travail (`horaire`, `forfait_jours`, `forfait_heures`) | `EmploymentContract::WORK_MODELS` | moteur de temps, garde paie, résolveur | contrats | non : liés au code du moteur (règles distinctes) | une nouvelle valeur exige du code | **rester en code** |
| Modes de pointage (A, B, C) | `TimePolicy::MODES` | politique, portail, moteur | politiques | non | comportement codé | **rester en code** ; bornes déjà datées par Market |
| Types de congés de référence | `LeaveTypeSeeder::typesForMarket` (FR seul) | création des sociétés | `workforce_leave_types` par société (déjà administrables par la société) | **oui pour GB** | copie par société : aucun impact rétroactif | référentiel par Market (Platform) **avant** d'ouvrir GB |
| Catégories de notes de frais | liste fermée (validation) | notes de frais, export | `workforce_expenses.category` | à confirmer (barèmes, TVA) | clés stockées | table si besoin métier prouvé |
| Débits API / comptes de service par plan | `ApiAuthenticate::RATE`, `ApiClientService::MAX_CLIENTS` | API v1 | — | possible (offre commerciale) | aucune donnée | rattacher aux plans quand l'offre l'exige |
| Catalogue des prestataires d'intégration | `ProviderCatalog::PROVIDERS` | Platform, Company | connexions | non (aucun prestataire réel) | — | rester en code tant qu'aucun accès partenaire |

## 3. Recette transverse (clone)

| Parcours | Résultat |
|---|---|
| Note de frais → justificatif → validation → export | Bob (téléphone) déclare 23,50 ; EICAR (vrai en-tête PDF) **refusé par l'antivirus**, message français, rien conservé ; `.exe` refusé (format) ; ticket PDF **sain**, ouvrable par Bob ; route valideur 403 pour Bob ; owner : « justificatif joint », ouverture 200, validation 200 ; autre société 403 ; reporting nov. 23,5 ; variables de paie `frais 23,50` |
| Planning → pointage → feuille → reporting → paie | feuille de Bob (22-24/11, nuit comprise) soumise puis validée → 11,92 h (2 h + 6 h + 3,92 h) ; reporting nov. 20,4 h (Sal 8,5 + Bob 11,9), HS 1,5 h, 4 jours de présence ; export paie `11,92` |
| Congé → validation → planning → compteur → notification | lots 5 / 6 (réservé au registre, absence au planning, solde utilisable, cloche avec motif) ; inchangé |
| Connecteur → API → donnée → événement → interface | compte de service (scopes) → `POST /v1/absences` **pending** (décision humaine), rejeu idempotent, événements lisibles, révocation immédiate |
| Communication | annonce ciblée **poste** dans l'écran → 1 destinataire ; cible d'une autre société 422 |
| Platform → Company → Employee | règle Market validée (lot 6) programmée ; référentiels : GB signalé non validé ; IA : non configurée → aucune action côté Company / salarié |
| Permissions / cross-tenant | 403 / 404 à chaque étape testée (justificatif, valideur, API autre société, révocation) |
| UX | téléphone clair / sombre (notes de frais, annonces), 0 débordement, 0 erreur JS |

## 4. Corrections du lot 7

1. **Justificatifs de notes de frais** par la chaîne antivirus existante (ADR-796.1) — indisponibles et annoncés sans moteur.
2. **Ciblage des annonces** service / poste dans l'écran ; la cible doit appartenir à la société (avant : identifiant non vérifié → publication à personne).
3. **Reporting** depuis les lignes de jour (répartition réelle entre mois) + HS identifiées, retards, présences, période 3-24 mois, sources affichées.
4. **Fichier de variables de paie** : `frais` écrit avec le séparateur décimal du modèle (avant `23.50` à côté de `11,92`) ; compatible avec les modèles déjà enregistrés.
5. Messages de validation de fichier traduits en français (`mimetypes`, `mimes`, `file`, `max.file`, `uploaded`, `image`).
6. **Markets non validés** signalés dans Platform (GB).

## 5. Bilan Workforce 6.0 (lots 0 → 7)

**Opérationnel (code + recette clone)** : fiche salarié à source unique, contrats / avenants / signature interne, planning (semaine, jour, postes, mois, couverture, conflits, sureffectif), pointage A/B/C avec plusieurs périodes par jour, nuits et changement d'heure, politiques héritées et datées, QR de site, géolocalisation proportionnée, congés (demande, aperçu serveur, validation, registre, ajustements audités, solde utilisable), demandes & validations unifiées avec notifications motivées, feuilles de temps, notes de frais avec justificatif (si antivirus), annonces ciblées avec accusé technique, reporting RH canonique, variables de paie et export fichier, API v1 / webhooks / connecteur universel, assistant IA gouverné (désactivé par défaut), gouvernance Platform (quatre yeux, référentiels, intégrations, notifications), portail salarié mobile installable.

**Partiel** : absences du reporting par mois de début ; référentiels non-FR ; reports de congés (paramètres présents, non appliqués — arbitrage) ; webhooks vers Internet (prouvés en simulation).

**Non livré** : OCR des bulletins, recommandé qualifié, SMS / WhatsApp, push et hors connexion, SFTP / OAuth / SSO, connecteurs nommés, génération de planning par IA, ciblage par site, édition des référentiels codés.

**Dépendances externes** : moteur antivirus (ClamAV) sur les serveurs ; prestataire de signature qualifié ; prestataire de recommandé qualifié ; accès partenaires ADP / Silae / PayFit ; fournisseur IA (clé et budget) ; prestataires SMS / WhatsApp.

## 6. Migrations et synchronisations nécessaires (aucune appliquée sur `leezr`)

`leezr` (lecture) : **2 migrations en attente** — `2026_12_28_000001_create_market_rule_proposals_table`, `2026_12_29_000001_add_receipt_to_workforce_expenses` (additives) ; **`system:sync`** requis (droits `view_markets`, `publish_market_rules`, `view_workforce_referentials`, `view_integrations`, sujet `workforce.request_decided`) ; contrôle `notifications:check-topics` (échoue aujourd'hui sur `workforce.request_decided`, attendu). DEV / PROD : mêmes étapes dans `deploy_release.sh` (migrate → system:sync → check-topics).

## 7. Risques

- **Métier** : reports de congés non appliqués (risque de soldes surévalués au-delà de l'échéance légale) ; absences du reporting par mois de début ; GB ouvert à l'inscription sans règles validées.
- **Juridique** : aucune conformité paie / DSN revendiquée ; accusé technique ≠ preuve de notification ; signature interne ≠ signature qualifiée ; géolocalisation à paramétrer par la société (justification) ; GB.
- **Technique** : antivirus absent → justificatifs indisponibles ; commit local volumineux non poussé (lots 3 → 7) ; `leezr.test` en retard de 2 migrations ; clone de recette enrichi de données de recette (jamais `leezr`).

## 8. Conditions

- **Recette DEV** : GO distinct ; push de la branche ; déploiement DEV par `deploy_release.sh` (sauvegarde, migrate, system:sync, check-topics) ; installer ClamAV ou accepter « justificatifs indisponibles » ; rejouer la recette transverse sur DEV avec comptes de recette DEV ; décider GB (désactiver pour Workforce ou valider ses règles).
- **PROD** : recette DEV validée ; arbitrage des reports de congés ; antivirus réel ; prestataires externes seulement après contrat et validation juridique ; décision OP-2bis et prérequis Release Readiness (ADR-851/852) toujours ouverts ; sauvegarde vérifiée ; aucune expiration automatique sans arbitrage.

## 9. Verdicts

| Question | Verdict |
|---|---|
| Consolidation Git (commit local des lots 0 → 7) | **GO** — suites vertes (voir ADR-898) |
| Déploiement DEV | **GO conditionnel** — sur GO explicite, migrations + `system:sync` par le script, antivirus ou « justificatifs indisponibles » assumé, décision GB |
| Production | **NO-GO** — arbitrage des reports, antivirus réel, recette DEV complète, prestataires externes absents, prérequis Release Readiness ouverts |

Workforce 6.0 **n'est pas déclaré entièrement terminé** : les éléments partiels et non livrés ci-dessus restent ouverts.

## 10. Résultats de tests (exacts)

- **PHP complet** : 5 049 réussis, **0 échec**, 13 ignorés. Nouveaux : `Adr898Lot7Test` (4). Attendus mis à jour volontairement : `Adr871PublicApiTest` (`0,00` au lieu de `0.00`), `Adr873ExtensionsTest` (une feuille de temps a ses lignes de jour).
- **JS** (`pnpm test:js`) : 70 / 70.
- **E2E (clone)** : libre-service M7, portail, pointage, congés (workflow, registre), isolation deux sociétés, droits, ux4, premier jour A→Z, navigation Platform, recettes audit 842 — **24 réussis, 11 ignorés, 0 échec**. Ignorés : 10 tests des recettes « audit 842 » qui exigent un fichier de mots de passe d'audit dédié (`AUDIT_PASSWORD_FILE`, non utilisé : comptes d'audit / Platform) et 1 test Platform sans compte Platform local.
- **Build** : vert. **Console / réseau** : 0 erreur JS, 0 réponse 5xx sur les parcours ; les 4xx observés sont les refus attendus.
- **Captures** : `captures/lot7/` ; captures de référence suivies inchangées.
- **Migrations** : 2 en attente sur `leezr` (lecture `migrate:status`), appliquées au clone seulement.
