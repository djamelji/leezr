# C — Registre d'anomalies (audit global Workforce, 2026-11-26)

Clone marqué `leezr_audit_ga1` (copie de leezr + jeux de recette L2, CU, Restauration, Coiffure, GB). Preuves :
`traces/*.json` (réponses, notes horodatées), `captures/*.jpg`, scripts `scenarios/ga-*.mjs` (rejouables).
Les constats « configuration » ont été recoupés sur la base locale `leezr` **en lecture SQL seule**.

Priorités :
- **P0** : rend une fonction métier fausse ou dangereuse en production (argent, données légales), sans garde-fou ;
- **P1** : défaut majeur d'un parcours principal ou d'une règle métier ;
- **P2** : défaut réel au contournement possible ;
- **P3** : finition.

Chaque entrée précise si la cause racine est **prouvée** (code + reproduction) ou une **hypothèse**.

---

## P0

### GA-01 — Une pré-paie est validée puis exportée alors que 54 salariés sur 55 en sont exclus
- **Page / fonction** : Préparation de la paie › période de novembre — validation, export (C6).
- **Reproduction** (`ga-payroll.mjs`, `ga-payroll2.mjs`, rôle Gestionnaire paie) :
  1. Période 13 (novembre), 54 anomalies de niveau `error` « No locked timesheet found for … ».
  2. Une seule ligne, celle de Collab.
  3. Calcul brut→net, puis `validate` avec `validation_note: "ok"` → **200 validated**.
  4. `export` → **200 exported**.
  5. `reopen` → 422 « Période déjà exportée : elle ne se rouvre pas ».
- **Attendu** : impossible de valider une période qui exclut des salariés sans décision explicite par salarié (« hors paie ce mois », avec motif). Une note libre ne suffit pas.
- **Constaté** :
  - les anomalies bloquantes de la période sont levées par **n'importe quelle note** ;
  - l'export est définitif ;
  - le fichier exporté couvre 1 salarié sur 55.
- **Cause racine (prouvée)** : `ValidatePayrollUseCase` exige seulement une `validation_note` quand la période porte des anomalies `error`. Les exclusions sont des anomalies de période, pas des décisions.
- **Modules** : pré-paie, export, régularisations (la correction ne peut plus passer que par une période suivante).
- **Recommandation** :
  - chaque salarié actif est soit en ligne, soit exclu par une décision nominative avec motif ;
  - une période ne se valide qu'à couverture complète ;
  - l'export reprend ce récapitulatif.
- **Risque de régression** : moyen (tests de validation C6 et parcours E2E paie à adapter).

### GA-02 — La pré-paie mensuelle ignore les feuilles de temps hebdomadaires du produit
- **Page / fonction** : Préparation de la paie (calcul) ; Temps & pointages › Feuilles de temps.
- **Reproduction** (`ga-chain.mjs` T1–T3, `ga-chain2.mjs` U1–U2) :
  1. Feuille du 23 au 29/11 de Sal créée, soumise, approuvée et **verrouillée**.
  2. Recalcul de la période de novembre → Sal reste exclu (« No locked timesheet found for Sal Arie »).
  3. L'écran affiche « Calculé 0 salarié ».
- **Constaté sur leezr (SQL, lecture)** : 8 feuilles hebdomadaires contre 3 mensuelles. Les validations proposées dans « Demandes & validations » sont hebdomadaires (« Feuille de temps du 26 oct. au 1 nov. »).
- **Cause racine (prouvée)** : `ComputePayrollUseCase` cherche **une** feuille verrouillée couvrant toute la période (`period_start <=` début ET `period_end >=` fin). Elle n'agrège jamais plusieurs feuilles. L'écran de génération est par salarié, à dates libres, sans lien avec la période de paie.
- **Impact** : une société au rythme hebdomadaire ne peut pas préparer sa paie. Pour 55 salariés en mensuel, il faut **220 opérations manuelles** par mois (générer, soumettre, approuver, verrouiller).
- **Recommandation** : la paie agrège les feuilles verrouillées qui couvrent exactement la période (sans trou ni chevauchement), ou bien une génération par lot alignée sur la période. Le message d'exclusion doit être traduit et dire quoi faire.
- **Risque** : élevé (cœur du calcul ; à traiter avec GA-01 et GA-03).

