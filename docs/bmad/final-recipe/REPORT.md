# Recette fonctionnelle finale Workforce (R01 → R13) — DEV, 2026-12-10/11

Environnement : clone isolé `leezr_recipe_billing2` (port 8955, horloge simulée 2027-01-20, ADR-903), navigateur réel
(Playwright Chromium, build front vérifié ADR-914.2), comptes distincts de l'entreprise 1 (owner, admin/Alice, bob,
rh-nopay, manager, ops, consultation, pay, salarie). Données fictives. Gel fonctionnel en vigueur (corrections de bugs
uniquement). Aucune action PROD, aucun push `main`.

## Périmètre livré
Workforce (personnes, planning & temps, absences/congés, feuilles de temps, préparation de paie, incidents de présence,
incidents professionnels, discipline D1→D7, automatisation D6, documents RH et familles de modèles D7), Markets
(références non validées / validées temporairement sur le clone).

## Matrice
Légende : **N** = navigateur (Playwright, clone) ; **P** = tests PHP/API (suite) ; NOT TESTED = non exécuté dans cette recette.

| # | Scénario | Résultat | Preuve |
|---|---|---|---|
| R01 | Modularité : activation/désactivation, entreprise sans Workforce, navigation | PASS (N) | company-module-toggle ; ux6-modules-nav (2) ; ux4 « sans Workforce » ; ux2 « sans Workforce » ; ux3 « sans Workforce » |
| R02 | Administration des personnes : création, contrat, fiche, profils de droits | PASS (N) | ui962-65 (5), ui962-67 (2), workforce-employee-lifecycle, workforce-eb4-lifecycle, ux2-team (8) |
| R03 | Planning & temps : créneau, pointage, pause, cockpit, correction guidée | PASS (N) | ux4-planning-time (6), workforce-clock-workflow, wg5-time-cockpit (4) |
| R03 | Journée multi-créneaux | PASS (N+P) après correction | final-r10 (3 créneaux) ; Adr96277 `slots_one_hour_apart…` |
| R03 | Travail de nuit | NOT TESTED (N) — PASS (P) | Adr96277 `night_shift_across_midnight` |
| R04 | Demande / approbation / refus / solde / registre | PASS (N) après correction | workforce-leave-workflow (3), workforce-leave-ledger, ui962-68, ui962-70, ui962-h3-3 (5) |
| R04 | RTT, absence partielle, maladie avec justificatif | NOT TESTED (N) — couverts (P) | suites Leave/Absences |
| R05 | Feuilles de temps : cycle complet, soumission salarié | PASS (N) | workforce-eb4-lifecycle ; ui962-h3-submit (desktop ; mobile ignoré par la spec) |
| R05 | Génération d'anomalies (retard/départ anticipé) | PASS (P) | Adr96277 (même verdict moteur / feuille) |
| R06 | Préparation de paie : run, calcul, refus période incomplète, export partiel, droits | PASS (N) | workforce-payroll-workflow ; ui962-h4-3 (7) |
| R06 | Détail des variables, heures sup., contrôles bloquants | NOT TESTED (N) — couverts (P) | suites Payroll |
| R07 | Retards détectés par le moteur, qualification « non justifié », historique, justification salarié avec pièce | PASS (N) | final-r10 ; ui962-74 ; ui962-76 |
| R07 | Départ anticipé, oubli de dépointage (qualification) | NOT TESTED (N) — couverts (P) | P0Presence* |
| R08 | Incidents professionnels : déclaration, examen, registre, côté salarié (contestation) | PASS (N) | ui962-79 (2) |
| R09 | Discipline : sans catalogue / avec catalogue, entretien, avertissement, blâme, notification, annulation | PASS (N) | ui962-81 before/after, ui962-82, ui962-83 |
| R10 | Automatisation : faits répétés → UN dossier préparatoire, rien de convoqué ni décidé | PASS (N) | ui962-84 (incidents sécurité) ; **final-r10 : règle « 3 retards non justifiés / 30 j »**, 3 faits réservés, 1 notification responsables |
| R11 | Documents RH : génération contrat, dossier, coffre, cycles, personnalisation des modèles | PASS (N) | ux2 (génération contrat), adr771, adr772, ux3-documents (7), ui962-85 |
| R11 | Documents de sortie (assistant de départ) | NOT TESTED (N) | specs adr940/adr943 : identifiant d'audit non disponible (non lu, volontairement) |
| R12 | RBAC, multi-tenant, accès direct | PASS (N) après correction | security-cross-tenant ; profils ux2/ux3/ux4 ; leave « unauthorized » ; h4-3 C-055 |
| R12 | audit842-isolation, c1-rule-engine, c3-workday | NOT TESTED (N) | même raison (identifiant d'audit) |
| R13A | Références non validées : rien de confirmable, catalogue en attente | PASS (N) | ui962-71, ui962-81 before, ui962-h5-3c (2) |
| R13B | Références validées temporairement sur le clone (discipline : sanctions, prescription, délais) | PASS (N) | ui962-81 after, 82, 83, 84, 85, final-r10 — retirées ensuite |
| R13B | Catalogue d'absences validé (revue de référence) | NOT TESTED (N) | ui962-73 : jeu de données non reconstitué |

Transverses : desktop + mobile PASS (N, nombreuses specs) ; sombre/tablette PASS (ux4) ; FR PASS ; **EN / AR NOT TESTED
en navigateur** (contrôle I18n en P) ; double soumission : boutons `busy` (discipline) — pas de campagne systématique
(NOT TESTED) ; concurrence : P (réservations atomiques D6, verrous) ; notifications : vérifiées (D6 : 1 notification
responsables, salarié exclu) ; réactivation de module : PASS (company-module-toggle) ; orphelins : **défaut trouvé
(outillage) et corrigé** ; aucun changement de paie/contrat inattendu : export partiel « sans paiement » vérifié.

## Défauts trouvés et corrigés (gel : bugs uniquement)
1. **R03/R07 — efeea229** : journée à plusieurs créneaux espacés de moins de 2 h → un pointage rattaché à tous les
   créneaux à portée ; les retards des 2ᵉ/3ᵉ créneaux n'étaient jamais détectés (moteur de présence ET anomalies de
   feuille). Désormais un pointage atteint seulement par la marge appartient au créneau qu'il recouvre (sinon le plus
   proche) ; un pointage couvrant réellement deux créneaux (coupure) couvre les deux. Test de non-régression.
