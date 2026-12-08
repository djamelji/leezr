# ADR-953 — Accueil Company jugé après plusieurs jours d'activité simulée (2026-12-08)

> **Audit seulement, aucune implémentation.** Mission convenue avec ChatGPT (consultant) après la mise en PROD d'ADR-952 :
> « Quand un dirigeant ouvre Leezr le matin, comprend-il ce qui se passe, quelles décisions prendre, quoi faire ? »
> Cinq axes : actions urgentes, cohérence des données, permissions, pertinence métier, valeur quotidienne.

## 0. Méthode

- **Clone isolé et marqué** `leezr_recipe_cockpit953` (`scripts/recipe/make-clone.sh`, source `leezr_recipe_activation950`, dump SHA-256 `5191dfa5…`), migré à `d44a591e`, servi par `scripts/audit842-serve.sh` sur 127.0.0.1:8953 avec **l'horloge de recette** (`RecipeClock`) fixée au **mercredi 9 décembre 2026, 09:20 Europe/Paris**. Aucune écriture sur DEV ni PROD.
- **Société** « Recette Activation Transport » (Logistique, Starter + RH & Effectifs + Planning). Préparation par les services existants : option Congés activée (`ModuleActivationEngine::enable`), organisation recommandée du métier appliquée (`OrganizationPresetService::apply` : 3 services, 5 postes), rôle « Responsable d'exploitation » créé depuis le preset du JobDomain (+ droits RH opérationnels qu'un propriétaire cocherait : présence, planning, congés, feuilles de temps).
- **Activité simulée** (5 jours ouvrés du 02/12 au 08/12 + aujourd'hui) : 11 salariés (9 sans compte, Claire Morel = responsable d'exploitation avec compte), créneaux publiés, pointages réels, et les situations demandées :

| Situation | Donnée créée |
|---|---|
| Chauffeur absent ce matin | Lucas : créneau 07:00–15:00, aucun pointage à 09:20 |
| Arrivée en retard | Sophie : créneau 06:00, pointée 06:25 |
| Congé journée entière | Hugo : congés payés approuvés 08→11/12 (non planifié) |
| **Absence partielle** | Léa : absence approuvée 07:00–09:00 (rendez-vous médical), pointée 09:05 |
| Congés en attente | Marc 21→24/12 ; Amina RTT le 18/12 |
| Oubli de sortie | Nina : entrée 08/12 07:00, pas de sortie |
| Heures sup. non prévues | Marc : 04/12 sorti à 18:30 (+3 h 30) |
| Absence injustifiée passée | Julien : lundi 07/12, ni pointage ni absence |
| Fin de CDD / fin d'essai | Thomas : CDD jusqu'au 18/12 ; Amina : essai jusqu'au 15/12 |
| Document expiré / qui expire | Julien (chauffeur poids lourd) : permis expiré le 05/12 ; Amina : pièce d'identité au 20/12 |
| Feuilles de temps soumises | Karim, Thomas : semaine 30/11–06/12 |
| Expéditions du jour | 8 : 3 livrées, 2 en transit (dont 1 en retard), 3 planifiées, aucune affectée |

- Deux profils rejoués dans le navigateur : **propriétaire** (Camille) et **responsable d'exploitation** (Claire). Chiffres recoupés avec la base et avec les réponses API lues côté serveur (mêmes endpoints, même horloge). Captures dans `docs/bmad/cockpit-953/`.
- **Limites de recette** (non retenues comme constats) : l'horloge simulée ne s'applique pas au navigateur (bandeau « Mardi 8 décembre », « Bonsoir », « Demain » chez Claire) ; les tâches planifiées ne tournent pas sur un clone (détection des incidents lancée à la main : `workforce:detect-presence-incidents --company=106`) ; les soldes de congés n'ont pas été alimentés.

## 1. Ce que montre l'accueil (propriétaire, 09:20)

Bandeau : « 3 livraisons terminées sur 8 prévues aujourd'hui. 1 en retard à surveiller. 5 expéditions à affecter. 9 personnes au travail. » — **À traiter (7 sujets)** : Accès à confirmer 1 · Politiques d'absence à confirmer 6 · Congés 2 · Pointages à corriger 1 · Feuilles de temps 2 · Expéditions en retard 1 · Expéditions à affecter 5 — raccourcis (Préparer le planning, Demander / Déposer un document) — **L'équipe aujourd'hui** : Attendus 10/11 · Présents 9 · En retard 1 · Absents 2 · Pointages à corriger 1 — **Vue d'ensemble** : Taux de conformité « 0 total », À valider 12, Manquants « — », Feuilles à valider 2, Planning de la semaine 51, Conformité par rôle (vide), Congés à approuver 2, Expéditions du jour 8, En transit 2, Heures travaillées 7 j, En retard 1, Chauffeurs actifs 0.

