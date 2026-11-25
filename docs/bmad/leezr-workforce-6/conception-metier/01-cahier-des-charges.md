# 01 — Cahier des charges Workforce consolidé

Sources : demandes initiales (`../audit-produit-reel/01`), référence TramitApp (`../16-reference-tramitapp.md`),
politiques de temps (`../21`), gouvernance Platform (`../24`), décisions ADR-561→906, demande de refonte du 2026-11-25.
Le périmètre est celui d'un **logiciel professionnel de gestion du personnel** (temps, présence, absences, planning,
préparation de paie) intégré à Leezr — pas d'un moteur de paie certifié (ADR-561 : Leezr n'est pas un logiciel RH ;
Workforce est un module horizontal en stabilisation).

## 1. Acteurs
| Acteur | Ce qu'il attend du produit |
|---|---|
| Salarié (mobile d'abord) | savoir où et quand il travaille, pointer, voir ses heures et ses soldes, demander, justifier, suivre les décisions, recevoir ses documents |
| Manager de site / chef d'équipe | savoir qui est là maintenant, traiter un absent, remplacer, valider la journée, corriger avec motif |
| Responsable d'exploitation | couvrir les besoins (postes, sites, catégories), anticiper, arbitrer sureffectif / sous-effectif, coûts |
| Responsable RH | règles applicables, contrats et avenants, absences et soldes, qualifications, conformité, préparation de paie |
| Gestionnaire de paie / cabinet | variables de paie fiables, datées, expliquées, exportées vers son logiciel |
| Administrateur Company | configurer l'entreprise sans connaître l'architecture réglementaire |
| Administrateur Platform | gouverner Markets, conventions, référentiels, presets JobDomain, versions et validations |

## 2. Exigences fonctionnelles (F) — numérotées, chacune reliée aux scénarios du doc 06
### F1 Référentiel des personnes et des contrats
- F1.1 Fiche salarié unique (avec ou sans compte), données canoniques (ADR-858/859) — **existe** [C].
- F1.2 Contrat : type, dates, **catégorie professionnelle**, **coefficient / niveau** de la convention, **régime de temps
  de travail** (hebdomadaire 35 h, temps partiel, forfait heures, forfait jours, cycle, aménagement pluri-hebdomadaire,
  équivalence transport), horaire de référence, convention et accords applicables, établissement d'affectation,
  rémunération — **partiel** (type, modèle, heures, convention, salaire seulement) [C].
- F1.3 Avenants datés qui modifient ces éléments sans réécrire le passé — **existe** pour les champs actuels [C].
- F1.4 Plusieurs régimes dans une même Company (cadre au forfait jours, ouvrier à 35 h, roulant en équivalence, temps
  partiel) — **non** : le régime n'est pas modélisé [C].

### F2 Règles applicables (moteur réglementaire et conventionnel)
- F2.1 Résoudre pour une personne, un jour et un fait, la règle applicable, sa valeur, sa source vérifiable, sa date
  d'effet, son statut de validation, et la chaîne qui l'explique — **principe existant** [C], **catalogue quasi vide** [C].
- F2.2 Aucune Company ne peut affaiblir une obligation légale ou conventionnelle d'ordre public — **existe** pour les
  natures `legal_min/legal_max` [C] ; à étendre à toutes les règles (doc 03).
- F2.3 Une règle non vérifiée n'est jamais appliquée : elle est « à compléter » et l'écran le dit [C] (principe ADR-799).

### F3 Planning
- F3.1 Besoins (postes, catégories, sites, créneaux), affectations, modèles, publication, couverture — **existe** [C].
- F3.2 Contrôles au moment de planifier : durées maximales, repos, amplitude, jours consécutifs, temps partiel
  (bornes contractuelles), compétences, absences — **partiel** (durées max, repos, absences) [C].
- F3.3 Remplacement : le titulaire reste absent (et qualifié), le remplaçant couvre ; la couverture prévue et réelle
  comptent une seule personne sur le poste — **partiel** (P0/P1) [C][O].
- F3.4 Déclarer depuis le créneau : absence (totale / partielle), retard prévu, départ anticipé, remplacement —
  **absent** [O].

### F4 Présence (pointage)
- F4.1 Pointage multicanal, pauses, interruptions, plusieurs périodes, rattachement au créneau — **existe** [C].
- F4.2 Faits constatés (retard, départ anticipé, absence présumée, sortie oubliée, travail hors planning) — **existe**
  (P0) [C].
- F4.3 Interruption (sortie pour un motif, retour) distincte d'une pause — **absent** [C].

### F5 Absences et congés
- F5.1 Types d'absence datés par Market / convention / Company : congés payés, RTT, maladie, AT/MP, maternité,
  paternité, événements familiaux, sans solde, formation, absence injustifiée, récupération, jour férié chômé —
  **partiel** (6 types) [C].
- F5.2 Absence **totale ou partielle** (heures), justificatif, qualification, décision motivée — **partiel** : la demande
  accepte des heures [O], mais une absence née d'un incident est toujours d'une journée [C].
- F5.3 Acquisition, période de référence, reports, plafonds, fractionnement, acquisition pendant la maladie —
  **partiel / non conforme** : acquisition mensuelle civile, reports non appliqués [C] ; décision juridique ouverte
  (`../41`) [D].

### F6 Temps validé et heures particulières
- F6.1 Journée de travail canonique : planifié, travaillé, pauses, interruptions, absences (totales / partielles),
  temps manquant non qualifié, temps validé — **partiel** [C] (doc 04).
- F6.2 Heures supplémentaires et complémentaires **par période légale** (semaine, cycle, période d'aménagement),
  tranches et taux issus des règles, contingent, contrepartie obligatoire en repos — **non conforme** [C].
- F6.3 Nuit, dimanche, jours fériés : mesurés (P1) [C] ; majorations et contreparties issues des règles — **absent**.
- F6.4 Repos compensateurs, récupération, compteurs (COR, RCR, récupération, modulation) — **absent** [C].

### F7 Validation et clôture
- F7.1 Feuille de temps : génération, soumission, validation, verrou, empreinte, réouverture tracée — **existe** [C].
- F7.2 Une feuille ne se valide pas tant qu'une journée doit être qualifiée — **existe** (P0) [C].
- F7.3 Validation **rétroactive** (correction après clôture) : régularisation sur période suivante, jamais réécriture
  silencieuse — **partiel** [C].

### F8 Préparation de paie (variables, pas de moteur de cotisations revendiqué)
- F8.1 Variables par salarié et période, issues des seules données validées et des décisions : heures normales, HS par
  tranche et taux, heures complémentaires, nuit, dimanche, férié, absences par motif (en heures et jours), indemnités
  déclenchées, compteurs de repos — **partiel** [C].
- F8.2 Codes d'absence et rubriques via un référentiel de correspondance par logiciel de paie — **partiel** (export
  universel) [C].

### F9 Demandes, décisions et notifications
- F9.1 Boîte unique (congés, corrections, présence, feuilles, échanges, frais, documents, avenants) — **existe** [C].
- F9.2 Décision motivée, tracée, notifiée au salarié — **existe** [C].

### F10 Reporting et pilotage
- F10.1 Mêmes chiffres partout, à partir des mêmes sources (P1) [C] ; indicateurs reliés à une action.

### F11 Gouvernance Platform / configuration Company
- F11.1 Platform gouverne Markets, conventions, accords-types, référentiels et presets avec versions et double
  validation [O] ; JobDomain = presets métier, **jamais** la convention par déduction [C] (ADR-799).
- F11.2 Company : comprend ses règles effectives, leur origine, ce qu'elle peut changer ; configure sans jargon.

## 3. Exigences non fonctionnelles
- N1 **Aucune règle inventée** : source vérifiable, champ d'application, date d'effet, statut de validation.
- N2 **Aucun effacement** : un fait, une décision ou une heure travaillée n'est jamais écrasé ; on qualifie, on corrige
  avec motif, on régularise.
- N3 **Explicabilité** : toute valeur de paie ou de compteur se justifie (règle, version, faits, décision).
- N4 **Datation** : tout est rejouable à une date (contrat, règle, convention, avenant, politique).
- N5 Multi-tenant strict, RBAC par domaine et périmètre, un JobDomain par Company, modules à dépendances automatiques.
- N6 Pas de double saisie : une information connue n'est jamais redemandée (PP2).
- N7 Mobile d'abord pour le salarié, actions au plus près de la situation pour le manager (PP3/PP4).

## 4. Hors périmètre (assumé)
Calcul des cotisations et bulletins certifiés (le module Paie existant reste « préparation / simulation »), DSN
(inchangée), gestion des tachygraphes en tant qu'appareil (lecture de fichiers : à étudier, doc 05), Markets non
vérifiés (aucune règle tant qu'aucune source n'est validée).
