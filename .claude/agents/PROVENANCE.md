# Leezr agents — provenance (ES-1, drafted 2026-12-15)

The five agents in this folder were **written for Leezr**. Some review checklists were adapted from a third-party
project, read as text only, treated as untrusted content, filtered and rewritten. Nothing was cloned, installed or run.

| Item | Value |
|---|---|
| Source repository | github.com/affaan-m/ECC (« Everything Claude Code ») |
| Tag | `v2.2.3` (annotated tag object `93f9f6154d164ccb9f4dc38858a2bc2d5dcab222`) |
| Commit | `c05b2d6614f62f6db0047669aa4eefb223d478f9` (from `gh api repos/affaan-m/ECC/git/ref/tags/v2.2.3`, dereferenced) |
| Read with | `gh api repos/affaan-m/ECC/contents/<path>?ref=v2.2.3 --jq .content \| base64 -d` |
| Licence | MIT — « Copyright (c) 2026 Affaan Mustafa » (see notice below) |
| Study | `docs/bmad/ES/ES-0-ECC-STUDY.md`; system description `docs/bmad/ES/ES-1-ENGINEERING-SYSTEM.md` |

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
