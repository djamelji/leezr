# ES-0 — Étude « Everything Claude Code » (ECC) pour Leezr

- **Statut** : étude en lecture seule, rien n'est installé. Pas de commit.
- **Date** : 2026-12-15
- **Source étudiée** : `github.com/affaan-m/ECC`, épinglée au tag **v2.2.3** (publié le 2026-10-01T23:00Z, fichier `VERSION` = `2.2.3`). Licence MIT.
- **Méthode** : lecture uniquement par l'API GitHub (`gh api repos/affaan-m/ECC/contents/...?ref=v2.2.3` et `git/trees/v2.2.3`). Aucun clone, aucune installation, aucun script ECC exécuté. Les fichiers temporaires de métadonnées ont été supprimés après l'analyse.
- **Limites** : le dépôt contient environ 5 770 fichiers. J'ai lu en entier les fichiers cités ci-dessous et seulement parcouru (en-têtes et grep) les gros scripts. Les recherches de code GitHub (`search/code`) portent sur la branche par défaut, pas sur le tag. **AgentShield n'est pas dans ce dépôt** (dépôt séparé `affaan-m/agentshield`, paquet npm `ecc-agentshield`) : son code n'a pas été vérifié.

---

## 1. Résumé exécutif

1. ECC v2.2.3 est un très gros plugin multi-harness : 68 agents, 293 skills, 94 commandes, 24 entrées de hooks, des règles et 35 exemples de serveurs MCP. Il exige Claude Code ≥ 2.1.0 (README l.1791). Notre 2.1.335 est compatible en principe, mais je n'ai pas fait de test d'exécution.
2. **L'installer en plugin ou avec le profil `developer`/`full` est déconseillé.** Le profil `standard` active par défaut des hooks qui observent chaque appel d'outil, écrivent hors du projet (`~/.claude/…`, `~/.local/share/ecc-homunculus`, `~/.gateguard`), relancent `claude -p` en arrière-plan avec des extraits du transcript, et injectent jusqu'à 8 000 caractères au démarrage de chaque session.
3. Je n'ai trouvé **aucune télémétrie vers un serveur ECC** dans les hooks. Les seules sorties réseau sont la sonde de santé MCP et les appels `claude -p` (résumés et observateur), qui passent par le compte Anthropic de l'utilisateur. Aucun hook ne fait de push, de merge ou de déploiement. En revanche, **les commandes** `/pr`, `/prp-pr`, `/prp-commit` et `/santa-loop` contiennent `git push`, et `/pr` propose `gh pr merge`.
4. Ce qui vaut la peine d'être repris, après adaptation et copie manuelle de fichiers épinglés :
   - les agents de revue (`code-reviewer`, `php-reviewer`, `vue-reviewer`, `security-reviewer`, `silent-failure-hunter`, `pr-test-analyzer`, `planner`) ;
   - quelques skills (`laravel-security`, `laravel-tdd`, `e2e-testing`, `verification-loop`/`laravel-verification`, `strategic-compact`, `context-budget`) ;
   - **le concept** GateGuard, limité aux commandes destructrices.
5. À écarter : continuous-learning/instincts, les résumés LLM de session, la vérification de santé MCP, le mémo-vault, l'orchestration tmux, les commandes de push/PR et l'auto-update.
6. La mémoire maison (MEMORY.md) et BMAD restent **la seule source de gouvernance**. Aucun « apprentissage » ne doit pouvoir écrire une règle.
7. Proposition : 5 agents Leezr (fusion des 8 demandés) et une table de routage par type de mission dans CLAUDE.md, sans hook automatique.
8. Suite : ES-1 (pilote de 3 agents, en lecture seule), ES-2 (skills et garde destructive), ES-3 (mesure, puis décision de généraliser ou de retirer).

---

## 2. Matrice des composants ECC

Légende : **R** = retenir quasi tel quel · **A** = adapter (réécrire pour Leezr) · **É** = écarter.

### 2.1 Agents (`agents/*.md`, 68 fichiers)

