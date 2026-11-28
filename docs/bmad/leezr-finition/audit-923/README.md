# Audit 923 — Configuration automatique des JobDomains : diagnostic et plan de refonte

Audit en lecture seule (aucun code produit modifié). Preuves : clone `leezr_clone_adr921` (4 conventions alimentées depuis
les textes officiels KALI : 16, 2216, 1090, 2683), annuaire officiel interrogé par code NAF, base `leezr` lue sans écriture.

## 0. Verdict

Le JobDomain n'est pas encore une « configuration métier complète » : c'est un **assemblage de moteurs justes mais
alimentés par un référentiel quasi vide** et présenté par **trop d'écrans qui se recouvrent**.

| Constat | Preuve |
|---|---|
| Aucune règle pays validée | les 37 règles FR (temps de travail, congés, cotisations…) sont toutes « à revoir » → rien n'est garanti au niveau de la loi |
| Règles pays absentes | pas de barème d'heures supplémentaires, d'heures complémentaires, de nuit, de dimanche, de jours fériés, de contingent, de repos compensateur, de moyenne 44 h / 12 sem., de jours travaillés max |
| Extraction conventionnelle très partielle | 7 motifs reconnus ; 1090 : 13 dispositions pour 3 453 articles ; 2216 : 5 pour 1 007 ; 2683 : 5 pour 159 ; aucune catégorie hors IDCC 16 |
| Majorations nuit / dimanche / férié | le moteur de décompte les **mesure** et sait les **valoriser**, mais aucune source ne les fournit (ni pays, ni extraction) |
| « Appliqué » trompeur | 7 paramètres « appliqués » pour toute convention sont des **valeurs par défaut du logiciel** (pause fractionnable, etc.), pas des règles juridiques |
| 25 % codé en dur | `CreateContractUseCase` / `ContractController` : `overtime_rate_bps = 2500` par défaut → la paie historique majore à 25 % sans règle applicable |
| leezr.test | veille, annuaire, synchronisation, textes : **désactivés** ; 2 conventions, 4 dispositions ; Logistique = 1 seul code NAF ; ce qui a été démontré l'a été **sur clone** |
| Écrans | 3 vues + 7 sections + 5 sélecteurs de convention + 3 aperçus « nouvelle société » + 2 listes « origine des règles » côté société |

## 1. Inventaire des paramètres

Légende : ✅ fait · 🟡 partiel / non validé · ❌ absent. Colonnes : **Src** source juridique dans le référentiel (pays / convention) ·
**Ctx** applicabilité (catégorie, sous-secteur, territoire, date) · **Ext** extraction conventionnelle · **Pre** presets ·
**Hér** héritage Company · **Ctl** contrôle module · **MàJ** mise à jour auto à la date · **Perso** personnalisation bornée.

