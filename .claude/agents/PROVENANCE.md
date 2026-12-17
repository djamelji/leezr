# Leezr agents — provenance (ES-1, drafted 2026-12-15; ES-2 agents added 2026-12-17)

The agents in this folder were **written for Leezr** (ES-1 reviewers 2026-12-15; ES-2 framing, implementation and QA
agents 2026-12-17, `docs/bmad/ES/ES-2-AGENT-TEAM-PROPOSAL.md`). Some review checklists were adapted from a third-party
project, read as text only, treated as untrusted content, filtered and rewritten. Nothing was cloned, installed or run.

| Item | Value |
|---|---|
| Source repository | github.com/affaan-m/ECC (« Everything Claude Code ») |
| Tag | `v2.2.3` (annotated tag object `93f9f6154d164ccb9f4dc38858a2bc2d5dcab222`) |
| Commit | `c05b2d6614f62f6db0047669aa4eefb223d478f9` (from `gh api repos/affaan-m/ECC/git/ref/tags/v2.2.3`, dereferenced) |
| Read with | `gh api repos/affaan-m/ECC/contents/<path>?ref=v2.2.3 --jq .content \| base64 -d` |
| Licence | MIT — « Copyright (c) 2026 Affaan Mustafa » (see notice below) |
| Study | `docs/bmad/ES/ES-0-ECC-STUDY.md`; system description `docs/bmad/ES/ES-1-ENGINEERING-SYSTEM.md`; team `docs/bmad/ES/ES-2-AGENT-TEAM-PROPOSAL.md` (§2 and annex) |

## Files read and how they were used

| ECC file (v2.2.3) | Used in | Kept | Left out |
|---|---|---|---|
| `agents/code-reviewer.md` | all five (report discipline) | pre-report gate (exact line, concrete failure, context read, defensible severity), « proof required for high severity », « zero findings is valid », false-positive list | React/Next/Node sections, code samples, 80 % confidence wording, APPROVE/BLOCK labels (replaced by GO/NO-GO) |
| `agents/php-reviewer.md` | leezr-architect, leezr-tenant-guardian | security and Eloquent checklist (mass assignment, injection, N+1, FormRequest, business logic out of controllers) | `declare(strict_types=1)` and `final`/`readonly` demands (not Leezr conventions), PHPStan/Psalm commands (not used here), Livewire/Filament |
| `agents/vue-reviewer.md` | leezr-architect, leezr-design-guardian | template correctness (keys, props mutation, v-model on computed, v-html), composable cleanup, forms | Nuxt/SSR, Options-API advice, library suggestions (VeeValidate, FormKit) that conflict with the Vuexy preset policy |
| `agents/security-reviewer.md` | leezr-tenant-guardian | OWASP checklist, false positives, secret masking | `npm audit`/`eslint-plugin-security` commands, Express-specific fixes |
| `agents/silent-failure-hunter.md` | leezr-tenant-guardian, leezr-release-guardian | hunt targets (empty catch, dangerous fallbacks, lost errors, missing rollback) | — |
| `agents/pr-test-analyzer.md` | leezr-release-guardian | behavioural coverage, test quality, gap rating | — |
| `agents/architect.md`, `agents/planner.md` | leezr-architect | trade-off and plan structure | replaced by the BMAD order and the ADR format; worked Stripe example dropped |

### ES-2 agents (same tag and commit, read as text, MIT, rewritten 2026-12-17)

