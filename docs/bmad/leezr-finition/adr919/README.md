# ADR-919 — Interface rationalisation (page by page)

Architecture kept : **Platform** = shared referentials (country rules, collective agreements), JobDomains, SaaS
administration · **JobDomain** = trade configuration and its links (conventions, modules, fields, documents, presets) ·
**Company** = uses the results. One source of truth per datum. No new page.

## Decisions

| Page / place (before) | Problem | Decision | Status |
|---|---|---|---|
| Platform › Référentiels Workforce › **Contrats & modèles** | product constants (contract types, work models, time modes) shown read-only ; nothing to decide | **delete** (the lists live in the code and are used where they matter) | done |
| Référentiels › **Pointage** | read-only copy of the Market rules (prepared / reviewed in Markets › Règles) | **delete** the copy ; kept read-only ONLY for an operator holding the referentials right without Market access (permission preserved) | done |
| Référentiels › **Congés** | default absence types per country, separate from the country | **move** to Markets › [pays] › Règles (« Ressources humaines dans ce pays ») | done |
| Référentiels › **Compatibilité** | Workforce readiness per Market, again separate from the Market | **move** to the same Market card (chip « RH proposable ») | done |
| Référentiels › **Conventions** + **Suivi des conventions** (ADR-918) | two tabs listing the same conventions (review vs supervision) | **merge** : one list — per convention its correspondence, texts, waiting decisions, import, categories and provisions with legal review ; latest runs below | done |
| Platform nav « Référentiels Workforce » | page now has one subject | **rename** « Conventions collectives » (same route, same permissions) | done |
| Company › Paramètres RH › **Temps de travail** (section A « Cadre applicable ») and › **Convention** | the convention chosen in one tab, followed in another | **one place** : the convention (section A of the SAME assistant) lives in the Convention tab ; Temps de travail keeps rhythm / rest / hours / behaviour ; guided assistants keep the full flow ; Home step points to Convention | done |
| Platform › Catalogue › **Presets** · JobDomain › **Configuration initiale** · **/platform/organization-presets** | the same preset families edited from three places (library, JobDomain, organisation presets pages) | **proposal** : edit presets only from the JobDomain (library becomes a read-only index linking to the owning JobDomain ; organisation presets folded into JobDomain › Configuration initiale) | **needs GO** (architecture / editing paths, shared families across JobDomains) |
| Platform › Gouvernance › **Modèles de contrat** | legal templates library outside the Catalogue « Données » group | **proposal** : move under Catalogue › Données next to document types (same permissions) | **needs GO** (navigation + permission mapping) |
| Platform › Paramètres › Notifications vs Messagerie › Notifications | checked : platform notification topics (admin) vs the operator's own notifications | keep (different data) | — |
| Platform › Facturation › Offres vs Catalogue › Offres | checked : billing only links to Catalogue › Plans | keep | — |
| Company navigation, Réglages hub | reworked in phase A (ADR-914.3) ; checked again : entries are links to one page each | keep | — |

## Features preserved

Legal review of convention rules and categories (same endpoints) ; text import ; supervision data ; country rules editing
and review (Markets › Règles) ; default absence types and Workforce readiness (now on the Market) ; convention
confirmation (same endpoint, same component) ; module setup assistant and onboarding unchanged ; routes unchanged ;
permissions unchanged (an operator with the referentials right only keeps his read view).

## Captures
`before-*.jpg` / `after-*.jpg` in this folder.
