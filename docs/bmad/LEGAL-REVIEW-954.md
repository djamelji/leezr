# Dossier de revue juridique ciblée — règles marché FR (ADR-954)

> **Statut : à valider par le propriétaire et la personne chargée de la validation juridique.**
> Ce dossier **ne valide rien** : aucune valeur n'a été modifiée, aucun statut changé. Il décrit l'état réel (base de recette clonée de la PROD, 2026-12-08) pour que la validation porte sur des fiches courtes.
> Les 60 règles marché FR sont en `to_review`. Le statut de relecture n'a pas le même effet selon le moteur :
> - **lecture « validé uniquement »** (`CountingRules`, `PaidLeaveRules`, `PayrollRuleResolver::rulesFor`) : tant que la règle n'est pas validée, **rien n'est appliqué**, ou une valeur propre à la Company est demandée ;
> - **lecture directe** (`WorkforceRuleResolver`, `PlanningComplianceEngine`, `ShiftRuleValidator`, `PayrollRuleResolver::resolveSmicHoraire`) : la règle est **appliquée telle quelle**, même en `to_review`.

## 0. Incohérences à trancher en premier (données, pas code)

| # | Constat | Effet aujourd'hui | Décision attendue |
|---|---|---|---|
| I-1 | **Deux SMIC horaires** : `workforce.min_wage_hourly_cents` = **11,78 €** (« Décret D3231-3 (2026) ») et `workforce_payroll.smic_horaire_cents` = **11,47 €** (« indicatif »), tous deux au 2026-01-01. | La **paie** calcule la réduction générale (RGDU, `RgduCalculator`) avec **11,47 €** et **sans contrôle du statut** de relecture. Le contrôle du salaire minimum dans le contrat (`ContractCompliance`) lit 11,78 €, mais **n'est pas appliqué** tant que la règle n'est pas validée. | Retenir **une seule** valeur officielle 2026 (source Légifrance, date d'effet), la valider, puis décider : (a) la paie lit-elle la même règle ? (b) faut-il refuser le calcul RGDU tant que le SMIC n'est pas validé ? |
| I-2 | **Deux règles `annual_leave_days`** : id 7 = **25 jours `working_days`** (effet 2000-01-01, sans LEGIARTI) et id 57 = **30 jours ouvrables**, 2,5 par mois (effet 2016-08-10, LEGIARTI). | Aucune des deux n'est héritable tant qu'elle n'est pas validée (ADR-954.3). Le type de congé initial reste « 25 jours ouvrés », valeur propre à la Company. | Garder la seule règle légale (30 ouvrables, 2,5/mois) et archiver l'autre, ou garder les deux avec une articulation explicite ouvrés ↔ ouvrables. |
| I-3 | Les règles 1 à 8 (35 h, 10 h, 48 h, 11 h, 35 h de repos, pause, congés, SMIC) ont une **date d'effet de remplacement (2000-01-01)** et une source « law » **sans LEGIARTI ni extrait**. | Traçabilité juridique insuffisante pour une validation. | Compléter source, LEGIARTI et date d'effet réelle avant validation. |
| I-4 | Pour un salarié à **6 jours par semaine**, le droit de 25 jours décompté en jours travaillés **sous-compte** les samedis (ADR-910 R5). | Écart possible sur les soldes. | Point de doctrine : décompte ouvrés ou ouvrables selon la base adoptée. |

## 1. Fiches — priorité 1 (bloquent ou faussent un calcul aujourd'hui)

Format : **source · date d'effet · champ d'application · exceptions · valeur actuelle · consommateur · conséquence si la règle reste non validée**.

### R1 — SMIC horaire (I-1)
- **Source** : Code du travail L3231-2 à L3231-12, décret de revalorisation annuel. Référence actuelle : « Décret D3231-3 (2026) », **à préciser**.
- **Date d'effet** : 2026-01-01, à confirmer.
- **Champ d'application** : tous les salariés ; abattements jeunes et apprentis **non modélisés**.
- **Valeur actuelle** : 11,78 € (`min_wage`) et 11,47 € (`smic_horaire`).
- **Consommateurs** : `ContractCompliance` (refus d'un contrat sous le minimum), `PayrollCalculationEngine` → `RgduCalculator`.
- **Si non validée** : aucun contrôle de salaire minimum au contrat ; la RGDU est calculée sur 11,47 €, **valeur non validée**.

### R2 — Durée légale hebdomadaire, 35 h (id 1)
- **Source** : L3121-27. **Date d'effet** : 2000-01-01 (date de remplacement).
- **Champ d'application** : temps plein ; les forfaits jours et les cadres dirigeants sont exclus.
- **Valeur** : 35 h.
- **Consommateurs** : `TimeCountingEngine` (seuil des heures supplémentaires), `ContractCompliance` (temps partiel), `WorkforceRuleResolver`.
- **Si non validée** : `CountingRules` ne l'applique pas (pas d'heures supplémentaires calculées par cette voie), alors que `WorkforceRuleResolver` l'applique. **Deux comportements coexistent.**

### R3 — Durée maximale quotidienne, 10 h (id 2)
- **Source** : L3121-18 ; dérogations L3121-19 (accord, jusqu'à 12 h) et D3121-4 à D3121-7 (inspection du travail).
- **Valeur** : 10 h.
- **Consommateurs** : `PlanningComplianceEngine`, `ShiftRuleValidator`, `WorkTimeComplianceChecker`.
- **Si non validée** : **appliquée quand même** ; elle **bloque** un créneau de plus de 10 h, même si une convention autorise 12 h.

### R4 — Durée maximale hebdomadaire, 48 h (id 3)
- **Source** : L3121-20 ; dérogation L3121-21 (jusqu'à 60 h, sur autorisation).
- **Valeur** : 48 h. **Consommateurs** : les mêmes que R3.
- **Si non validée** : appliquée ; bloquante.

### R5 — Moyenne hebdomadaire sur 12 semaines, 44 h (id 39)
- **Source** : L3121-22 ; un accord peut porter la limite à 46 h (L3121-23).
- **Valeur** : 44 h sur 12 semaines.
- **Consommateurs** : `PlanningComplianceEngine`, `WorkforceRuleResolver`.
- **Si non validée** : appliquée ; bloquante.

### R6 — Repos quotidien, 11 h (id 4)
- **Source** : L3131-1 ; dérogations L3131-2 (accord) et D3131-1 à D3131-7.
- **Valeur** : 11 h.
- **Consommateur** : `WorkforceRuleResolver`, et la planification via le résolveur.
- **Si non validée** : appliquée ; bloquante, **sans les dérogations** (par exemple le transport).

### R7 — Repos hebdomadaire, 35 h (id 5)
- **Source** : L3132-2 (24 h + 11 h) ; dérogations L3132-4 à L3132-14.
- **Valeur** : 35 h.
- **Consommateur** : `WorkforceRuleResolver`.
- **Si non validée** : appliquée ; bloquante.

### R8 — Six jours de travail au plus par semaine (id 40)
- **Source** : L3132-1. **Valeur** : 6.
- **Consommateurs** : `PlanningComplianceEngine`, `WorkforceRuleResolver`.
- **Si non validée** : appliquée ; bloquante.

### R9 — Pause de 20 min après 6 h de travail (id 6)
- **Source** : L3121-16 ; une convention peut prévoir plus (L3121-17).
- **Valeur** : 6 h → 20 min.
- **Consommateur** : `WorkforceRuleResolver`.
- **Si non validée** : appliquée ; bloquante si la politique de pause de la Company est « block ».

### R10 — Congés payés, droit annuel (ids 7 et 57, voir I-2)
- **Source** : L3141-3 (2,5 jours ouvrables par mois, plafonnés à 30). **Date d'effet** : 2016-08-10 (id 57).
- **Champ d'application** : tous les salariés ; des jours d'ancienneté conventionnels peuvent s'ajouter.
- **Consommateurs** : `PaidLeaveRules` (base héritée), `AccrueLeaveUseCase`.
- **Si non validée** : la base « héritée » est **refusée** (ADR-954.3) ; la Company garde sa propre base, 25 jours ouvrés par défaut. **Aucun droit à 0.**

### R11 — Période de référence au 1ᵉʳ juin (id 58) et arrondi au jour supérieur (id 60)
- **Source** : R3141-4 (période de référence) ; L3141-7 (arrondi au nombre entier supérieur).
- **Consommateurs** : `LeaveReferencePeriod`, `PaidLeaveAcquisitionClosing`, `ExitSettlementEngine`.
- **Si non validées** : l'acquisition utilise le 1ᵉʳ juin par défaut. L'**arrondi légal n'est pas appliqué** à la clôture : un simple aperçu est produit. Le solde de tout compte lit la même période.

### R12 — Suspension de l'acquisition (id 61)
- **Source** : L3141-5, L3141-5-1 (maladie : 2 jours ouvrables par mois, plafonnés à 24, depuis la loi du 22 avril 2024). **Date d'effet** : 2025-12-24, **à vérifier** au regard de la rétroactivité au 1ᵉʳ décembre 2009 prévue par la loi.
- **Valeur** : catégories suspensives, plus l'acquisition réduite pour maladie.
- **Consommateur** : `LeaveAcquisitionFactor`.
- **Si non validée** : la suspension n'est pas appliquée ; l'acquisition reste pleine.

## 2. Priorité 2 (calculs, sans blocage)
- Majorations des heures supplémentaires (`overtime_scale`, L3121-36) : `TimeCountingEngine`, validé uniquement.
- Contingent annuel (D3121-24).
- Plage de nuit 21 h–6 h (L3122-20) : **appliquée** par `WorkforceRuleResolver` ; paramétrable par la Company.
- Majorations de nuit, du dimanche et des jours fériés.
- Durée minimale du temps partiel, 24 h (L3123-27).
- Heures complémentaires.
- Préavis de licenciement (L1234-1).
- Forfait de 218 jours (L3121-64).

## 3. Priorité 3 (techniques, hors Code du travail)
- `time.geo_retention`, 60 jours (doctrine CNIL ; source « custom ») : **appliquée** par la purge.
- `time.mode_c_substitutes` (D3171-8).
- `time.days_counting` (L3121-58).
- Cotisations sociales 2026 (`workforce_payroll.*`, toutes « indicatif ») : à traiter dans une revue paie distincte.

## 4. Ce que le propriétaire décide
1. Le SMIC unique 2026 (I-1) : valeur, source et date d'effet ; la paie doit-elle refuser le calcul RGDU sur une valeur non validée ?
2. Le doublon `annual_leave_days` (I-2).
3. La validation, fiche par fiche, de R1 à R12, avec le nom de la personne qui valide (`legal_reviewed_by`) et une note.
4. Les dérogations (transport, accords collectifs) pour R3, R6 et R7 : à modéliser dans les conventions, ou à documenter comme limite.

## 5. Mise en sécurité DEV de la RGDU (ADR-954.9) et rapport d'impact

**Fait sur DEV (aucune valeur réglementaire modifiée, aucun recalcul historique)** : la RGDU n'est plus calculée que si ses trois références sont **validées** : `smic_horaire_cents`, `rgdu_coefficient_t` et `rgdu_eligible_codes`. Sinon, `relief_lines.status = not_computable`, `not_computable = [{code: rgdu, reason: rgdu_references_not_validated, rules}]`, montant **null** (jamais un 0 lisible comme « calculé à 0 € »), et le bulletin indicatif affiche « Non calculable (références réglementaires en attente de validation) » au lieu de « 0,00 € ». Le reste de la paie **n'est pas bloqué** (pas d'anomalie bloquante). Une règle **absente** reste une anomalie bloquante, comme avant.

**Qui lit quoi :**
- `smic_horaire_cents` → `PayrollRuleResolver::resolveSmicHoraire` → `PayrollCalculationEngine` → `RgduCalculator`.
- `min_wage_hourly_cents` → `ContractCompliance`, lu via `CountingRules`, donc seulement si validé.
- La RGDU apparaît dans le snapshot du calcul (`relief_lines`, `calculation_snapshot.relief_summary`) et dans la variable `calculation.relief_total_formatted` du bulletin **indicatif**. **Elle n'est ni dans l'export DSN ni dans un écran.**

**Références officielles avancées par ChatGPT, non vérifiées par Claude Code et à confirmer sur Légifrance :** SMIC horaire brut 12,02 € au 1ᵉʳ janvier 2026 (référence RGDU 2026 en métropole), puis 12,31 € (juin) et 12,51 € (décembre). **Les deux valeurs de Leezr (11,47 € et 11,78 €) seraient alors fausses toutes les deux.** Ne pas aligner l'une sur l'autre.

**Impact :**
- Clone de recette : 1 calcul de paie, **sans RGDU**.
- PROD : **non mesuré**. Il faut une requête en lecture seule (`workforce_payroll_calculations` dont `relief_lines.total_employer_relief_cents > 0`, par Company et par période) : à lancer sur GO du propriétaire. Aucun recalcul automatique.