### Cohérence des chiffres (axe B)

| Indicateur | Accueil | Réalité (base) | Verdict |
|---|---|---|---|
| Attendus | 10 sur 11 | 10 créneaux publiés aujourd'hui, 11 actifs | ✅ |
| Présents | 9 | 9 pointages ouverts | ✅ |
| En retard | 1 | Lucas non arrivé (140 min) ; Sophie arrivée à +25 min, comptée présente | ✅ |
| **Absents** | **2** | **1 absent (Hugo)** ; Léa, absente 07:00–09:00, est **présente depuis 09:05** | ❌ comptée présente ET absente : 9 + 2 + 1 = 12 pour 10 attendus |
| Pointages à corriger | 1 | Nina, sortie oubliée le 08/12 | ✅ |
| Planning de la semaine | 51 | 11 × 5 jours − 4 jours de congé de Hugo = 51 | ✅ |
| Heures travaillées 7 j | 286,5 h, puis 295,5 h | Σ pointages 03→09/12 = 295,5 h (après la correction de Nina, faussée de +1 h, voir P0-1) | ✅ calcul, ❌ donnée corrigée |
| Expéditions jour / transit / retard | 8 / 2 / 1 | identiques | ✅ |
| **Chauffeurs actifs** | **0** | 2 expéditions en transit, 8 chauffeurs au planning | ❌ voir P0-3 |
| **Conformité documentaire** | « Aucun document requis configuré » | permis de Julien **expiré** le 05/12 | ❌ voir P0-2 |
| **À valider** | « 12 demande(s) en attente » | 12 = toutes les décisions (dont 6 réglages et 1 accès) ; 3 demandes de document réelles | ❌ libellé faux + doublon de « À traiter » |

## 2. Constats prouvés

