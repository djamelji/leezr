# ADR-921 — Self-maintaining JobDomain, convention watch, automatic inheritance

Design : `DESIGN.md`. One engine (WorkforceRuleResolver / CompanyConfigurationResolver), no copy of legal data, no migration.

## Proof — recipe on the isolated clone `leezr_clone_adr921` (browser + engine), fictitious amendment values

| # | Scenario | Result |
|---|---|---|
| 1 | Create a trade (« Transport de marchandises ») | prepared at creation : activity codes 49.41B / 49.41A from the official registry (index), IDCC 16 observed, 2 939 official articles read (idempotent), HR modules proposed, missing preset families reported (`A-new-trade-*.jpg`) |
| 2 | Discovery of official conventions | IDCC 16 found from declarations (shares per code shown) ; « indices, each company confirms » said |
| 3 | New version detected and validated | « Synchroniser maintenant » : snapshot amendment imported, provisions `draft` (never applied) ; the designated reviewer validates from Logistique › Vue d'ensemble › Valider (`B-*`, `D-*`, `I-reviewer-in-context.jpg`) |
| 4 | Inherited company (126) | at 2027-01-01 : break minimum 35 and target 35 (source « default » following the minimum) ; impact `applied`, nothing asked |
| 5 | Own setting (company 1, target 30 = the former value) | kept as `overridden` (explicit row) ; at the date it becomes **incompatible** : engine protection applies 35, priority decision on the Home (« Réglages à corriger »), Platform exception ; « Revenir à la valeur recommandée » ends the own setting (`F-*`, `G-*`) |
| 6 | Two categories | PHPUnit : ouvrier 40 / cadre 30 from the same convention, scope shown |
| 7 | Replay of the watch | PHPUnit : identical counts of rules, versions, changes, impacts |
| 8 | Failure then recovery | PHPUnit : 3 attempts, one alert `active`, resolved by the next success |
| 9 | Limited operators | trade reader : 3 views + details, no write control, no refused call ; legal reviewer : overview + exceptions, review in place |
| 10 | Company view = engine | PHPUnit + recipe : « Vos règles et leur origine » values equal the resolver at the date |

## Automations really running

- `conventions:watch` (own entry `scripts/conventions-watch.sh`, lock, retries with back-off, run record, Platform alert, idempotent) :
  catalogue → texts → extraction (legal review) → analysis → propagation. Enabled per environment by `CONVENTIONS_WATCH_ENABLED` (GO).
- `conventions:propagate` (also inside the watch) ; `jobdomains:prepare` (also at creation and « Relancer la préparation »).

## Not done / blocked

- Recurring installation of the watch on DEV / PROD (cron / timer) and outbound sources there : distinct GO.
- An abrogation of a VALIDATED provision is detected and held for review ; applying the end date after the review is not automated yet.
- Copies made before ADR-921 carry no provenance : never rewritten automatically, only proposed.