---

## P1

### GA-03 — Le temps manquant d'un retard ou d'un départ anticipé ne bloque ni la feuille ni la paie
- **Reproduction** (`ga-chain.mjs` P1–Q4, `ga-payroll.mjs` M1–M4) :
  1. Collab est planifié 08:00–16:00 et pointé 10:00–14:00 ; la détection crée un retard et un départ anticipé, non qualifiés.
  2. La journée affiche `missing_to_qualify = 240`.
  3. Feuille mensuelle générée, puis soumise, approuvée et verrouillée (200 à chaque étape).
  4. Ligne de paie : salaire mensuel plein, aucune anomalie « présence à qualifier ».
- **Attendu** : invariant **I4** (doc 12), soit « pas de validation avec du temps manquant non qualifié ».
- **Cause racine (prouvée)** :
  - les incidents `late_arrival` et `early_departure` sont créés avec `blocks_timesheet = 0` ;
  - `PresenceTimesheetGuard::openBlocking` et `summary()['to_qualify']` ne retiennent que les incidents bloquants (absence présumée, oubli de sortie, conflits).
- **Recommandation** : tout temps prévu non couvert, partiel compris, est à qualifier avant approbation. Une feuille ne peut être approuvée qu'une fois la période terminée (voir GA-14).
- **Risque** : moyen (feuilles et paie, tests ADR-905).

