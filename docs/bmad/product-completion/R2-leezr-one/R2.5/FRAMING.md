# R2.5 — Parcours d'inscription (LEEZR ONE) : framing

Branch `leezr-one/r2.5-prep` (from `origin/leezr-one/r2.4-prep`, `213c64ce`). Status: **preparation**, implementation after the answers of §8.
Sources: `R2-DECOUPAGE.md` §R2.5 (design branch; no `preparation/R2.5-PREPARATION.md` exists), mockups `inscription-light.html` /
`inscription-dark.html` / `inscription-convention-light.html` / `inscription-configuration-{light,dark}.html` / `inscription-compte-light.html` /
`inscription-recapitulatif-light.html` + captures `-1024` / `-390`, code `pages/register/*` (4 022 lines), `routes/api.php:20-80`.
Directing rule: **identity applied to the real flow, functionality constant** (DECOUPAGE). No new endpoint, no new business rule.
Dependencies: **R1** (CGU + consent, absent today: no field in `RegisterRequest`), **R3** (offer chosen at signup). Not built in R2.5 (Q1, Q2).
Surface mode: Persuade (`impeccable/reference/mode-persuade.md`).

## 1. Blocks, sources, gaps

Route stays `/register` (`pages/register/index.vue`, 1 917 lines; split already started in `_RegisterStep*.vue`). Steps are the code's
`stepKeys` (`index.vue:87`): `company` · [`convention` if `needs_choice`] · [`scope` if required] · `prepared` · `account` · `summary` = the
mockup's 4 base steps (Entreprise · Votre configuration · Compte · Récapitulatif) + the added ones (« Étape 2 sur 5 »).

| # | Block | Source (existing) | Gap |
|---|---|---|---|
| A | Dossier rail (left, 1440/1280; collapsed summary at 390): company initials + name + city, Métier « choisi par vous », SIRET « trouvé », NAF « trouvée », Convention « à confirmer / à choisir n / confirmée », « Préparé · n réglages », Formule, Administrateur | `lookup.identity`, `lookup.activity_code`, `lookup.candidates/suggested/needs_choice`, `preview.*`, `selectedPlan`, `form.first_name/last_name` | **G1** NAF label (« Transports routiers de fret… ») is not in `lookup` — code only unless the label exists server-side (Q5) |
| B | Stepper « Étape n sur N · <titre> » + back to done steps | `stepKeys`, `stepItems`, `currentStep` (`index.vue:956-973`) | — |
| E1 | Métier (one card today, « Le SIRET ne le choisit jamais ») | `GET /public/plans` → `jobdomains` (`signup_available`) | — |
| E2 | SIRET optional + Rechercher + found/not found/unavailable line | `POST /register/lookup` → `registry ∈ found/not_found/unavailable/not_asked` | — |
| E3 | Nom, Forme juridique, « Compléter (TVA, adresse…) » disclosure | `company_name`, `GET /public/markets/{key}` legal statuses, `GET /public/fields` | — |
| C1 | Convention choice, **nothing preselected**, « Correspond le mieux » tag, « Je ne sais pas » | `lookup.candidates`, `suggested`, `establishments`; `conventionChoice='none'` | tag source = `establishments`/`declared` only (no score invented) |
| P1 | « Ce que Leezr a préparé »: Postes, Absences, Temps de travail, Modèles de contrat → Prêt / À vérifier; « n à relire » | `POST /register/preview` → `functions`, `leave_types`, `work.*.flagged/verified`, `contracts`, `to_verify` | **G2** mockup « 38 réglages » has no server count → render only counts derived from these arrays (Q4) |
| P2 | Convention proposée + « C'est bien ma convention » | `proposedConvention`, `conventionConfirmed` → `convention_confirmed` | — |
| P3 | « Votre équipe 1 à 5 / 6 à 20 / 21 à 50 / 51+ » | **none** (no field in `RegisterRequest` nor estimate) | **G3** not rendered (Q3) |
| P4 | Formule Mensuel/Annuel, plan cards, « Ajouter des options · n disponibles » | `GET /public/plans`, `/public/plans/preview`, `/public/addons`, `preview.needs_options`, `preview.modules[].presentable` | mockup prices (29/79/149 €) never ported: server price + `Intl` only; offer content = R3 (Q2) |
| U1 | Prénom, Nom, e-mail pro (+ « compte existe → Se connecter »), mot de passe + live checklist | `RegisterRequest` (`first_name`, `last_name`, `email unique`), `PasswordPolicy` (min 8, mixedCase, numbers, symbols, uncompromised) | « fuites connues » = server only, shown as « vérifié à l'envoi » (no client check) |
| S1 | Récapitulatif: Formule, Options, Total HT, TVA, TTC, essai, code promo, CTA « Démarrer l'essai » / « Créer » | `POST /public/plans/estimate-registration` (+ `quote_hash`), `POST /public/validate-coupon`, `POST /register`, Stripe embedded + `/billing/subscription/settlement` | **G4** CGU/consent checkbox + legal links = R1 (Q1); « Données hébergées en France » only if true and approved (Q6) |
| S2 | Reassurance footer « Rien n'est créé avant le récapitulatif », « Environ 3 minutes » | static i18n | — |

