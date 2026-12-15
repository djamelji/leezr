# MF-5 — Core document editor (plan)

Owner directive: ONE transversal full-page WYSIWYG editor in Core, reused by every module. First client: contract
templates (Platform → JobDomain → Company), then amendments, attestations / exit documents, discipline letters, HR letters.

## What exists (survey 2026-12-15)

Keep — the backend is already one engine:
- `document_templates` (body/header/footer, paper size, versions, platform → company copies) and `generated_documents`
  (immutable, snapshot, signature fields, vault) ;
- `GenerateDocumentUseCase` (single entry point), `DocumentPdfGenerator` (dompdf), signature use cases (fingerprint, PAdES).

Replace — the editing layer is scattered and below the bar:
- five editing surfaces (2 drawers, 1 fullscreen dialog, 2 inline), two TipTap wrappers ;
- variables inserted as raw `{{ employee.full_name }}` text, English hard-coded labels ;
- no A4 page, no header/footer editing, no tables or images, no autosave ;
- two lifecycles (`ContractTemplateService`, `CompanyTemplateLifecycle`), two preview renderers (HTML ≠ PDF) ;
- regex sanitiser that drops images and `<style>`, header printed on page 1 only.

## Benchmark (short)

Google Docs / Notion (page, typing comfort, slash menu), PandaDoc and DocuSign templates (fields as labelled chips,
roles, conditional blocks), Qonto / Payfit contract generation (human field names, preview with sample person).
Retained: the page IS the editor ; fields are chips with readable names (« Nom du salarié »), never tokens ; a « / »
menu and a fields panel ; conditional clauses as visible blocks (« Seulement si CDD ») ; preview = the PDF itself.

## Target

1. `resources/js/components/document-editor/LzDocumentEditor.vue` (Core) — full page, A4 sheet(s) on a neutral
   canvas, editable header and footer zones, toolbar (styles, fonts, alignment, lists, tables, image/logo, page break),
   field chips (TipTap inline atom node `field` serialised to `{{ key }}` for the engine), conditional block node
   (serialised to `{{#if}}…{{/if}}`), autosave (debounced draft save + « Enregistré à HH:MM »), no lost input
   (beforeunload + route guard while saving), keyboard and mobile reading.
2. Field catalogue with human labels (fr/en) and groups, from `DocumentVariableResolver` (labels moved to i18n keys),
   filtered by permission (pay fields).
3. One preview: the PDF from the same renderer (`DocumentPdfGenerator`), header/footer repeated on each page, sample
   person or a chosen real one.
4. One lifecycle service for all template kinds (draft → published immutable → new version ; Platform → JobDomain →
   Company layering ; legal review where it applies).
5. Sanitiser: allow-list (tables, inline styles of the editor, images from the tenant's own uploaded assets / data URLs
   size-capped), never scripts.
6. Pages: `/platform/documents/templates/:id/edit`, `/company/documents/templates/:id/edit` — the same component.
   Drawers removed. Person file « Générer un document ».
7. Ollama: suggestions in the editor (clause wording, missing mandatory mentions) under human validation.

Order: (1)(2)(3) on contracts first, then the lifecycle merge (4), the sanitiser (5), the other families, Ollama (7).