### GA-04 — Des heures non qualifiées deviennent un montant dans le brut exporté
- **Reproduction** (`ga-payroll.mjs` M4) : la ligne de Collab porte `overtime_unqualified_minutes = 270` et `overtime_qualified = false`, mais `overtime_cents = 11126` (111,26 €) est inclus dans `gross_basis_cents`. Cette ligne a été exportée (GA-01).
- **Attendu** (consigne de l'audit) : « un élément non qualifié ou non vérifiable juridiquement ne devient pas silencieusement un montant fiable ».
- **Cause (prouvée)** : choix C2.3.1-C, qui conserve les montants historiques et ajoute un simple avertissement. L'export n'en tient pas compte (seule la DSN est refusée).
- **Recommandation** : ces heures sortent de la base de calcul tant qu'elles ne sont pas qualifiées (variable « à qualifier », valeur nulle), ou bloquent la validation. **Décision produit requise** (D-3).

### GA-05 — Le « manager d'équipe » agit sur toute la société (absences, feuilles, planning)
- **Reproduction** (`ga-chain.mjs` S1–S5, `ga-planning.mjs` K13, capture `abs-c-c3-maladie.jpg`), avec `manager@` (rôle « Manager equipe », 4 rapports directs) :
  - lit 13 demandes de Bob, hors équipe ;
  - a le droit `authorize` sur le dossier d'absence de Bob ;
  - peut déclarer une absence pour Bob (`can.declare_absence = true`) ;
  - voit les feuilles de 9 salariés ;
  - crée et publie des créneaux pour Bob et Nina, hors équipe ;
  - dans le dialogue, voit la demande de Bob avec ✓ / ✗.
- **Cause racine (prouvée)**, dans `WorkforceAccess::viewAllWith` :
  - `leave` = `leave_view_all` **ou `leave_approve`** ;
  - `time` = `timesheet_approve` ou `time_manage` ;
  - `planning` = `planning_publish`.
  - Il n'existe aucune variante « équipe » pour les absences et le planning. `timesheet_approve_team` existe pour les feuilles seulement.
- **Constaté sur leezr** : `leave_approve` est attribué dans 2 sociétés.
- **Recommandation** :
  - périmètre par domaine distinct du droit d'action (équipe / établissement / société) ;
  - variantes « équipe » pour l'approbation des absences et la publication du planning ;
  - matrice de droits rejouée en navigateur.
- **Risque** : élevé (tous les écrans filtrent par ces règles).

### GA-06 — Aucune notification d'absence n'apparaît dans l'application
- **Constaté** (`ga-justif.mjs`, SQL) :
  - après une déclaration avec justificatif obligatoire, le dépôt d'un document, son refus, son acceptation, le passage en retard et la demande de complément, **aucune** entrée `workforce.absence_*` n'existe dans `notification_events` ;
  - seules `workforce.request_decided` et `workforce.presence_*` sont émises.
- **Cause racine (prouvée)** : les sujets `workforce.absence_justification_*` sont définis dans `NotificationTopicRegistry`, mais **absents de la table `notification_topics`**, sur le clone comme sur leezr (0 ligne). `NotificationDispatcher` retombe alors sur « e-mail seulement » : rien dans la cloche, et un e-mail qui dépend de la configuration SMTP.
- **Recommandation** :
  - synchroniser les sujets au déploiement (migration ou `system:sync`) ;
  - faire signaler par un test d'invariant tout sujet du registre absent en base ;
  - faire pointer le lien RH vers le dossier, pas vers `/company/workforce/leave` (GA-10).

### GA-07 — Une absence de nuit qui traverse minuit est coupée à minuit
- **Reproduction** (`ga-absences.mjs` C5, D4, D4b) : poste de Lucie le 08/12 de 22:00 à 06:00 ; absence déclarée de 23:00 à 02:00 (enregistrée 3 h).
  - Journée du 08/12 : 60 min d'absence ; la plage 00:00–06:00 reste « à venir », donc attendue au travail.
  - Journée du 09/12 : absence 00:00–02:00 rattachée à une journée **sans** poste (prévu 0).
- **Attendu** : les 180 minutes retirées du poste de nuit qui les contient.
- **Cause (hypothèse forte)** : `WorkDayBuilder` découpe l'absence par jour civil, puis la confronte aux postes de ce même jour. Le poste appartient au 08 ; sa partie après minuit n'est pas rapprochée de l'absence du 09.
- **Conséquence** : 120 min « manquantes » sur le poste de nuit, d'où un incident possible ou du temps à qualifier, et un écart entre feuille et paie.
- **Recommandation** : rattacher les absences aux postes par intervalle réel, pas par date civile. Test de nuit à travers minuit et au changement d'heure.

### GA-08 — La disponibilité calculée pour « Réaffecter » (calendrier) est décalée du fuseau
- **Reproduction** (`ga-avail.mjs`) : Sal est absent le 07/12 de 18:00 à 19:00 (Paris).

  | Format envoyé | 18:00–19:00 Paris | 19:00–20:00 Paris |
  |---|---|---|
  | naïf (vue Postes) | `unavailable` (juste) | — |
  | UTC « Z », comme le calendrier (`toISOString`) | **`available`** (faux) | **`unavailable`** (faux) |

  Même décalage sur l'absence de 10:00–10:15 : « occupé » au lieu d'« indisponible ».
- **Cause racine (prouvée)** : `_PlanningCalendar.vue` envoie `start` / `end` en UTC (`toISOString`), `_PostsView.vue` en heure locale naïve. Le serveur (`ShiftQueryController@availability`) compare des instants à des heures murales d'absence.
- **Impact** : le calendrier propose une personne absente comme disponible ; décalage de 1 h l'hiver, 2 h l'été, et d'autant plus sur un autre Market.
- **Recommandation** : un seul format (instant + zone du lieu) et des absences converties en instants côté serveur.

### GA-09 — La RH n'a aucune file « justificatifs à examiner » ; le dossier d'absence est introuvable depuis l'écran Absences
- **Constaté** (`ga-justif.mjs` J6, code) :
  - l'écran Absences › Demandes ne montre ni l'état du justificatif, ni l'autorisation, ni le retard ;
  - aucun filtre ne les fait apparaître ;
  - `AbsenceFileDrawer` (documents, contrôle, demande de complément, autorisation, arrêt de travail / AT) n'est ouvert que depuis le panneau « Journée » du planning ou des temps (`WorkDayDrawer`) et depuis « Mes absences » du salarié ;
  - la notification RH prévue (GA-06) pointe vers `/company/workforce/leave`, où le dossier ne s'ouvre pas.
- **Impact** : pour contrôler un justificatif, la RH doit connaître la personne et la date, ouvrir le planning, puis la journée, puis l'absence. Les retards de justificatifs ne sont listés nulle part.
- **Recommandation** : une file « Justificatifs » (à examiner / en retard / complément demandé), le dossier ouvrable depuis chaque ligne d'absence, et des compteurs dans le cockpit.

### GA-10 — Les types d'absence existants n'ont aucune politique (dont « Congé maladie »)
- **Constaté** :
  - sur leezr, en lecture SQL : **42 types, 0 politique renseignée** ;
  - sur le clone, société 1 : « Congé maladie — *Arrêt maladie avec justificatif médical* » a pour politique effective catégorie `other`, justificatif « Non requis », non prolongeable, sans section « arrêt de travail » ;
  - les « Congé maternité / paternité / sans solde » sont proposés comme types acceptant les heures pour une absence d'une heure (C7).
- **Cause (prouvée)** : la migration 000012 ajoute des colonnes nulles et `AbsenceFileService::policy` retombe sur `other` / `none`. Aucune reprise ni proposition n'a été faite pour les types système.
- **Recommandation** : proposer une politique par type système, confirmée une fois par la société, avec trace (même mécanisme que la reprise des contrats C2). **Décision D-5.**

### GA-11 — Les justificatifs sont inopérants sans antivirus configuré
- **Constaté** : sur leezr.test, `documents.scanner.driver = none` (aucune variable `DOCUMENT_SCANNER`). Tout dépôt est donc refusé (fail-closed, conforme à la conception). Le clone de recette utilise le pilote **simulé**.
- **Impact** : la chaîne justificatifs n'a jamais fonctionné sur leezr.test ; en DEV ou en PROD elle exige ClamAV, dont l'installation n'est pas prouvée.
- **Recommandation** : prérequis de mise en service, et indicateur « réception des justificatifs : active / inactive » sur l'écran RH.

### GA-12 — Rappels et retards de justificatifs : la commande n'est pas planifiée et sa panne est invisible
- **Constaté** :
  - `workforce:absence-justifications` n'apparaît pas dans `routes/console.php` (`schedule:list`), par conception (« never the global scheduler ») ;
  - `workforce:presence-health` ne couvre que la détection de présence.
  - En recette, le passage en retard n'a eu lieu qu'avec `--apply` lancé à la main.
- **Impact** : en production, aucun justificatif ne passe en retard et aucun rappel ne part, sans alerte.
- **Recommandation** : planification explicite, signal de santé dédié, rattrapage déjà prévu par la commande. Voir E.

### GA-13 — Saisie manuelle de pointage sans auteur, motif ni journal, et possible pour soi-même
- **Reproduction** (`ga-chain.mjs` P1, P1b, P1d) :
  - `POST /api/workforce/time-entries` crée une période `source=manual` sans auteur ni motif, et **0** ligne dans `company_audit_logs` ;
  - le propriétaire crée une période pour lui-même (201).
- **Cause (prouvée)** : `RecordManualTimeEntryUseCase` n'écrit ni `created_by`, ni motif, ni audit, et ne contrôle pas la période verrouillée.
- **Impact** : du temps payé peut être ajouté sans trace.
- **Recommandation** : motif obligatoire, auteur, audit, jamais pour soi-même, refus sur une période verrouillée (sinon régularisation).

### GA-14 — Une feuille de temps est approuvée et verrouillée avant la fin de sa période, et compte les créneaux en brouillon
- **Reproduction** :
  - le 26/11, la feuille du 23 au 29/11, puis celle de novembre (incluant le 27 et le 28), ont été approuvées et verrouillées ;
  - le 26/11 non déclaré n'est qu'un `info` ;
  - le 28/11 en **brouillon** (non publié) produit `missing_time_entry` et entre dans le prévu (2 880 min).
- **Recommandation** : approbation possible seulement après le dernier jour de la période, jours non déclarés bloquants, prévu calculé sur le publié seul.

### GA-15 — Avec les règles françaises « à revoir », la conformité n'est jamais opposable à la publication
- **Constaté** (`ga-planning.mjs` K2, K3 ; Platform) :
  - **37 règles FR « à revoir », 0 validée**, aucun relecteur juridique désigné ;
  - l'aperçu de publication renvoie `status: unverified`, `needs_acknowledgement: false` ; l'API publie (200) sans accusé ni motif ;
  - un créneau le **1er janvier** n'est pas signalé ;
  - à la création, en revanche, le repos quotidien (11 h) et la durée maximale (10 h) sont refusés.
- **Nature** : conforme à C2.2.1 (« une règle seulement à revoir n'exige rien »), mais le résultat est un planning français jamais « conforme » ni « non conforme » à la publication. **Décision D-1** (relecture juridique) avant toute mise en service.

---

## P2

| ID | Page / fonction | Constat (preuve) | Cause | Recommandation |
|---|---|---|---|---|
| GA-16 | Absences › Soldes | Types sans solde (maladie, AT) : réservations débitrices → `dispo = −2` et `−3` jours pour Sal ; colonnes « 0 jour » en rouge pour chaque type sans solde (`ga-c5` L5, `c5-soldes.jpg`) | le grand livre réserve aussi les types `accrual=none` | les absences sans solde vont dans un compteur d'« absences prises », jamais dans un solde |
| GA-17 | Demande de congé | 19 → 21/12 (sam.–lun.) estimé à 3 j et 21 h ; le bandeau dit « estimation en jours du calendrier, à vérifier » (`ga-c5` L11) | décompte calendaire par défaut (ouvrés / ouvrables non validés) | **Décision D-2** ; d'ici là, ne débiter que les jours planifiés |
| GA-18 | `leave:accrue` | `--period=2027-03` accepté : 44 salariés crédités d'avance ; `balance_after` repasse de 420 à 208 (`ga-c5` L10, grand livre de Sal) | aucune garde de période future ni d'ordre chronologique | refuser une période future ou non consécutive ; recalculer `balance_after` à partir du grand livre |
| GA-19 | Fiche › Prestations | Ilyes, contrat **freelance**, statut vide → traité en salarié : pointage, CP et RTT acquis, « Période de paie », congés demandables ; la fiche dit « à vérifier » (`ga-people`). Le statut se change dans le panneau « Prestations » | `worker_status` nul vaut `employee` ; aucune cohérence imposée avec le type de contrat | statut demandé à l'embauche et cohérent avec le contrat ; statut visible dans l'identité |
| GA-20 | Rôles de la société 1 (reflet de leezr) | « Manager equipe » : 403 pour qualifier les incidents de **son** équipe, mais approuve les absences de toute la société ; 1 seule notification de présence pour lui, contre propriétaire et exploitation pour les autres (`ga-chain` Q1, Q2, U8) | droits indépendants sans modèle de rôle cohérent | proposer un rôle « manager d'équipe » de référence (qualifier, approuver, planifier dans son équipe) |
| GA-21 | Menu | Collab (salarié, rôle Dispatcher) n'a ni « Mon activité » ni « Temps » dans son menu, mais y accède par l'URL (`crawl` multi) | menu libre-service dérivé du rôle d'accès et non du statut de salarié | le libre-service suit le dossier salarié |
| GA-22 | Rôles | Le verrouillage des feuilles exige `workforce.time_approve` (« Approve Timesheets »), distinct de `timesheet_approve` (« Approve Timesheets (Company) ») ; **0 rôle** l'a sur leezr | permission mal nommée | renommer en « Verrouiller pour la paie » et l'attribuer au profil paie |
| GA-23 | Dialogue « Déclarer une absence » | boutons de mode qui se chevauchent (« JournPlusieurs jo Heures ») ; « Justificatif (facultatif) » affiché sous « Justificatif obligatoire » ; types absurdes proposés pour 1 h (`abs-c-c3-maladie.jpg`) | libellés longs dans un `VBtnToggle` compact ; libellé fixe | libellés courts ou disposition verticale, libellé dynamique, propositions filtrées par catégorie |
| GA-24 | Vocabulaire | onglet « Types de congés », bouton « Nouveau type de congé », colonne « Payé », notification « Votre demande : acceptée » pour une absence **déclarée par le manager** | historique « congés » | un seul vocabulaire « absence » ; « déclarée par … » |
| GA-25 | Notifications | `request_decided` nomme la nature : « Congé maladie du 8 déc. — acceptée », « Accident du travail … — acceptée » | `RequestDecidedNotification` ignore la règle « jamais de motif de santé » | libellé neutre « votre absence du 8 déc. » |
| GA-26 | Fiche › Temps & absences | les créneaux du 8 au 11/12 restent « Publié », sans aucune marque de maladie ni d'AT (`people-horaire-Temps_absences.jpg`) | la liste ne lit pas les absences | badge d'absence sur le créneau |
| GA-27 | Déclaration | absences acceptées hors créneau (18:00–19:00) ou un jour sans planning (Collab, le 09/12), sans avertissement, enregistrées 1 h chacune | aucun contrôle de couverture par le planning | avertir, et ne compter que le temps prévu |
| GA-28 | Cohérence | même journée : 510 min d'absence dans « Journée », 420 min dans la feuille (maladie le 25/11, CP le 24/11) | la feuille valorise l'absence à 35 h ÷ 5, la journée au planning | une seule règle de valorisation, affichée |
| GA-29 | i18n serveur | en français, réponses en anglais : « Cannot assign shift: employee has approved leave », « No locked timesheet found for … », « PayrollRun has error-level anomalies… », « Cannot validate: … Run ComputePayrollCalculations first », « Only draft shifts can be modified », « Shift #… is not in draft status », « Cannot export PayrollRun… », « Timesheet has 6 anomalies » ; descriptions de modules en anglais sur Platform | messages codés en dur | clés de traduction ; test d'invariant sur les `DomainException` |
| GA-30 | Accessibilité | axe WCAG A/AA : champs sans libellé (**critique**) sur Planning (4), Temps (6), Absences (2), « Mon activité » (7) ; contraste insuffisant sur le Planning (58 éléments) ; barres de progression sans nom (48) ; aucun lien d'évitement ; sur mobile, la tabulation parcourt le menu masqué (`ga-a11y`) | — | lot accessibilité dédié |
| GA-31 | Droits (code) | `validated_by` du type est enregistré mais jamais appliqué ; toute déclaration par un manager est approuvée et « autorisée » d'office (`WorkDayService::absence` → `ApproveLeaveRequestUseCase`) | politique non branchée | appliquer « qui valide » ou retirer le champ |

## P3

| ID | Constat | Recommandation |
|---|---|---|
| GA-32 | Communication & reporting : onglet « Reporting RH » visible pour RH, manager, consultation et exploitation, qui reçoivent un toast rouge (403 `/api/workforce/reporting`) dès l'arrivée sur la page | masquer l'onglet sans le droit |
| GA-33 | Codes bruts affichés : `annual_leave` dans Soldes et dans l'aperçu de clôture ; clés techniques dans Platform › Référentiels et dans les journaux | libellés |
| GA-34 | Liste des types d'absence : ni catégorie, ni justificatif, ni unité, ni durées | colonnes de politique |
| GA-35 | Menu latéral tronqué (« Demandes & validatio… », « Communication & rep… ») ; mois en capitales (« 26 Nov. 2026 ») dans la fiche | libellés courts ; format de date |
| GA-36 | Hypothèse non reproduite (code) : dans `WorkDayController`, la priorité des opérateurs autorise un type **archivé** dont `declarable_by` est vide à rester proposé (`archived_at === null && … \|\| in_array('hr', …)`) | parenthéser ; test |

## Fonctionnement vérifié conforme (pour mémoire)
- Antivirus simulé : EICAR refusé, quarantaine vide.
- Contenu d'un justificatif : lisible par le salarié, la RH et le propriétaire ; 403 pour le manager ; 404 pour la paie, l'exploitation, un collègue et une autre société.
- Refus avec motif, puis nouvelle transmission, puis acceptation ; retard après échéance par la commande isolée ; demande de complément ; prolongation refusée si elle chevauche une autre absence ; historique et journal société complets.
- Absence de 15 min : 15 min d'absence, temps prévu conservé, aucun débit. Absence de 2 h : 120 min. Annulation et rectification : la journée est recalculée.
- Plusieurs jours (AT 9 → 11) : 3 jours, journée entière d'absence.
- Heures refusées sur un type compté en jours, avec explication et suggestions.
- Détection isolée : retard et départ anticipé exacts (120 / 120 min), absence présumée ; aucun incident pour le forfait jours ni pour le mode déclaratif ; santé « active » après exécution.
- Remplacement refusé si le remplaçant est en congé.
- Création de créneau : repos quotidien de 11 h et maximum de 10 h refusés ; un créneau publié n'est plus modifiable.
- Aperçu de clôture des congés (société 1) : « Hypothèse seulement : 3 personne(s) perdraient 60 jour(s) », opération bloquée.
- Acquisition mensuelle idempotente pour un même mois.
- Pré-paie : réouverture refusée après export.
