# Third-party design skills — provenance (installed 2026-12-15, owner's explicit authorisation)

| Skill | Source (commit) | Licence | Installed | Left out, and why |
|---|---|---|---|---|
| impeccable | github.com/pbakaus/impeccable @ a5e8518 (`.claude/skills/impeccable`) | Apache-2.0 | SKILL.md, reference/ | `scripts/` — its launcher can download a platform binary (curl/wget) |
| ui-ux-pro-max | github.com/nextlevelbuilder/ui-ux-pro-max-skill @ fc9f19d | MIT | SKILL.md, references/, data/, scripts/ (local Python stdlib search) | `scripts/preview.py`, `scripts/tests/` |
| taste-skill (design-taste-frontend) | github.com/Leonxlnx/taste-skill @ 952435f | MIT | SKILL.md, references/, library/ | `scripts/` (Node tools), `assets/` (37 MB images) |
| unslop | github.com/heydamir/unslop @ 896748a | CC-BY-4.0 | SKILL.md, references/ (text) | `scripts/`, `agents/`, reference images |

No runtime dependency of the application; nothing here is loaded by Leezr itself. Scripts left out are never run.
Modern Web Guidance (official) and Playwright visual QA stay the verification tools. Update = re-clone, re-inspect,
re-copy with the same exclusions.
