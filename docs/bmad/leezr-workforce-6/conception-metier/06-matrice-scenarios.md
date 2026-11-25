# 06 — Matrice des scénarios métier (146 scénarios)

> Portée universelle de chaque scénario et formulation qui fait foi : [doc 15](15-audit-universalite-scenarios.md)
> (les références françaises / logistiques ci-dessous sont des instances d'épreuve).

**Lecture.** Chaque ligne = un scénario distinct. Colonnes : **Risque** (R1 légal / paie, R2 exploitation, R3 confort) ·
**1 Situation** · **2 Règles** (doc 05, [J] = à valider) · **3 Action** (E = salarié, M = manager / exploitation,
RH, P = Platform) · **4 Attendu** · **5 Données** modifiées · **6 Incidences** (couverture, feuille, paie, reporting,
notifications) · **7 Observé** dans Leezr ([C] code, [O] navigateur, [N] non vérifié) · **8 Manque / incohérence** ·
**9 Décision** requise (doc 11) · **10 Critère UI** de validation (doc 12).
« WD » = journée canonique (doc 04). « Qualif. » = qualification motivée.

## A. Contrats, régimes, classification (10)
| # | R | 1 Situation | 2 Règles | 3 Action | 4 Attendu | 5 Données | 6 Incidences | 7 Observé | 8 Manque | 9 Déc. | 10 Critère UI |
|---|---|---|---|---|---|---|---|---|---|---|---|
| A01 | R1 | Embauche d'un préparateur de commandes CDI 35 h | droit commun + convention confirmée | RH crée le contrat | catégorie, coefficient, régime « 35 h hebdo », convention, établissement saisis une fois | contrat | règles effectives visibles sur la fiche | contrat sans catégorie ni régime [O] `o5-formulaire-contrat` | catégorie, coefficient, régime | D01 | la fiche affiche « Régime 35 h · Ouvrier niv. X · Convention N » et l'origine des règles |
| A02 | R1 | Cadre au forfait jours | L3121-58/64 [J] | RH | régime forfait 218 j, suivi charge, aucun HS | contrat | planning sans heures obligatoires, paie refuse HS | modèle forfait jours existe, plafond non géré [C] | plafond annuel, jours de repos | D02 | compteur « jours travaillés / plafond » sur la fiche |
| A03 | R1 | Temps partiel 24 h | L3123-7, L3123-28 [J] | RH | régime temps partiel, durée minimale contrôlée, répartition prévue | contrat | heures complémentaires au lieu de HS | seuil HS = horaire contractuel [C] | régime temps partiel, bornes HC | D03 | « Heures complémentaires : 2 h (+10 %) » sur la feuille |
| A04 | R1 | Conducteur poids lourd (roulant) | décret 2016-1550, Règl. 561/2006 [J] | RH | régime « roulant marchandises », temps de service, période de décompte mensuelle | contrat | décompte spécifique, contingent spécifique | non modélisé [C] | activité roulant, équivalences | D04, D05 | la fiche affiche « Régime : roulant (équivalence) — règles à valider » |
| A05 | R1 | Avenant passage 35 h → 28 h au 1er du mois | avenant daté | RH | règles et seuils changent à la date, passé intact | avenant | décompte de la semaine coupée au prorata [J] | avenants datés existent [C] | régime dans l'avenant | D06 | semaine du changement explicitée (2 parties) |
| A06 | R1 | Changement de catégorie (ouvrier → agent de maîtrise) | convention [J] | RH | nouvelles règles conventionnelles à la date | avenant | majorations, primes | non modélisé [C] | classification datée | D01 | historique de classification sur la fiche |
| A07 | R2 | Salarié sur deux établissements | convention / établissement [J] | RH | rattachement principal + sites de travail | contrat | règles locales (fériés locaux) | sites de travail existent [C], établissement non | établissement | D07 | sélecteur d'établissement au contrat |
| A08 | R1 | CDD de remplacement d'un absent nommé | L1242-2 [J] | RH | motif et salarié remplacé liés | contrat | lien avec l'absence | type CDD sans motif lié [C] | motif de recours | — | le CDD montre « remplace : Bob (maladie) » |
| A09 | R2 | Intérimaire sur le planning | hors contrat de travail Leezr | M | ressource planifiable sans contrat employeur, temps rapproché pour facturation | personne / mission | couverture comptée, pas de paie | non modélisé [N] | catégorie « intérimaire » | D08 | l'intérimaire apparaît au planning, exclu de la paie |
| A10 | R1 | Fin de contrat en cours de période | contrat | RH | jours après la fin hors planning, solde de congés à liquider | contrat | feuille tronquée, paie de sortie | fin de relation existe [C] | indemnité CP calculée ? | D09 | la feuille s'arrête à la date de fin |

## B. Planning (12)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| B01 | R1 | Créneau de 11 h | max 10 h (12 h par accord) [J] | M planifie | refus ou dérogation motivée si accord enregistré | créneau | — | refus 10 h [C] | dérogation par accord | D10 | message « 10 h max (L3121-18) ; dérogation : accord requis » |
| B02 | R1 | 6e jour consécutif | 6 jours max [J] | M | avertir / bloquer selon règle | — | — | règle non définie par défaut [O] `o1` | règle légale 6 j | — | message au planning |
| B03 | R1 | Repos < 11 h entre deux créneaux | L3131-1 | M | refus | — | — | refus [C][O] (stabilisation, test D) | — | — | message explicite (déjà) |
| B04 | R1 | Semaine planifiée à 50 h | 48 h [J] | M | refus | — | — | refus [C] (copie de semaine) | — | — | message |
| B05 | R1 | Moyenne 12 semaines > 44 h | L3121-22 [J] | M | avertir dès la planification | — | — | non contrôlé [C] | règle moyenne | — | jauge « moyenne 12 sem. » |
| B06 | R1 | Temps partiel planifié au-delà du 1/10 | L3123-28 [J] | M | refus ou avenant de complément | — | — | non contrôlé [C] | bornes HC | D03 | message « limite d'heures complémentaires » |
| B07 | R2 | Publication d'une semaine | — | M | notifications, délai de prévenance éventuel | créneaux | salarié notifié | publication + notifications [C] | délai de prévenance (convention) | D11 | avertissement si < délai |
| B08 | R2 | Modification d'un créneau publié la veille | délai de prévenance [J] | M | trace + notification + motif si hors délai | créneau | — | notification [C], pas de délai | délai | D11 | motif exigé hors délai |
| B09 | R2 | Copier une semaine partiellement bloquée | — | M | copie partielle explicite, résultat | brouillons | — | ✔ (P1) [O] | — | — | ✔ |
| B10 | R2 | Sureffectif volontaire | politique | M | confirmation (motif si exigé) | — | coût | ✔ [O] | — | — | ✔ |
| B11 | R2 | Besoin non couvert le jour même | couverture | M | voir le manque, proposer des disponibles | — | — | couverture + candidats [O] | — | — | « 1 besoin non couvert · Trouver » |
| B12 | R1 | Planifier un salarié en congé approuvé | absences | M | refus | — | — | refus [C] | — | — | message |

## C. Pointage, pauses, interruptions (12)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| C01 | R1 | Pas de pause sur 7 h | 20 min après 6 h [J] | — | fait « pause manquante », compté selon règle | WD | feuille : alerte | « Durées à vérifier » (P1) [C] | fait non qualifiable | — | alerte sur la journée, qualif. possible |
| C02 | R2 | Pause de 50 min au lieu de 30 | politique | E | pause > max → signalée | WD | — | règles de pause [C] | — | — | « pause longue » |
| C03 | R2 | Sortie 14:00–15:00 (rendez-vous), retour | — | E pointe sortie / retour | **interruption** motivée, pas un départ | WD.interruptions | temps manquant 1 h à qualifier | traité comme 2 périodes [C] | interruption | D12 | bouton « Sortie temporaire » mobile |
| C04 | R2 | Deux périodes (coupure) planifiées | — | E | rattachement à chaque créneau | WD | — | ✔ (P0) [C] | — | — | ✔ |
| C05 | R1 | Oubli de sortie | P0 | E / M | incident, correction motivée | pointage corrigé | feuille | ✔ (P0) [O] | — | — | ✔ |
| C06 | R1 | Pointage depuis un autre site | géoloc proportionnée | E | accepté, signalé | — | — | zones [C] | — | — | ✔ |
| C07 | R2 | Pointage d'arrivée 10 min avant le créneau | tolérance | E | heures avant le créneau : non comptées sauf accord / décision | WD | HS ? | comptées en travail [C] | règle d'arrondi / préembauche | D13 | « 10 min avant l'horaire : à valider » |
| C08 | R1 | Arrondis de pointage | jurisprudence (temps réel) [J] | — | pas d'arrondi défavorable | — | — | pas d'arrondi [C] | — | D13 | — |
| C09 | R1 | Travail de nuit à cheval sur minuit | jour local | E | découpe par jour (P1) | WD | nuit 3 + 2 h | ✔ (P1) [C] | — | — | ✔ |
| C10 | R2 | Pointage ouvert depuis 1 mois | P0/P1 | M | pointage à corriger partout le même | — | bloque | ✔ [O] | — | — | ✔ |
| C11 | R2 | Régime B (déclaration journalière) | politique B | E déclare | aucun incident de pointage | déclaration | — | ✔ [C] | — | — | ✔ |
| C12 | R1 | Pointage pendant un congé | P0 | E | conflit à trancher | décision | — | ✔ (P0) [C] | — | — | ✔ |

## D. Retards, départs, absences non prévues (14)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| D01 | R2 | Retard 20 min justifié (train) | tolérance | E justifie, M décide | retard « justifié », 20 min non travaillées **non** absence | décision | feuille : 20 min manquantes justifiées | justification + décision [O] (P1) | les 20 min restent « écart » sans nature | D14 | journée : « 20 min retard justifié (non payé / payé selon décision) » |
| D02 | R1 | Retard 2 h, non justifié | — | M | absence partielle injustifiée 09:00–11:00 | WD.absences | paie : variable absence injustifiée (heures) | qualif. « non justifié » seulement [C] | absence partielle depuis l'incident | D14 | « Absence partielle 2 h · injustifiée » |
| D03 | R1 | **Départ anticipé 2 h, rendez-vous médical** | — | M qualifie | absence partielle 15:00–17:00 justifiée, travail 09:00–15:00 conservé | WD.absences | paie, solde éventuel | impossible : « justifié / non justifié » [C] | **absence partielle** | D14 | depuis le créneau : « Parti plus tôt → absence partielle » |
| D04 | R1 | Départ anticipé malade, arrêt de travail le lendemain | maladie [J] | E / M | absence partielle maladie le jour J, maladie J+1 | absences | carence / IJSS hors Leezr | type maladie journée [C] | partielle + continuité | D15 | 2 absences liées |
| D05 | R2 | Ne vient pas, prévient à 8 h | — | E déclare depuis le mobile | absence déclarée **avant** l'incident, couverture rouverte | absence | remplacement proposé | justification seulement après incident [O] | déclaration préalable (« Je ne viendrai pas ») | — | bouton « Prévenir d'une absence » sur le créneau mobile |
| D06 | R1 | Absence non justifiée journée | P0 | RH | absence injustifiée, aucune retenue calculée par Leezr | décision | paie : variable | ✔ (P0) [O] | — | D16 | ✔ |
| D07 | R2 | Absent sans nouvelles 3 jours | P0 + procédure [J] | RH | incidents liés, procédure (mise en demeure) suggérée | — | — | incidents séparés [C] | regroupement « absence prolongée » | D17 | carte « absence prolongée · 3 jours » |
| D08 | R2 | Retard puis départ anticipé le même jour | — | M | deux faits, une journée | WD | — | 2 incidents [C] | vue unique de la journée | — | panneau de journée unique |
| D09 | R1 | Absent un jour férié planifié | férié [J] | — | selon règle (chômé payé ou absence) | — | — | non traité [C] | règle férié | D18 | — |
| D10 | R2 | Retard dans la tolérance | tolérance | — | aucun incident, temps réel compté | — | — | ✔ [O] | — | D13 | ✔ |
| D11 | R2 | Arrivée en avance et départ à l'heure | — | — | minutes d'avance non comptées sauf décision | — | HS ? | comptées [C] | règle | D13 | — |
| D12 | R1 | Salarié parti en accident du travail | AT/MP [J] | M | absence AT, déclaration hors Leezr | absence | — | type AT absent [C] | type AT/MP | D19 | — |
| D13 | R2 | Absence présumée puis pointage oublié prouvé | P0 | M | régularisé par pointage | pointage | — | ✔ (P0) [O] | — | — | ✔ |
| D14 | R2 | Interruption non revenue (part à 15 h « pause ») | — | — | départ anticipé après délai | — | — | pause ouverte [C] | règle pause → départ | D12 | — |

## E. Absences et congés (16)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| E01 | R1 | Demande de 3 jours de congés payés | CP [J] | E | décompte ouvrables / ouvrés selon règle | demande | solde | décompte « jours du calendrier » estimé [O] `o3` | décompte légal (ouvrables) | D20 | « 3 jours ouvrables décomptés » |
| E02 | R1 | Demi-journée de congés | — | E | 0,5 j, créneau ajusté | demande | planning | ½ j possible [O] | lien au créneau | — | ✔ |
| E03 | R1 | Absence de 2 h (rendez-vous) | — | E | absence partielle sur le créneau, temps travaillé conservé | demande | couverture 2 h | « quelques heures » [O] | lien au créneau et au pointage | — | le créneau montre la plage absente |
| E04 | R1 | Maladie 5 jours avec arrêt | maladie [J] | E dépose | absence + justificatif (coffre, antivirus) | demande, document | acquisition CP pendant maladie [J] | type sans solde [C], pièce non branchée (P0) [C] | justificatif, acquisition | D15 | pièce jointe obligatoire configurable |
| E05 | R1 | Acquisition CP pendant la maladie | loi 2024-364 [J] | — | 2 j ouvrables / mois, 24 max | ledger | solde | non [C] | règle | D20 | compteur distinct |
| E06 | R1 | Période de référence juin–mai | R3141-4 [J] | — | acquisition sur la période | ledger | — | civile [C] | période | D20 | soldes « N-1 / N » |
| E07 | R1 | Report de congés non pris | accord / jurisprudence [J] | RH | report selon règle validée | ledger | — | non appliqué [C] (`../41`) | moteur de report | D21 | — (bloqué) |
| E08 | R1 | Fractionnement | L3141-19 [J] | — | jours de fractionnement | ledger | — | non [C] | règle | D20 | — |
| E09 | R2 | Congé annulé après approbation | — | E / M | solde recrédité, planning rouvert | ledger | couverture | annulation [C] | — | — | ✔ |
| E10 | R1 | Mariage du salarié | L3142-4 [J] | E | 4 jours, sans solde consommé | demande | — | type absent [C] | types événements familiaux | D19 | — |
| E11 | R2 | Congé pendant une période de forte activité | politique | M | refus motivé ou arbitrage | décision | — | refus motivé [C] | règles de période bloquée | D22 | — |
| E12 | R1 | Jour férié pendant les congés | L3141-? / usage [J] | — | férié chômé non décompté | ledger | — | non [C] | calendrier dans le décompte | D20 | — |
| E13 | R1 | RTT | accord [J] | — | acquisition selon accord | ledger | — | type RTT [C] sans règle | règle d'acquisition | D23 | — |
| E14 | R2 | Solde insuffisant | — | E | refus clair, sans-solde proposé | — | — | refus FR (P0) [C] | proposition | — | ✔ |
| E15 | R1 | Absence sans solde | — | E / RH | heures absentes, variable paie | demande | paie | type [C] | — | — | ✔ |
| E16 | R2 | Congé maternité / paternité | L1225 [J] | RH | durées légales selon situation | demande | — | types [C] sans durées | durées | D19 | — |

## F. Remplacements et couverture (8)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| F01 | R2 | Absent remplacé toute la journée | I2 | M | titulaire absent (qualifié), remplaçant couvre, couverture = 1 | créneau remplaçant | couverture, feuilles des deux | remplacement publié (P1) [O] | couverture prévue compte-t-elle les deux ? [N] | — | couverture « 1/1 » et titulaire « absent · remplacé » |
| F02 | R2 | Remplacement partiel (10:00–17:00) | I2 | M | 09:00–10:00 non couvert visible | — | sous-effectif réel | fenêtre de remplacement [C] | affichage du trou | — | frise : trou 09–10 |
| F03 | R1 | Remplaçant dépasse 10 h ou repos | règles | M | candidat exclu ou signalé | — | — | candidats filtrés [O] « Disponible » | motif d'exclusion visible | — | badge « repos insuffisant » |
| F04 | R2 | Remplacement au-delà du besoin | sureffectif | M | même confirmation | — | — | ✔ (P1) [O] | — | — | ✔ |
| F05 | R2 | Échange de créneaux entre salariés | ShiftSwap | E / M | échange validé, règles vérifiées | créneaux | — | échanges [C] | — | — | ✔ |
| F06 | R2 | Titulaire revient finalement à 11 h | — | M | deux présents 11–17 : sureffectif signalé, choix | — | — | non traité [N] | conflit retour | — | alerte « titulaire arrivé, remplaçant présent » |
| F07 | R2 | Remplacement par un intérimaire | A09 | M | couverture rétablie sans paie | — | — | non [C] | intérimaires | D08 | — |
| F08 | R2 | Couverture réelle vs prévue | P1 | M | deux chiffres distincts | — | — | ✔ (P1) [O] | — | — | ✔ |

## G. Heures supplémentaires, complémentaires, majorations (14)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| G01 | R1 | Semaine 9+9+9+8 = 35 h | L3121-27/28 [J] | — | **0 HS** | compteurs | paie : 0 | 4 h « HS » journalières payées [C] | décompte hebdomadaire | — | feuille : « 35 h · 0 HS » |
| G02 | R1 | Semaine de 45 h, sans accord | L3121-36 [J] | — | 8 h à +25 %, 2 h à +50 % | compteurs | paie par tranche | HS journalières, taux unique, seuil 8 h codé [C] | barème validé | D24 | « 8 h à 125 % · 2 h à 150 % (source : L3121-36) » |
| G03 | R1 | Accord d'entreprise à +10 % | L3121-33 [J] | RH enregistre l'accord | 10 % appliqué, document joint | accord | paie | pas d'accord collectif [C] | CollectiveAgreement | D25 | « origine : accord du … » |
| G04 | R1 | Conducteur roulant 46 h | décret transport [J] | — | régime d'équivalence, taux de branche | compteurs | paie | non [C] | régime roulant | D04 | — |
| G05 | R1 | Contingent 220 h dépassé | D3121-24, L3121-30 [J] | — | COR 50 % / 100 % acquis | compteur COR | droit à repos | non [C] | contingent + COR | D26 | compteur « contingent 225/220 · COR 5 h » |
| G06 | R1 | HS payées en repos (RCR) | L3121-37 [J] | RH | heures converties en repos | compteur | absences « récupération » | non [C] | RCR | D27 | — |
| G07 | R1 | Semaine coupée par deux feuilles | période de décompte | — | HS calculées sur la semaine entière | compteurs | — | calcul par feuille [C] | compteurs de période | — | la feuille cite la semaine complète |
| G08 | R1 | Absence (CP) dans une semaine de 41 h travaillées | assimilation [J] | — | CP non comptés pour le seuil sauf accord | compteurs | — | non défini [C] | assimilations | D28 | détail du seuil |
| G09 | R1 | Jour férié chômé dans la semaine | assimilation [J] | — | selon règle | — | — | non [C] | idem | D28 | — |
| G10 | R1 | Temps partiel 24 h, semaine 27 h | L3123-29 [J] | — | 3 h complémentaires +10 % | compteurs | paie | 3 h « HS » [C] | HC | D03 | « 3 h complémentaires » |
| G11 | R1 | Temps partiel au-delà du 1/10 sans accord | L3123-28 [J] | — | signalé illégal / non planifiable | — | — | non [C] | borne | D03 | — |
| G12 | R1 | Forfait heures 39 h, semaine 42 h | L3121-56 [J] | — | 3 h au-delà du forfait | compteurs | — | dépassement signalé, non préparé [O] `o7` | calcul | D02 | — |
| G13 | R1 | HS non autorisées par le manager | jurisprudence [J] | M | les heures accomplies restent dues si demandées / acceptées ; décision tracée | décision | — | non [C] | validation des HS | D29 | « 1 h au-delà : accepter / refuser (motif) » |
| G14 | R1 | Aménagement sur 4 semaines | L3121-44 [J] | — | HS au-delà de la moyenne en fin de période | compteurs | — | non [C] | période pluri-hebdo | D30 | — |

## H. Nuit, dimanche, jours fériés (8)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| H01 | R1 | Préparateur 22:00–05:00 | nuit supplétive [J] | — | 7 h de nuit, contreparties selon règle | compteurs | paie | mesuré si plage définie (P1) [C] | contreparties | D31 | « 7 h de nuit » + contrepartie |
| H02 | R1 | Devient travailleur de nuit | L3122-5 [J] | — | statut détecté, limites 8 h / 40 h, suivi médical | — | planning | non [C] | statut | D31 | badge « travailleur de nuit » |
| H03 | R1 | Travail le dimanche | dérogation [J] | M planifie | dérogation requise ou signalée ; contreparties | — | paie | mesuré (P1) [C] | dérogation | D32 | « dimanche : dérogation N » |
| H04 | R1 | Travail le 1er mai | L3133-6 [J] | — | +100 % | compteurs | paie | mesuré comme férié (P1) [C] | règle 1er mai | — | « 1er mai : +100 % » |
| H05 | R1 | Travail un autre férié | accord [J] | — | selon règle | — | — | mesuré [C] | règle | D18 | — |
| H06 | R2 | Férié en Alsace-Moselle | L3134-13 [J] | — | calendrier local | — | — | exclu (P1) [C] | fériés locaux | D07 | — |
| H07 | R1 | Plage de nuit modifiée par la Company | bornes [J] | RH | dans les bornes, datée | règle | — | réglage libre, non borné [C][O] `o1-horaires` | borne légale | — | refus hors bornes |
| H08 | R1 | Nuit et HS cumulées | cumul [J] | — | majorations cumulées selon règle | — | — | non [C] | règle de cumul | D33 | — |

## I. Repos et compensations (6)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| I01 | R1 | Prise d'un repos compensateur (COR) | L3121-30 [J] | E demande | décompte du compteur COR | absence | solde COR | non [C] | type + compteur | D26 | solde COR visible |
| I02 | R1 | Récupération d'heures (accord) | accord [J] | E | compteur récupération | — | — | non [C] | compteur | D27 | — |
| I03 | R1 | Repos hebdomadaire < 35 h | L3132-2 | M | refus planning | — | — | contrôlé [C][O] | — | — | ✔ |
| I04 | R1 | Repos de nuit compensateur | L3122-8 [J] | — | acquisition | — | — | non [C] | — | D31 | — |
| I05 | R2 | Jour de pont accordé par l'entreprise | usage | RH | absence collective, sans solde consommé (ou récupération) | absences | planning | non [N] | absence collective | D34 | — |
| I06 | R1 | Forfait jours : jours de repos | L3121-64 [J] | — | jours de repos calculés | compteur | — | non [C] | — | D02 | — |

## J. Rétroactivité et corrections (8)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| J01 | R1 | Correction d'un pointage d'une semaine validée | I6 | RH | régularisation sur la période ouverte, pas de réécriture | régularisation | paie M+1 | refus → réouverture → régénération (P0) [C] | régularisation automatique | D35 | « régularisation +1 h sur décembre » |
| J02 | R1 | Arrêt de travail reçu 10 jours après | — | RH | absence rétroactive, incidents requalifiés | absence | paie régularisée | absence rétroactive possible [C] ; incidents rejoints [N] | requalification groupée | — | ✔ attendu |
| J03 | R1 | Règle conventionnelle publiée rétroactivement | N2 | P | aucune période validée recalculée ; régularisation proposée | — | — | règles datées [C] | régularisation | D35 | liste des périodes impactées |
| J04 | R1 | Avenant signé avec date d'effet passée | — | RH | recalcul des périodes ouvertes, régularisation des closes | avenant | — | avenants datés [C] | idem | D35 | — |
| J05 | R2 | Congé approuvé par erreur puis annulé après la date | — | RH | absence annulée, temps manquant réapparaît à qualifier | — | — | P0 : fait réapparu [C] | — | — | ✔ |
| J06 | R1 | Paie déjà calculée, correction de feuille | — | RH | blocage ou régularisation | — | — | paie calculée non modifiable [C] (mémoire paie) | — | D35 | — |
| J07 | R2 | Changement de manager en cours de période | périmètre | RH | la nouvelle équipe voit l'historique utile | — | — | périmètre [C] | — | — | — |
| J08 | R1 | Changement de convention de la Company | — | RH | date d'effet, transition, ancien droit conservé jusque-là | — | — | confirmation datée [O] | transition | D36 | — |

## K. Simultané et contradictoire (6)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| K01 | R2 | Deux managers décident le même incident | verrou | M | un seul gagne, l'autre voit la décision | — | — | version / verrou [C] | — | — | ✔ |
| K02 | R1 | Absence approuvée et pointage le même jour | P0 | RH | conflit tranché | — | — | ✔ [C] | — | — | ✔ |
| K03 | R2 | Salarié justifie pendant que le manager qualifie | — | — | ordre conservé, aucune perte | — | — | événements [C] | — | — | ✔ |
| K04 | R1 | Absence partielle recouvrant du travail pointé | I1 | — | refus du recouvrement, ou ajustement | — | — | non contrôlé [N] | contrôle | — | message « recouvre 1 h travaillée » |
| K05 | R2 | Créneau modifié après l'incident | P0 | M | incident suit le créneau | — | — | ✔ (P0) [C] | — | — | ✔ |
| K06 | R1 | Deux absences qui se chevauchent | — | E | refus | — | — | refus [O] (campagne) | — | — | ✔ |

## L. Préparation de paie et reporting (8)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| L01 | R1 | Variables du mois | — | RH | heures normales, HS par tranche, HC, nuit, dimanche, férié, absences par motif (h et j), compteurs | variables | export | partiel [C] | catalogue de variables | D37 | liste des variables avec source |
| L02 | R1 | Absence injustifiée sans code | — | — | signalée « à compléter » (P0) | — | — | ✔ [C] | correspondance des codes | D37 | ✔ |
| L03 | R1 | Export vers un logiciel de paie | correspondances | RH | rubriques par logiciel | — | — | export universel [C] | référentiel de rubriques | D37 | — |
| L04 | R2 | Reporting des heures de nuit | P1 | RH | mêmes chiffres que les feuilles | — | — | ✔ (P1) [O] | — | — | ✔ |
| L05 | R2 | Coût du sureffectif | — | exploitation | estimé et marqué « estimation » | — | — | non [C] | — | D38 | — |
| L06 | R1 | Clôture mensuelle | — | RH | toutes les feuilles validées, variables figées, écarts listés | — | — | par feuille [C] | clôture de période | D35 | « clôture de novembre : 3 feuilles manquantes » |
| L07 | R2 | Retards du mois | P1 | RH | une seule définition | — | — | deux lignes, même seuil (P1) [C] | — | — | ✔ |
| L08 | R1 | Variables d'un forfait jours | — | RH | jours, repos, pas d'heures | — | — | partiel [C] | — | D02 | — |

## M. Gouvernance et configuration (6)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| M01 | R1 | Publier une règle Market | double validation | P | nouvelle version validée par 2 opérateurs | règle | toutes les Companies du Market | ✔ [O] `o7-market-fr-regles` | revue juridique tracée | D39 | ✔ + champ « revue juridique » |
| M02 | R1 | Ajouter une convention (IDCC 0016) | revue | P | convention, versions, champ, statut | référentiel | Companies qui la confirment | une seule convention [C] | catalogue conventions | D04 | — |
| M03 | R2 | JobDomain Logistique propose des conventions | ADR-799 | P | suggestions, jamais imposées | preset | — | suggestions possibles, liste vide [C][O] | candidates | D04 | « Suggestions : IDCC 0016… (à confirmer) » |
| M04 | R1 | Company tente d'abaisser le repos quotidien | public_order | RH | refus expliqué | — | — | refus [O] `o1` (« jamais les réduire ») | — | — | ✔ |
| M05 | R2 | Company comprend ses règles effectives | — | RH | « Mes règles » : valeur, origine, modifiable ? | — | — | partiel (« Réglages détaillés ») [O] | vue unique | — | doc 08 W5 |
| M06 | R1 | Market sans règles vérifiées (ex. MA) | N1 | — | contrôles « non vérifiables », aucune valeur inventée | — | — | « not verifiable » [C] | — | — | ✔ |

## N. Employee (mobile) (12)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| N01 | R2 | Je serai en retard (prévenir) | — | E | information avant l'incident ; incident pré-justifié | demande | manager notifié | non [C] | « Prévenir » | — | bouton sur le créneau mobile |
| N02 | R2 | Je pars plus tôt (demander) | — | E | demande d'absence partielle avant le départ | demande | couverture | via Absences « quelques heures » [O] | depuis le créneau | — | ✔ attendu |
| N03 | R2 | J'ai oublié de pointer | P0 | E | justification avec heures | — | — | ✔ (P0) [O] | — | — | ✔ |
| N04 | R2 | Voir mes heures de la semaine et mes HS | — | E | semaine, HS par tranche, compteurs | — | — | heures [C], HS non fiables [C] | compteurs | — | ✔ attendu |
| N05 | R2 | Voir mes soldes (CP, RTT, COR) | — | E | soldes datés | — | — | CP/RTT [C] | COR, récupération | D26 | — |
| N06 | R2 | Déposer un justificatif (arrêt) | — | E | pièce sécurisée (antivirus) | document | — | non branché (P0) [C] | pièce jointe | — | ✔ attendu |
| N07 | R2 | Échanger un créneau | — | E | proposition → acceptation → validation | — | — | ✔ [C] | — | — | ✔ |
| N08 | R2 | Contester une décision | — | E | demande de révision tracée | — | — | non [C] | recours | D40 | — |
| N09 | R2 | Pointer sans réseau | — | E | file locale horodatée, synchronisation | — | — | non vérifié [N] | hors ligne | D41 | — |
| N10 | R2 | Voir pourquoi on me demande une justification | P0 | E | fait, règle, délai | — | — | ✔ [O] | — | — | ✔ |
| N11 | R3 | Notifications groupées | — | E | pas de rafale | — | — | rappels uniques (P0) [C] | — | — | ✔ |
| N12 | R2 | Ma décision a été prise | P0 | E | décision motivée visible | — | — | ✔ [O] | — | — | ✔ |

## O. Manager / exploitation (6)
| # | R | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| O01 | R2 | « Qui manque maintenant ? » | P0/P1 | M | liste actionnable (Traiter) | — | — | ✔ [O] | — | — | ✔ |
| O02 | R2 | Valider la journée d'une équipe | — | M | valider en lot les journées sans écart | — | — | par feuille [C] | validation journalière | D42 | « Valider 12 journées sans écart » |
| O03 | R2 | Traiter un absent depuis le créneau | — | M | menu : absent, parti plus tôt, remplacer | — | — | absent du menu [O] `o2` | actions de créneau | — | menu du créneau |
| O04 | R2 | Prévoir la semaine suivante sous contraintes | — | M | modèles, besoins, règles | — | — | ✔ [C] | — | — | ✔ |
| O05 | R2 | Voir le coût / volume d'HS de l'équipe | — | M | HS par tranche, contingent | — | — | non fiable [C] | compteurs | — | — |
| O06 | R2 | Déléguer la validation pendant mes congés | — | M | suppléant temporaire | — | — | non [N] | délégation | D43 | — |

**Total : 146 scénarios**, dont 24 déjà conformes dans Leezr (colonne 7 commençant par ✔ — gardés comme garde-fous de non-régression) ; les autres sont des écarts à couvrir par la roadmap (doc 10).
