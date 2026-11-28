# ADR-920 — JobDomain configuration centre

## P1 — blank JobDomain page on leezr.test

Cause : not an old build. The local database `leezr` still lacks migrations 2026_12_31_000013/14/15 (ADR-915/916/918).
`GET /api/platform/jobdomains/{id}/profile` fails (`Unknown column 'condition_key'`) and the page had no error state.
Reproduced on the clone with the current build by failing that call. Fixed : the page shows « Métier indisponible »,
the server's reason and « Réessayer » ; it never stays blank. **leezr.test needs the three migrations (GO).**

## P2 — one centre, seven sections (Platform › Catalogue › Métiers › [métier])

| Section | Content |
|---|---|
| Métier | identity, vocabulary, navigation, countries (creation path per country) |
| Modules | compatible / start / recommended modules, dependencies, offers |
| Conventions | recommended conventions, activity codes, discovery + synchronisation, shared legal referential (texts, categories, provisions, legal review) for the trade's conventions |
| Champs et documents | company creation fields, starting library, suggested requirements |
| Fonctions et classifications | access roles, organisation and positions, convention classifications (validated → functions) |
| Presets | planning values, variants by convention, category and territory (lists, no free text) |
| Démarrage | what a new company receives (same engine as signup, with the convention presets), availability, diagnostics |

## P3 — duplicates removed

- `/platform/workforce/referentials` : no menu entry ; the address redirects to Catalogue › Métiers. The legal referential
  stays one backend source, read in JobDomain › Conventions (`_ConventionLegal.vue`) for the conventions the trade
  discovers or its companies use (DSN 9999 never).
- Legal reviewers (view_markets + review_market_rules_legal) : Catalogue menu → Métiers → Conventions only, review in place.
- D-1 : document types (people AND company) in Réglages › Catalogues only : required for everyone, manual order
  (up / down), edit / archive / delete own types ; Documents › Types & réglages links to it.
- D-2 : module settings write (`PUT /api/modules/{key}/settings`) removed after checking every consumer (none) ; the read
  stays (module page reads its mandatory fields).

## P4 — recipe (clone leezr_audit_pa2, browser)

1. JobDomain opened by super admin : 7 sections, no API error ; phone without horizontal scroll.
2. Conventions : IDCC 16 with texts, categories, provisions ; reviewer sees 132 review actions.
3. Variant added in the UI (planning values ↔ IDCC 16), shown in Démarrage, then removed in the UI.
4. Company 126 created from the Platform wizard (Logistique, IDCC 16 confirmed, sub-sector prestations logistiques).
5. It received the convention variant (planning family), 8 functions of the validated classification, 10 conventional
   absence types ; 31 provisions stay « à vérifier », not applied.
6. Restricted roles : legal reviewer (Conventions only, no write), trade reader (all sections, no write control, no
   refused call), operator without right (refused).

Captures : `jd-*.jpg`, `d1-*.jpg`.