Mockup content never ported: « Transports Morel », SIRET 853 214 907 00026, 29/79/149 €, 94,80 €, « 38 réglages », « 9 types », « Nicolas Morel ».

## 2. Role and permission variations

Public page, no permission. Variants are **states of the visitor**, not roles:
- Anonymous visitor → full flow. Authenticated user → existing redirect behaviour unchanged (not redesigned).
- Draft restored (`useTunnelPersistence`) → resumes on step 1 with rail filled from the draft (`index.vue:136-139`).
- Market without registry (`registry=unavailable`) → SIRET field stays, line « Annuaire indisponible, saisissez vos informations »; never blocks.
- Paid plan without trial → Stripe embedded phase after `POST /register` (existing), same identity; trial → no card today (existing `hasTrial`).
- Only one `signup_available` JobDomain (logistique) → card rendered read-only with « vous pourrez le changer », never auto-chosen from the SIRET.

## 3. States

- **Loading**: plans/markets skeleton in the step's exact shape; lookup = button spinner + rail lines in `…` state; preview = P1 rows skeleton (4 rows).
- **Empty**: no candidate convention → no C1 step, P2 says national rules apply; `to_verify = 0` → no « à relire »; no addon → P4 options line hidden.
- **Error**: lookup failure → inline line under SIRET, manual entry continues; preview failure → P1 box error + « Réessayer », Continue still allowed?
  (Q7); `POST /register` 422 → field errors in place, focus first invalid, step jumps to the owning step; 409/`quote_changed` → re-estimate,
  new total shown, explicit re-consent (MF-3A, existing); throttle 429 → generic retry line, form kept.
- **CLS** < 0.05 at 390 and 1440, DPR 2, throttled network; rail never shifts the form column.

## 4. Real time

Public, unauthenticated: **no Echo topic**. The only live truth is the price: the estimate is recomputed on plan/interval/addon/coupon
change (debounced) and **re-checked at submit** via `quote_hash` (409 → re-consent). No « En direct » label. Two-session test not
applicable; replaced by « admin changes plan price between estimate and submit → 409 path shown » (clone fixture).

## 5. FR / EN / AR, long labels, widths

- Strings under `register.*` (existing namespace, step components scoped i18n `index.vue:1859`); FR/EN complete; AR = RTL check: `dir=rtl`,
  rail on the right, stepper order mirrored, chevrons/back arrows flipped, SIRET and amounts kept LTR (`dir=ltr` / `unicode-bidi: isolate`).
