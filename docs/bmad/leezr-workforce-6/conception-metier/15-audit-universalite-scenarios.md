# 15 — Audit d'universalité des 146 scénarios (complément ADR-907)

Méthode : chaque scénario de la matrice (doc 06) est classé selon **ce dont il dépend**. Aucun scénario n'exige une
architecture française ou logistique : quand il cite la France, un article de loi, la logistique ou le transport,
c'est une **instance d'épreuve** d'un mécanisme universel ; sa **formulation universelle** est donnée ci-dessous et
c'est elle qui fait foi pour l'implémentation et les tests (les valeurs françaises deviennent des **jeux de données**
de test, au même titre qu'un Market fictif sans règle).

| Code | Sens |
|---|---|
| **U** | universel : aucune hypothèse de Market, de convention ou de métier |
| **M** | mécanisme universel ; **valeurs et existence** fournies par les règles du Market (absentes → « non vérifiable ») |
| **C** | mécanisme universel ; valeurs fournies par une convention ou un accord (absents → règle Market ou rien) |
| **X** | nécessite une **extension métier** (doc 13 §4) en plus des règles |

**Bilan : 146 scénarios — U 87 · M 45 · C 12 · X 2.** Non classés : 0.

Conséquence sur les tests : chaque scénario M / C / X est testé **deux fois** — avec le jeu de règles d'épreuve (ex. France) **et** avec un Market sans règle (résultat attendu : mesure sans valorisation, contrôle « non vérifiable », aucune valeur inventée). Les scénarios X sont testés sans l'extension (comportement générique) et avec.

| # | R | Portée | Formulation d'origine | Formulation universelle (fait foi) |
|---|---|---|---|---|
| A01 | R1 | C — Mécanisme universel · valeurs de convention / accord | Embauche d'un préparateur de commandes CDI 35 h | Embauche d'un salarié à temps plein : classification issue de la convention confirmée (si elle en a une), régime, établissement |
| A02 | R1 | M — Mécanisme universel · valeurs du Market | Cadre au forfait jours | Régime au forfait en jours, si le Market le permet (plafond, repos fournis par les règles) |
| A03 | R1 | M — Mécanisme universel · valeurs du Market | Temps partiel 24 h | Temps partiel : bornes et heures au-delà de la durée contractuelle fournies par les règles du Market / de la convention |
| A04 | R1 | X — Extension métier + règles | Conducteur poids lourd (roulant) | Collaborateur dont le temps est mesuré par une source métier (ex. conduite) : extension métier + règles du Market |
| A05 | R1 | U — Universel | Avenant passage 35 h → 28 h au 1er du mois | identique (déjà universel) |
| A06 | R1 | C — Mécanisme universel · valeurs de convention / accord | Changement de catégorie (ouvrier → agent de maîtrise) | Changement de classification : règles conventionnelles applicables à la nouvelle catégorie à sa date d'effet |
| A07 | R2 | U — Universel | Salarié sur deux établissements | identique (déjà universel) |
| A08 | R1 | M — Mécanisme universel · valeurs du Market | CDD de remplacement d'un absent nommé | Contrat à durée limitée pour remplacer un absent : cas de recours fournis par le Market |
| A09 | R2 | U — Universel | Intérimaire sur le planning | identique (déjà universel) |
| A10 | R1 | U — Universel | Fin de contrat en cours de période | identique (déjà universel) |
| B01 | R1 | M — Mécanisme universel · valeurs du Market | Créneau de 11 h | Créneau dépassant la durée maximale quotidienne du Market (dérogations selon ses règles) |
| B02 | R1 | M — Mécanisme universel · valeurs du Market | 6e jour consécutif | Dépassement du nombre maximal de jours consécutifs (si le Market le fixe) |
| B03 | R1 | M — Mécanisme universel · valeurs du Market | Repos < 11 h entre deux créneaux | Repos entre deux journées inférieur au minimum du Market |
| B04 | R1 | M — Mécanisme universel · valeurs du Market | Semaine planifiée à 50 h | Semaine planifiée au-delà du maximum du Market |
| B05 | R1 | M — Mécanisme universel · valeurs du Market | Moyenne 12 semaines > 44 h | Moyenne sur période de référence au-delà du plafond du Market |
| B06 | R1 | M — Mécanisme universel · valeurs du Market | Temps partiel planifié au-delà du 1/10 | Temps partiel planifié au-delà de la limite d'heures en plus fixée par les règles |
| B07 | R2 | U — Universel | Publication d'une semaine | identique (déjà universel) |
| B08 | R2 | C — Mécanisme universel · valeurs de convention / accord | Modification d'un créneau publié la veille | Changement tardif d'un créneau publié : délai de prévenance de la convention / de la politique |
| B09 | R2 | U — Universel | Copier une semaine partiellement bloquée | identique (déjà universel) |
| B10 | R2 | U — Universel | Sureffectif volontaire | identique (déjà universel) |
| B11 | R2 | U — Universel | Besoin non couvert le jour même | identique (déjà universel) |
| B12 | R1 | U — Universel | Planifier un salarié en congé approuvé | identique (déjà universel) |
| C01 | R1 | M — Mécanisme universel · valeurs du Market | Pas de pause sur 7 h | Pause obligatoire absente au-delà du seuil fixé par le Market |
| C02 | R2 | U — Universel | Pause de 50 min au lieu de 30 | identique (déjà universel) |
| C03 | R2 | U — Universel | Sortie 14:00–15:00 (rendez-vous), retour | identique (déjà universel) |
| C04 | R2 | U — Universel | Deux périodes (coupure) planifiées | identique (déjà universel) |
| C05 | R1 | U — Universel | Oubli de sortie | identique (déjà universel) |
| C06 | R1 | U — Universel | Pointage depuis un autre site | identique (déjà universel) |
| C07 | R2 | U — Universel | Pointage d'arrivée 10 min avant le créneau | identique (déjà universel) |
| C08 | R1 | M — Mécanisme universel · valeurs du Market | Arrondis de pointage | Arrondis de pointage : interdits ou encadrés selon le Market |
| C09 | R1 | U — Universel | Travail de nuit à cheval sur minuit | identique (déjà universel) |
| C10 | R2 | U — Universel | Pointage ouvert depuis 1 mois | identique (déjà universel) |
| C11 | R2 | U — Universel | Régime B (déclaration journalière) | identique (déjà universel) |
| C12 | R1 | U — Universel | Pointage pendant un congé | identique (déjà universel) |
| D01 | R2 | U — Universel | Retard 20 min justifié (train) | identique (déjà universel) |
| D02 | R1 | U — Universel | Retard 2 h, non justifié | identique (déjà universel) |
| D03 | R1 | U — Universel | **Départ anticipé 2 h, rendez-vous médical** | identique (déjà universel) |
| D04 | R1 | M — Mécanisme universel · valeurs du Market | Départ anticipé malade, arrêt de travail le lendemain | Départ anticipé pour maladie puis arrêt : types d'absence maladie du Market |
| D05 | R2 | U — Universel | Ne vient pas, prévient à 8 h | identique (déjà universel) |
| D06 | R1 | U — Universel | Absence non justifiée journée | identique (déjà universel) |
| D07 | R2 | M — Mécanisme universel · valeurs du Market | Absent sans nouvelles 3 jours | Absence prolongée sans nouvelles : procédure éventuelle selon le Market (aucune automatique) |
| D08 | R2 | U — Universel | Retard puis départ anticipé le même jour | identique (déjà universel) |
| D09 | R1 | M — Mécanisme universel · valeurs du Market | Absent un jour férié planifié | Absence un jour férié planifié : traitement selon le calendrier et les règles du Market / de la convention |
| D10 | R2 | U — Universel | Retard dans la tolérance | identique (déjà universel) |
| D11 | R2 | U — Universel | Arrivée en avance et départ à l'heure | identique (déjà universel) |
| D12 | R1 | M — Mécanisme universel · valeurs du Market | Salarié parti en accident du travail | Accident survenu au travail : type d'absence légal du Market |
| D13 | R2 | U — Universel | Absence présumée puis pointage oublié prouvé | identique (déjà universel) |
| D14 | R2 | U — Universel | Interruption non revenue (part à 15 h « pause ») | identique (déjà universel) |
| E01 | R1 | M — Mécanisme universel · valeurs du Market | Demande de 3 jours de congés payés | Demande de plusieurs jours de congés : unité de décompte du Market (ex. ouvrables / ouvrés / heures) |
| E02 | R1 | U — Universel | Demi-journée de congés | identique (déjà universel) |
| E03 | R1 | U — Universel | Absence de 2 h (rendez-vous) | identique (déjà universel) |
| E04 | R1 | M — Mécanisme universel · valeurs du Market | Maladie 5 jours avec arrêt | Absence maladie avec justificatif : règles du Market |
| E05 | R1 | M — Mécanisme universel · valeurs du Market | Acquisition CP pendant la maladie | Acquisition de congés pendant une absence : selon les règles du Market |
| E06 | R1 | M — Mécanisme universel · valeurs du Market | Période de référence juin–mai | Période de référence des congés fixée par le Market / un accord |
| E07 | R1 | M — Mécanisme universel · valeurs du Market | Report de congés non pris | Report de congés non pris : règles du Market / d'accord |
| E08 | R1 | M — Mécanisme universel · valeurs du Market | Fractionnement | Fractionnement / règles de prise : Market / accord |
| E09 | R2 | U — Universel | Congé annulé après approbation | identique (déjà universel) |
| E10 | R1 | M — Mécanisme universel · valeurs du Market | Mariage du salarié | Événement familial : types et durées fournis par le Market |
| E11 | R2 | U — Universel | Congé pendant une période de forte activité | identique (déjà universel) |
| E12 | R1 | M — Mécanisme universel · valeurs du Market | Jour férié pendant les congés | Jour férié pendant des congés : règles du Market |
| E13 | R1 | C — Mécanisme universel · valeurs de convention / accord | RTT | Jours de réduction du temps de travail : uniquement si un accord les prévoit |
| E14 | R2 | U — Universel | Solde insuffisant | identique (déjà universel) |
| E15 | R1 | U — Universel | Absence sans solde | identique (déjà universel) |
| E16 | R2 | M — Mécanisme universel · valeurs du Market | Congé maternité / paternité | Congés liés à la parentalité : types et durées du Market |
| F01 | R2 | U — Universel | Absent remplacé toute la journée | identique (déjà universel) |
| F02 | R2 | U — Universel | Remplacement partiel (10:00–17:00) | identique (déjà universel) |
| F03 | R1 | U — Universel | Remplaçant dépasse 10 h ou repos | identique (déjà universel) |
| F04 | R2 | U — Universel | Remplacement au-delà du besoin | identique (déjà universel) |
| F05 | R2 | U — Universel | Échange de créneaux entre salariés | identique (déjà universel) |
| F06 | R2 | U — Universel | Titulaire revient finalement à 11 h | identique (déjà universel) |
| F07 | R2 | U — Universel | Remplacement par un intérimaire | identique (déjà universel) |
| F08 | R2 | U — Universel | Couverture réelle vs prévue | identique (déjà universel) |
| G01 | R1 | M — Mécanisme universel · valeurs du Market | Semaine 9+9+9+8 = 35 h | Période dont le total égale exactement la durée de référence : aucune heure au-delà (stratégie de période) |
| G02 | R1 | M — Mécanisme universel · valeurs du Market | Semaine de 45 h, sans accord | Période au-delà de la référence : ventilation par le barème applicable (supplétif Market ou accord) |
| G03 | R1 | C — Mécanisme universel · valeurs de convention / accord | Accord d'entreprise à +10 % | Accord collectif modifiant le barème dans les limites du mode de la règle |
| G04 | R1 | X — Extension métier + règles | Conducteur roulant 46 h | Régime d'équivalence ou temps de service : stratégie dédiée (extension) + règles validées |
| G05 | R1 | M — Mécanisme universel · valeurs du Market | Contingent 220 h dépassé | Plafond annuel d'heures au-delà de la référence et repos acquis au-delà (si le Market les prévoit) |
| G06 | R1 | C — Mécanisme universel · valeurs de convention / accord | HS payées en repos (RCR) | Paiement remplacé par du repos : selon le Market / un accord |
| G07 | R1 | U — Universel | Semaine coupée par deux feuilles | identique (déjà universel) |
| G08 | R1 | M — Mécanisme universel · valeurs du Market | Absence (CP) dans une semaine de 41 h travaillées | Absence dans une période de décompte : assimilations définies par les règles |
| G09 | R1 | M — Mécanisme universel · valeurs du Market | Jour férié chômé dans la semaine | Jour férié chômé dans la période : assimilation selon les règles |
| G10 | R1 | M — Mécanisme universel · valeurs du Market | Temps partiel 24 h, semaine 27 h | Temps partiel dépassant la durée contractuelle : heures complémentaires selon les règles |
| G11 | R1 | M — Mécanisme universel · valeurs du Market | Temps partiel au-delà du 1/10 sans accord | Temps partiel au-delà de la limite légale : signalé selon les règles |
| G12 | R1 | M — Mécanisme universel · valeurs du Market | Forfait heures 39 h, semaine 42 h | Forfait en heures dépassé : stratégie `fixed_hours` |
| G13 | R1 | U — Universel | HS non autorisées par le manager | identique (déjà universel) |
| G14 | R1 | C — Mécanisme universel · valeurs de convention / accord | Aménagement sur 4 semaines | Aménagement sur plusieurs semaines : stratégie `averaging` selon accord |
| H01 | R1 | M — Mécanisme universel · valeurs du Market | Préparateur 22:00–05:00 | Travail dans la plage de nuit définie par le Market / un accord |
| H02 | R1 | M — Mécanisme universel · valeurs du Market | Devient travailleur de nuit | Statut de travailleur de nuit selon les critères du Market |
| H03 | R1 | M — Mécanisme universel · valeurs du Market | Travail le dimanche | Travail un jour de repos légal (ex. dimanche) : dérogations du Market |
| H04 | R1 | M — Mécanisme universel · valeurs du Market | Travail le 1er mai | Jour férié à régime particulier du Market (ex. chômé et majoré) |
| H05 | R1 | C — Mécanisme universel · valeurs de convention / accord | Travail un autre férié | Autre jour férié : traitement selon convention / accord |
| H06 | R2 | M — Mécanisme universel · valeurs du Market | Férié en Alsace-Moselle | Jours fériés propres à une région du Market (périmètre géographique) |
| H07 | R1 | M — Mécanisme universel · valeurs du Market | Plage de nuit modifiée par la Company | Plage de nuit modifiée par la Company dans les bornes du Market |
| H08 | R1 | C — Mécanisme universel · valeurs de convention / accord | Nuit et HS cumulées | Cumul de majorations : selon les règles de la convention |
| I01 | R1 | M — Mécanisme universel · valeurs du Market | Prise d'un repos compensateur (COR) | Prise d'un repos acquis (compteur) prévu par le Market |
| I02 | R1 | C — Mécanisme universel · valeurs de convention / accord | Récupération d'heures (accord) | Récupération d'heures selon accord |
| I03 | R1 | M — Mécanisme universel · valeurs du Market | Repos hebdomadaire < 35 h | Repos hebdomadaire inférieur au minimum du Market |
| I04 | R1 | M — Mécanisme universel · valeurs du Market | Repos de nuit compensateur | Contrepartie au travail de nuit selon les règles |
| I05 | R2 | U — Universel | Jour de pont accordé par l'entreprise | identique (déjà universel) |
| I06 | R1 | M — Mécanisme universel · valeurs du Market | Forfait jours : jours de repos | Jours de repos d'un forfait en jours |
| J01 | R1 | U — Universel | Correction d'un pointage d'une semaine validée | identique (déjà universel) |
| J02 | R1 | U — Universel | Arrêt de travail reçu 10 jours après | identique (déjà universel) |
| J03 | R1 | U — Universel | Règle conventionnelle publiée rétroactivement | identique (déjà universel) |
| J04 | R1 | U — Universel | Avenant signé avec date d'effet passée | identique (déjà universel) |
| J05 | R2 | U — Universel | Congé approuvé par erreur puis annulé après la date | identique (déjà universel) |
| J06 | R1 | U — Universel | Paie déjà calculée, correction de feuille | identique (déjà universel) |
| J07 | R2 | U — Universel | Changement de manager en cours de période | identique (déjà universel) |
| J08 | R1 | C — Mécanisme universel · valeurs de convention / accord | Changement de convention de la Company | Changement de convention de la Company : transition datée |
| K01 | R2 | U — Universel | Deux managers décident le même incident | identique (déjà universel) |
| K02 | R1 | U — Universel | Absence approuvée et pointage le même jour | identique (déjà universel) |
| K03 | R2 | U — Universel | Salarié justifie pendant que le manager qualifie | identique (déjà universel) |
| K04 | R1 | U — Universel | Absence partielle recouvrant du travail pointé | identique (déjà universel) |
| K05 | R2 | U — Universel | Créneau modifié après l'incident | identique (déjà universel) |
| K06 | R1 | U — Universel | Deux absences qui se chevauchent | identique (déjà universel) |
| L01 | R1 | U — Universel | Variables du mois | identique (déjà universel) |
| L02 | R1 | U — Universel | Absence injustifiée sans code | identique (déjà universel) |
| L03 | R1 | U — Universel | Export vers un logiciel de paie | identique (déjà universel) |
| L04 | R2 | U — Universel | Reporting des heures de nuit | identique (déjà universel) |
| L05 | R2 | U — Universel | Coût du sureffectif | identique (déjà universel) |
| L06 | R1 | U — Universel | Clôture mensuelle | identique (déjà universel) |
| L07 | R2 | U — Universel | Retards du mois | identique (déjà universel) |
| L08 | R1 | M — Mécanisme universel · valeurs du Market | Variables d'un forfait jours | Variables d'un forfait en jours |
| M01 | R1 | U — Universel | Publier une règle Market | identique (déjà universel) |
| M02 | R1 | C — Mécanisme universel · valeurs de convention / accord | Ajouter une convention (IDCC 0016) | Ajout d'une convention au référentiel Platform |
| M03 | R2 | U — Universel | JobDomain Logistique propose des conventions | identique (déjà universel) |
| M04 | R1 | M — Mécanisme universel · valeurs du Market | Company tente d'abaisser le repos quotidien | Company tentant d'affaiblir une règle d'ordre public du Market |
| M05 | R2 | U — Universel | Company comprend ses règles effectives | identique (déjà universel) |
| M06 | R1 | U — Universel | Market sans règles vérifiées (ex. MA) | identique (déjà universel) |
| N01 | R2 | U — Universel | Je serai en retard (prévenir) | identique (déjà universel) |
| N02 | R2 | U — Universel | Je pars plus tôt (demander) | identique (déjà universel) |
| N03 | R2 | U — Universel | J'ai oublié de pointer | identique (déjà universel) |
| N04 | R2 | U — Universel | Voir mes heures de la semaine et mes HS | identique (déjà universel) |
| N05 | R2 | M — Mécanisme universel · valeurs du Market | Voir mes soldes (CP, RTT, COR) | Voir ses soldes (congés et compteurs de repos définis par les règles) |
| N06 | R2 | U — Universel | Déposer un justificatif (arrêt) | identique (déjà universel) |
| N07 | R2 | U — Universel | Échanger un créneau | identique (déjà universel) |
| N08 | R2 | U — Universel | Contester une décision | identique (déjà universel) |
| N09 | R2 | U — Universel | Pointer sans réseau | identique (déjà universel) |
| N10 | R2 | U — Universel | Voir pourquoi on me demande une justification | identique (déjà universel) |
| N11 | R3 | U — Universel | Notifications groupées | identique (déjà universel) |
| N12 | R2 | U — Universel | Ma décision a été prise | identique (déjà universel) |
| O01 | R2 | U — Universel | « Qui manque maintenant ? » | identique (déjà universel) |
| O02 | R2 | U — Universel | Valider la journée d'une équipe | identique (déjà universel) |
| O03 | R2 | U — Universel | Traiter un absent depuis le créneau | identique (déjà universel) |
| O04 | R2 | U — Universel | Prévoir la semaine suivante sous contraintes | identique (déjà universel) |
| O05 | R2 | U — Universel | Voir le coût / volume d'HS de l'équipe | identique (déjà universel) |
| O06 | R2 | U — Universel | Déléguer la validation pendant mes congés | identique (déjà universel) |

## Scénarios ajoutés pour la portabilité (P)
| # | R | Situation | Attendu | Critère UI |
|---|---|---|---|---|
| P01 | R1 | Company d'un Market sans aucune règle validée (ex. Royaume-Uni [C]) | toutes les fonctions universelles marchent ; contrôles « non vérifiables » ; aucune valeur présentée comme légale | bandeau « règles du pays non configurées » ; aucun 0 trompeur |
| P02 | R1 | Création de créneaux depuis un modèle de semaine dans un autre fuseau que Paris | créneaux au fuseau du lieu de travail | heures affichées = heures du modèle dans le fuseau local (défaut actuel : Paris forcé [C]) |
| P03 | R2 | Nouveau JobDomain créé par Platform (ex. Restauration) sans code | presets, postes, modèles, conventions suggérées disponibles | création d'une Company du JobDomain sans déploiement |
| P04 | R1 | Convention confirmée par la Company mais non validée dans Leezr | règles Market seules ; signalement | « convention reconnue, règles en cours de validation » |
| P05 | R1 | Deux collaborateurs de la même Company avec des régimes différents (temps plein / forfait / temps partiel) | chaque compteur suit la stratégie du régime de chacun | feuilles et compteurs distincts, origine visible |
| P06 | R2 | Extension métier désactivée (ex. temps de conduite) | le noyau fonctionne sans elle ; les faits propres à l'extension ne sont plus attendus | aucune erreur ; écrans sans les éléments de l'extension |
| P07 | R1 | Jour férié régional (périmètre géographique d'un Market) | appliqué aux seuls établissements du périmètre | calendrier par établissement |
| P08 | R1 | Règle dont le mode diffère selon le Market (ordre public ici, supplétive ailleurs) | résolution selon le mode du Market de la Company | « Mes règles » : origine et « modifiable ? » corrects dans les deux Markets |
