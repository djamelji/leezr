# MF-6 — /register, the entry into Leezr (2026-12-15)

Owner feedback (via ChatGPT): /register was still the Vuexy « auth-v2 » page — form in a VCard, grey mask, Vuexy stepper,
tinted SIRET box. Diagnosis: not a regression; the page had never been redesigned (same structure since 6bab1551,
2026-03-10). MF-6 pilots had not touched it. This lot redesigns it; the business logic is unchanged.

## Method — the design skills, applied

- **Impeccable** (`new-work` playbook; launcher not installed: it can download a binary, see `.claude/skills/PROVENANCE.md`,
  so the project context was read directly). Mode: *Operate* (the visitor completes a task) with a Persuade first
  impression. Direction contract below (§5 of the playbook); craft floor checked on the captures (contrast, spacing,
  type, motion, states, copy).
- **Unslop** — audit of the before captures (signs found: outer bordered frame, truncated stepper « Compte / Vos infor »,
  one centred tile with a radio, tinted purple box, cyan banner, equal tile grids, empty panel with a decorative mask,
  « Votre offre 0,00 € » repeated) then the five direction lines and the passes (spacing, colour, icons, copy, type,
  layout, details, visuals, motion).
- **UI/UX Pro Max** — `search.py --design-system` for « B2B SaaS HR workforce transport onboarding signup » returned the
  category default (glassmorphism, trust blue + orange, Plus Jakarta Sans): **declined** (it is exactly the rut Impeccable
  calibrates against); its pre-delivery checklist was kept (no emoji icons, visible focus, 4.5:1, reduced motion,
  375 → 1440).
- **Taste Skill / Modern Web Guidance** — CSS logical properties, `color-mix(in oklab)` for the ink derived from the
  brand colour, `:has()` for the radio focus ring, `text-wrap: balance`, `prefers-reduced-motion`.

## Direction contract

- **THESIS** — Signing up is watching your company's workspace being assembled, not filling a form in a box. Refuses the
  category default: split auth page, illustration on the left, stepper card on the right.
- **OWN-WORLD** — The company file being opened: an ink desk (the brand colour mixed into near-black, so any Platform
  brand keeps the world), a paper sheet with dashed ruled lines, tabular figures, the Leezr dot as the only ornament
  (ring = to complete, filled = true). Chrome quiet; the sheet is the one rich surface.
- **STORY** — The visitor chooses the trade, types the SIRET, and sees the sheet fill: company name set large, SIRET,
  address, convention, modules prepared, the offer and its trial. They understand Leezr prepares their space from what
  they say, and continue.
- **FIRST VIEWPORT** — Left 5/12: ink desk, « Votre espace Leezr », the sheet. Right 7/12: « Déjà un compte ? Se
  connecter », the route (one dot per step, done steps reopenable), the question in 2 rem, the trade as radio rows,
  the SIRET lookup as an open section; « Suivant » the one primary action at the end of the flow.
- **FORM** — seed: none (pinned) — « La page d'inscription doit être traitée comme une véritable expérience d'entrée
  dans Leezr » (ChatGPT / owner directive); world derived from the product's own mechanism (public site: « Leezr prépare
  votre espace »).
- **FINISH** — "unreviewed and undocumented is unfinished; this build ends with the finish review, the verdict,
  DESIGN.md, and every shipping raster carrying its provenance"

## What changed (and what did not)

| | Before | After |
|---|---|---|
| Left | grey panel, decorative mask, slogan, « Votre offre 0,00 € » box | ink desk with the live company file (only typed or official values; « À compléter » otherwise) and the offer |
| Progress | Vuexy AppStepper (icons, truncated labels) | the route: Leezr dots, done steps reopenable, « Étape n sur N » on a phone |
| Form | inside a VCard (max 850) | open column (max 780), quiet top bar with sign-in |
| Trade | one centred tile with a radio | a real radio group (keyboard, screen reader), rows with the full description |
| SIRET | purple tonal box + success/info banners | open section between two rules, result said with a dot (`role="status"`) |
| Later steps | Vuexy headings, cyan alerts, shadowed cards | same components, one scoped language: headings, quiet alerts (meaning kept by the coloured icon), hairline cards |
| Phone | — | the file summed up in one line (company · offer); « Suivant » stays sticky |

Unchanged: every field, validation, server call, consent rule, payment flow, and every `register-*` data-test.

## Defect found on the way (pre-existing, fixed)

Paid signup without trial: a click on « Passer au paiement » before the price estimate returned sent the signup
without the accepted terms (`quote_hash`, MF-3A) — refused with « Confirmez le récapitulatif… ». Reproduced on the
HEAD build too (recipe `adr9641-registration-recipe`). The validation button now waits for the estimate
(`termsPending` in `_RegisterStepSummary.vue`).

## Evidence

- Captures before / after (desktop 1440, phone 390): `captures/mf6-register/` (`before-reg-*`, `after-reg-*`),
  recipe `tests/e2e/mf6-register-captures.spec.js`.
