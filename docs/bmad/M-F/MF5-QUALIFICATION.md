# MF-5 — Core document editor : qualification (2026-12-15)

Plan: `MF5-DOCUMENT-EDITOR.md`. Recipe clone `leezr_recipe_md1` (MySQL, isolated storage), fictitious companies only.

## Plan items

| # | Item | State | Evidence |
|---|------|-------|----------|
| 1 | One full-page Core editor (A4 sheet, header / footer zones, toolbar, field chips, clause blocks, autosave) | Done (earlier lots) | `LzDocumentEditor.vue`, `LzTemplateScreen.vue`; Platform and Company use the same screen |
| 2 | Field catalogue with human labels, permission-filtered | Done (earlier lots) | `fieldCatalogue.js`, `DocumentVariableResolver` |
| 3 | One preview = the PDF itself ; header / footer on every page | Done | `DocumentPdfGenerator` fixed page regions ; `Mf5DocumentPdfLayoutTest` ; 14-page contract checked page by page (pdftotext + page images) |
| 4 | One lifecycle ; Platform → trade → Company ; legal review | Done (earlier lots) + duplicate-to-adapt | `ContractTemplateService::platformDuplicate`, `JobdomainRoles::duplicateFor`, `Mf5JobdomainRolesTest` |
| 5 | Sanitiser allow-list (tables, editor styles, embedded raster images size-capped, never scripts) | Done | `HtmlSanitizer` (data:image png/jpeg/gif/webp ≤ ~1 MB in `src` only, never SVG) ; test in `Mf5DocumentPdfLayoutTest` |
| 6 | Pages, drawers removed, person file « Générer un document » | Done | `_PersonGenerateDocument.vue` ; recipe `mf5-person-generate-document-recipe.spec.js` |
| 7 | AI suggestions (Ollama) under human validation | Done — Platform editor | `TemplateReviewAssistant`, `PlatformTemplateReviewController` ; `Mf5TemplateReviewAssistantTest` |

## Fidelity with the templates written before the editor

`mf5-editor-fidelity-recipe.spec.js` opens every contract template of the clone (6 Platform, 7 Company) in the editor
and compares, against the stored HTML: text, fields, headings, paragraphs, lists, tables and cells, emphasis,
alignment — 13/13 identical (`captures/mf5/mf5-editor-fidelity.json`). One real gap found and fixed: clause markers
saved by the editor between two blocks left empty paragraphs once composed ; `ConditionalClauses::unwrapEditorMarkers`
removes the editor wrappers so an edited template renders exactly like the hand-written one (CDD and CDI proven).

## Review assistant — scope and limits

- Platform contract editor only. A Company-side review would consume the Company's AI budget and requires its explicit
  opt-in (`AiAssistantSetting`, off by default, ADR-872) : not enabled here, to be decided with the assistant settings.
- Only the template text is sent, fields as their human label, never a value ; the answer is bounded (6 items,
  sizes capped, no markup) ; the template is never edited by the assistant ; every request is logged
  (`documents.template_review`) ; no provider → the action is hidden and the API answers 503 with a plain message.
- Not yet exercised against a live Ollama : none runs on the development machine (installing one needs the owner's
  authorisation). To be confirmed on DEV, where the Platform AI provider is configured.

## Regression triage (pre-existing E2E failures, fixed)

- `workforce-contract` download : the spec downloaded « the first row » ; the clone's isolated storage holds older
  rows without file → it now downloads the document it generated (3/3 green).
- `m7-lot2-people` removal : removal now asks for a reason in its own dialog (4/4 green).
- `ui962-85-template-families` : the sanction scale is gated by the legal validation of the catalogue (a human
  decision) — the spec checks the gate, then customises the letters (green).