Format : situation · observé · problème · impact · correction (réutilisation d'abord) · **clics depuis l'accueil** jusqu'à l'action utile.

### P0 — résultat faux ou risque légal/opérationnel

**P0-1. Corriger un oubli de sortie enregistre une heure de trop (deux en été).**
- *Situation* : Nina, sortie oubliée le 08/12 (entrée réelle 07:00 Paris).
- *Observé* : À traiter › Pointages à corriger › Ouvrir → « Clôturer le pointage (oubli de sortie) » affiche l'arrivée à **06:00** ; départ saisi **15:00**, motif saisi → « Pointage corrigé ». Base : `clock_out = 15:00 UTC` = **16:00 à Paris** ; 540 min travaillées au lieu de 480, plus une alerte « Pause insuffisante ».
- *Cause (code)* : la liste Temps & pointages formate l'heure en UTC (`TimeEntryReadModel.php:74`, `->format('H:i')`) et la fenêtre de correction coupe la chaîne ISO UTC puis renvoie une heure sans fuseau (`time/[[tab]].vue:205` et `:227-228`). Les deux autres fenêtres de correction, elles, convertissent correctement (`_TimeCockpit.vue:131,142` et `_DayDetailPanel.vue:114,125` : `wallOf` / `instantFromWall`).
- *Impact* : heures payées et heures sup. faussées à chaque correction depuis cette page, qui est **la cible du lien de l'accueil** ; affichage à −1 h dans toute la liste.
- *Correction* : réutiliser `wallOf` / `instantFromWall` (déjà en place à côté) et formater dans le fuseau du lieu ou de la société côté serveur. Proposer l'heure de fin du créneau comme départ (PP1). Coût faible, risque faible ; tests de non-régression heure d'hiver et d'été.
- *Clics* : 2 (ligne À traiter → Ouvrir), puis 2 saisies.

**P0-2. Un chauffeur avec un permis expiré n'apparaît nulle part sur l'accueil.**
- *Situation* : Julien, poste « Chauffeur poids lourd » (créé par le preset du métier), permis expiré le 05/12, au planning et en poste aujourd'hui.
- *Observé* : accueil : conformité « Aucun document requis configuré », aucune ligne À traiter ; Documents › À traiter : seulement « 3 demandes en attente de dépôt ». Le permis n'est visible que dans sa fiche (Documents & contrats : « Permis de conduire · **Optionnel** · Expiré · 05/12/2026 »).
- *Cause* : aucun poste du preset logistique n'exige de document (`DocumentResolverService::positionRequirements(106, poste)` = vide pour Chauffeur-livreur, Chauffeur PL et Préparateur) ; le permis et la visite médicale « obligatoires » du preset de **rôle** chauffeur (`JobdomainRegistry`, `doc_config`) ne s'appliquent qu'aux personnes qui ont un compte. Or, dans le transport, les chauffeurs n'ont souvent pas de compte.
- *Impact* : risque pénal et assurance (conduite sans permis valide). La promesse de « conformité documentaire » vendue au transport n'est pas tenue.
- *Correction* : faire porter au **preset du poste** (données du JobDomain, via `RequirementsPresetAdapter` / `EffectiveRequirementResolver`) les exigences permis + visite médicale pour les postes de conduite. La priorité existante `documents_expired` (`DocumentsHomePriorities`) s'allumera alors seule. Aucun nouveau widget. Coût moyen (données de preset + rattrapage des sociétés existantes), risque faible.
- *Clics* : impossible depuis l'accueil. Recherche + fiche + onglet = 3 clics, à condition de savoir où chercher.

**P0-3. Les expéditions ne peuvent pas être affectées aux chauffeurs du planning.**
- *Situation* : 5 expéditions « à affecter », 8 chauffeurs planifiés et présents, tous sans compte.
- *Observé* : fiche d'une expédition › « Affecter à » : seule **Claire Morel** (responsable d'exploitation, avec compte) est proposée. Widget « Chauffeurs actifs : 0 » alors que 2 expéditions sont en transit.
- *Problème* : Expéditions affecte des **comptes utilisateurs**, le Planning gère des **salariés**. Ce sont deux référentiels de personnes qui ne se parlent pas (contraire à PP5 « produit unique »). L'indicateur « à affecter » de l'accueil ne peut pas être résolu.
- *Impact* : le cœur du métier logistique (qui livre quoi aujourd'hui) est inutilisable sans créer un compte à chaque chauffeur, et l'accueil affiche une alerte permanente.
- *Correction à décider* : l'affectation cible la **personne** (salarié, compte facultatif), comme les demandes de document depuis ADR-950.1. Les chauffeurs proposés sont ceux du planning du jour, et « Chauffeurs actifs » lit la présence réelle. Coût moyen à élevé ; touche Expéditions et Workforce → **à arbitrer avec ChatGPT puis par le propriétaire** (frontière de modules).
- *Clics* : sans issue.

### P1 — l'information existe mais n'arrive pas au bon endroit

**P1-4. Une absence partielle est comptée comme une absence.** Léa (absente 07:00–09:00, présente depuis 09:05) apparaît dans « Absents » ET « Présents ». `HrCockpitReadModel.php:72-73,151` prend toute absence approuvée qui couvre la date, sans heures. Or `PresenceEvaluator` sait déjà distinguer une absence partielle (`:65-67,120-135`). *Correction* : lire l'état du `PresenceEvaluator` (on_leave seulement si l'absence couvre le créneau) et afficher « absente 07:00–09:00 ». Coût faible. *Impact* : un indicateur faux, ce qui entame la confiance (axe B).

**P1-5. « À traiter » n'est pas trié par gravité.** Les lignes suivent l'ordre d'apparition des types (`HomePrioritiesSection.vue:40-44`, `Object.entries(counts)`). Une fois la détection exécutée, le chauffeur non arrivé (Lucas, 140 min) devient une décision… en **5ᵉ ligne**, après « Accès à confirmer » et « Politiques d'absence à confirmer (6) ». Même ordre dans la Vue RH : le congé de Marc est 8ᵉ, sous la ligne de flottaison. *Correction* : ordre par gravité (incident de présence, expédition en retard, document expiré, puis décisions datées, réglages en dernier). Coût faible.

**P1-6. Des réglages ponctuels sont mélangés aux décisions du jour.** L'activation de l'option Congés crée 6 « Politiques d'absence à confirmer » (une par type de congé), auxquelles s'ajoute « Accès à confirmer (Chauffeur-livreur) ». 7 des 12 décisions sont du **paramétrage**, pas du quotidien, et gonflent « 7 sujets » et « À valider 12 ». *Correction* : les regrouper en une ligne « Terminer la mise en service (2) » dans le widget de mise en service existant (`_OnboardingWidget`). Coût faible.

