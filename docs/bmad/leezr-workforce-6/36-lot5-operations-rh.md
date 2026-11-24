# Workforce 6.0 · 36 — Lot 5 : pointage, congés, absences, demandes, validations, réglages RH

> 2026-11-24 · ADR-895 · local, non poussé, non déployé. Base : lot 4.1 (`b20c744a`). Écritures sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr.test` en consultation. Navigateurs de recette en Europe/Paris.

## 1. Audit ciblé (ce qui existe, ce qui manque)

| Élément | État constaté |
|---|---|
| Politique de temps (ADR-870) | **Complet** : modes A/B/C, résolution Market → Company → poste → collaborateur, datée (`effective_from/to`), origine exposée, mode C refusé sans dispositif de substitution du marché, canaux limités à ceux réellement configurés (WhatsApp / Telegram jamais affichés sans prestataire), géolocalisation désactivée par défaut et « obligatoire » refusée sans justification, rétention par marché. |
| Réglages RH › Suivi du temps | **Lisible** : politique de l'entreprise, règle par poste (« Hérite : … » / propre), exceptions individuelles datées et motivées. |
| Fiche collaborateur | « Mode — origine » (« Pointage horaire — hérité du poste Livreur ») dans l'onglet Temps. |
| Portail salarié | Mode A : arrivée / pause / départ ; mode B : déclarer sa journée (travaillée, demi-journée si autorisée, repos, absence) ; mode C : aucun bouton, explication. Information géolocalisation honnête. |
| Demandes & validations | Boîte unique (congés, corrections, déclarations, feuilles de temps, échanges, frais, documents, avenants) avec actions décrites par le serveur ; mêmes services depuis le cockpit (lot 2). |
| Congés | Demande avec aperçu de déduction **calculé par le serveur**, chevauchement refusé, validation → réservation au registre, absence dans le planning. |
| **Manquant : notification au salarié** | Aucune notification de décision pour un congé, une déclaration de journée ou une feuille de temps (seuls les échanges de créneaux notifiaient). |
| **Manquant : ajustement RH d'un solde** | Le registre sait écrire des ajustements (`adjustment`), mais **aucune route ni écran** ne permettait au RH d'ajuster un compteur. |
| Robustesse | `leaves/{id}` non numérique → 500 (route sans contrainte). |
| Dettes E2E | `e3r-r4` sur une page retirée ; 12 specs écrivaient leurs captures par chemin littéral ; valeurs historiques des champs canoniques non affichées. |

## 2. Plan exécuté (court)

1. **Décision notifiée** : sujet unique `workforce.request_decided` (congé, journée, feuille de temps), envoyé après validation de la transaction, au seul compte du salarié, rendu dans **sa** langue (mots et dates), motif inclus en cas de refus. Branché dans les services existants (`ApproveLeaveRequestUseCase`, `RejectLeaveRequestUseCase`, `DayDeclarationService::decide`, `Approve/RejectTimesheetUseCase`) — rien dans les composants Vue.
2. **Ajustement de solde** : `POST /workforce/employees/{id}/leave-adjustments` (`workforce.leave_manage`, périmètre, motif obligatoire, jamais négatif) → **une écriture `adjustment` du registre existant** + audit ; écran Absences › Soldes : colonne « Ajusté » et action « Ajuster ».
3. `leaves/{id}` : `whereNumber('id')` (404 au lieu de 500).
4. Dettes : `e3r-r4` réécrit vers `/company/people` (même objectif) ; chemins littéraux de captures → `E2E_OUT` ; anciennes saisies des champs canoniques affichées à part, en lecture seule.

Aucune table, aucune migration, aucun second compteur ; le nouveau sujet de notification est créé par la synchronisation système (clone seulement).

## 3. Recette (clone, navigateurs Europe/Paris)

| # | Parcours | Résultat |
|---|---|---|
| 5 | Politique de l'entreprise | effective « Pointage horaire — politique de l'entreprise » |
| 6 | Politique par poste | poste « Planification » → mode **B**, origine **poste** |
| 7 | Exception individuelle | sans motif → **422** ; avec motif → 201 |
| 8 | Date d'effet | aujourd'hui **B (poste)**, à J+3 **A (exception)** ; retour à l'héritage → B (poste) |
| — | Mode C | sans dispositif de substitution → **422** ; portail : bloc « sans pointage », **aucun bouton**, pointage API → **422** |
| 4 | Déclaration de journée (B) | portail : bloc journalier, aucun bouton de pointage ; déclaration → boîte ; refus motivé (200) ; seconde décision **409** ; le salarié voit le motif |
| 1-2 | Arrivée, pause, départ (A) | 201 / 201 / 200 / 200 |
| 3 | Correction de pointage | 200, 8 h 30 travaillées ; « Validées 8 h 30 » dans le portail |
| 9 | QR de site | QR généré ; QR inconnu refusé (message clair) ; pointage QR → canal `qr` ; position imprécise acceptée (ponctuelle) |
| 10-14 | Congé | ajustement RH +3 j (motif) ; demande (aperçu serveur) → boîte ; chevauchement **422** ; validation → réservation au registre ; absence au planning ; **notification « Votre demande : acceptée — RTT du 21 déc. 2026… »** ; refus motivé → le salarié voit le motif + **notification « refusée. Motif : … »** ; ajustement rendant le solde négatif **422** |
| 15 | Feuille de temps | générée, soumise, dans la boîte, validée par l'action de la boîte → **notification au salarié** |
| 16 | Demandes & validations | toutes les décisions passent par les actions décrites par le serveur (mêmes que le cockpit) |
| 17 | Périmètre | un salarié ne peut pas valider un congé (**403**) ; sa boîte de validation est vide (0) |
| 18 | Isolation | politique / demandes d'une autre société → **403** |
| 19 | Responsive / sombre | portail mobile modes A, B, C ; réglages, demandes, absences en clair / sombre, ordinateur / téléphone ; 0 erreur JS |
| 20 | Cohérence | congé validé visible au planning, heures corrigées dans le portail, décisions identiques boîte / cockpit |

Données historiques : le pointage n° 27 n'a pas été touché.

## 4. Tests

PHP : `Adr870TimePoliciesTest` (la décision d'une déclaration notifie le salarié, lui seul), `LeaveLifecycleTest::test_hr_adjusts_a_balance_through_the_ledger_with_a_reason_and_never_below_zero` ; suite complète **5 034 réussis, 0 échec, 13 ignorés**. E2E (clone) : temps, pauses, compteur, congés (workflow, registre, calendrier), droits, isolation deux sociétés, réglages, ux4, libre-service, e3r-r4 — **34 réussis, 1 ignoré, 0 échec** ; captures de référence suivies intactes.

## 5. Risques résiduels

1. Le portail n'offre pas de second pointage après « Terminé » alors que l'API accepte plusieurs pointages par jour (journées coupées) : à décider.
2. Une décision prise avant la synchronisation du sujet sur un environnement n'est pas notifiée (le sujet n'existe pas encore) ; la synchronisation système le crée au déploiement.
3. L'ajustement de solde porte sur l'année en cours ; les reports d'une année sur l'autre restent ceux du moteur d'acquisition.
4. La création de politique par l'API devient la règle de l'entreprise s'il n'en existe aucune (`as_default` vrai par défaut pour l'API, faux pour l'écran — ADR-886).
