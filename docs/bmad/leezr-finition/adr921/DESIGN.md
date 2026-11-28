# ADR-921 — Self-maintaining JobDomain, convention watch, automatic inheritance (design, short)

One engine : WorkforceRuleResolver / CompanyConfigurationResolver (dated, validated-only), ADR-915/916/918 pipeline.

## Inheritance (single source of truth)

validated legal referential (MarketRuleSet, ConventionCollectiveRule) → applicable convention (company, establishment,
contract) → JobDomain links → preset → company override (CompanyPolicy source=admin_manual) → establishment / contract.

- **inherited** = no company override row : the dated engine reads the referential at each date → a validated avenant
  applies BY ITSELF at its effective date. Nothing is copied, nothing is written, nothing is asked.
- **overridden** = an explicit CompanyPolicy row (admin_manual). Provenance is the row, never a value comparison.
  « Revenir à la valeur recommandée » = closing the override (value null) — the referential applies again.
- Copies that exist (functions from a classification, conventional absence types) carry `provenance` in metadata :
  inherited copies follow validated changes automatically ; a company edit turns them `overridden`.

## Propagation of a validated change (ConventionChangeAnalyzer + ConventionPropagation)

| Company situation | Treatment | Effect |
|---|---|---|
| value inherited | automatic | applies at its date (engine) ; at the date the impact becomes `applied` (trace, audit) |
| value overridden, still compliant at the date | company_confirmation (proposal) | override kept ; « keep mine / adopt » |
| value overridden, incompatible (less favourable than a mandatory bound, clamped) | **incompatible** (priority) | engine protection applies the bound ; Home decision « à corriger » ; never shown compliant |
| unvalidated new version | legal_review | former validated value keeps applying, flagged « en vérification » (never « conforme ») |
| inherited functions / absence types | automatic | coefficients / days updated, new jobs of an inherited classification added, at the date |

Signed contracts, closed periods, computed payroll, balances : never touched (preserved).

## Watch (`conventions:watch`, own entry scripts/conventions-watch.sh, never the global scheduler)

lock → catalogue sync (source) with retries (3, back-off) → official texts of the conventions in use (KALI, hash) →
extraction → legal review submission → analysis → propagation of what reached its date → run record (stats) ;
failure after retries → Platform alert ; next success resolves it. Idempotent : hashes / upserts / unique impacts.
Detects new conventions, versions / amendments, value changes, classification changes, new effective dates, abrogations
(effective_until), replaced provisions.

## JobDomain (Platform) — one experience, three views

- **Vue d'ensemble** : readiness, conventions found (indices, legal status), presets, modules / functions prepared,
  companies concerned, last watch run, exceptions count. Legal review of the trade's conventions in place (reviewers).
- **Configuration automatique** : discovered & prepared · applied · updates automatically · customised by companies ·
  preview of a new company. Technical sections stay reachable (progressive, by permission).
- **Exceptions** : ambiguous convention, source unavailable, rules awaiting review, incompatible customisations,
  unresolved preset.
Automatic preparation on creation (and « Relancer ») : activity codes (official registry sample, indices only) →
conventions observed → texts → extraction → modules → presets ; each step recorded with its status.

## Company

Convention tab : each rule with its source (« votre convention », « la loi », « votre réglage »), date, scope ; revert to
the recommended value when overridden. Home decisions : proposals and priority incompatibilities only. No Platform word.