| ECC file (v2.2.3) | Used in | Kept | Left out |
|---|---|---|---|
| `skills/product-capability/SKILL.md` | leezr-product-analyst | capability in one sentence, fixed vs open constraints, actors, states and transitions, non-goals, blocking questions, readiness verdict, « do not invent product truth » | `openspec/` tree, `PRODUCT.md` creation (the contract lives in the lot folder) |
| `agents/spec-miner.md` | leezr-product-analyst | Requirement WHEN → THEN / Invariant with test anchor; « every path that writes a status field » | `openspec/` output format |
| `agents/gan-planner.md` | leezr-product-analyst | acceptance criteria per feature | « be deliberately ambitious, 12-16 features », palette invention (against radical simplicity and MF-DS) |
| `agents/planner.md` | leezr-product-analyst | plan structure (already used by leezr-architect) | — |
| `skills/product-lens/SKILL.md` | none | — | YC / PMF / ICE strategy diagnostics (out of scope) |
| `agents/php-reviewer.md` | leezr-backend-engineer | « never a silent catch », FormRequest, `$fillable`/`$casts`, logic out of controllers | `declare(strict_types=1)`, `final`/`readonly`, PHPStan/Psalm, Livewire/Filament |
| `agents/code-architect.md` | leezr-backend-engineer | follow existing patterns, build sequence | — |
| `skills/laravel-patterns`, `skills/backend-patterns` | leezr-backend-engineer | service/action shape, events after commit | Pest, cache commands |
| `skills/mysql-patterns/SKILL.md` | leezr-backend-engineer | §Transactions: short transactions, deterministic lock order, no external call inside, bounded retry on deadlock; `utf8mb4` | — |
| `skills/database-migrations/SKILL.md`, `agents/database-reviewer.md` | leezr-backend-engineer (Database profile) | expand/contract, backfill separate from schema change | PostgreSQL/Supabase/RLS, `psql`, `EXPLAIN ANALYZE` on a real base, « forward-only in production » (contrary to the Leezr reversible `down()` rule), « UUIDv7 / bigint everywhere » |
| `skills/finance-billing-ops/SKILL.md`, `skills/customer-billing-ops/SKILL.md` | leezr-backend-engineer (Billing profile) | « do not say per seat if the entitlement path does not apply it »; billing fact vs code truth vs recommendation | any live Stripe access, refunds, MRR analysis, price benchmarks |
| `agents/vue-reviewer.md` | leezr-frontend-engineer | correctness part: Vue 3.5 reactivity, composable cleanup, stable `v-for` key, props not mutated, `v-model` on computed with setter | Nuxt/SSR, Options API, VeeValidate/FormKit, « SFC > 300 lines » as a blocking rule |
| `agents/a11y-architect.md` | leezr-frontend-engineer | WCAG 2.2 checklist reduced to Vuexy components | — |
| `agents/gan-generator.md` | leezr-frontend-engineer | read the spec, build, self-check, hand back | `npm run dev`, `gan-harness/` state, « never self-evaluate » (Leezr requires a measurable self-check; judgement stays with leezr-design-guardian) |
| `agents/tdd-guide.md`, `skills/laravel-tdd` | leezr-qa-runner | RED → GREEN → REFACTOR, test behaviour not implementation, weak assertions prove nothing, edge cases, factories and HTTP tests | 80 % coverage threshold, `npm test`, Pest, Supabase/OpenAI mocks, eval-driven pass@3 |
| `agents/e2e-runner.md`, `skills/e2e-testing` | leezr-qa-runner | wait for a condition never a delay, locator auto-wait, independent tests, trace on first retry, repeated runs for stability | Vercel Agent Browser, `npm install -g`, `npx playwright` (here `pnpm exec playwright`), automatic `test.fixme()` quarantine (a ChatGPT decision), CI artefact upload, any DEV/PROD target |
| `agents/gan-evaluator.md` | leezr-qa-runner | test the running app: empty/long/special input, double click, keyboard, widths, loading states, « do not talk yourself into minor », declared mode reached | weighted « originality » score (replaced by MF-DS measurable criteria) |
| `agents/code-explorer.md`, `agents/chief-of-staff.md` | none | — | read for the inventory only |

Not copied: the « Prompt Defense Baseline » block verbatim (its intent is kept as the « untrusted text » hard limit),
`model:` frontmatter (omitted on purpose), any hook, script, command, rule file, MCP config or installer. The ECC
verification sequence was not reused because it runs `config:cache`/`route:cache`/`view:cache`.

## Update procedure

Read the wanted tag again with `gh api`, compare, rewrite by hand, update this file (tag, commit SHA, date). Never
`auto-update`, never install the ECC plugin or run its installer.

## MIT licence notice (ECC)

```
MIT License

Copyright (c) 2026 Affaan Mustafa

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated
documentation files (the "Software"), to deal in the Software without restriction, including without limitation the
rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit
persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the
Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE
WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR
COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR
OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
```