- Accessibility: axe WCAG 2.1 AA on `.lzr-register`, entry screen filled in, desktop 1440 and phone 390: 0 violation
  (three found and fixed on the way: description contrast, « À compléter » contrast, route buttons without a name on a
  phone). Dark theme (the owner's preference on DEV): desk deepened below the dark surface with a hairline edge,
  sign-in as a quiet text link; axe reports only the focused field label in the brand colour, the theme-level
  finding already open (ADR-743).
- Functional recipes on the clone (MySQL, fictitious companies): `mf3a-commercial-recipe` 3/3, `mf3b-commercial-recipe`
  5/5, `smoke-critical-recipe` 10/10, `mf6-register-captures` 4/4. `adr9641-registration-recipe`: the race above fixed
  (the signup now leaves with its terms); the paid scenarios then stop at the card step because the clone's stored
  Stripe test keys can no longer be decrypted (« The MAC is invalid »: encrypted with another app key) — an environment
  limit of the clone, handled by the product as designed (account created, nothing charged, `checkout_pending`).
- Open product finding (not in this lot, billing domain): after a `checkout_pending` signup, the Billing page shows no
  plan and no « reprendre le paiement » action — the resumable checkout promised by MF-3A is not visible.

## Theme governance (owner's request, 2026-12-15)

The desk and the sheet were decided by the page (ink mixed locally, sheet always white): in dark mode the desk stayed
night-blue and the sheet white. The existing theme engine (Platform › Paramètres › Thème, `PlatformSetting.theme`,
`applyTheme`, Vuetify themes) is extended, no second engine:

- **Two palettes, one brand colour.** `resources/js/core/theme/palette.js` generates light and dark palettes from the
  brand colour: light keeps the brand as chosen; dark derives the nearest nuance readable on the dark surface. Tokens:
  primary, background, surface, contrasted panel, text, borders, success, info, warning, error.
- **Simple by default, advanced on demand.** Per mode: the primary (automatic or chosen); a switch opens the other
  tokens. Only choices are stored (`theme.palettes.{light,dark}`), everything else stays generated, so Leezr default
  updates reach every platform that kept them. Live preview (the whole app, plus a miniature), reset per mode and to
  the Leezr defaults, WCAG checks (text 4.5:1, status icons 3:1).
- **ADR-743 fixed at the source.** `applyTheme` used to write the brand colour into both modes, so the dark primary
  failed contrast. Each mode now gets its own palette (cookies, Vuetify, and a stored copy so the first frame already
  wears it).
- **/register uses tokens only.** Desk = `contrast` / `on-contrast`, sheet = `surface` / `on-surface`, accents =
  `primary`. Dark theme axe: 0 violations, with no exception.
- **Owner decision pending.** In light mode the status colours inherited from Vuexy (success 2.2:1, info 2.4:1,
  warning 2.0:1 on white) stay below 3:1 for icons. The settings screen shows this. Darkening them would change chips
  and alerts across the whole app, a visual generalisation left to the owner.

### Logo — typographic wordmark only (owner directive; RELEASE-FIX-01, 2026-12-16)

- The image-logo upload shipped on 2026-12-15 (`theme.logos`, `POST|DELETE /api/platform/theme/logos/{variant}`,
  Platform › Thème › Logo) was a deviation from the owner's directive and is withdrawn: endpoints, store, settings
  section, payload field and translations removed. A leftover `theme.logos` key is neither served nor kept by the next
  theme save (`Mf6ThemePalettesTest::test_no_logo_can_be_uploaded_and_no_payload_carries_one`). Files possibly left in
  `storage/app/public/branding/` are not deleted automatically (no destructive operation); they are no longer referenced.
- One component (`BrandLogo`) for every place: layouts, navigation (semi-dark included), auth, public pages, invoices,
  wall screen. It renders « leezr. » in text: the name in the readable colour of its real background; the dot in the
  brand colour on a light background and in the text colour on a dark background (dark mode, semi-dark navigation,
  contrasted panel with `on="contrast"` such as /register's desk).
- Recipe: `tests/e2e/mf6-register-captures.spec.js` « brand wordmark » in light and dark mode on /login and /register
  (no image, text « leezr », dot rule checked on the computed colours).
- A more assertive drawn wordmark belongs to R2 (identity 2027), not to this fix.

### Status colours (proposal, owner's validation)

`theme.status_colors`: `legacy` (default, the shipped Vuexy colours) or `accessible` (MF-6 proposal). The accessible
scheme moves each status colour only as far as needed to read at 4.5:1 on the surface of its mode. In Vuetify one
token per status serves icons, text, tonal text and fills; muted backgrounds are derived from it by opacity; the
content on a filled status (`on-*`) is computed. So all four roles become compliant without separate per-component
tokens. Light: success #1B874B, info #007E8E, warning #A3662B, error #CC3D41. Dark: only error moves (#FF7074);
content on filled states becomes the deep ink. Platform overrides still win. A switch in Platform › Thème shows it
live; it is off until the owner validates.

### checkout_pending and rights

The pending_payment subscription pauses business mutations (ADR-737: 402 `subscription_required`, billing open). Before
a5e1994c the same company had no subscription at all, which counted as an implicit free plan with plan_key pro: full
access without payment. Covered by MF3ACommercialAuthorityTest.