### Temps de travail
| Paramètre | Src | Ctx | Ext | Pre | Hér | Ctl | MàJ | Perso | Correction / critère |
|---|---|---|---|---|---|---|---|---|---|
| Durée légale / de référence | 🟡 pays à revoir | ✅ | ❌ | – | ✅ dyn. | ✅ seuil HS (C4) | ✅ | ✅ | valider la règle pays ; extraire « durée … heures » ; critère : seuil HS d'une semaine type = valeur validée |
| Max. quotidien / hebdo (10 / 48) | 🟡 | ✅ | ❌ | – | ✅ | ✅ planning, pointage | ✅ | ✅ plafond légal | idem |
| Moyenne 44 h / 12 sem. | ❌ pays | – | ❌ | – | – | moteur prêt (PlanningCompliance) mais **sans valeur** | – | – | ajouter la règle pays ; critère : alerte planning sur 12 sem. |
| Repos quotidien / hebdo (11 h / 35 h) | 🟡 | ✅ | 🟡 (16, 2216, 2683, 1090 – non validées) | – | ✅ | ✅ validateur créneaux | ✅ (prouvé ADR-922) | ✅ plancher | valider ; critère : refus d'un créneau à 10 h 30 de repos |
| Pause (20 min / 6 h) | 🟡 | ✅ | ❌ (convention) | – | ✅ | ✅ | ✅ | ✅ | extraire les pauses conventionnelles |
| Jours travaillés max / consécutifs | ❌ pays | – | ❌ | – | – | moteur prêt sans valeur | – | – | ajouter règles pays |
| Amplitude journalière | ❌ | – | ❌ | – | – | ❌ (pas dans le moteur) | – | – | ajouter au catalogue du moteur + contrôle validateur |
| Temps partiel (24 h min, coupures) | ❌ | – | ❌ | – | – | ❌ | – | – | règles pays + contrôle contrat |
| Forfait jours (218 j, repos) / forfait heures | ❌ plafonds | – | ❌ | – | volume saisi au contrat | 🟡 décompte jours / compteur Lot 4 | – | – | règle pays « plafond forfait » + contrôle contrat |
| Dimanche (repos dominical, dérogations) | ❌ | – | ❌ | – | – | minutes mesurées seulement | – | – | règle pays + contrôle planning (avertissement) |
| Jours fériés (chômés, 1er mai) | 🟡 calendrier territorial (données) | ✅ territoire | ❌ | – | – | « signalé » au planning | – | – | règles « chômé / payé » par territoire |

### Heures supplémentaires et complémentaires
| Paramètre | Src | Ctx | Ext | Pre | Hér | Ctl | MàJ | Perso | Correction / critère |
|---|---|---|---|---|---|---|---|---|---|
| Barème 125 % / 150 % | ❌ pays ; 🟡 conv. 16 (motif unique, non validée) | ✅ | 🟡 | – | ✅ dyn. | ✅ paie **uniquement en décompte C4** | ✅ | ❌ | règle pays validée + extraction des barèmes ; **supprimer le 25 % codé en dur** ; critère : sans règle validée, HS « non valorisées », jamais 25 % implicite |
| Seuil propre à la convention (équivalences transport 39/43 h…) | ❌ | – | ❌ | – | – | ❌ | – | – | nouvelle disposition « durée d'équivalence » lue par le seuil C4 |
| Heures complémentaires (10 % / 25 %) | ❌ | – | ❌ | – | – | moteur prêt (C4) sans valeur | – | – | règle pays |
| Contingent annuel, contrepartie en repos | ❌ | – | ❌ | – | – | ❌ | – | – | compteur annuel dans le moteur de décompte + règle |
| Cumul nuit / dimanche / férié | ❌ | – | ❌ | – | – | majorations séparées, règle de cumul absente | – | – | règle de cumul explicite (donnée) |

### Travail de nuit
| Paramètre | Src | Ctx | Ext | Pre | Hér | Ctl | MàJ | Perso | Correction / critère |
|---|---|---|---|---|---|---|---|---|---|
| Plage de nuit (21 h–6 h ou conv.) | ❌ pays, ❌ conv. | – | ❌ | – | réglage société seulement | 🟡 minutes de nuit au pointage, indicateur au planning | – | ✅ | règle pays + extraction ; critère : minutes de nuit calculées sans réglage société |
| Statut de travailleur de nuit | ❌ | – | ❌ | – | – | ❌ | – | – | règle + calcul sur période |
| Limites (8 h / 40 h sur 12 sem.) | ❌ | – | ❌ | – | – | ❌ | – | – | règles + contrôle planning |
| Majoration / repos de nuit | ❌ | – | ❌ | – | – | moteur prêt (`night_work_premium`) sans valeur | – | – | règle + extraction |

