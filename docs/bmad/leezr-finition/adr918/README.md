# ADR-918 — Intelligent Company onboarding : browser recipe (clone `leezr_audit_pa2` only)

Live official directory enabled on the clone server only (`CONVENTIONS_REGISTRY_ENABLED=true`). Real SIRET of a public
logistics company ; account e-mails `@clone.invalid`.

| Step | What happened (desktop, `desktop-*.jpg`) |
|---|---|
| Activity | Logistique |
| Company | SIRET → name, address, postal code, city, activity code pre-filled ; 5 declared conventions found |
| Convention | **skipped** : the head office declares one convention (IDCC 16) → proposed, confirmed in one click on the next screen ; the 4 others go to establishments |
| Activity within the convention | asked, because validated wage tables / classifications depend on it (« activités de prestations logistiques ») |
| What Leezr prepared | modules included vs optional (none ticked), 8 functions, 10 family-event leaves, documents, contracts, working-time highlights with their origin, 31 items « under legal review » (not applied) ; the client ticks the free HR option himself |
| Account → Summary → created | 11 clicks, 29 s |
| Database | convention confirmed + sub-sector, 8 job roles, 10 absence types (conventional days kept as reference), only the ticked module activated |
| Home (`desktop-07-accueil.jpg`) | start card : convention ✓, sub-sector ✓, **assign the conventions of the other establishments** (remaining), invite, first document |
| Paramètres RH › Convention (`desktop-08-convention.jpg`) | convention, sub-sector, 4 establishment conventions to assign, « propose what my agreement provides » |

Phone (`phone-*.jpg`) : same journey without any option, 10 clicks, 24 s, no API error ; the screen says which optional
module the convention items need, without ticking it.

Platform : `platform-jobdomain-conventions.jpg` (activity codes, conventions read from the shared referential with their
evidence and legal coverage, conditional presets), `platform-suivi-conventions.jpg` (coverage, texts, runs, waiting decisions).

Defects found by the recipe and fixed : the front register call dropped the convention fields ; convention items depending
on an optional module were not explained ; module names in English ; a 403 on signature options when the module is off ;
truncated card titles on phone.
