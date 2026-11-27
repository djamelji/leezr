# ADR-916 — Convention automation : evidence (clone `leezr_audit_pa2` only)

## Real data, official sources

| Step | Source | Result on the clone |
|---|---|---|
| JobDomain « logistique » → conventions | API Recherche d'entreprises (DINUM) — conventions declared in DSN ; identity from the Code du travail numérique API | 7 activity codes × 100 declaring companies : IDCC 16 (Transports routiers et activités auxiliaires du transport, KALICONT000005635624) kept for all, share 61 % (53.20Z) to 98 % (52.29A) ; every other IDCC < 10 % → not proposed (`clone-correspondences-logistique.json`) |
| A real company | same API, by SIRET | a large logistics provider declares 5 conventions (16, 2216, 44, 3013, 3216) → all proposed as « declared », none pre-selected (choice per establishment) ; identities catalogued from CDTN |
| Texts of IDCC 16 | DILA KALI open-data archive `Freemium_kali_global_20261108-140000.tar.gz` (sha256 5c9f00b1…ae4c7), session scratchpad, not in the repo | 670 texts, 2 939 articles in force imported, 553 versions ; 139 provisions extracted and grounded : 80 wage tables, 33 classifications, 10 notice / trial, 8 leave, 4 rest, 1 overtime premium — all « to review », 0 validated |
| Legal review | existing C1 review, a reviewer account created on the clone | 4 real provisions validated (family leave, notice, 2026 logistics minima, logistics classification) → 4 « rule_validated » changes, presets compiled (5 snapshots), impacts prepared |
| Company | Paramètres RH › Convention (captures) | automatic : minima, notice, family leave ; to decide : 8 functions of the classification → accepted in the browser → 8 job roles created ; contracts « unchanged » |

The first extraction run stopped at 1 939 articles (paging while marking rows) — fixed (by id) and completed on the second run.

## Captures
`convention-changes-desktop.jpg` (before the decision), `convention-changes-after-accept.jpg`, `convention-changes-phone.jpg`, `home-decisions.jpg` (after the decision : no convention item left to decide).
