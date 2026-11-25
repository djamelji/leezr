# C0 — Dossier d'arbitrage (D01–D54) · PROPOSÉ, aucun développement

> Préparation de C0 après CU (`0bf3d5c7`). Rien n'est codé, migré ni activé. Les six couches de l'ADR-907 (doc 13)
> sont conservées : **1 Noyau** (mécanique, aucune valeur) · **2 Market** (loi datée) · **3 Conventions & accords** ·
> **4 JobDomain** (suggère) · **5 Company** (choisit dans les bornes) · **6 Collaborateur** (contrat, régime, exceptions
> favorables). Aucune valeur réglementaire ni convention n'est proposée ici comme « validée » : une valeur de droit
> français citée est un **point à valider**, pas une donnée à saisir.
>
> Colonnes : **Pb** problème réel · **Reco** recommandation · **Pf** configurable par Platform · **Co** ce que la Company
> peut légalement personnaliser · **Ct** contrat / salarié · **J** validation juridique requise · **Impact** sur
> l'existant ([C] = vérifié dans le code ou en base).

## 0. Lecture en une minute
1. **C1 n'a besoin d'aucune valeur juridique validée.** C1 construit le moteur (définitions, versions datées,
   statuts, modes, revue). Il lui faut **7 décisions produit** (niveau A ci-dessous) et le **nom d'un relecteur
   juridique** (Q1). Les valeurs restent `to_complete` et sont signalées, jamais appliquées comme légales.
2. **La validation juridique bloque C4, C5 et C7**, pas C1 ni C3. On peut donc lancer C1 (+ C3) pendant que le
   catalogue FR est relu.
3. **Trois constats faits pendant la préparation** (à intégrer à C1 / C3) :
   - les résolveurs de règles appliquent une règle de convention **sans vérifier `verified_at`** [C]
     (`WorkforceRuleResolver::readConvention`, `PayrollRuleResolver`) ; en base `leezr` seule la convention de test
     9999 est rattachée (société 5) ; la Métallurgie 3248 est présente, **non vérifiée**, rattachée à personne ;
   - un Market n'a **qu'un fuseau** et les fériés n'ont qu'une portée `national` [C] (33 lignes) ;
   - le **jour d'un pointage** et le contrôle des règles de créneau sont calculés dans le fuseau du **Market**, pas du
     lieu [C] (`ShiftTime::companyZone`, 12 consommateurs dont `ClockInUseCase`, `ShiftRuleValidator`,
     `GenerateTimesheetUseCase`) ; il existe déjà un lieu à Casablanca dans une société FR (9 créneaux) → voir §8.

## 1. Décisions regroupées par dépendance
| Niveau | Débloque | Décisions | Nature |
|---|---|---|---|
| **A — fondations** | C1 | D46, D39, D25, D44, D36, D47 ✔, D50, **D51–D54** | produit ; seule D46 demande un avis juridique sur le principe |
| **B — produit opérationnel** | C2, C3 | D01, D02 (volet produit), D06, D07, D08, D12, D13, D14, D15, D16 ✔, D17, D40, D41, D42, D43, D10, D11 | produit ; D10/D11/D13/D15/D17 encadrées « aucun effet sans règle validée » |
| **C — droit FR supplétif** | C4, C5, C6 | D03, D09, D18, D19, D20, D21, D22, D23, D24, D26, D27, D28, D29, D30, D31, D33, D34, D35, D37, D38, D45 | **juridique** : relecture du catalogue FR (doc 05) |
| **D — conventions** | C7 | D04, D05, D32 | juridique + choix commercial |
| **Hors lot** | — | D49 | reste « non configuré » |
✔ = déjà tranché (D16 en P0, D47 par CU).

---