| Composant (fichier) | Décision | Raison |
|---|---|---|
| `agents/code-reviewer.md` (13,9 Ko ; Read/Grep/Glob/Bash ; sonnet) | **A** | Bon cadre : filtrage par confiance, « preuve requise pour HIGH/CRITICAL », zéro finding accepté. À purger des sections React/Next/Node et à brancher sur nos invariants (contrôleur ≤ 250 lignes, pas de `DB::`, frontières Core/modules, ADR-562). |
| `agents/php-reviewer.md` (5,7 Ko) | **A** | PSR-12, Eloquent, mass assignment, FormRequest. À fusionner dans « Leezr Architect/Reviewer ». Attention : il exige `declare(strict_types=1)`, ce qui n'est pas forcément notre convention ; à vérifier dans `07-dev-rules.md`. |
| `agents/vue-reviewer.md` (15,3 Ko) | **A** | Composition API et réactivité. Il ne connaît pas Vuexy ni BMAD-UI-001 : à combiner avec la politique UI et les 4 skills design. |
| `agents/security-reviewer.md` (5,4 Ko) | **A** | OWASP générique. À adapter pour couvrir l'isolation multi-tenant (`company_id`), le RBAC, les secrets et les webhooks de facturation. |
| `agents/silent-failure-hunter.md`, `agents/pr-test-analyzer.md` (~2 Ko chacun) | **R** | Courts et génériques, utiles en revue. |
| `agents/planner.md` (opus, lecture seule), `agents/architect.md` | **A** | Doublon partiel avec BMAD. Recyclables dans « Leezr Architect », en imposant le format ADR et `docs/bmad`. |
| `agents/database-reviewer.md` | **A** (partiel) | Centré PostgreSQL/Supabase alors que nous utilisons MySQL/MariaDB (CI SQLite + MariaDB). Seule la checklist « migrations sûres » est réutilisable. |
| `agents/e2e-runner.md` | **A** | Préfère « Vercel Agent Browser » et ne garde Playwright qu'en repli. Chez nous, Playwright est la norme (`tests/e2e`). À réécrire autour de nos specs `adrXXX-*-recipe`. |
| `agents/performance-optimizer.md` (13,5 Ko, peut écrire) | **A** | Base pour « Performance Guardian », mais en lecture seule chez nous. |
| `agents/tdd-guide.md`, `agents/build-error-resolver.md`, `agents/refactor-cleaner.md` | **É** | Orientés TS/knip/couverture 80 %. Nos invariants PHPUnit et la recette réelle les couvrent mieux. |
| `agents/doc-updater.md` | **É** | Génère `docs/CODEMAPS/*`, ce qui ferait concurrence à `docs/bmad`. |
| `agents/a11y-architect.md` | **A** (option) | Peut alimenter « Design Guardian » (WCAG 2.2). |
| `agents/spec-miner.md` | **É** (pour l'instant) | Produit `openspec/specs/…`, une structure concurrente des ADR. |
| `agents/harness-optimizer.md`, `agents/agent-evaluator.md`, `agents/loop-operator.md`, `agents/conversation-analyzer.md` | **É** | Méta-outillage ECC, dépend de leur runtime. |
| `agents/gan-*`, `agents/chief-of-staff.md`, `agents/marketing-agent.md`, `agents/opensource-*`, `agents/healthcare-reviewer.md`, `agents/mle-reviewer.md`, `agents/rag-pipeline-reviewer.md`, `agents/network-*`, `agents/homelab-architect.md`, `agents/seo-specialist.md` (WebFetch/WebSearch) | **É** | Hors périmètre. |
| Reviewers/resolvers d'autres langages (cpp, csharp, dart, django, fastapi, flutter, fsharp, go, harmonyos, java, kotlin, python, pytorch, react, rust, swift, typescript) | **É** | Hors stack. |
| `agents/docs-lookup.md` (Context7 MCP) | **É** | Ajouterait un MCP réseau. Modern Web Guidance couvre déjà le besoin web. |

### 2.2 Skills (`skills/*/SKILL.md`, 293)

| Skill | Décision | Raison |
|---|---|---|
| `laravel-security` (26,6 Ko) | **A** | Riche (auth, policies, Eloquent, CSRF, XSS, API). Trop long : à découper et à compléter par le multi-tenant et nos ADR de sécurité (ADR-816, ADR-972). |
| `laravel-tdd` (17,9 Ko) | **A** | Mentionne Pest et Sanctum ; nous utilisons PHPUnit. À réduire aux motifs utiles (factories, HTTP tests). |
| `laravel-verification` (4,4 Ko) | **A** | Bonne séquence. **Mais** la phase 6 lance `config:cache`, `route:cache` et `view:cache`, à proscrire en local. Pas de phpstan chez nous (Pint seulement). À remplacer par notre séquence : invariants, puis suite, puis lint JS, puis E2E. |
| `verification-loop` (2,8 Ko) | **A** | Fusionner avec la précédente en une seule skill « leezr-verify ». |
| `e2e-testing` (8,2 Ko) | **A** | Playwright, POM, flakiness. Compatible avec `tests/e2e`. |
| `laravel-patterns`, `vue-patterns`, `api-design`, `mysql-patterns` | **A** (lecture de référence) | Utiles comme référence, mais en concurrence avec `07-dev-rules.md` et la politique Vuexy. Ne copier que des extraits, jamais en chargement automatique. |
| `database-migrations` (12 Ko) | **A** (partiel) | Garder « expand-contract / réversible ». Le reste vise Postgres, Prisma et Drizzle. |
| `strategic-compact` (8,6 Ko), `context-budget` (8 Ko) | **R** (texte seul) | Méthode de compaction et audit de budget de contexte, sans hook. |
| `search-first` | **A** | Bonne discipline « chercher avant d'écrire », alignée sur ADR-802 (« one function, one path »). Retirer la partie npm/PyPI/GitHub, qui fait des appels réseau. |
| `safety-guard`, `gateguard` | **A** (concept) | Voir §2.4. |
| `security-review` | **A** | Checklist courte, à fusionner dans Tenant/Billing Guardian. |
| `accessibility` | **A** (option) | Pour Design Guardian. |
| `continuous-learning`, `continuous-learning-v2`, `unified-memory`, `skill-stocktake`, `eval-harness`, `agent-sort` | **É** | Voir §2.5 et §7. (`agent-sort` est intéressant en méthode, mais sa revue repose sur l'outillage ECC.) |
| `security-scan` (AgentShield) | **É** | Recommande `npx ecc-agentshield` non épinglé et `npm install -g`, ce qui contredit le README d'ECC (l.1894 : « Do not substitute an unversioned one-shot download »). |
| `frontend-design-direction`, `design-system`, `ui-to-vue`, `frontend-patterns`, `frontend-a11y` | **É** | Doublons des 4 skills design installées le 2026-12-15 et de la politique Vuexy. `frontend-*` vise React. |
| `plan-canvas`, `council`, `blueprint`, `plan-orchestrate`, `prompt-optimizer` | **É** | Serveur local navigateur ou méthodes concurrentes de BMAD. |
| Tout le reste (business, social, média, ML, réseau, supply-chain, ito, nasiko…) | **É** | Hors périmètre. |

### 2.3 Hooks (`hooks/hooks.json`, `hooks/hooks.metadata.json`, `scripts/hooks/*`)

Chaque entrée passe par un « bootstrap » `node -e` qui cherche la racine d'ECC dans `CLAUDE_PLUGIN_ROOT`, puis dans `~/.claude/plugins/{ecc,…}`, puis dans `~/.claude/plugins/cache/*`. Les profils se règlent avec `ECC_HOOK_PROFILE=minimal|standard|strict` et la désactivation fine avec `ECC_DISABLED_HOOKS`.

| Événement | Id (script) | Profils | Action | Décision |
|---|---|---|---|---|
| PreToolUse Bash | `pre:bash:dispatcher` (`pre-bash-dispatcher.js` → `bash-hook-dispatcher.js`) | min/std/strict | Agrège les sous-hooks listés ci-dessous. | — |
| ↳ | `pre:bash:block-no-verify` (`block-no-verify.js`) | min/std/strict | Bloque `--no-verify` et `-c core.hooksPath=`. | **A** (idée utile, réimplémentation simple) |
| ↳ | `pre:bash:auto-tmux-dev` (`auto-tmux-dev.js`) | (défaut) | **Réécrit** `npm/pnpm run dev` pour le lancer dans tmux. | **É** |
| ↳ | `pre:bash:tmux-reminder`, `pre:bash:git-push-reminder`, `pre:bash:commit-quality` | strict | Rappels. Le rappel push n'est qu'un message et **laisse passer** le push. | **É** |
| ↳ | `pre:bash:gateguard-fact-force` | std/strict | GateGuard Bash (§2.4). | **A** |
| PreToolUse PowerShell | `pre:powershell:gateguard-fact-force` | std/strict | — | **É** (macOS) |
| PreToolUse Write | `pre:write:doc-file-warning` | std/strict | Avertit sur NOTES/TODO hors dossiers structurés. | **É** (nos docs BMAD sont structurés) |
| PreToolUse Edit/Write | `pre:edit-write:suggest-compact` | std/strict | Suggère `/compact`. | **É** (bruit) |
| PreToolUse `.*` (async) | `pre:observe:continuous-learning` (`observe-runner.js` → `skills/continuous-learning-v2/hooks/observe.sh`) | std/strict | **Enregistre chaque appel d'outil** (entrées et sorties « scrubbées ») dans `~/.local/share/ecc-homunculus/projects/<hash>/observations.jsonl`. | **É** |
| PreToolUse Bash/Edit/Write | `pre:governance-capture` | std/strict (actif seulement si `ECC_GOVERNANCE_CAPTURE=1`) | Écrit des événements dans un state-store. | **É** (doublon de `secret-guard.py`) |
| PreToolUse Write/Edit | `pre:config-protection` (`config-protection.js`) | std/strict | Bloque la modification des configs de lint/format. | **A** (idée : protéger `phpunit.xml`, `.eslintrc`, `pint.json`, les tests d'invariants) |
| PreToolUse `^mcp__` | `pre:mcp-health-check` (`mcp-health-check.js`, `http`/`https`/`spawn`) | std/strict | **Sonde réseau** des endpoints MCP, peut **relancer ou tuer** les processus MCP. | **É** |
| PreToolUse Edit/Write | `pre:edit-write:gateguard-fact-force` | std/strict | Refuse la première édition de chaque fichier tant que les « faits » ne sont pas fournis. | **É** en l'état (coût, conflit avec le mode auto-exécution) |
| PreCompact | `pre:compact` (`pre-compact.js`) | std/strict | **`claude -p --model haiku`** sur le transcript (`lib/llm-summary.js`), écrit dans `~/.claude/session-data`. | **É** |
| SessionStart | `session:start` (`session-start-bootstrap.js` → `session-start.js`) | — | Injecte le résumé de la session précédente, les instincts (≥ 0,7, max 6) et les learned skills, **jusqu'à 8 000 caractères**. | **É** (concurrent de MEMORY.md) |
| SessionStart | `plan-canvas-sessions` | std/strict | Plan Canvas. | **É** |
| PostToolUse (sync/async) | `posttooluse-dispatcher.js` : `design-quality-check`, `edit:accumulator`, `console-warn`, `governance-capture`, `session-activity-tracker` (→ `~/.claude/metrics/tool-usage.jsonl`), `ecc-metrics-bridge` (min/std/strict), `ecc-context-monitor`, `post:bash:*` (journal de commandes, PR créée, build terminé), `quality-gate`, `observe`, `skill:track` | divers | Formatage, journaux et métriques locales. | **É** |
| PostToolUseFailure | `post:mcp-health-check` (tente une reconnexion), `post:skill:track` (`~/.claude/state/skill-runs.jsonl`) | std/strict | — | **É** |
| Stop | `plan-canvas-pending` (HTTP vers `127.0.0.1`), `format-typecheck` (Biome/Prettier/tsc **modifie les sources**), `check-console-log`, `session-end` (**`claude -p` haiku** si contexte < 20 % ou tous les 50 messages), `evaluate-session`, `cost-tracker` (`~/.claude/metrics/costs.jsonl`), `desktop-notify` (`osascript`) | — | — | **É** (`check-console-log` est éventuellement **A** en CI plutôt qu'en hook) |
| SessionEnd | `session:end:marker` | — | Marqueur. | **É** |

L'installeur lui-même déclare ces capacités dans `scripts/lib/install/hook-consent.js` : « automatic-source-writes », « command-rewrite-and-process-control », « **transcript-derived-llm-egress** », « mcp-network-and-process-activity », « automatic-permission-gates », « session-observation-and-cost-records ».

### 2.4 AgentShield et GateGuard

- **GateGuard** (`skills/gateguard/SKILL.md`, `scripts/hooks/gateguard-fact-force.js` de 69,5 Ko, `gateguard-heredoc.js`) est un hook PreToolUse en trois temps : refus, demande de faits, puis autorisation.
  - **Première édition de chaque fichier** : il exige la liste des importeurs, les fonctions publiques touchées, le schéma des données et la citation verbatim de la consigne.
  - **Création de fichier** : il exige l'appelant et la preuve d'absence de doublon.
  - **Bash destructif**, à chaque fois : `rm -rf`, `git reset --hard`, `git push --force`, `checkout --`, `clean -f`, `drop table`/`delete from`/`truncate`. Il demande la liste des effets, un rollback en une ligne et la consigne.
  - **Bash routinier** : une fois par session.
  - L'état est stocké dans `~/.gateguard`, et il se désactive avec `ECC_GATEGUARD=off`.
  - Le gain de « +2,25 points de qualité » est **auto-déclaré** (deux tâches) et je ne l'ai pas vérifié.
  - **Il ne connaît pas** `artisan migrate:fresh`, `db:wipe`, `migrate:reset` ni `--force` d'artisan : il faudrait passer par `GATEGUARD_BASH_EXTRA_DESTRUCTIVE`.
  - Le skill signale lui-même que des éditions envoyées en parallèle sur un fichier encore non touché peuvent être appliquées sans l'édition refusée, ce qui crée un **risque d'état partiel**.
  - **Décision** : retenir le *concept* pour les commandes destructrices seulement, réimplémenté en quelques lignes dans notre hook existant. Écarter le gate de première édition, qui coûterait cher en tokens et en tours et contredit le mode auto-exécution (ADR-460/461).
- **AgentShield** : CLI externe (`ecc-agentshield` sur npm, dépôt `affaan-m/agentshield`) qui scanne `CLAUDE.md`, `settings.json`, la config MCP, les hooks et les agents (14 motifs de secrets, permissions, injection de hooks, risque MCP). Son option `--opus` lance 3 agents Opus (red, blue et auditor), avec envoi de contenu au LLM. **Hors du dépôt ECC, donc non vérifié.** Le skill `security-scan` recommande `npx` non épinglé, ce qui contredit la propre politique de provenance d'ECC (README l.1894). **Décision : É** pour l'instant. Si nous voulons un audit de configuration un jour, ce sera une revue manuelle avec le skill `security-review` adapté, ou un paquet épinglé, relu et installé dans un dossier isolé, sur décision du propriétaire.

### 2.5 Commandes, mémoire et apprentissage, MCP, règles, installeur

| Composant | Décision | Raison |
|---|---|---|
| `commands/` (94) : `/plan`, `/code-review`, `/quality-gate`, `/test-coverage`, `/review-pr` | **A** (en option) | Nos skills natives `/code-review`, `/simplify` et `/security-review` existent déjà. Inutile de doubler. |
| `commands/pr.md`, `prp-pr.md`, `prp-commit.md`, `santa-loop.md` | **É** | Contiennent `git push -u origin HEAD`, `gh pr create`, et `gh pr merge` en suggestion. Contraire à « ChatGPT/propriétaire dirigent les publications ». |
| `commands/auto-update.md` → `scripts/auto-update.js` | **É** | `git fetch --all`, `git pull --ff-only` sur le dépôt ECC, puis réinstallation. Manuel, mais c'est une mise à jour non épinglée. |
| `commands/learn*`, `evolve`, `promote`, `instinct-*`, `skill-create`, `hookify*` | **É** | Génèrent des skills, commandes ou agents à partir d'observations. |
| `skills/continuous-learning-v2` (observateur) | **É** | `config.json` : `observer.enabled: false` par défaut. **Mais** une fois activé, `agents/observer-loop.sh` (l.269-273, 399-400) lance `claude --model haiku --print --allowedTools "Read,Write"` en arrière-plan avec la consigne « Do NOT ask for permission… write an instinct file directly ». C'est de l'écriture autonome hors contrôle. `/evolve` transforme ensuite ces instincts en skills, commandes ou agents. |
| `skills/continuous-learning` v1 (`learned_skills_path: ~/.claude/skills/learned/`, `auto_approve: false`) | **É** | Déprécié, écrit au niveau utilisateur. |
| Memory Vault (`scripts/memory.js`, `memory-mcp.mjs`, `skills/unified-memory`) | **É** | Nécessite `npm install -g ecc-universal`. Ferait doublon avec MEMORY.md. |
| `mcp-configs/mcp-servers.json` (35 exemples : github, firecrawl, supabase@latest, context7@latest, vercel, railway, browser-use…) et `.mcp.json` (chrome-devtools-mcp@1.10.1) | **É** | Beaucoup de `npx -y` et de `@latest` (dérive de la chaîne d'approvisionnement), des services tiers et de l'exfiltration potentielle. Aucun besoin. |
| `rules/common/*` (10 fichiers, 18,4 Ko, **sans frontmatter `paths`**, donc chargés à chaque session) | **É** | Concurrence CLAUDE.md. `rules/common/agents.md` impose « Immediate agent usage… ALWAYS parallel », contraire à notre sobriété. `git-workflow.md` annonce que l'installeur met `includeCoAuthoredBy: false` (§7). |
| `rules/php/*` (5,8 Ko) et `rules/vue/*` (10,7 Ko), avec `paths:` | **A** (extraits) | Chargés seulement à la lecture de `*.php` ou `*.vue` (frontmatter `paths`). Réutilisables en partie, mais jamais au-dessus de `07-dev-rules.md` et de la politique Vuexy. |
| Installeur (`install.sh` → `scripts/install-apply.js`, `manifests/install-profiles.json`, `install-modules.json`, `scripts/lib/install-targets/claude-project.js`) | **É** (on ne l'exécute pas) | Voir §5. Il fait `npm install --ignore-scripts` dans le clone, fusionne les hooks dans `.claude/settings.json` (`merge-hook-ids`), écrit `.claude/ecc/install-state.json` et `.claude/scripts/{hooks,lib}/package.json`. Copie manuelle préférée. |

---

## 3. Architecture cible (niveau projet uniquement)

```
~/Sites/leezr/
├── CLAUDE.md                      (inchangé sur le fond : BMAD, Vuexy, auto-mode)
│   └── + section « Routage agents/skills » (≈ 25 lignes, §9) : seul ajout always-on
├── docs/bmad/                     (source de vérité, ADR ; inchangé)
│   └── ES/ES-0-ECC-STUDY.md, ES-1…   (traçabilité de l'intégration)
└── .claude/
    ├── settings.local.json        (hooks PreToolUse existant : secret-guard.py ; inchangé en ES-1)
    ├── agents/                    (NOUVEAU — 5 agents Leezr, dérivés d'ECC, épinglés v2.2.3)
    │   ├── leezr-architect.md     (planner + architect + php/vue-reviewer adaptés)
    │   ├── tenant-guardian.md     (security-reviewer adapté : tenant, RBAC, billing)
    │   ├── design-guardian.md     (vue-reviewer partiel + a11y, appelle impeccable/unslop…)
    │   ├── release-guardian.md    (verification adaptée, e2e-runner adapté, pr-test-analyzer)
    │   └── knowledge-manager.md   (propose ADR/MEMORY, n'écrit jamais seul)
    ├── skills/
    │   ├── impeccable/ ui-ux-pro-max/ taste-skill/ unslop/   (existants)
    │   ├── leezr-verify/          (laravel-verification + verification-loop réécrits)
    │   ├── leezr-laravel-security/ (laravel-security découpé + multi-tenant)
    │   ├── leezr-e2e/             (e2e-testing adapté à tests/e2e)
    │   └── PROVENANCE.md          (+ lignes ECC v2.2.3, fichiers et exclusions)
    └── (AUCUN hooks/, AUCUN scripts/, AUCUN rules/ecc/, AUCUN .mcp.json)
```

Niveau utilisateur : **rien ne change**. `~/.claude/settings.json` reste avec ses hooks iTerm2 (`it2 handle-agent-hook`) sur 10 événements, son statusLine, le plugin `modern-web-guidance@googlechrome` et `claude-status-set.sh`. La mémoire `~/.claude/projects/<projet>/memory/` (index MEMORY.md plus un fichier par décision) reste l'unique mémoire persistante. Aucun plugin ECC n'est ajouté dans `enabledPlugins`.

Principes :
- **Les agents ECC deviennent des agents Leezr.** Ce sont des copies réécrites et versionnées dans git, avec une en-tête de provenance, et non une dépendance.
- **Pas de nouveau hook en ES-1.** La garde destructive (ES-2) sera une extension de `~/.claude/hooks/secret-guard.py` ou un nouveau script local relu, pas le runtime Node d'ECC.
- **La gouvernance ne bouge pas** : CLAUDE.md, ADR, MEMORY.md. Un agent peut *proposer* une décision, jamais l'écrire seul.

---

## 4. Inventaire des conflits et doublons

| Zone Leezr | Composant ECC | Conflit |
|---|---|---|
| `~/.claude/settings.json` : hooks iTerm2 sur 10 événements et statusLine `statusline-bg.sh` | `hooks.json` (SessionStart/Stop/PostToolUse…), `ecc-statusline.js`, `desktop-notify.js` | Les hooks s'ajouteraient, avec double notification et un Stop plus lent (jusqu'à 300 s pour format-typecheck). |
| `.claude/settings.local.json` : `hooks.PreToolUse` (matcher `Bash\|Read\|NotebookRead` → `secret-guard.py`) et `permissions.allow` (443 entrées) | `pre:bash:dispatcher`, `governance-capture` (secrets), `config-protection` ; l'installeur fusionne les hooks dans `.claude/settings.json` | Deux détecteurs de secrets. Deux fichiers settings au niveau projet (`settings.json` créé par ECC et `settings.local.json`), donc un ordre de priorité à surveiller. |
| Mémoire fichier MEMORY.md (≈ 20 fichiers) et `claude-status-set.sh` | `session-start.js` (injection de 8 000 caractères), `session-end.js`, `pre-compact.js` (`~/.claude/session-data`), instincts `ecc-homunculus`, Memory Vault | **Trois mémoires concurrentes**, avec des « instincts » de confiance 0,7 injectés automatiquement et non relus. Risque de contradiction avec les décisions propriétaire. |
| CLAUDE.md (BMAD, mode auto-exécution ADR-460/461 : push dev/main autorisé) | `rules/common/*` toujours chargées ; `rules/common/agents.md` (« ALWAYS parallel », « No user prompt needed ») ; GateGuard (refus de la première édition) | Directives contradictoires sur l'autonomie et le parallélisme. GateGuard contredit « exécuter directement ». |
| Mémoire « ChatGPT dirige les publications ; PROD après accord » | `/pr`, `/prp-pr`, `/prp-commit`, `/santa-loop` (push, PR, suggestion de merge) | Contraire. À écarter. Note : CLAUDE.md autorise lui-même le push vers dev/main ; ce point est à recadrer par le propriétaire (hors ES-0). |
| Skills design (impeccable, ui-ux-pro-max, taste-skill, unslop) + Modern Web Guidance + politique Vuexy | `frontend-design-direction`, `design-system`, `ui-to-vue`, hook `design-quality-check`, agent `a11y-architect` | Doublons de direction design. |
| BMAD (`docs/bmad`, 41 ADR et plus, numérotation `ADR-NNN`) | `planner`, `blueprint`, `plan-prd`, `prp-*`, `spec-miner` (`openspec/`), `doc-updater` (`docs/CODEMAPS`) | Formats de spécification concurrents. |
| Tests d'invariants PHPUnit (15 fichiers Invariant/Architecture/Boundary), CI `tests.yml` (PHPUnit SQLite + MariaDB, lint JS, tests JS) | `verification-loop` (couverture 80 %, tsc), `tdd-guide`, `stop-format-typecheck` (Biome/Prettier) | Métriques différentes : couverture plutôt qu'invariants. Formatage automatique de nos JS/Vue au Stop, qui créerait des diffs parasites. |
| Gestionnaire de paquets pnpm | `session-start` détecte le gestionnaire, `auto-tmux-dev` réécrit `pnpm dev` | Réécriture de commande indésirable. |
| `CLAUDE_CONFIG`/attribution des commits | L'installeur met `includeCoAuthoredBy: false` dans `~/.claude/settings.json` si rien n'est défini (`scripts/lib/claude-commit-attribution.js`) | Modifie silencieusement une préférence utilisateur. |
| Skills natives Claude Code (`/code-review`, `/simplify`, `/security-review`) | `commands/code-review.md`, `quality-gate.md`, `review-pr.md` | Doublons de noms et de rôles. |

---

## 5. Stratégie d'installation sélective (sans installeur, sans global)

**Principe** : on n'exécute ni l'installeur ECC ni `/plugin install`, et on ne fait aucun `npm`. On copie des **fichiers texte**, lus via `gh api …?ref=v2.2.3`, en les réécrivant, comme pour `PROVENANCE.md` des skills design.

### 5.1 Fichiers sources (tag v2.2.3), à relire et réécrire

| Source ECC (v2.2.3) | Destination Leezr | Transformation |
|---|---|---|
| `agents/code-reviewer.md`, `agents/php-reviewer.md`, `agents/vue-reviewer.md`, `agents/planner.md`, `agents/architect.md` | `.claude/agents/leezr-architect.md` | Fusion. `tools: Read, Grep, Glob, Bash` (Bash pour `git diff` et les tests). On retire React/Node et on ajoute les invariants Leezr. |
| `agents/security-reviewer.md`, `agents/silent-failure-hunter.md`, extraits de `skills/laravel-security/SKILL.md` | `.claude/agents/tenant-guardian.md` | Ajout de l'isolation par `company_id`, du RBAC, des surfaces billing/webhooks. Lecture seule. |
| `agents/vue-reviewer.md` (partie template), `agents/a11y-architect.md` | `.claude/agents/design-guardian.md` | Lecture seule. Appelle les skills design existantes. |
| `agents/pr-test-analyzer.md`, `agents/e2e-runner.md`, `skills/laravel-verification/SKILL.md`, `skills/verification-loop/SKILL.md` | `.claude/agents/release-guardian.md` et `.claude/skills/leezr-verify/SKILL.md` | On retire `config:cache`/`route:cache`, la couverture 80 % et tsc. On ajoute `--filter 'Invariant\|Architecture\|Boundary'`, la suite complète, `pnpm lint:undef`, `pnpm test:js` et la recette E2E. |
| `skills/e2e-testing/SKILL.md` | `.claude/skills/leezr-e2e/SKILL.md` | Adapté aux conventions `tests/e2e/adrNNN-*.spec.js`. |
| `skills/laravel-security/SKILL.md` (découpé) | `.claude/skills/leezr-laravel-security/SKILL.md` (+ `references/`) | Divulgation progressive : SKILL.md ≤ 6 Ko, le reste en références. |
| `skills/strategic-compact/SKILL.md`, `skills/context-budget/SKILL.md` | (optionnel) `.claude/skills/…` | Texte seul, sans hook. |

**Ne jamais copier** : `hooks/`, `scripts/`, `rules/common/`, `.mcp.json`, `mcp-configs/`, `commands/`, `skills/continuous-learning*`, `.claude-plugin/`, `manifests/`, `install.*`.

### 5.2 Épinglage et provenance
- Ajouter dans `.claude/skills/PROVENANCE.md` (et en tête de chaque agent) : `Source: github.com/affaan-m/ECC @ v2.2.3 (MIT) — fichiers: … — réécrit pour Leezr le AAAA-MM-JJ`. Pour verrouiller la source, noter aussi le SHA du commit du tag.
- Mise à jour = nouvelle lecture du tag voulu, nouvelle inspection, nouvelle réécriture. Jamais `auto-update`.

### 5.3 Rollback et désactivation
- Tout est versionné dans git, sous `.claude/agents/` et `.claude/skills/leezr-*`. Pour revenir en arrière : `git revert` du commit d'intégration, ou suppression des fichiers.
- Aucun état hors projet n'est créé, donc il n'y a rien à nettoyer dans `~/.claude`, `~/.local/share` ou `~/.gateguard`.
- Pour désactiver un agent ou un skill sans le supprimer : le renommer ou le déplacer hors de `.claude/agents|skills`. Pour une garde destructive ajoutée en ES-2, prévoir une variable d'environnement de coupure documentée dans l'ADR.

---

## 6. Impact tokens (estimations, environ 4 caractères par token)

| Élément | Installation ECC complète (plugin) | Sélection Leezr proposée |
|---|---|---|
| Listing des skills (nom + description) | 293 skills ≈ 100 Ko ≈ **25 000 tokens** (mesuré sur les frontmatters, tronqués à 600 caractères). Claude Code borne ce listing, donc une partie serait tronquée et la sélection dégradée. | 3 à 5 skills ≈ 1,5 Ko ≈ **400 tokens** (en plus des 4 skills design existantes ≈ 1,4 Ko de descriptions) |
| Listing des agents (description dans l'outil Agent) | 68 agents ≈ 17 Ko ≈ **4 300 tokens** | 5 agents ≈ 1,5 Ko ≈ **400 tokens** |
| Commandes (94 descriptions) | ≈ 2 000 à 3 000 tokens (estimé, non mesuré) | 0 |
| Règles toujours chargées | `rules/common` 18,4 Ko ≈ **4 600 tokens** par session (+ php 5,8 Ko et vue 10,7 Ko à l'ouverture des fichiers) | 0 (routage ≈ 25 lignes dans CLAUDE.md ≈ **300 tokens**) |
| Injection au SessionStart | jusqu'à 8 000 caractères ≈ **2 000 tokens** par session | 0 (MEMORY.md, déjà en place) |
| Hooks par appel d'outil | Contexte additionnel des dispatchers et refus GateGuard : un tour supplémentaire par **premier fichier édité** (≈ 300 à 600 tokens de consigne, plus la recherche d'importeurs) | 0 |
| LLM en arrière-plan | `claude -p` haiku : résumé (≤ 7 000 caractères de transcript) à PreCompact, si contexte < 20 % ou tous les 50 messages ; observateur haiku toutes les 5 min s'il est activé | 0 |
| **Total permanent par session** | ≈ **35 000 tokens** et plus | ≈ **1 100 tokens** |
| À la demande (corps de SKILL ou d'agent quand invoqué) | — | leezr-architect ≈ 3 000 à 4 000 ; leezr-laravel-security ≈ 1 500 (+ références au besoin) ; leezr-verify ≈ 1 000 ; un sous-agent coûte son propre contexte, mais ne renvoie qu'un résumé au fil principal |

Note : les 4 skills design existantes ont des SKILL.md lourds (taste-skill 31 Ko, unslop 32 Ko, ui-ux-pro-max 18,7 Ko), chargés seulement à l'invocation. La description de taste-skill est quasi vide (16 caractères), ce qui gêne son déclenchement : c'est une correction possible hors ES.

---

## 7. Sécurité

### 7.1 Constats (tous lus au tag v2.2.3)

| # | Constat | Fichier(s) | Gravité pour nous |
|---|---|---|---|
| S1 | **Envoi du transcript à un LLM** : `claude -p --model haiku` avec les ~25 derniers tours (≤ 7 000 caractères) à PreCompact, et au Stop si contexte < 20 % ou tous les 50 messages. Ça passe par le compte Anthropic local, sans tiers, mais c'est une duplication de données et un coût caché. | `scripts/lib/llm-summary.js` l.150-160, `scripts/hooks/session-end.js` l.249-265, `scripts/hooks/pre-compact.js` | Moyenne |
| S2 | **Observation exhaustive** : chaque appel d'outil (entrée et sortie, avec un scrub regex des secrets) est stocké **hors projet**, dans `~/.local/share/ecc-homunculus/projects/<hash>/observations.jsonl`. Le hash vient de l'URL `git remote`. | `skills/continuous-learning-v2/hooks/observe.sh` (l.265-360), `scripts/hooks/observe-runner.js` | Élevée (données métier et RH fictives, mais aussi chemins et sorties de commandes) |
| S3 | **Apprentissage autonome qui écrit** : l'observateur, s'il est activé, lance `claude --print --allowedTools "Read,Write"` avec « Do NOT ask for permission… write an instinct file directly ». `/evolve` et `/promote` transforment ensuite ces instincts en **skills, commandes ou agents**, et SessionStart réinjecte les instincts de confiance ≥ 0,7. | `skills/continuous-learning-v2/agents/observer-loop.sh` l.269-273, 399-400 ; `skills/continuous-learning-v2/config.json` (`enabled: false` par défaut) ; `scripts/hooks/session-start.js` l.37-41 | Élevée (dérive des règles sans relecture) |
| S4 | **Réseau** : `mcp-health-check.js` fait des requêtes `http`/`https` vers les endpoints MCP configurés et peut `spawn`/`kill` des processus MCP (reconnexion). `plan-canvas-pending.js` appelle seulement `127.0.0.1`. **Aucune télémétrie vers ecc.tools** trouvée dans `scripts/hooks/*` (grep sur `https?://`, `fetch(`, `curl`, `wget`) ; `feedback-links.js` ne contient qu'une URL d'issue. | `scripts/hooks/mcp-health-check.js` l.18-20, 362-491 | Moyenne |
| S5 | **Push, merge, déploiement** : **aucun hook** ne pousse. `pre-bash-git-push-reminder.js` ne fait qu'ajouter un message et laisse passer. En revanche, **les commandes** `commands/pr.md` et `prp-pr.md` (l.88-95 `git push -u origin HEAD`, l.137 `gh pr create`, l.173 suggestion `gh pr merge`), `prp-commit.md` (l.96) et `santa-loop.md` (l.175) poussent. `skills/laravel-verification` phase 6 lance `config:cache`, ce qui est dangereux en local. | fichiers cités | Élevée si on les installe |
| S6 | **Écritures hors projet** : `~/.claude/session-data`, `~/.claude/metrics/{costs,tool-usage}.jsonl`, `~/.claude/state/skill-runs.jsonl`, `~/.claude/skills/learned/`, `~/.gateguard`, `~/.local/share/ecc-homunculus`. | `scripts/lib/utils.js` l.48-79, `cost-tracker.js`, `session-activity-tracker.js`, `skill-run-tracker.js`, `skills/gateguard/SKILL.md` | Moyenne |
| S7 | **Changement de préférences utilisateur** : l'installeur met `includeCoAuthoredBy: false` dans `~/.claude/settings.json` si aucun choix explicite n'existe. | `scripts/lib/claude-commit-attribution.js`, `rules/common/git-workflow.md` | Faible, mais silencieux |
| S8 | **Réécriture de commandes et formatage automatique** : `auto-tmux-dev.js` réécrit `pnpm dev` ; `stop-format-typecheck.js` et `post-edit-format.js` modifient les sources (Biome/Prettier). | fichiers cités | Moyenne |
| S9 | **Chaîne d'approvisionnement** : `install.sh` fait `npm install --ignore-scripts` (atténué). `auto-update.js` fait `git fetch`/`pull --ff-only` (manuel, non épinglé). `mcp-servers.json` contient beaucoup de `npx -y` et de `@latest`. `security-scan` recommande `npx ecc-agentshield` non épinglé. | `install.sh`, `scripts/auto-update.js` l.274-275, `mcp-configs/mcp-servers.json`, `skills/security-scan/SKILL.md` | Élevée si on les utilise |
| S10 | **Points positifs** : `block-no-verify.js` protège les hooks git ; `config-protection.js` empêche d'affaiblir les linters ; GateGuard couvre `git push --force`, `reset --hard` et le SQL destructif ; la « Prompt Defense Baseline » est présente dans les agents ; `hook-consent.js` affiche les capacités avant l'installation ; `--ignore-scripts` est appliqué. | fichiers cités | — |
| S11 | **Non vérifié** : le code d'AgentShield (dépôt séparé), le comportement réel des hooks plugin sous Claude Code 2.1.335 (`PostToolUseFailure`, `userConfig` du manifest), les 2,9 Mo de `scripts/` hors hooks (dashboard, control-pane, github-coordination, nasiko, ito) n'ont été que listés. | — | — |

### 7.2 Garde-fous imposés à toute intégration (ES-1 à ES-3)

1. **Pas de push, merge ou déploiement automatique** : aucun agent Leezr n'a d'instruction `git push`, `gh pr create|merge` ni deploy. Le Release Guardian *produit un rapport GO/NO-GO* ; la publication reste à ChatGPT et au propriétaire (mémoire « ChatGPT dirige les publications »).
2. **Pas d'élargissement de permissions** : on ne touche ni à `permissions.allow` (settings.local.json), ni à `~/.claude/settings.json`, ni à `enabledPlugins`. Les agents de revue ont `tools: Read, Grep, Glob` (plus Bash si nécessaire pour `git diff` et les tests, jamais Write ni Edit), sauf Architect en mode implémentation, qui hérite du fil principal.
3. **Aucun transfert de données externe** : pas de MCP ajouté, pas de WebFetch dans les agents, pas de `claude -p` en arrière-plan, pas de stockage hors projet.
4. **L'apprentissage n'édite jamais la gouvernance seul** : le Knowledge Manager *propose* un diff (ADR ou entrée MEMORY.md) que l'agent principal présente. CLAUDE.md, les ADR, les invariants et `07-dev-rules.md` ne sont modifiés que sur décision documentée. Pas d'instincts, ni d'injection automatique de connaissances non relues.
5. **Provenance** : chaque fichier dérivé d'ECC porte la source, le tag et la date. Re-inspection obligatoire avant toute mise à jour.
6. **Garde destructive** (ES-2) : motifs Leezr (`artisan migrate:fresh|db:wipe|migrate:reset|--force`, `DROP`, `TRUNCATE`, `reset --hard`, `push --force`, `push … main`), implémentée localement, relue, avec coupure documentée.

---

## 8. Proposition d'agents Leezr

Fusions proposées : **Performance Guardian** est absorbé dans Leezr Architect (revue) et Release Guardian (mesure) ; **Billing Guardian** et **Workforce Guardian** sont des *profils* (checklists) du Tenant Guardian, car leurs invariants sont du même type (isolation, droits, intégrité, `BillingPaidInvoiceInvariantTest`, `WorkforceInvariantsTest`). Cela donne **5 agents** au lieu de 8.

| Agent | Responsabilité | Déclencheur | Outils | Contexte nécessaire | Livrables | Limites | Base ECC |
|---|---|---|---|---|---|---|---|
| **Leezr Architect** | Planifier selon BMAD, puis revoir le diff (Core sans métier, modules, markets, contrôleur ≤ 250 lignes, pas de `DB::`, ADR-802 one path). Inclut le volet performance du code (N+1, index, eager loading). | Toute feature ou migration ; revue avant push | Read, Grep, Glob, Bash (lecture : `git diff`, `php artisan route:list`, phpunit ciblé) | CLAUDE.md, `docs/bmad/03-architecture.md`, `04-decisions.md`, `07-dev-rules.md`, ADR concernés | Plan au format BMAD ou ADR ; revue en findings (CRITICAL/HIGH avec preuve) | Ne réécrit pas l'ADR seul ; pas de Write en mode revue | `planner`, `architect`, `code-reviewer`, `php-reviewer`, `vue-reviewer`, `performance-optimizer`, `database-reviewer` (partie migrations) |
| **Tenant Guardian** (+ profils Billing et Workforce) | Isolation multi-tenant, RBAC et permissions (ADR-786/807/808), sécurité (OWASP, secrets, webhooks), facturation (ADR-964.1, factures payées immuables), Workforce (stabilisation, pas d'extension, ADR-561) | Changement de modèles, policies, routes, permissions, billing, workforce ; mission sécurité | Read, Grep, Glob, Bash (tests d'invariants ciblés) | ADR sécurité et RBAC, tests `*Invariant*`, `SecurityInvariantTest`, `CompanyRolePermissionInvariantTest`, `BillingPaidInvoiceInvariantTest`, `WorkforceInvariantsTest` | Rapport des fuites potentielles entre tenants, droits manquants et propositions de tests d'invariants | Lecture seule ; ne modifie pas les permissions | `security-reviewer`, `silent-failure-hunter`, `laravel-security`, `security-review` |
| **Design Guardian** | Conformité Vuexy et BMAD-UI-001, simplicité radicale, fin du « tout en cartes », accessibilité, temps réel | Refonte UI/UX (M-F), nouvelle page | Read, Grep, Glob (+ Playwright via le fil principal pour les captures) | `06-ui-policy.md`, mémoires design, skills impeccable/unslop/taste/ui-ux-pro-max, Modern Web Guidance | Écarts au canon, captures avant/après demandées, liste de doublons de parcours | N'invente pas de composant ; ne remplace pas la validation sur l'iPhone du propriétaire | `vue-reviewer` (template), `a11y-architect`, `accessibility` |
| **Release Guardian** | Vérification avant push : invariants, suite PHPUnit, lint et tests JS, recette E2E réelle (MySQL), qualité des tests (pr-test-analyzer), mesures de performance | Fin de lot ; avant toute demande de GO à ChatGPT | Read, Grep, Glob, Bash (tests uniquement) | `.github/workflows/tests.yml`, `tests/e2e`, mémoire « Invariants avant push », « Rien de bâclé » | Rapport GO/NO-GO chiffré (tests, échecs, couverture des parcours) | **Jamais** de push, merge, deploy ni tag | `pr-test-analyzer`, `e2e-runner`, `laravel-verification`, `verification-loop` |
| **Knowledge Manager** | Capitaliser erreurs et décisions : proposer ADR, entrée MEMORY.md ou mise à jour de règle ; détecter les doublons de décisions | Fin de mission, ou après un incident ou une correction du propriétaire | Read, Grep, Glob | `docs/bmad/04-decisions.md`, index MEMORY.md, ADR récents | **Proposition** de texte (diff) présentée au fil principal | N'écrit rien seul dans CLAUDE.md, les ADR ou la mémoire ; pas d'apprentissage automatique | Idée de `continuous-learning` (sans hook ni observateur) |

---

## 9. Workflow intelligent : sélection par type de mission

Mécanisme : **table de routage courte dans CLAUDE.md**. Les descriptions d'agents et de skills sont précises pour que le modèle les sélectionne seul. Aucun hook, et chaque agent n'est chargé qu'à l'invocation.

| Mission | Agents (ordre) | Skills | Sortie attendue |
|---|---|---|---|
| Feature | Leezr Architect (plan) → implémentation dans le fil principal → Tenant Guardian si modèles, routes ou permissions sont touchés → Release Guardian | leezr-verify | ADR ou plan, diff, rapport GO/NO-GO |
| Bug | Fil principal (reproduction et test rouge) → Leezr Architect (revue) → Release Guardian | leezr-verify, leezr-e2e si c'est un parcours | Test de non-régression et correctif |
| Refonte UI/UX | Design Guardian (benchmark et écarts) → fil principal → Design Guardian (contrôle) → Release Guardian (E2E et captures) | impeccable, unslop, taste-skill, ui-ux-pro-max, leezr-e2e | Captures avant/après, URL DEV |
| Migration de données ou de schéma | Leezr Architect (expand-contract, réversibilité) → Tenant Guardian (scoping) → Release Guardian (MariaDB) | (extrait database-migrations dans Architect) | Migration réversible, tests sur MariaDB |
| Sécurité | Tenant Guardian | leezr-laravel-security | Rapport et tests d'invariants proposés |
| Permissions, isolation multi-tenant | Tenant Guardian (profil RBAC) → Release Guardian | leezr-laravel-security | Matrice des droits et invariants |
| Tests, recette | Release Guardian | leezr-e2e, leezr-verify | Spec `adrNNN-*-recipe` et résultats |
| Préparation de release | Release Guardian (+ Tenant Guardian si billing) | leezr-verify | GO/NO-GO, puis envoi à ChatGPT par le fil principal |
| Capitaliser une erreur ou une décision | Knowledge Manager | — | Proposition d'ADR ou d'entrée mémoire |

Règles : au maximum 2 agents en parallèle par mission ; les agents ne s'invoquent pas entre eux ; le fil principal garde la décision et l'envoi ChatGPT.

---

## 10. Proposition ES-1, ES-2, ES-3

**ES-1 — Pilote lecture seule (environ 1 lot)**
1. Écrire `.claude/agents/leezr-architect.md`, `tenant-guardian.md` et `release-guardian.md`, dérivés d'ECC v2.2.3, avec un en-tête de provenance.
2. Écrire `.claude/skills/leezr-verify/SKILL.md`.
3. Ajouter la table de routage (§9) dans CLAUDE.md, ≤ 30 lignes.
4. Mettre à jour PROVENANCE.md et créer un ADR « ES-1 intégration ECC sélective ».
5. Mesurer la ligne de base (§11) sur 2 à 3 lots, puis les mêmes métriques avec les agents.
6. Pas de hook, pas de changement de settings.

**ES-2 — Compléments**
1. Ajouter Design Guardian, Knowledge Manager, `leezr-laravel-security` et `leezr-e2e`.
2. Ajouter une garde destructive locale (motifs artisan, SQL, git), en extension relue de `secret-guard.py` ou dans un script projet, avec un test et une coupure documentée.
3. Option : un équivalent de `config-protection` qui protège les tests d'invariants, `phpunit.xml` et la config lint contre l'affaiblissement.

**ES-3 — Évaluation et décision**
1. Comparer les métriques de §11 entre la ligne de base et la période avec agents.
2. Retirer ce qui n'apporte rien (critère : moins d'un finding utile pour 5 invocations).
3. Décision du propriétaire, par ADR, sur la généralisation, et éventuellement sur un audit de configuration (AgentShield épinglé et relu, ou checklist manuelle).

---

## 11. Critères mesurables

| Critère | Mesure | Cible ES-3 |
|---|---|---|
| Échecs CI évités | Nombre de runs `tests.yml` rouges après push, par lot (`gh run list`) | −50 % par rapport à la ligne de base |
| Findings avant push | Findings CRITICAL/HIGH du Release Guardian et du Tenant Guardian confirmés (corrigés) contre faux positifs | Précision ≥ 70 % |
| Régressions | Bugs rouverts ou recettes E2E en échec sur DEV après un GO | En baisse ; 0 fuite inter-tenant |
| Invariants | Nouveaux tests `*Invariant*` créés à partir des propositions du Tenant Guardian | ≥ 1 par lot touchant les droits ou le billing |
| Tokens | Tokens par tâche (transcripts, `/cost`) ; surcoût permanent de contexte | Surcoût permanent ≤ 1 500 tokens ; surcoût par lot ≤ 15 % |
| Durée | Temps entre « lot prêt » et GO DEV | Stable ou en baisse |
| Gouvernance | Modifications de CLAUDE.md, ADR ou MEMORY.md non approuvées | 0 |
| Sécurité | Fichiers écrits hors du projet par l'intégration ; appels réseau ajoutés | 0 et 0 |
| Utilité | Invocations par agent et part avec au moins un finding utile | ≥ 20 % ; sinon l'agent est retiré |

---

### Annexe — fichiers ECC lus (tag v2.2.3)
`VERSION`, `.claude-plugin/plugin.json`, `.claude-plugin/marketplace.json`, `.claude-plugin/README.md`, `.mcp.json`, `CLAUDE.md`, `install.sh`, `README.md` (extraits), `SECURITY.md` (titres), `hooks/hooks.json`, `hooks/hooks.metadata.json`, `hooks/README.md` (extraits), `scripts/hooks/{pre-bash-dispatcher,bash-hook-dispatcher,pre-bash-git-push-reminder,evaluate-session,observe-runner,session-end,pre-compact,session-start,cost-tracker,posttooluse-dispatcher,mcp-health-check,plan-canvas-pending,gateguard-fact-force,desktop-notify,block-no-verify,auto-tmux-dev,config-protection,governance-capture,quality-gate,design-quality-check,suggest-compact,doc-file-warning,skill-run-tracker,session-activity-tracker,post-edit-format,stop-format-typecheck}.js` (complets ou en-têtes et grep), `scripts/lib/{llm-summary,utils,agent-data-home,claude-commit-attribution}.js`, `scripts/lib/install/{hook-consent,claude-settings}.js`, `scripts/lib/install-targets/{claude-project,helpers}.js`, `scripts/auto-update.js`, `manifests/install-profiles.json`, `manifests/install-modules.json`, `manifests/context-profiles/lean@1.json`, `manifests/context-packs/skill-triggers@1.json`, `mcp-configs/mcp-servers.json`, `skills/{gateguard,continuous-learning-v2,security-scan,unified-memory,laravel-verification}/SKILL.md`, `skills/continuous-learning*/config.json`, `skills/continuous-learning-v2/{hooks/observe.sh,agents/observer-loop.sh}` (grep), `rules/common/{agents,git-workflow}.md`, `rules/php/coding-style.md`, frontmatter des 68 `agents/*.md` et des 293 `skills/*/SKILL.md`, `commands/{pr,prp-pr,prp-commit,auto-update,santa-loop}.md` (grep), `agents/{php-reviewer,code-reviewer}.md`.