**P1-7. Le responsable d'exploitation voit une décision qu'il ne peut pas prendre.** Claire : À traiter › Accès à confirmer › Ouvrir → « Chauffeur-livreur — vous ne pouvez pas confirmer ce rôle vous-même ». Impasse en 2 clics. *Correction* : n'afficher la décision `access` qu'à qui peut la confirmer (même règle que la page des rôles). Coût faible.

**P1-8. Les échéances contractuelles ne sont pas sur l'accueil.** La fin de CDD de Thomas (18/12) et la fin d'essai d'Amina (15/12) sont calculées par l'endpoint que l'accueil appelle déjà (`/workforce/cockpit` → `deadlines`), mais seule la Vue RH les affiche (« À surveiller › Échéances », 1 clic + défilement). *Correction* : une ligne « Échéances de contrat (2) » dans À traiter, à partir de la même donnée. Pas de nouveau widget, pas de nouvel appel. Coût faible.

**P1-9. Les lignes de décision ne donnent pas de quoi décider.** Valider le congé de Marc est refusé **après** le clic (« Solde insuffisant : 0 jour disponible pour 4 jours demandés ») : la ligne n'affiche ni le solde, ni le type (le RTT d'Amina s'affiche « Congés »), ni qui d'autre est absent ces jours-là. Les feuilles de temps n'affichent ni heures ni écarts. *Correction* : afficher type + solde + chevauchements (données existantes : soldes, `LeaveRequest`, planning) ; heures et écart pour une feuille. Coût faible à moyen.

**P1-10. Cartes vides et doublons dans la Vue d'ensemble.** Chez le propriétaire comme chez Claire : 3 cartes de conformité « Aucun document requis configuré », « À valider 12 demande(s) » (= le total des décisions, déjà dans À traiter), « Heures travaillées · meilleur jour : Ve » (le vendredi est le jour des +3 h 30 de Marc : plus d'heures n'est pas « meilleur »). *Correction* : masquer les cartes sans donnée applicable (ou une seule invitation « Définir les pièces exigées par poste »), retirer « À valider » quand À traiter est affiché, renommer en « Jour le plus chargé ». Coût faible.

### P2 — finitions

11. Le preset d'organisation logistique (`logistique_base_v1_v4`) crée un service nommé **« DHL »** (marque d'un transporteur) dans toute nouvelle société.
12. Menu du compte : « **Logout** » en anglais.
13. « Expéditions à affecter » ouvre la liste complète, livrées comprises (aucun filtre) ; « Désassigner » est actif sur une expédition non affectée.
14. Les widgets d'expéditions et d'heures calculent « aujourd'hui » en UTC (`config/app.php` timezone UTC, `whereDate(…, now())`), contrairement à la Vue RH (fuseau du marché). Entre 00:00 et 01:00 (02:00 en été), l'accueil montrerait la veille. *Prouvé dans le code, non rejoué.*

## 3. Ce qui fonctionne (à garder)

