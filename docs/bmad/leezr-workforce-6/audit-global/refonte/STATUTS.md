# Statut des anomalies GA après la phase R0, R2, R3, R1 (2026-11-26)

**Légende** :
- ✅ **corrigé** : reproduction avant, correction, test de non-régression, recette ;
- 🟡 **partiel** ;
- ⏸ **ouvert, hors phase** (R4 à R7, pas de GO) ;
- ⚖️ **décision requise** ;
- ❎ **faux positif de l'audit**.

**Sources** :
- « Avant » : audit `9c8c49a0`, sur le clone `leezr_audit_ga1` (traces `../traces/`) ;
- « Après » : tests `tests/Feature/WfR0*`, `WfR2*`, `WfR3*` et la recette `scenarios/r910-recipe.mjs` sur `leezr_audit_r910` (traces `traces/`).

| ID | Prio | Statut | Avant → après (preuve) | Correction (cause racine) |
|---|---|---|---|---|
| GA-01 | P0 | ✅ (R1.1) | **R0** : validée avec « ok » et exportée avec 54/55 exclus → 422 nominatif. **R1.1** : l'exclusion par une note libre est elle-même supprimée. Les 45 exclusions « aucune activité » de la recette R0 sont refusées (UI et API) et celles déjà enregistrées ne valent plus. Une exclusion n'est acceptée que sur une situation démontrable : suspension non payée couverte par des absences approuvées, ou autre circuit avec référence et approbation d'une autre personne. Elle est réévaluée à chaque lecture, validation et export (`WfR11` ; `r11-recipe` A1–A7, B1–B7) | `PayrollExclusionPolicy` + `PayrollPopulation` ; export avec conséquences confirmées ; export partiel |
| GA-02 | P0 | ✅ | une feuille hebdomadaire verrouillée laissait la personne exclue → 5 feuilles hebdomadaires agrégées, semaine à cheval traitée (`WfR0` ; recette R0 ; société R11 en feuilles hebdomadaires dont une à cheval) | `PayrollTimeSource` jour par jour ; « Générer les feuilles manquantes » et « Verrouiller les approuvées » |
| GA-03 | P1 | ✅ | feuille approuvée et verrouillée avec retard et départ non qualifiés → refus `TimesheetBlockedByPresence` (`WfR3TimeTraceability` ; recette R2-4, R2-5) | le temps manquant partiel bloque comme une journée manquante ; aucune retenue automatique |
| GA-04 | P1 | ✅ (R1.1) | **R0** : 111,26 € d'heures non qualifiées dans le brut → 0 €. **R1.1** : ces heures ne sont plus jamais des heures non payées. Leur quantité et les variables manquantes (qualification, taux validé) sont affichées, et la ligne est bloquée jusqu'à une décision explicite : transmettre comme quantité à valoriser, ou reporter. Le montant est exporté « incomplet » et les heures reportées reviennent le mois suivant. Les tranches C4 sans taux validé sont traitées de la même façon (`WfR11` ; `r11-recipe` A5, B3, B7) | `PayrollPreparationService::decideHours`, `PayrollCarriedHours` |
| GA-05 | P1 | ✅ | le manager lisait, approuvait, déclarait, publiait et annulait pour toute la société → 403 hors équipe (`WfR2` ; recette R2-1, R2-2, R2-6) | approbation = action ; variante d'équipe pour la publication ; annulation contrôlée ; regroupement d'équipe réel |
| GA-06 | P1 | ✅ | aucune notification d'absence dans la cloche → présente même avant la synchronisation, sujets créés par `system:sync` (`WfR3AbsenceFiles` ; recette) | repli sur la définition du code + test d'invariant ; synchronisation normale |
| GA-07 | P1 | ✅ | absence 23:00 → 02:00 : 60 min sur le poste, 2 h orphelines → 180 min une seule fois ; changement d'heure 240 min réelles (`WfR3NightAndZones` ; recette R3-4) | `LeaveRequest::absentInterval` utilisé par la journée, la détection, le remplacement et la feuille |
| GA-08 | P1 | ❎ / ✅ | **Constat d'audit en partie faux** : mon test envoyait de vrais instants UTC, alors que les écrans envoient l'**heure murale** (le planning sérialise l'heure stockée avec un « +00:00 » nominal, le calendrier la reprend telle quelle). Dans l'écran réel, la disponibilité était donc juste pour un seul fuseau. Ce qui a été corrigé : l'entrée est lue explicitement comme heure murale du lieu, puis comparée en **instants**, ce qui règle les absences de nuit, le changement d'heure et les fuseaux (`WfR3NightAndZones` ; E2E WG4B). Ma première correction lisait « +00:00 » comme un vrai instant et décalait d'une heure : l'E2E l'a détecté, c'est corrigé | `ShiftQueryController::instant` + `PlanningBoardReadModel::availability` |
| GA-09 | P1 | ✅ | aucune file, dossier seulement via la Journée → onglet « Justificatifs & dossiers », dossier ouvrable depuis la file et chaque demande (`WfR3AbsenceFiles` ; recette R3-1 à R3-3) | `AbsenceQueueReadModel` + écran |
| GA-10 | P1 | ✅ | 42 types sans politique, « Congé maladie » = autre / non requis → état et proposition par type, confirmation tracée, jamais d'obligation inventée (`WfR3AbsenceFiles`) | `AbsencePolicyReview` ; bandeau et colonne « Politique » |
| GA-11 | P1 | 🟡 | justificatifs impossibles sans antivirus, sans le dire → l'écran RH et le dossier le disent | l'installation de ClamAV reste un **prérequis d'exploitation** (D-8) |
| GA-12 | P1 | ✅ | aucune exécution réelle des échéances → tâche planifiée surveillée ; l'écran dit quand elle ne tourne pas (leezr.test) | `workforce:sweep-absence-justifications` + cockpit Automatisations |
| GA-13 | P1 | ✅ | saisie manuelle sans trace, possible pour soi → motif, auteur, horodatage, journal ; refus pour soi et sur feuille verrouillée (`WfR3TimeTraceability`) | `RecordManualTimeEntryUseCase` |
| GA-14 | P1 | ✅ | feuille approuvée avant la fin, brouillons comptés → refus tant qu'un créneau publié reste à venir ; brouillons exclus (`WfR3TimeTraceability`) | `TimesheetPeriodClock` ; génération sur le publié seul |
| GA-15 | P1 | 🟡⚖️ | **R4** : un créneau un jour férié du calendrier territorial est signalé, sans effet juridique inventé. Un calendrier manquant est dit, jamais lu « pas de férié ». La feuille de temps n'affiche plus « Conforme » sur une valeur légale non validée : elle est « non vérifiable », avec le statut de la règle. Le planning restait « non vérifiable » (`WfR4NightCompliance`, `WorkforceComplianceP1a` ; `r46-recipe` R4-3). **Reste D-1** : 37 règles FR « à revoir », aucune validée | `PlanningComplianceEngine`, `WorkTimeComplianceChecker` |
| GA-16 | P2 | ✅ | soldes −2 / −3 sur maladie et AT → les types sans compteur ne sont plus des soldes (`WfR3AbsenceFiles`) | lecture des soldes filtrée par nature |
| GA-17 | P2 | ✅⚖️ | samedi → lundi estimé 3 jours → **1 jour** : seuls les jours de travail de la personne sont comptés (planning publié, sinon semaine du contrat, jours fériés non travaillés exclus), avec leur base. Le mode légal ouvrés / ouvrables reste **D-2** (`WfR5` ; `r46-recipe` R5-1) | `LeaveDeductionCalculator` |
| GA-18 | P2 | ✅ | `--period=2027-03` acceptée → refusée ; le mois en cours aussi. Les mois s'acquièrent une fois écoulés et dans l'ordre (le lot mensuel crédite le mois écoulé). L'embauche ne crédite plus le mois en cours, affiché « en cours d'acquisition » (projection jamais utilisable). L'historique n'est pas réécrit (`WfR5`, `LeaveLifecycle`, `WfLeaveEngineC5` ; `r46-recipe` R5-2) | `AccrueLeaveUseCase::assertAccruable`, `LeaveBalanceReadModel` |
| GA-19 | P2 | ✅⚖️ | Ilyes (freelance, statut vide) traité en salarié → **« Statut à confirmer »** dans l'identité. Tant que le statut n'est pas confirmé : absent de la paie salariale (bloque, jamais exclu), sans acquisition ni demande de congé payé, sans export ; la confirmation exige un motif, liée au contrat. L'indépendant cohérent reste hors paie, ses prestations exportées. Aucune réécriture (`WfR6` ; `r46-recipe` R6-1). Statut juridique final du freelance : **D-7** | `Employee::workerStatus` |
| GA-20 | P2 | ✅ | manager d'équipe sans droit de qualifier → le regroupement d'équipe inclut la qualification ; rôle reconfiguré par la société dans l'éditeur (recette R2-0, R2-4) | regroupement ; les rôles existants ne sont jamais modifiés d'office |
| GA-21 | P2 | ❎ | « Mon activité » est dans le menu de l'avatar pour un rôle de gestion (ADR-775) ; mon crawler ne lisait que la barre latérale | aucune correction |
| GA-22 | P2 | ✅ | permission de verrouillage mal nommée → « Verrouiller les feuilles pour la paie », traduite ; action de verrouillage groupé depuis la pré-paie | — |
| GA-23 | P2 | ✅ | boutons qui se chevauchent, « facultatif » sous « obligatoire », maternité proposée pour 1 h → corrigé (build, recette) | dialogue |
| GA-24 | P2 | ✅ | vocabulaire « congé » pour toutes les absences ; « Votre demande » pour une absence déclarée → vocabulaire « absence », sujet « Absence enregistrée » | i18n + notifieur |
| GA-25 | P2 | ✅ | « Congé maladie … acceptée » dans la notification → « Absence » | notifieur |
| GA-26 | P2 | ✅ | créneaux « Publié » sans marque d'absence dans la fiche → badge « Absent » / « Absence partielle » | fiche |
| GA-27 | P2 | ✅ | absence hors planning acceptée sans rien dire → avertissement ; elle ne retire plus de temps ni ne compte en feuille | réponse serveur + feuille |
| GA-28 | P2 | ✅ | 510 min dans la journée contre 420 dans la feuille → la feuille vaut le temps prévu ce jour-là | génération de feuille |
| GA-29 | P2 | ✅ | messages serveur en anglais : 192 refus Workforce passés sur 164 clés traduites (fr / en) et 7 messages des lignes de paie traduits. Un test d'invariant interdit tout nouveau refus en anglais codé en dur. Restent des validations techniques d'entrée qu'aucun écran n'envoie | `lang/*/workforce_errors.php` ; `WfR7MessagesInvariant` |
| GA-30 | P2 | ✅ (partiel) | axe A/AA sur Planning, Temps, Absences et Mon activité : champs sans nom, barres sans nom et icônes sans nom résolus. Ajouts : lien d'évitement en premier arrêt clavier, menu masqué `inert` sur mobile. **Restent** 2 infobulles vides de la barre `@layouts` par page, et le contraste du planning à reprendre avec la charte | plugin `4.a11y.js` (sans toucher `@core`/`@layouts`) |
| GA-31 | P2 | ✅ | « qui valide » / « qui déclare » ignorés → appliqués côté serveur (`WfR2`, `WfR3AbsenceFiles`) | `AbsenceDecisionPolicy` |
| GA-32 | P3 | ✅ | onglet Reporting en 403 avec toast rouge → masqué sans le droit | — |
| GA-33 | P3 | ✅ | codes bruts (`annual_leave`, `FREELANCE`, `payroll_run.*`, `week_across_periods`, `other_payroll_circuit`) → libellés ; passe visuelle sans code brut | libellés i18n |
| GA-34 | P3 | ✅ | politique invisible dans la liste des types → colonne « Politique » | — |
| GA-35 | P3 | ✅ | menu tronqué → libellés sur deux lignes ; dates au format de la langue de l'interface (plus de « 26 Nov. » en français) | `styles.scss`, `displayLocale` |
| GA-36 | P3 | ✅ | type archivé proposable (priorité d'opérateurs) → règle réécrite, type jamais proposé à qui ne peut pas le déclarer | `WorkDayController` |
| **GA-37** | P1 | ✅ | **nouveau** : une saisie manuelle « 10:00 » était enregistrée à 10:00 UTC (11:00 à Paris) → heure du lieu (`WfR3TimeTraceability`) | `RecordManualTimeEntryUseCase` |
| **GA-38** | P1 | ✅ | **nouveau, trouvé par la recette** : publier plus d'une vingtaine de créneaux d'un coup faisait une erreur SQL (identifiant d'audit > 100 caractères), toute la publication annulée → identifiant de lot (`WfR3NightAndZones`) | `PublishShiftsUseCase` |
| **GA-39** | P2 | ✅ | reprise à 02:00 après une absence de nuit relevée « travail non planifié » le lendemain. Elle est désormais rattachée au poste de nuit par une règle unique (`PunchDay`), partout : présence, journée, feuille. Un vrai pointage hors planning reste signalé (`WfR4NightCompliance` ; `r46-recipe` R4-1, R4-2) | `PunchDay` |

## Écarts de la recette à connaître
- **Exclusions de masse.** Dans la recette, l'opérateur a exclu 45 personnes « sans activité rémunérée » : comptes de test de leezr, et salariés sans rémunération ni temps sur la période. Le produit enregistre et trace ces décisions nominatives, mais **ne peut pas juger leur légitimité**. Une exclusion abusive reste possible ; elle est visible et auditée.
- **Données de leezr reprises telles quelles.** La semaine du 26/10 existait déjà dans leezr : feuilles soumises, rejetées ou vides, retards et sorties non pointées. Le produit a refusé chaque finalisation jusqu'à la décision correspondante : qualification, puis rejet, réouverture, régénération, soumission, approbation et verrouillage.
- **Feuille rendue obsolète par une qualification.** Après une absence partielle créée en qualifiant un incident, il faut rejeter, rouvrir puis régénérer la feuille avant de l'approuver, soit 3 actions. Une régénération depuis l'état « soumis » simplifierait ce parcours (R7).

## Incident pendant la recette : écritures concurrentes sur leezr (pas de mon fait)
- **Les écritures** : entre 17:33:37 et 17:50:22 UTC, des actions ont été écrites dans la base `leezr` depuis un **Chrome 157 réel**, sous le compte propriétaire (acteur 1) :
  - recalcul de la paie 13 ;
  - génération de 52 feuilles en brouillon pour novembre ;
  - verrouillage de 2 feuilles ;
  - **bascule du décompte C4** de la société 1 ;
  - un créneau créé et publié ;
  - une saisie de temps modifiée.
- **Leur origine** : mes navigateurs de recette sont des Chrome **sans interface 158** et visaient uniquement les clones. Ces écritures ne viennent donc pas de mes processus. Elles correspondent à une utilisation manuelle de leezr.test pendant la campagne. Je n'ai rien annulé ni modifié sur leezr.
- **L'effet sur les tests** : les clones E2E copiés à 17:38 ont hérité de ces changements et 3 specs ont échoué pour cette raison. Le rejeu a utilisé des clones construits depuis le dump de **17:32** (empreinte SHA-256 vérifiée), antérieur à ces écritures.

## Phase 2 (R1.1, R4 à R7)
- Détail et preuves : `PHASE2.md`.
- Recettes : `r11/r11-recipe.mjs` (pré-paie), `r11/r46-recipe.mjs` (nuit, conformité, congés, statut), `r7/r7-visual.mjs` (passe visuelle).
- Fixture : `r11/r11-fixture.php` (société « Atelier Paie R11 »).
- **Nouvelle anomalie trouvée et corrigée** : une période calculée avant le changement de statut d'une personne gardait sa ligne de salaire « calculée ». Le statut courant est désormais recontrôlé sur chaque ligne, à la lecture, à la validation et à l'export.
