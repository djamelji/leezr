# ADR-957 — Matrice de couverture réglementaire France + Transport (préparation commerciale)

Date : 2026-12-08. Livrable demandé par le propriétaire (« le socle légal doit être commercialisable ») et cadré avec ChatGPT : **matrice d'abord, aucune nouvelle interface, aucune valeur juridique modifiée, aucune règle validée** (la validation reste au relecteur habilité, `RuleLegalReviewService`).

Méthode : base DEV (règles identiques aux imports PROD, à confirmer en lecture seule), lecteurs trouvés par recherche de la clé de règle dans `app/`, comportement « règle non validée » lu dans le code du lecteur (`CountingRules`, `PaidLeaveRules`, `PlanningComplianceEngine`, `PayrollRuleResolver`, `ReferenceConfiguration`).

## 0. État global

| Référentiel | Règles | Validées |
|---|---|---|
| Marché FR (`market_rule_sets`) | 60 (32 temps/congés/contrat, 25 paie, 3 temps technique) | **0** |
| IDCC 16 Transports routiers (`convention_collective_rules`) | 143 : minima de salaire 82, classification 34, préavis 10, congés 8, temps de travail 4, nuit 3, heures sup. 2 | **0** |

Trois comportements existent dans le code quand une règle n'est pas validée :
- **A. Appliquée, signalée « à revoir »** : le contrôle tourne et alerte, sans garantie (planning).
- **B. Non appliquée** : la valeur est dite, jamais utilisée ; le résultat est « non calculable » ou « à vérifier » (`CountingRules`, `PaidLeaveRules`, règles de convention via `isApplicable`, RGDU depuis ADR-954.9).
- **C. Appliquée SANS aucun contrôle de validation** : la valeur sert au calcul comme si elle était sûre.

## 1. Matrice par fonction vendue

| Fonction | Règles nécessaires (clés) | Lecteurs | Si non validée | Statut | Risque actuel | Ce qui débloque |
|---|---|---|---|---|---|---|
| **Planning — limites** | daily_hours_max 10 h, weekly_hours_max 48 h, weekly_hours_avg_max 44 h/12 sem., rest_daily_min 11 h, rest_weekly_min 35 h, work_days_week_max 6, weekly_reference_period, break_after_hours 6 h/20 min, sunday_rest, holiday_may_first_off, night_daily_hours_max | PlanningComplianceEngine, ShiftRuleValidator, WorkTimeComplianceChecker, WorkforceRuleResolver | **A** | 0/11 | Alertes justes en droit commun mais sans garantie ; **dérogations transport absentes** (IDCC 16 temps de travail 4 règles, 0 validée) → un planning de chauffeur peut être signalé à tort ou laissé passer | R2–R9 validées + IDCC 16 temps de travail/nuit |
| **Temps & heures sup.** | weekly_hours_legal 35 h, overtime_scale, overtime_annual_quota, overtime_compensatory_rest, complementary_hours_scale / max_percent, night/sunday/holiday premiums, night_work_window | TimeCountingEngine, CountingRules, OvertimeQuota | **B** | 0/11 | Heures supplémentaires et majorations « à vérifier » : aucune valeur financière produite (sain mais non vendable comme « calcul des heures sup. ») | R2 + overtime_scale + IDCC 16 heures sup. (2) |
| **Congés payés** | annual_leave_days (**2 versions contradictoires, I-2**), leave_reference_period, leave_rounding, leave_accrual_suspension, IDCC 16 congés (8) | PaidLeaveRules, LeaveReferencePeriod, PaidLeaveAcquisitionClosing, LeaveAcquisitionFactor | **B** | 0/4 + 0/8 | Aucun droit acquis calculé (« aucun droit acquis enregistré ») → la fonction congés n'a pas de solde légal | Trancher I-2, valider R10–R12 |
| **Contrat — contrôles** | min_wage_hourly_cents (**11,78 €, probablement faux, I-1**), weekly_hours_legal, part_time_min_weekly_hours 24 h, forfait_days_max, IDCC 16 minima (82) + classification (34) | ContractCompliance, CountingRules | **B** | 0/4 + 0/116 | Aucun contrôle de salaire minimum (légal ni conventionnel) | SMIC unique sourcé (I-1) + grille IDCC 16 de l'année |
| **Sortie / préavis** | dismissal_notice_min, IDCC 16 préavis (10), leave_reference_period | NoticeControl, ExitSettlementEngine | **B** | 0/1 + 0/10 | Préavis et indemnités « non calculables » | Préavis légal + IDCC 16 préavis |
| **Paie — cotisations** | 20 × contribution_*, plafond_ss_monthly_cents, csg_base_multiplier | PayrollRuleResolver → PayrollCalculationEngine → **GenerateOfficialPayslipsUseCase, ExportPayrollDsnUseCase** | **C** | 0/22 | **P0 — bulletins officiels (non supprimables) et DSN produits avec des taux non relus** (marqués « indicatif » en base). Les gardes existantes vérifient la validation du CALCUL par la société, pas celle des taux | Revue paie distincte (taux 2026, PSS 2026) ou blocage du caractère « officiel » tant que non validés |
| **Paie — RGDU** | smic_horaire_cents (**11,47 €, I-1**), rgdu_coefficient_t, rgdu_eligible_codes | PayrollCalculationEngine | **B** (ADR-954.9) | 0/3 | « Non calculable », la paie continue | I-1 + 2 références RGDU |
| **Temps — technique** | time.geo_retention 60 j (purge), time.days_counting, time.mode_c_substitutes | TimePolicyResolver, purge géoloc. | A (purge appliquée) | 0/3 | Faible (doctrine CNIL, hors Code du travail) | Relecture simple |
| **Travail de nuit** | night_work_window, night_worker_threshold, night_weekly_hours_avg_max, IDCC 16 nuit (3) | WorkforceRuleResolver, ReferenceConfiguration | A/B | 0/4 + 0/3 | Population « nuit » non déterminée tant que rien n'est validé (ADR-954.5) | Fenêtre de nuit + IDCC 16 nuit |