### Ressources humaines
| Paramètre | Src | Ctx | Ext | Pre | Hér | Ctl | MàJ | Perso | Correction / critère |
|---|---|---|---|---|---|---|---|---|---|
| Congés payés + méthode (ouvrables / ouvrés) | 🟡 pays (libellé d'unité incohérent) | – | 🟡 | type copié | copie | acquisition = type (copie) | ❌ | ✅ | **unités normalisées** (ouvrables vs ouvrés) dans les deux référentiels ; acquisition lue à la date |
| Absences conventionnelles | ✅ conv. 16 | ✅ cat./ancienneté | 🟡 | types créés | ✅ | ✅ demande d'absence (ADR-922) | ✅ | ✅ | étendre l'extraction (1090, 2683 trouvées, non validées) |
| Classification / coefficients | ✅ 16 seulement | ✅ | 🟡 (16) | fonctions | ✅ | 🟡 coefficient **texte libre** au contrat | ✅ | ✅ | coefficient choisi dans la grille de la convention |
| Salaires minimaux | ✅ 16 | ✅ | 🟡 (16) | – | ✅ | ✅ création de contrat (pas les avenants) | ✅ | ❌ | contrôle aux avenants de rémunération + paie |
| SMIC | 🟡 pays | – | – | – | – | paie (RGDU) | – | – | contrôle contrat / paie |
| Période d'essai | ❌ pays ; ✅ conv. | ✅ | 🟡 | – | ✅ | ✅ contrat (ADR-922) | ✅ | ✅ | maximum légal pays |
| Préavis | ❌ pays ; 🟡 conv. | ✅ | 🟡 | – | ✅ | ❌ information seulement | – | – | contrôle à la fin de collaboration |
| Ancienneté, primes | 🟡 (3248 non validée) | – | ❌ | – | – | ❌ | – | – | GO paie |
| Mutuelle / prévoyance | 🟡 | – | ❌ | – | – | ❌ | – | – | GO paie |
| Indemnités (repas, déplacement transport) | ❌ | – | ❌ | – | – | ❌ | – | – | dispositions + préparation de paie |
| Documents obligatoires (DPAE, registre, DUERP, visites) | ❌ comme règles | – | – | catalogue documents | ✅ | 🟡 exigences par poste | – | – | lier chaque document à sa règle |

## 2. Cartographie NAF → conventions → configuration (annuaire officiel, 75 entreprises par code)

| NAF | Conventions déclarées (part) | Lecture |
|---|---|---|
| 49.41A Fret interurbain | 16 : 97 % · 1090 : 3 % | non ambigu |
| 49.41B Fret de proximité | 16 : 92 % · 7002 : 3 % · 2216 : 1 % | non ambigu |
| 49.42Z Déménagement | 16 : 100 % | non ambigu (sous-secteur « déménagement » de la 16) — **absent du métier** |
| 52.10B Entreposage | 16 : 63 % · 2216 : 7 % · 1388 : 5 % · 3013 : 3 % · 44 : 3 % (11 % sans IDCC) | **ambigu** : l'entrepôt suit souvent la convention du donneur d'ordre |
| 52.29A Messagerie | 16 : 97 % | non ambigu |
| 52.29B Affrètement | 16 : 93 % · 1980 : 3 % · 275 : 3 % | non ambigu |
| 52.24B Manutention | 16 : 73 % · 1090 : 5 % · 538 : 4 % · 3248 : 3 % | ambigu (manutention portuaire 538) |
| 53.20Z Autres courriers | 16 : 56 % · 2683 : 11 % · 3127 : 7 % · 1501 : 5 % | **ambigu** (portage de presse, services à la personne) |
| 52.21Z Services auxiliaires terrestres | 1090 : 71 % · 2583 : 11 % · 16 : 4 % | **hors 16** — à ne pas proposer comme « Logistique / 16 » |

Ce qu'une Company recevrait (moteur actuel, clone) : 16 ouvrier prestations logistiques 22 appliqués / 9 à vérifier ;
16 cadre ou employé 8 / 21 ; 2216, 1090, 2683, 3248 : 7 « appliqués » qui ne sont que des défauts logiciels, le reste à vérifier
ou non prévu. Une Company sans catégorie précisée voit les congés et contrats « non prévus » (les dispositions sont par catégorie).

Règles : la fréquence est un **indice** ; l'applicabilité vient du champ d'application de la convention (texte) et de
l'activité réelle de l'établissement, confirmée par la Company.

## 3. Diagnostic UX

| Écran (Platform) | Sert à | Problème | Décision |
|---|---|---|---|
| Vue d'ensemble | état, KPI, conventions, validation | KPI comptent des défauts comme « appliqués » ; « entretenu automatiquement » possible veille éteinte | fusionner dans l'écran unique « Métier » (en-tête) |
| Configuration automatique | préparation, appliqué, MàJ, aperçu, réglages détaillés | **2 aperçus** (référence ADR-922 + aperçu nouvelle société ADR-918) | un seul aperçu (la configuration de référence) |
| Exceptions | liste | bonne idée, mais séparée de l'objet concerné | badge + tiroir contextuel, chaque exception attachée au paramètre |
| Métier (détail) | identité, vocabulaire, navigation, pays | réglages rares mélangés au quotidien | « Réglages du métier » (tiroir) |
| Modules (détail) | composition / offres | doublon « Appliqué actuellement » | garder ici seulement |
| Conventions (détail) | références, codes NAF, découverte, référentiel juridique | 4 cartes, codes saisis en texte libre, pas de vue par code | **devient le panneau Activités** (NAF → conventions) |
| Champs et documents | champs de création, bibliothèque, exigences | presets techniques | « Réglages du métier » |
| Fonctions | rôles, organisation, classifications | classifications = configuration (doublon avec l'aperçu) | rôles/organisation → réglages ; classifications → aperçu |
| Presets | planning + variantes conditionnelles | formulaire technique (famille / condition) | variantes créées depuis l'aperçu (« pour cette convention, utiliser… ») |
| Démarrage | aperçu nouvelle société, publication, diagnostics | doublon d'aperçu | publication → en-tête ; diagnostics → réglages |
| Catalogue › Presets / Presets d'organisation | bibliothèque | 3e emplacement d'édition des familles | bibliothèque en lecture ; édition depuis le métier |
| Marchés › Règles | règles pays | OK (source unique) | lien depuis chaque paramètre « loi » |

| Écran (Company) | Problème | Décision |
|---|---|---|
| Paramètres RH › Temps de travail | réglages | garder (personnalisation) |
| Convention › « Votre configuration de conformité » + « Vos règles et leur origine » | **deux listes** des mêmes règles | une seule liste : valeur, origine, état, « revenir à la recommandation » |
| Convention › Suivi / À décider | OK | garder, compact |

## 4. Nouvelle interface (un seul écran « Métier »)

Parcours : **Logistique → activité NAF → convention → catégorie (→ sous-secteur / territoire)** = la fiche complète que
recevra une Company, immédiatement ; « Comparer » ajoute une 2ᵉ convention en colonne.

```
┌ Logistique ─────────────────────── ● Prêt à 72 % · veille : éteinte (!) · 3 exceptions ▸ ┐
│ ACTIVITÉS (NAF)        │ CONFIGURATION FOURNIE AUX COMPANIES                                │
│ ▸ 49.41A Fret interurb.│ [IDCC 16 Transports ▾] [Ouvriers ▾] [Prestations log. ▾] [Comparer]│
│   49.41B Fret proximité│ ┌ Temps de travail ─────────────── 8 validés · 3 à vérifier ┐     │
│   49.42Z Déménagement  │ │ Repos quotidien      11 h   Loi (à vérifier)   Planning    │     │
│   52.10B Entreposage ⚠ │ │ Pause                30 min Convention ✓       Pointage    │     │
│   …                    │ ├ Heures supplémentaires ───────────────────────────────────┤     │
│ CONVENTIONS (52.10B)   │ │ 36ᵉ→43ᵉ h +25 %  44ᵉ+ +50 %  Convention (à vérifier)  Paie │     │
│  16  63 % déclarées    │ ├ Nuit · Congés · Contrats · Rémunération · Classification ┤     │
│  2216 7 %  ⚠ ambigu    │ └ chaque ligne ▸ texte source · valider (relecteur) · exception ┘│
│  + critères du texte   │ Défauts logiciels affichés à part (« réglage Leezr », non juridique)│
└────────────────────────┴───────────────────────────────────────────────────────────────────┘
   ⚙ Réglages du métier (tiroir) : identité · modules & offres · champs/documents · rôles · modèles
```
Critères : 1 écran, 0 onglet obligatoire ; tout paramètre a une seule ligne, une seule origine, un seul endroit d'édition ;
un relecteur valide depuis la ligne ; aucun libellé « automatique » si la veille n'a pas tourné depuis 48 h.

## 5. Architecture cible (presets et héritage)

- **Configuration de référence = calculée**, jamais stockée : règles pays validées → dispositions conventionnelles
  validées (population, sous-secteur, territoire, date) → défauts du logiciel (étiquetés « réglage Leezr »).
- **Presets = structure seulement** (rôles, organisation, champs / documents, modèles de planning, modules). Aucune
  valeur juridique dans un preset ; variantes conditionnelles seulement pour de la structure.
- **Activités** : `jobdomain.activity_codes` + répartition par code conservée (aujourd'hui seule la part ≥ 10 % d'une convention est gardée, sans vue par code).
- **Company** : hérite dynamiquement ; personnalisation = ligne explicite (`CompanyPolicy` / provenance) ; copies structurelles seulement (fonctions, types d'absence).
- **Automatisation** : la veille est **la seule** source de mise à jour ; son état (activée, dernière exécution, échec) conditionne tout libellé « automatique ».

## 6. Plan de réalisation ordonné

| # | Lot | Correction | Critère de validation |
|---|---|---|---|
| 1 | Vérité de l'état | statuts : « validé » / « à vérifier » / « réglage Leezr » ; supprimer le 25 % implicite ; « automatique » seulement si veille active < 48 h | sans règle validée, aucune HS valorisée ; leezr.test affiche « veille éteinte » |
| 2 | Référentiel pays complet (données) | ajouter les règles pays manquantes (HS, complémentaires, nuit, dimanche, fériés, contingent, COR, 44 h/12 sem., amplitude, temps partiel, forfaits, essai, préavis légal) + revue juridique | 100 % des paramètres du §1 ont une règle pays (validée ou à revoir) |
| 3 | Unités et clés normalisées | ouvrables / ouvrés, `overtime_premium` ↔ `overtime_scale`, classification ↔ coefficient du contrat | congés payés conventionnels appliqués sans conversion implicite |
| 4 | Extraction élargie | extracteurs par famille (temps, pauses, nuit, dimanche, HS, équivalences, catégories) + assistance IA déjà prévue (validation humaine) ; corriger catalogue (`short_name` trop long, référence officielle non complétée) | sur 16 / 2216 / 1090 / 2683 : ≥ 80 % des familles du §1 trouvées ou déclarées « absentes du texte » |
| 5 | Branchement des contrôles manquants | amplitude, nuit, dimanche, contingent, préavis, salaire aux avenants, temps partiel, forfaits — dans les moteurs existants | un test métier par contrôle |
| 6 | Activités NAF | répartition par code conservée, cas ambigus marqués, codes manquants proposés (49.42Z…), 52.21Z exclu de « 16 » | carte du §2 reproduite automatiquement |
| 7 | Écran unique « Métier » | wireframe §4, comparaison, validation en ligne, réglages en tiroir ; suppression des 7 sections et des doublons | parcours Logistique → NAF → convention → catégorie en 1 écran |
| 8 | Company | une seule liste « configuration » (fusion des deux) | aucune règle listée deux fois |
| 9 | Exploitation | veille récurrente + propagation sur DEV puis PROD (GO), supervision | « automatique » affiché sur DEV avec dernière exécution < 24 h |
