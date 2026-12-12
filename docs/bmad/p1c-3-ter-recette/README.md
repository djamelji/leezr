# Discipline browser acceptance test — P1c-3 ter (ADR-966.29), 2026-12-12

**Environment**
- Isolated `leezr_recette_discipline` database: freshly created, migrated, seeded by `DisciplineRecetteSeeder` (fictional company and accounts `*@recette-discipline.test`).
- Local server at `http://localhost:8971`:
  - separate storage (`LARAVEL_STORAGE_PATH`, `php -d variables_order=EGPCS`);
  - synchronous queue;
  - `mail=log`.
- Production build of the front end.
- Neither DEV, its data nor its commercial settings were touched.

**Setup**
- The setup actions were carried out by HR (Rita) through the real API, in the browser session: incident, qualification, case, convocation letter, communication.
- The checks were made **on screen and on the network** for each profile.

| Letter | Status |
|---|---|
| G1 | Convocation for Sam, **draft only** |
| G2 | Convocation for Sam, **communicated** |
| G3 | Convocation for Diane, **communicated** (Diane is herself an HR officer with Discipline rights) |

| Profile | Discipline register | Listed (generic register) | HR view / download G1 G2 G3 | Own space (`/me`) |
|---|---|---|---|---|
| RH (Rita), all rights | 3 cases | G1 G2 G3 | 200 / 200 | — |
| Manager (Marc), no Discipline right | 403, "Accès refusé" page | **none** | 403 / 403 | — |
| Officer concerned (Diane) | Sam's 2 cases, **never her own** (case 3: 404) | G1 G2 (**not G3**) | G3: 403 | **G3 only**: "Lire la convocation" |
| Employee concerned (Sam) | — (403) | — (403) | 403 | **G2 only**: G1 (draft) 404, G3 404; the draft case does not appear |
| Owner (Odile), Company archive | — | — | — | Discipline and Incidents **locked by default** and declared (`dataset_locked_by_policy`); no letter, no fact text in the files; 94/94 SHA-256 checked by `shasum` and by `sha256sum`; archive in French |

**Defect found and fixed**
- In "Mon espace", the shift swaps (Planning module) were requested even when Planning is off.
- Result: a 403 response and a red toast "fonctionnalité non activée" shown to the employee.
- The component is now mounted only when Planning is active, guarded by `tests/js/my-space-module-guards.test.mjs`.
- After the fix: no request returns 4xx on this page (captures 06 and 08).

**Remarks (not blocking, see ADR-966.29)**
- In the HR register, a draft letter and a communicated letter share the same title ("Convocation à un entretien préalable"). Nothing distinguishes them.
- A 403 API response from the Discipline module carries an English message listing the permission keys. The screen shows a clean French page, but the raw message is technical.
- No plan and no JobDomain grants Discipline: on DEV, no company has it. Making it available is a commercial decision for the owner.
- The first server, started with `artisan serve`, did not pass on `LARAVEL_STORAGE_PATH`:
  - 3 PDFs and 1 archive from the acceptance test were written to DEV storage, with UUID names, so nothing was overwritten;
  - they were moved to the acceptance test storage;
  - the server was restarted with `variables_order=EGPCS` and checked.

Captures: `01`…`08` in this folder.
