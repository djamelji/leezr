# B — Matrice des scénarios exécutés

Clone marqué `leezr_audit_ga1`, servi sur `127.0.0.1:8885` avec l'antivirus simulé (uniquement là).

**Horloge réelle : jeudi 26/11/2026, vers 16 h–18 h (Paris).**

**Personas.**

| Persona | Compte | Remarque |
|---|---|---|
| Propriétaire | `owner@` | |
| RH distincte | `rh-nopay@` | |
| Paie | `pay@` | |
| Manager | `manager@` | « Manager equipe », 4 rapports directs |
| Salarié horaire en mode déclaratif | Sal | |
| Forfait jours | Lucie | |
| Multi-fonctions | Collab | Livreur + Formateur interne, fonction terminée au 06/12 |
| Indépendant | Ilyes | |
| Consultation | `consultation@` | |
| Exploitation | `ops@` | |
| Propriétaires d'autres sociétés | Restauration (106), Coiffure (107), GB (109) | |
| Platform, non super-admin | `gov-mgr` | |
| Platform, super-admin | `admin@leezr.com` | clone seulement, lecture |

**Légende des statuts.** ✅ conforme · ⚠️ partiel · ❌ anomalie (renvoi au registre C) · ⏸ non exécuté (voir H).

## 1. Collaborateurs, contrats, statuts, modes de suivi

| # | Contexte | Rôle | Action | Attendu | Constaté | Intermodules | Preuve | Statut |
|---|---|---|---|---|---|---|---|---|
| P-1 | Fiche de Sal (CDI 35 h) | propriétaire | ouvrir les 5 onglets | contrat, régime, mode et origine lisibles | « Déclaration des heures — personnalisé », exception individuelle motivée, convention « aucune » expliquée | — | `people-horaire-*.jpg` | ✅ |
| P-2 | Fiche de Lucie (forfait 218 j) | propriétaire | idem | suivi en jours hérité du régime | « Suivi en jours — hérité du régime du contrat » ; aucun solde de forfait calculé (période de référence absente) | Mon activité : « Confirmer ma journée » | `people-forfait-*`, `me-forfait-mobile.jpg` | ✅ |
| P-3 | Fiche de Collab (2 fonctions) | propriétaire | onglet Informations & emploi | fonctions datées, heures par fonction | Livreur + Formateur interne, heures comptées une fois | Planning : fonction terminée refusée le 09/12 (motif affiché) | `people-multi-*` | ✅ |
| P-4 | Ilyes, contrat freelance | propriétaire | fiche + Mon activité | statut indépendant, pas de paie ni de congés | statut salarié, pointage, CP et RTT acquis, période de paie ; « à vérifier » affiché | Soldes, pré-paie | `people-indep-*`, `me-indep.jpg` | ❌ GA-19 |
| P-5 | Collab (rôle Dispatcher) | Collab | menu | accès à « Mon activité » | absent du menu, accessible par l'URL | — | crawl | ❌ GA-21 |
| P-6 | Création, invitation, avenants, signature, fin de contrat | — | — | — | non exécuté | — | — | ⏸ |

## 2. Absences (priorité)

