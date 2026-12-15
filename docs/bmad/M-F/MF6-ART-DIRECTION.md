# MF-6 — Leezr 2027 art direction (pilot)

Status: PILOT, scoped to `.lz27` on three screens (Company modules catalogue, People list, person file) until the
owner and ChatGPT validate it; then it becomes the theme. Layer: `resources/styles/leezr/_lz27.scss`.
Method: Unslop direction + Impeccable « Operate » mode, UI/UX Pro Max as data only, Modern Web Guidance, Playwright
captures (`docs/bmad/M-F/captures/mf6-pilots`, before/after, 1440 / 1024 / 390, dark).

Context: third owner refusal (2026-12-15) — neither the Vuexy « card everywhere » look nor bare white pages.

## Direction

- **Product** — Leezr runs the daily operations of a small company (people, contracts, planning, shipments, payroll
  preparation) for its manager and office staff.
- **Character** — exact, steady, warm without familiarity.
- **World** — the operations office: the day's board, delivery slips, time sheets, a route on a map.
- **Moments** — where richness goes: the person's identity and progress on the person file; what the company runs
  on the modules catalogue; the team's state on People.
- **Signature** — the Leezr dot (from the logo « leezr. »): a filled dot = done / in service, a ring = to do, a grey
  ring = not concerned. Used for every plain state and every progress, instead of coloured chips.

## Rules

- Three surface levels: canvas (page), panel (a working block: hairline, 12 px radius, soft neutral shadow in light,
  none in dark), inset (a group or a quiet control inside a panel).
- One accent, rare: the brand colour marks the ONE action that matters in a block, the selection, a key figure.
  Other actions are neutral (outlined secondary / text).
- Quiet chrome: icons take the text colour in a neutral glyph square, never their own colours; labels in sentence
  case (no uppercase tracked eyebrows); two weights (400 / 600); tabular figures.
- Rows: one height, one rhythm, hover that says « this opens ».
- Every state of a component exists (hover, focus, active, disabled, loading, error); motion 150–250 ms, state only.

## Pilot progress

1. Modules catalogue — first pass done: quiet summary, sections titled in sentence case, in-service modules as one
   panel with the dot status and the accent only on what remains to configure, offers on panels with aligned prices.
2. Person file — first pass done: identity header (avatar, access state as a dot, role as a neutral tag, quiet
   facts line, neutral « Actions »), panels side by side instead of cards nested in a card, onboarding read as a
   five-pip track with the accent on the NEXT step only, neutral glyphs for « Au quotidien », contract state as a dot.
3. People list — first pass done: one tone at most in the strip (« À traiter »), HR status and access as dots,
   the next step as a quiet link with a moving chevron (was 62 identical red chips), list on a panel, « Configurer
   les champs » neutral. Prioritised columns kept (1440 / 1024 recipe green).