2. **R04 — 1c9b3961** : tiroirs de demande (salarié et RH) affichaient le compteur de l'année en cours (« −15 jours »)
   au lieu du solde utilisable vérifié par le serveur.
3. **R12 — 71e50f16** : une personne sans `workforce.view` ouvrant sa propre fiche → 403 sur `employees/{id}/workday` ;
   lecture via `/workforce/me/workday`.
4. **Outillage — dd91ca0a** : le démontage e2e laissait les incidents de présence du salarié de la recette (orphelins).
5. Recettes périmées réalignées sur le produit (pas des défauts) : leave (Mon espace › Absences), lifecycle (contrat en
   vigueur à la création), ux2 (aperçu avant fiche, dialogue de génération, lignes de documents, libellé d'invitation).
   Constat de conception confirmé : la liste RH n'affiche jamais ses propres incidents (ADR-907).

## Suite complète
`php artisan test` : **5719 passés, 0 échec, 13 ignorés** (32 726 assertions).

## Limites, dettes
- Techniques : variables d'environnement d'audit requises par 5 specs (non lues) ; ui962-73 sans fixture rejouable ;
  pas de campagne double-soumission / EN-AR en navigateur ; le tiroir d'incident de présence liste tous les pointages
  du jour (lecture, pas de calcul) — à revoir dans l'audit UI/UX ; deux instances du tiroir sur la fiche.
- Réglementaires : catalogues Markets (sanctions, prescription, délais, absences) **non validés** hors clone —
  validation juridique réservée au propriétaire ; fuseau horaire entreprise (dette déjà consignée).

## Nettoyage du clone (vérifié)
0 dossier, fait, règle, incident de présence, état de détection, créneau/pointage de recette ; 0 règle Markets
« RECETTE CLONE » ; 0 modèle d'entreprise discipline/sortie ; horloge restaurée (2027-01-20T06:01:30Z) ; limiteur de
connexion réinitialisé.

## Passe ciblée finale F01 → F07 (2026-12-11)
Recettes navigateur sur clone (billing2 ; F05 sur le clone 935, migré, qui porte les règles FR de sortie), données
fictives restaurées après chaque scénario. N = navigateur (Playwright), P = PHP (PHPUnit), A = API dans la recette.

| # | Scénario | Résultat | Preuve |
|---|---|---|---|
| F01 | Travail de nuit 22:00 → 06:00 (détection, feuille, grille par jour, repos) | **N PASS après correctif** | `final-f01-night` ; P `Adr96277ShiftDeviationTest` ; `f01-night-timesheet.png` |
| F02 | RTT : rien d'acquis tant que non configuré ; configuration (mois d'effet, politique) → mois écoulé crédité une fois ; demande, approbation, consommation ; CP intact | **N PASS après correctif** | `final-f02-rtt` ; contrôle registre hors navigateur (0 crédit RTT avant, CP inchangé) |
| F03a | Absence partielle (décompte au prorata, champs heures, remplacement) | **N PASS** | `workforce-lot3-complement` 3/3 (créneau temporaire), `ui962-c024-p4` 8/8 |
| F03b | Maladie : politique confirmée par les RH, déclaration sur la journée (jamais pour soi, ADR-910 R2), certificat transmis par le salarié, prolongation liée (en attente de validation), document accepté depuis la file | **N PASS** | `final-f03-sickness` ; `f03-sickness-file-*.png` |
| F04 | Catalogue d'absences du Market : revue, « garder » une modification, adopter un nouveau type | **N PASS** | `ui962-73-reference-review` avec un catalogue validé TEMPORAIRE « RECETTE CLONE F04 » (retiré) — pas une validation juridique |
| F05 | Documents de sortie (Mon espace › Documents de sortie) | **N PASS** | `adr943-exit-cycle` 5/5 (clone 935) |
| F06 | Isolation multi-entreprise, c1, c3 | **N PASS** (c1 Platform : spec périmée → P) | `audit842-isolation`, `c1` Company, `c3` 2/2 ; P `C1RuleEngineTest`, `Adr958*`, `Adr960RuleAutoValidationTest` |
| F07 | Paie : heures au-delà + absence partielle → feuille verrouillée → ligne de paie → décision RH sur les heures non valorisées → export partiel | **N PASS après correctif** | `final-f07-payroll` ; P `OvertimeVentilationTest` |