| # | Contexte | Rôle | Action | Attendu | Constaté | Intermodules | Preuve | Statut |
|---|---|---|---|---|---|---|---|---|
| A-1 | Écran Absences › Types | propriétaire | lire la liste | catalogue d'absences, politique visible | onglet « Types de congés », bouton « Nouveau type de congé », politique invisible dans la liste | — | `abs-a0-types-tab.jpg` | ❌ GA-24, GA-34 |
| A-2 | Création dans le tiroir | propriétaire | 5 types : autorisée (min), à examiner (h), AT (j, 48 h, prolongeable), trajet, personnelle | 201, politique enregistrée | 201 ×5, relus à l'identique (le 6ᵉ, « Autre », non créé : défaut du script, non du produit) | — | `abs-a1-type-*.jpg` | ✅ |
| A-3 | Type système « Congé maladie » | propriétaire | lire la politique effective | maladie + justificatif | `other`, non requis, non prolongeable ; corrigé par le propriétaire (200) | 42 types sans politique sur leezr | `absences.json` A2–A4 | ❌ GA-10 |
| A-4 | 15 min (10:00–10:15), Sal, 07/12 | manager (dialogue) | déclarer | 15 min, pas de journée | 201 ; journée : 15 min d'absence, temps prévu conservé | disponibilité ✅ (format naïf) / ❌ (format calendrier) | `abs-c-c1-15min.jpg` | ✅ / ❌ GA-08 |
| A-5 | 2 h (14–16) | manager | déclarer | 120 min | 201 ; 120 min | — | — | ✅ |
| A-6 | Journée maladie, 08/12 | manager | déclarer | 1 jour, justificatif attendu sous 48 h | 201 ; journée 510 min ; `expected` | solde maladie −1 | `abs-c-c3-maladie.jpg` | ✅ / ❌ GA-16, GA-23 |
| A-7 | Plusieurs jours, AT du 9 au 11/12 | manager | déclarer | 3 jours ouvrés | 201 ; `j=300` ; journées à 510 min | solde AT −3 | — | ✅ / ❌ GA-16 |
| A-8 | Nuit 23:00–02:00 sur poste 22:00–06:00 | manager | déclarer | 180 min sur le poste | 60 min sur le 08 ; 00–02 rattaché au 09 sans poste ; 00–06 reste « à venir » | incidents / feuille | `absences.json` D4 | ❌ GA-07 |
| A-9 | Deux créneaux le même jour (10–11 et 13–14) | manager | déclarer | 2 absences partielles | 201 ×2, mais la personne n'avait **aucun** créneau ce jour (création refusée : sureffectif / fonction échue) | — | D5 | ⚠️ GA-27 |
| A-10 | Heures sur un type en jours | manager | déclarer | refus expliqué | enregistrement bloqué, types proposés, dont maternité et paternité | — | C7 | ✅ / ❌ GA-23 |
| A-11 | Chevauchement 10:05–10:10 | manager | déclarer | refus | 422 « chevauchent » | — | C8 | ✅ |
| A-12 | Hors créneau 18–19 | manager | déclarer | avertissement | 201, aucun avertissement | disponibilité | C9 | ⚠️ GA-27 |
| A-13 | Annulation puis rectification | manager | annuler 2 h, redéclarer 14:30–16:00 | journée recalculée | 105 min | — | E1–E3 | ✅ |
| A-14 | Salarié qui annule une absence déclarée | salarié | API | refus | 403 | — | E4 | ✅ |
| A-15 | Retard + départ anticipé (pointage 10–14 sur 08–16) | détection isolée | `presence-local-check --apply --notify` | 2 incidents de 120 min | créés ; notifications au propriétaire et à l'exploitation | journée : 240 min « à qualifier » | `chain.json` P3–P5 | ✅ |
| A-16 | Qualification en absence partielle | manager | décider | absence typée | 403 (permission absente du rôle) | — | Q1, Q2 | ❌ GA-20 |
| A-17 | Absence pendant une période validée | — | — | régularisation | non exécuté (aucune période validée pour les personas ; la seule validée a été exportée en fin de recette) | — | — | ⏸ |
| A-18 | Multi-fonction, absence journée | — | — | — | couvert par la campagne G (D3), non rejoué | — | — | ⏸ |

## 3. Justificatifs

| # | Action | Attendu | Constaté | Preuve | Statut |
|---|---|---|---|---|---|
| J-1 | Le salarié (mobile) ouvre « Mes absences » | dossiers attendus visibles | 3 attendus | `jus-1-*.jpg` | ✅ |
| J-2 | Envoi d'EICAR | refus, rien conservé | 422 « refusé par l'analyse antivirus », 0 document | J2, J2b | ✅ |
| J-3 | Envoi d'un PDF valide | `submitted` | 201 | `jus-3-valide.jpg` | ✅ |
| J-4 | Lecture du contenu par 8 profils | salarié et RH uniquement | salarié / RH / propriétaire 200 ; manager 403 ; paie, exploitation, collègue, autre société 404 | J4 | ✅ |
| J-5 | La RH trouve les justificatifs à examiner | une file | aucune mention dans l'écran Absences | `jus-4-rh-demandes.jpg` | ❌ GA-09 |
| J-6 | Refus avec motif, puis nouvelle transmission, puis acceptation | — | `refused` (motif visible du salarié), puis `submitted`, puis `accepted` ; le manager ne peut pas accepter (403) | J7–J10b | ✅ |
| J-7 | Échéance dépassée (date déplacée sur le clone), commande isolée `--apply` | `late`, jamais « injustifiée » | `late` ; autorisation inchangée | J11–J14 | ✅ |
| J-8 | Notifications attendues (attendu, reçu, décidé, retard) | dans la cloche | **aucune** | SQL `notification_events` | ❌ GA-06 |
| J-9 | Demande de complément par le manager | redevient « attendu » | 200 `expected` | J16 | ✅ |
| J-10 | Prolongation chevauchant l'AT | refus | 422 | J17 | ✅ |
| J-11 | Historique RH / salarié, journal société | complet / filtré | 11 événements RH, 7 pour le salarié ; 9 actions auditées | J18–J20 | ✅ |

## 4. Planning et conformité