## 2. Ce que Leezr peut vendre aujourd'hui, et ce qu'il ne peut pas promettre

- **Vendable sans promesse réglementaire** : gestion RH (salariés, contrats, documents, planning, pointages, demandes, congés en saisie), avec les alertes planning « à revoir ».
- **Ne peut pas être promis** : contrôle de conformité du planning en transport, calcul des heures supplémentaires, soldes de congés légaux, contrôle des minima, préavis et indemnités de sortie, paie officielle et DSN.
- **À corriger avant toute vente de la paie** : le comportement C (cotisations non relues → bulletin officiel et DSN).

## 3. Validations qui débloquent le plus de valeur (ordre proposé)

1. **I-1 (SMIC unique) + I-2 (congés unique)** — données contradictoires : débloque contrat, RGDU et congés.
2. **R2–R9 (durées, repos, pause)** — 8 règles : transforme les alertes planning de « à revoir » en contrôles garantis pour le droit commun.
3. **R10–R12 (congés)** — 4 règles : la fonction congés obtient un solde légal.
4. **IDCC 16 essentiel** : temps de travail (4), nuit (3), heures sup. (2), congés (8), préavis (10), minima de l'année en cours (sous-ensemble des 82) — le vertical logistique devient vendable.
5. **Paie** : revue distincte des 22 références de cotisations, ou bien statut « indicatif » imposé aux bulletins et à la DSN tant qu'elles ne sont pas validées (décision du propriétaire).

## 4. Hors périmètre de ce livrable

Aucune valeur modifiée, aucune règle validée, aucun accès PROD. Les dossiers de preuve (source officielle, date d'effet, valeur lue, écart) suivent, règle critique par règle critique, dans `LEGAL-REVIEW-954.md`.

## 5. Mise à jour 957.1 (DEV)

- **Paie (comportement C → corrigé sur DEV)** : `PayrollReferenceGate` — bulletin officiel et export DSN **refusés côté serveur** tant qu'une référence de marché réellement utilisée par le calcul (`rules_applied[].source_level = market_law`, plus plafond SS et assiette CSG) n'est pas validée ; message listant les références ; le calcul préparatoire porte `references_not_validated` ; aucune valeur zéro de substitution. Les bulletins brouillons/indicatifs restent possibles.
- **Inventaire PROD à faire (lecture seule, GO propriétaire)** :
  ```sql
  -- bulletins officiels déjà produits
  SELECT company_id, COUNT(*) n, MIN(created_at), MAX(created_at) FROM generated_documents
  WHERE JSON_EXTRACT(metadata, '$.official') = true GROUP BY company_id;
  -- DSN déjà exportées
  SELECT company_id, COUNT(*) n, MIN(created_at), MAX(created_at) FROM workforce_dsn_declarations GROUP BY company_id;
  ```
  Aucune modification automatique de ces documents : leur traitement (information des clients, rectification) est une décision du propriétaire.
- **Transport (E-2)** : le régime du personnel roulant TRM (temps de service, 12 h/jour, 56 h) n'est pas modélisé : les limites du planning sont celles du droit commun. Voir `LEGAL-EVIDENCE-957.md`.