- Amounts via `Intl.NumberFormat(locale, {style:'currency', currency})` with the **server** currency; never a literal « € » / « HT » amount string.
- Long labels: convention names (≥ 90 chars, IDCC suffix), company legal names ×2, EN/AR strings: wrap on 2 lines max then ellipsis + `title`.
- 1440: rail 1/3 + form 2/3 (mockup). 1280: same grid, rail narrower. 390: rail collapsed into a one-line summary above the stepper
  (expandable), single column, sticky Continue not covering the last field, no horizontal scroll, keyboard does not hide the focused field.

## 6. Acceptance criteria (measurable)

1. WHEN `/register` is walked step by step at 1280/1440/390 FR/EN/AR (+ long labels) THEN `ui-geometry-guard` reports 0 finding on the 8 rules at every step — anchor `r25-register.spec.js` « geometry ».
2. WHEN `lookup.needs_choice` is false THEN steps = 4 base keys; WHEN true THEN the convention step is inserted after `company` and « Étape n sur N » follows — anchor unit `flowSteps` + spec « dynamic steps ».
3. WHEN the convention step shows THEN no option is checked on arrival and « Je ne sais pas » exists — anchor unit `conventionOptions` + spec.
4. WHEN a SIRET is found THEN the JobDomain stays the one chosen by the user (never changed by the lookup) — anchor unit `railFacts` + spec.
5. WHEN any amount is shown THEN it equals the server estimate/plan price in the server currency; no mockup amount appears — anchor unit `amountLabel` + spec « server price ».
6. WHEN the password is typed THEN the checklist mirrors `PasswordPolicy` (8, mixed case, digit, symbol) and « fuites » is never claimed green client-side — anchor unit `passwordChecks`.
7. WHEN P1 renders THEN « À vérifier » count = `preview.to_verify` and every row status derives from `preview` — anchor unit `preparedRows`.
8. WHEN submit gets 409 `quote_changed` THEN the new total is shown and nothing is created until re-consent — anchor spec « quote drift ».
9. WHEN loading THEN skeleton has the step shape and CLS < 0.05 — anchor spec « CLS ».
10. WHEN `dir=rtl` THEN the rail is on the inline-end side and SIRET/amounts read LTR — anchor spec « RTL ».
11. Non-regression: existing register specs (`adr9641-registration-recipe`, `mf3a-commercial-recipe`, `mf3b-commercial-recipe`; `mf6-register-captures` re-shot) stay green on a fresh clone; `node --test tests/js` green except the R2.5 red file until implementation.

## 7. RED tests (this branch)

- `tests/js/r25-register.test.mjs` — pure contract of `resources/js/core/registration/registrationFlow.js` (not yet written): `flowSteps`, `stepLabel`, `railFacts`, `conventionOptions`, `preparedRows`, `amountLabel`, `passwordChecks`. Fails by design.
- `tests/e2e/r25-register.spec.js` — skeleton on `data-test="r25-*"` anchors; fails by design. Marked clone only (ADR-831). Never submits on DEV.

## 8. Blocking questions for ChatGPT

- **Q1 (R1)** CGU/consent: build R2.5 **without** a consent checkbox (functionality constant) and add it in R1, or wait for R1's `terms_accepted` field + versioned CGU before R2.5 ships?
- **Q2 (R3)** Plan cards: keep today's `/public/plans` content (names, server prices) as-is in the new identity, offer content changes in R3 — confirm?
- **Q3 (G3)** « Votre équipe 1 à 5 / … / 51+ »: no field exists. Drop it (recommended, functionality constant) or add a field (to what end: plan suggestion?) ?
- **Q4 (G2)** « Préparé · 38 réglages »: no server total. Show the sum of real arrays (postes + absences + temps de travail + modèles) or only « Prêt / À vérifier » per row?
- **Q5 (G1)** NAF label next to the code: is a server label available (official nomenclature) or show the code only?
- **Q6** Reassurance badges « Paiement sécurisé · Données hébergées en France · Sans engagement »: which are true and approved for display?
- **Q7** Preview failure: allow Continue with « l'accueil vous le redemandera » (as for convention) or block the step?