## 2. Universalité
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D47 ✔ | une donnée absente devenait française | **tranché par CU** : Market de la société → Market déclaré par défaut → refus explicite | déclare le Market par défaut | — | — | non | fait (`CompanyMarket`) |
| D48 | qui active une extension métier (transport, etc.) | module activé par la Company, **suggéré** par le JobDomain ; version + tests de contrat obligatoires ; aucune valeur embarquée | publie l'extension et ses définitions | active / désactive | — | non | aucune extension n'existe ; DSN = 1re candidate (audit CU) |
| D49 | GB actif sans règle | rester **non configuré** jusqu'à une demande client | constituer les règles si demande | — | — | oui si constitué | rien (garde `market_not_ready` conservée) |
| D50 | Restauration / Coiffure | créer leurs presets **après C1** (ils s'appuient sur régimes + stratégies) ; existent seulement sur le clone de recette | crée les JobDomains | — | — | non | aucun en `leezr` |
| D51–D54 | Markets à plusieurs fuseaux | voir §8 | | | | | |

## 3. Gouvernance
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D46 | une même règle n'a pas la même force selon le pays | le **mode d'articulation** est porté par la définition **par Market** et fixé par Platform, avec revue juridique de la version | fixe le mode | — | — | **oui** (chaque mode) | les 12 règles FR actuelles [C] n'ont pas de mode : reprises en `public_order` / `floor` à confirmer |
| D39 | aucune preuve de revue juridique | rôle Platform `legal_reviewer` distinct des 2 opérateurs ; preuve (relecteur, date, source) conservée par version | attribue le rôle | — | — | — | circuit « proposition → 2ᵉ opérateur » existant (ADR-897) complété d'un 3ᵉ statut |
| D44 | permissions manquantes | `rules.agreements_manage`, `payroll.period_close` au catalogue RBAC, attribuées aux rôles RH existants **sur décision** (pas d'élargissement automatique) | catalogue | attribution aux rôles | — | non | rôles existants inchangés tant que non attribuées |
| D40 | recours du salarié | demande de révision tracée sur une décision (journée, absence, HS), traitée par la RH | — | délai interne | — | non | aucune voie de recours aujourd'hui |
| D43 | absence du valideur | suppléant **daté** (du / au), journalisé | — | désigne | — | non | aucune suppléance datée identifiée |

## 4. Temps de travail
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D10 | dépasser la durée quotidienne max | dérogation **uniquement** par accord déposé (D25) ; pas de saisie « autorisation de l'inspection » en C1 | définit le thème dérogeable | dépose l'accord | — | oui (thème) | contrôle `daily_hours_max` [C] inchangé |
| D11 | changements de planning tardifs | délai de prévenance = avertissement **seulement** si une règle validée existe ; sinon rien | définition | valeur dans les bornes | — | oui | aucun avertissement aujourd'hui ; aucun ajouté sans règle |
| D12 | sortie temporaire en journée | « interruption » = temps manquant qualifié comme absence partielle (motif, approbation) | catalogue de motifs | motifs internes, payé / non payé selon politique | — | non | nouveau (C3) |
| D13 | minutes avant / après l'horaire | **à valider** par le manager ; jamais d'arrondi défavorable au salarié | interdiction de l'arrondi défavorable (noyau) | tolérance dans les bornes (existante) | — | oui (arrondi) | tolérance déjà lue de `PresenceRules` (ADR-906) ; rien de compté automatiquement |
| D14 | un retard n'a pas de qualification | catalogue : absence partielle typée (défaut), justifié payé, justifié non payé, injustifié | catalogue | choisit « justifié payé » au cas par cas | — | non | incidents P0/P1 existants deviennent la source |
| D41 | pointage sans réseau | file locale horodatée, marquée « hors ligne », validée au retour | — | autorise ou non | — | non (preuve) | absent [C] |
| D42 | valider jour par jour est long | validation en lot des journées **sans écart** | — | active | — | non | validation hebdomadaire existante (`timesheet_approve_team`) conservée |
| D08 | intérimaires | ressources planifiables **hors paie**, comptées dans la couverture | — | — | — | non | absent [C] |

## 5. Contrats
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D01 | catégorie / coefficient libres | grille issue de la convention **confirmée et validée** ; saisie libre marquée « non vérifiée » sinon | grilles par convention | confirme sa convention | classification au contrat | oui (grille) | classification **libre** dans `contract.metadata` + avenant de type `classification` [C] ; aucune grille ; valeurs existantes conservées, marquées « non vérifiée » (jamais réécrites) |
| D02 | forfaits jours / heures | gérer plafond annuel + jours de repos ; suivi de charge = entretien tracé (document) | stratégies `fixed_days` / `fixed_hours` | — | convention de forfait au contrat | oui (plafond, conditions) | `WORK_MODELS` = horaire, forfait_jours, forfait_heures [C] ; aucun plafond calculé |
| D03 | temps partiel | bornes et majorations HC = droit supplétif **à valider** ; rien de calculé avant | règles du Market | — | durée contractuelle, répartition | **oui** | HC non calculées [C] |
| D06 | changement de régime en cours de semaine | décompte par sous-période avec seuil proratisé, **signalé** | stratégie | — | avenant daté | oui (prorata) | avenants existants (ADR-885) fournissent les dates |
| D07 | établissement ≠ site | **établissement** (entité légale, rattaché au contrat) distinct du **lieu de travail** ; porte zone et subdivision (§8) | — | crée ses établissements | établissement au contrat | non | l'établissement n'existe que dans la DSN (niveau société) [C] |
| D09 | indemnité de CP à la sortie | non calculée : **variable transmise** (jours restants) | catalogue de variables | — | — | oui | rien calculé aujourd'hui |

## 6. Absences et congés
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D15 | départ anticipé pour maladie | absences liées (partielle → arrêt) ; carence et indemnités hors Leezr | — | — | — | oui (lien) | aucun calcul ajouté |
| D16 ✔ | absence injustifiée | variable seulement, pas de retenue calculée | — | — | — | — | P0 |
| D17 | absence prolongée sans nouvelles | regroupement + information de la RH ; **aucune** procédure automatique | — | — | — | oui (texte affiché) | incidents existants regroupés |
| D19 | types d'absence légaux | catalogue Market **validé, avec source** ; aucune durée sans source | catalogue par Market | types internes en plus | — | **oui** | catalogue FR encore dans le code (`LeaveTypeSeeder::frenchTypes`) [C] → à sortir en données |
| D20 | mode de décompte des congés | ouvrables / ouvrés, période de référence, acquisition maladie, fractionnement : droit commun **à valider** ; mode affiché | règle Market | choix ouvrés / ouvrables si permis | — | **oui** | règle `time.days_counting` existe [C] |
| D21 | reports / plafonds | aucun report automatique avant décision (fiche 41) | règle | — | — | **oui** | report paramétré mais **inerte** [C] (affiché « arbitrage en attente ») |
| D22 | périodes bloquées | configuration Company, refus motivé | — | **oui** | — | non | nouveau |
| D23 | RTT | acquisition **uniquement** si un accord est déposé | — | dépose l'accord | — | oui | type RTT semé [C] sans acquisition calculée |
| D34 | ponts, fermetures | type « absence collective » avec choix décompte / récupération | — | choisit | — | oui (récupération) | nouveau |

## 7. Conventions et accords
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D04 | quelle convention d'abord | **0016** (transports routiers) **si** un relecteur est nommé (Q1/Q2) ; aucune autre sans demande client | publie convention + versions | confirme / aucune | convention du contrat si différente | **oui** | modèle `convention_collectives` existe [C] (3248 non vérifiée, 9999 test) ; **C1 : filtrer `verified_at`** |
| D05 | personnel roulant | hors C1–C6 ; afficher « régime roulant : règles non validées » | extension `transport.driving` (C7) | — | régime au contrat | **oui** | rien |
| D25 | accords d'entreprise | la RH **dépose** le document ; Leezr n'active que les thèmes que la définition autorise (mode) | thèmes ouverts par définition | dépose, date, périmètre | — | oui (thèmes) | aucun dépôt aujourd'hui |
| D32 | travail du dimanche (logistique / transport) | signalement seulement | — | — | — | **oui** | dimanche mesuré (P1), non valorisé |
| D36 | changement de convention | date d'effet + note ; **aucun** calcul de maintien d'avantages | — | déclare | — | oui | `effective_from` existe sur la convention [C] |

## 8. Markets à plusieurs fuseaux (nouvelles décisions D51–D54)
Cas réels : un même Market couvre plusieurs fuseaux (France et territoires d'outre-mer, Espagne et Canaries,
Portugal et Açores, États-Unis, Canada, Australie) et parfois des **règles locales** (ex. fériés propres à certains
départements ou territoires, à sourcer). Données actuelles : `markets.timezone` unique, fériés `scope = national`
uniquement, `workforce_work_locations.timezone` existe, créneaux avec fuseau (ADR-893) [C].
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D51 | dans quel fuseau tombe le **jour** d'un fait | fuseau du **lieu** du fait ; sinon de l'**établissement** du contrat (D07) ; sinon fuseau par défaut du Market ; jamais celui de l'appareil (enregistré seulement) | — | fuseau de chaque lieu / établissement | établissement au contrat | non | **12 consommateurs** de `companyZone` [C] à passer au fuseau du lieu en **C3** (journée canonique) ; un pointage entre 23 h et minuit sur un lieu à Casablanca peut aujourd'hui être rattaché à la mauvaise journée |
| D52 | un Market = un fuseau | Market = fuseau **par défaut** + liste de **fuseaux admis** ; un lieu hors liste = avertissement explicite | liste par Market | choisit parmi la liste | — | non | colonne unique aujourd'hui ; ajout additif (migration en C1) |
| D53 | règles et fériés locaux | **subdivisions** de Market (données) ; fériés et versions de règles peuvent porter une subdivision ; lieu / établissement rattaché à une subdivision | subdivisions, fériés, portée | rattache ses lieux | — | **oui** (chaque férié / règle locale, avec source) | portée `national` seule [C] ; rien de local inventé |
| D54 | bornes de période entre fuseaux | bornes (semaine, nuit, dimanche, férié) évaluées **à l'heure locale** du lieu ; période de décompte ancrée sur le fuseau de l'**établissement** ; durées toujours en temps réel (changement d'heure : nuit du 24→25 oct. = 9 h, prouvé en CU) | — | — | — | oui (ancrage de la période) | nuit déjà résolue jour par jour (ADR-906) ; semaine réglementaire déjà donnée Market (CU) |

## 9. Calculs (C4–C6) — niveau C, bloqués par la relecture juridique
| ID | Pb | Reco | Pf | Co | Ct | J | Impact |
|---|---|---|---|---|---|---|---|
| D24 | HS calculées par jour à taux unique [C] | décompte **de période** + barème par tranches du Market, après validation | barème daté | — | taux contractuel **plus favorable** seulement | **oui** | seuil 8 h, taux unique (`ComputePayrollUseCase`) et 25 % par défaut au contrat [C] **remplacés** en C4 |
| D26 | contingent / repos obligatoire | compteur **informatif** tant que non validé | règle | — | — | **oui** | absent |
| D27 | repos compensateur de remplacement | uniquement avec accord ou décision documentée | thème | dépose | — | oui | absent |
| D28 | ce qui compte pour les HS | travail effectif seul, sauf accord | règle | accord | — | **oui** | aucune assimilation aujourd'hui |
| D29 | HS non demandées | heures affichées ; acceptation / refus tracé ; **jamais supprimées** | — | décide | — | oui (effets) | heures accomplies déjà affichées |
| D30 | aménagement pluri-hebdomadaire | uniquement avec accord déposé (stratégie `averaging`) | stratégie | accord | — | **oui** | absent |
| D31 | nuit | plage + statut travailleur de nuit **informatif** tant que non validé | règle | — | — | **oui** | heures de nuit **mesurées** (ADR-906), non valorisées |
| D18 | fériés (hors 1er mai) | aucune valorisation avant validation ; mesure seule | calendrier + règle | — | — | **oui** | fériés mesurés (P1), calendrier `market_public_holidays` [C] |
| D33 | cumul de majorations | **aucun** cumul calculé sans règle | règle | — | — | **oui** | aucun |
| D45 | bascule du nouveau calcul | par Company et par période, **après simulation comparée** validée par la RH ; périodes validées intactes | — | décide la date | — | non | paies passées jamais recalculées |
| D35 | régularisations après clôture | proposées, validées par la RH, datées sur la période suivante | — | valide | — | non | `RegularizationCalculator` existe [C] |
| D37 | variables de paie | catalogue Leezr + correspondances par logiciel (connecteur) | catalogue | correspondances | — | non | DSN branchée sur le calcul direct (audit CU) |
| D38 | coût estimé (sureffectif, HS) | affiché, marqué « estimation » | — | masquer | — | non | sureffectif confirmé (ADR-906) sans coût |

---

## 10. Questions auxquelles vous devez répondre
Une réponse « OK » à une question valide la recommandation proposée.
| # | Question | Recommandation | Débloque |
|---|---|---|---|
| **Q1** | Qui relit juridiquement (personne ou cabinet nommé) ? Sans relecteur, aucune valeur ne peut passer `validated`. | nommer un relecteur externe ; le rôle `legal_reviewer` (D39) trace sa revue | C4, C5, C7 |
| **Q2** | La convention 0016 est-elle bien la première (D04) ? | oui, si Q1 ; aucune autre sans demande client | C7 |
| **Q3** | Que deviennent les **12 règles FR déjà en vigueur** pendant la relecture ? | statut « en vigueur — reprise, à revoir » : **appliquées comme aujourd'hui** (aucune régression) et signalées ; une valeur jugée fausse est corrigée par une nouvelle version datée | C1 |
| **Q4** | Leezr reste-t-il **pré-paie** (variables transmises, aucune indemnité ni maintien calculé : D09, D15, D36, D37) ? | oui | C6 |
| **Q5** | Fuseaux : retenez-vous l'**établissement** comme ancrage (D07 + D51–D54) ? | oui ; fériés locaux uniquement avec source (D53) | C1 (données), C3 |
| **Q6** | Bascule du calcul HS (D45) : par Company après simulation comparée ? | oui, aucune bascule globale | C4 |
| **Q7** | Les estimations de coût (D38) doivent-elles être visibles des managers, ou de la RH seulement ? | RH et propriétaire seulement | C6 |
| **Q8** | Royaume-Uni (D49) : rester non configuré ? | oui | — |

## 11. Ce que C1 contiendra si GO (pour mémoire, non lancé)
Définitions et versions de règles (mode par Market, champ d'application, statut, source, revue) ; conventions et
accords (dépôt, `verified_at` **obligatoire** pour appliquer) ; subdivisions et fuseaux admis du Market ;
établissement ; « Mes règles » en lecture. Migrations additives ; règles existantes reprises sans changer leurs effets.
C3 (journée canonique, fuseau du lieu) peut démarrer en parallèle. **C1 et C3 ne sont pas commencés.**