- La bande « L'équipe aujourd'hui » est juste sur attendus, présents, retards et pointages à corriger, et mène à la Vue RH en **1 clic**, filtrée sur le bon sujet (« En retard » → Lucas, 140 min, avec Voir la journée / Ouvrir la fiche / Voir dans le planning).
- Pointage à corriger : **2 clics** jusqu'à une fenêtre qui explique le problème (le défaut P0-1 mis à part).
- Congés et feuilles de temps : validation en ligne, **2 clics** depuis l'accueil.
- Avec la détection planifiée active (cas de la PROD), retards et non-arrivées deviennent des décisions « incident de présence ».
- **Permissions** : Claire ne voit aucun chiffre interdit (rien sur la paie ni la facturation, pas les politiques d'absence) ; aucun lien testé n'aboutit à un 403. Les pistes de 403 relevées dans le code (décisions `absence_policy`, `convention_change`, `payroll_hours_to_decide` vers une page dont les droits d'entrée diffèrent) ne se produisent pas avec ce profil : **non reproduites**, à vérifier avec un rôle qui n'aurait que `leave_manage` ou `payroll_validate`.

## 4. Valeur quotidienne (axe E) : les trois raisons de revenir chaque matin

1. **« Qui manque, et qu'est-ce que ça bloque ? »** Le chauffeur absent ET ses livraisons du jour. Aujourd'hui : l'absence est visible (bande), mais **non reliée aux expéditions** (P0-3) et classée après le paramétrage (P1-5).
2. **« Ce que je dois décider, avec de quoi décider en un clic. »** Aujourd'hui : validation en 2 clics, mais sans solde ni contexte, et noyée parmi 7 réglages (P1-6, P1-9).
3. **« Ce qui va devenir un problème. »** Permis expiré, fin de CDD, fin d'essai, pièce qui expire. Aujourd'hui : **rien sur l'accueil** (P0-2, P1-8), alors que les données existent.

## 5. Grille produit et ordre recommandé

| # | Valeur Company | Simplicité | Pertinence JobDomain | Intérêt commercial | Coût · risque |
|---|---|---|---|---|---|
| P0-1 heure de correction | Paie juste | Aucun geste en plus | Tous | Confiance | Faible · faible |
| P0-2 pièces exigées par poste | Conformité réelle | Zéro réglage à faire | Transport ++ | Argument n°1 du transport | Moyen · faible |
| P0-3 affectation au salarié | Exploitation du jour | Supprime des comptes inutiles | Logistique | Cœur du vertical | Moyen-élevé · moyen (**à arbitrer**) |
| P1-4 absence partielle | Chiffre juste | — | Tous | Confiance | Faible · faible |
| P1-5/6/7 tri, réglages à part, droits | Priorités claires | Moins de lignes | Tous | Perception « pilotage » | Faible · faible |
| P1-8 échéances sur l'accueil | Anticipation | 0 clic | Tous | Fidélisation | Faible · faible |
| P1-9 contexte de décision | Décider en 1 clic | Pas de refus surprise | Tous | Gain de temps mesurable | Faible-moyen · faible |
| P1-10 cartes vides | Lisibilité | Moins d'éléments | Tous | Image | Faible · nul |

Ordre proposé : **lot A** = P0-1 + P1-4 (chiffres justes, petit et sûr) ; **lot B** = P1-5 à P1-8 + P1-10 (un accueil qui hiérarchise, sans nouveau widget) ; **lot C** = P0-2 (données de preset + rattrapage) ; **lot D** = P0-3 après arbitrage (frontière Expéditions ↔ Workforce) ; P1-9 et les P2 en finition.

## 6. Faits et hypothèses

- **Prouvé en navigateur et en base** : P0-1, P0-2, P0-3, P1-4 à P1-10, P2-11 à P2-13.
- **Prouvé dans le code seulement** : P2-14 (UTC), pistes de 403 non reproduites (§3).
- **Non conclu** : l'absence injustifiée de Julien lundi n'est relevée nulle part sur le clone, parce que la détection lancée à la main ne remonte que d'un jour (08 et 09/12). En PROD, la tâche tourne toutes les 5 minutes et l'aurait relevée le jour même. Il reste à vérifier qu'un incident passé non traité reste visible dans « À traiter ».

## 7. Relecture ChatGPT (2026-12-08) et périmètre du défaut de fuseau

**Arbitrages ChatGPT** : A (fuseaux + absence partielle) en priorité, avec des tests été/hiver, sans altérer les pointages historiques, et sans additionner des catégories qui se chevauchent ; B validé (ordre : urgences opérationnelles → décisions attendues → échéances → mise en service, sans multiplier les cartes ; une action non autorisée est masquée ou présentée comme relevant d'un administrateur habilité) ; C validé sur le principe (exigences rattachées au salarié et à son poste, sans dépendre d'un compte), **mais sans obligation aveugle** : proposées par le preset métier avec leur justification pour les nouvelles sociétés, rattrapage **contrôlé et proposé** pour les existantes ; D : affectation au salarié (Employee sans Membership), jamais un compte automatique, **à présenter au propriétaire** avant tout changement de modèle.

**Périmètre du défaut de fuseau (lecture du code, à traiter en lot A)** :
- Confirmé : `TimeEntryReadModel.php:74-75` et `:182-183` (heures de pointage formatées en UTC) ; `time/[[tab]].vue:205,227-228` (correction : ISO UTC tronqué, renvoyé sans fuseau).
- À vérifier dans le même lot : l'ajout manuel de pointage de la même page (`manualData`) ; « Mes incidents de présence » (`_MyPresenceIncidents.vue:48,57`, oubli de pointage déclaré par le salarié : envoie une heure locale, il faut vérifier que le serveur l'interprète dans le fuseau du créneau) ; la planification d'une expédition (`shipments/[id].vue:141,148`, `scheduled_at` UTC tronqué puis renvoyé sans fuseau).
- Hors défaut : les heures de **créneau** formatées en `H:i` (planning, échanges, publication) sont des heures locales par construction (ADR-893) ; les fenêtres de correction du cockpit (`_TimeCockpit.vue`, `_DayDetailPanel.vue`) et l'incident côté manager (`PresenceIncidentDrawer.vue`) convertissent déjà correctement.