Défauts démontrés et corrigés pendant la passe :
1. **F01 — ae1babc6** : nuit à cheval sur minuit — le planifié restait entier sur le 1ᵉʳ jour (« 8 h planifiées,
   1 h 58 travaillées, −6 h 02 ») et 6 h « sans planning » le lendemain ; la nuit était lue comme un repos quotidien
   négatif (« constaté −7 h 58 »). Le planifié d'un jour travaillé est désormais réparti à minuit local comme le
   travaillé ; un recouvrement n'est jamais un repos. Test de non-régression.
2. **F02 — 36096449** : les mois « Droit applicable depuis » suivaient la langue du navigateur (« December 2026 » sur
   un écran français).
3. **F07 — 64f1c42f** (paie, mode de calcul historique) : l'instantané de feuille écrit `type_code`, la paie lisait
   `leave_type_code` → **toute absence, congés payés compris, était comptée non payée puis déduite** ; une absence à
   l'heure sur un jour travaillé était **perdue**. Lecture des deux clés ; l'absence partielle compte pour sa part du
   planifié du jour, payée ou non selon son type. Test de non-régression (échoue sans le correctif).

Constats de conception (pas des défauts) : une absence sans solde (maladie) se déclare par le manager/RH sur la journée,
pas dans « Demander un congé » (ADR-910 R2) ; les types hérités du clone (`legacy_seed`) attendent la confirmation de
leur politique par l'entreprise (ADR-962.69/70) ; les heures au-delà du seuil sans taux validé bloquent la personne
jusqu'à une décision RH (ADR-925) ; une prolongation déposée par le salarié est une demande (en attente).

Suite complète après les correctifs F01/F02/F07 : `php artisan test` **5721 passés, 0 échec, 13 ignorés**
(32 730 assertions).

Nettoyage vérifié (billing2) : 0 créneau/pointage de recette, 0 catalogue, 0 règle « RECETTE CLONE », 0 demande
« Recette F0x », 0 période de paie de recette, 0 feuille de recette, 0 incident de présence ; RTT « à configurer » et
type maladie restaurés ; horloge 2027-01-20T06:01:30Z.

## Verdict
**GO pour la clôture fonctionnelle de Workforce sur DEV**, avec les réserves NOT TESTED ci-dessus (couvertes en PHP pour
la plupart). Aucun GO PROD.