| # | Action | Attendu | Constaté | Statut |
|---|---|---|---|---|
| K-1 | Nuit + matin avec 2 h de repos | refus | création du 2ᵉ créneau refusée (repos 11 h) | ✅ |
| K-2 | Créneau de 13 h | refus | refusé (maximum 10 h) | ✅ |
| K-3 | Publication de semaines (FR) par API sans accusé | « conforme », « non conforme » ou accusé requis | 200, statut « non vérifié », aucun accusé | ❌ GA-15 |
| K-4 | Modifier un créneau publié pour créer une infraction | refus | 422 « Only draft shifts can be modified » (en anglais) | ✅ / ❌ GA-29 |
| K-5 | Manager d'équipe qui publie pour des personnes hors équipe | refus | publié | ❌ GA-05 |
| K-6 | 7 jours consécutifs avec le 1er janvier | alerte de repos hebdomadaire et jour férié | 1er jour refusé (sureffectif) ; règle société « 2 jours de repos » en avertissement ; **1er janvier non signalé** | ⚠️ GA-15 |
| K-7 | Remplacement par une personne en congé | refus | 422, message en anglais | ✅ / ❌ GA-29 |
| K-8 | Glisser-déposer, modèles, copie de semaine, échanges, changement d'heure, multi-fuseaux | — | non rejoués (couverts par l'E2E existant ; voir H) | ⏸ |

## 5. Feuilles de temps, pré-paie (C4 / C6), congés (C5)

| # | Action | Attendu | Constaté | Statut |
|---|---|---|---|---|
| T-1 | Feuille du 23 au 29/11 de Sal (RH sans paie) | — | 403 (`time_manage` requis) : la RH ne peut pas générer de feuille | ⚠️ (conception des rôles) |
| T-2 | Même feuille par le propriétaire, approuvée et verrouillée le 26/11 | refus avant la fin de période | approuvée et verrouillée | ❌ GA-14 |
| T-3 | Pré-paie de novembre avec la feuille hebdomadaire verrouillée | ligne de Sal | exclu (« No locked timesheet ») | ❌ GA-02 |
| T-4 | Feuille mensuelle de Collab avec retard et départ non qualifiés | blocage | approuvée et verrouillée | ❌ GA-03 |
| T-5 | Ligne de paie de Collab | heures non qualifiées sans montant | 111,26 € inclus dans le brut | ❌ GA-04 |
| T-6 | Validation avec une note ; export ; réouverture | refus (54 exclus) | validée ; exportée ; réouverture refusée après export | ❌ GA-01 |
| T-7 | Valorisation de l'absence | identique à la journée | 420 min contre 510 min | ❌ GA-28 |
| C-1 | Solde de Bob : écran contre grand livre | égal | 20 j disponibles, égal | ✅ |
| C-2 | Soldes de Sal | — | maladie −2, AT −3 | ❌ GA-16 |
| C-3 | Aperçu de clôture, société 1 | hypothétique, bloqué | « Hypothèse seulement : 3 personne(s) perdraient 60 jour(s) » ; bloqué | ✅ |
| C-4 | Acquisition de décembre lancée 2 fois | idempotente | 134 → 134 écritures | ✅ |
| C-5 | Acquisition de mars 2027 | refus | acceptée, 44 salariés crédités | ❌ GA-18 |
| C-6 | Estimation d'un congé du samedi au lundi | jours ouvrés ou ouvrables | 3 jours calendaires (avertissement « à vérifier ») | ❌ GA-17 |

## 6. Platform, Markets, métiers

| # | Persona | Action | Constaté | Statut |
|---|---|---|---|---|
| G-1 | `gov-mgr` / super-admin | Market FR › Règles | 37 règles « à revoir », 0 validée ; référentiel essentiel « présent » ; aucun droit de revue juridique (`can_legal_review = false`, même pour le super-admin) | ⚠️ D-1 |
| G-2 | idem | Market GB › Règles | « essentiel incomplet : 5 règle(s) manquante(s) » ; société GB sans aucune page Workforce | ✅ (honnête) |
| G-3 | idem | Modules Planning / Congés & Absences | identité, dépendances, sociétés ; descriptions du manifeste en anglais | ⚠️ GA-29 |
| G-4 | idem | Référentiels Workforce | lecture seule ; convention Métallurgie « à revoir, non appliquée » | ✅ |
| G-5 | Restauration, Coiffure | crawl de 12 pages et 23 onglets chacune | 0 erreur, 0 réponse 4xx/5xx | ✅ |
| G-6 | `support-only` | menu | aucune page Workforce (attendu) | ✅ |

## 7. Crawl des menus réels (16 personas)

- **Volume** : 91 visites de pages et 192 onglets cliqués ; 19 pages distinctes.
- **Erreurs** : 0 erreur JavaScript, 0 réponse 5xx.
- **Réponses 4xx** : uniquement `/api/workforce/reporting`, pour 4 profils (GA-32).

Mesures détaillées par page et par onglet : `traces/crawl-all.json`.
