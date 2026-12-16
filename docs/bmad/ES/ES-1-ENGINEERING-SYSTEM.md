# ES-1 — Système d'ingénierie Leezr : agents, routage, vérification

- **Statut** : brouillon livré pour revue. Rien n'est commité ni poussé. `CLAUDE.md`, les ADR, la mémoire et les réglages ne sont pas modifiés : le patch `CLAUDE.md` en §8 est une **proposition**.
- **Date** : 2026-12-15
- **S'appuie sur** : `docs/bmad/ES/ES-0-ECC-STUDY.md` (étude ECC v2.2.3, lecture seule).
- **Fichiers créés** :
  - `.claude/agents/leezr-architect.md`, `leezr-tenant-guardian.md`, `leezr-design-guardian.md`, `leezr-release-guardian.md`, `leezr-knowledge-manager.md`
  - `.claude/agents/PROVENANCE.md` (ECC `v2.2.3`, commit `c05b2d6614f62f6db0047669aa4eefb223d478f9`, licence MIT)
  - `scripts/verify/leezr-verify.sh` (exécutable)
- **Écart assumé avec ES-0 §10** : ES-0 proposait un pilote à 3 agents ; la mission ES-1 demande les 5. Les 5 sont rédigés, mais la mesure (§7) se fait d'abord sur des missions comparables avant toute généralisation.

---

## 1. Les cinq agents

Tous les agents sont des **réviseurs en lecture seule** (outils `Read, Grep, Glob`, plus `Bash` pour les commandes de lecture et les tests). Aucun ne pousse, ne fusionne, ne tague ni ne déploie. Aucun n'écrit en dehors de son rapport, sauf si le fil principal lui demande explicitement une implémentation. Le modèle n'est pas fixé (il hérite du fil principal). Chaque fichier contient : responsabilité, déclencheurs, contexte à lire (chemins vérifiés), contrôles, format de rapport, limites strictes et hiérarchie des règles.

**leezr-architect** — Gardien de la structure. Il planifie dans l'ordre BMAD quand on lui demande un plan, et sinon il revoit un diff. Il vérifie la frontière Core/modules (ADR-562 : aucun dossier `app/Core/{Vertical}/`, aucun `if ('FR')`, les spécificités pays passent par les Markets), le principe « une fonction, un parcours » (ADR-802), les invariants contrôleur (≤ 250 lignes, pas de `DB::`), la forme des modèles et des migrations (expand/contract, `down()` réversible), les dépendances ajoutées et la performance (N+1, requêtes non bornées, index manquants). Il signale toute décision structurelle sans ADR. Point de départ mesuré : 14 fichiers de `app/Core` importent déjà `App\Modules\…` ; ils sont classés `pre_existing`, et tout nouvel import est `important`.

**leezr-tenant-guardian** — Gardien de l'isolation, des droits et de la sécurité. Il vérifie le scoping `company_id` (`BelongsToCompany`, `CompanyScope`, pas de `withoutCompanyScope()` sur une surface Company), le middleware `company.access`, les policies et les clés de permission (ADR-786, ADR-807, ADR-808), l'autorisation des canaux temps réel (`routes/channels.php`, ADR-868), les webhooks (signature, idempotence), les fichiers et exports, les secrets et les défaillances silencieuses. Il a deux **profils** :
- **Billing** : aucun tarif inventé (tout prix ou règle de prorata vient des données de plan ou d'une décision du propriétaire), aucune modification des abonnements existants sans autorisation, factures payées immuables, ADR-964.1 respecté (consolidation au renouvellement seulement, V1 conservée) ;
- **Workforce** : aucune règle légale inventée (chaque seuil, taux ou durée remonte à une source légale citée, à une convention en données ou aux Markets), et toute extension majeure est signalée au regard d'ADR-561 (stabilisation).

**leezr-design-guardian** — Gardien du système de design et du parcours. Il applique la politique UI Vuexy (presets, wrappers App*, `@core/` et `@layouts/` intouchables, BMAD-UI-001), la direction artistique MF-6 (`docs/bmad/M-F/MF6-ART-DIRECTION.md`, `resources/styles/leezr/_identity.scss`, `_lz27.scss` : trois niveaux de surface, un seul accent et rare, chrome discret, le point Leezr pour les états), la simplicité radicale, un seul endroit canonique par réglage, l'accessibilité, le mode sombre et le responsive (1440, 1024, 390). Il consulte les 4 skills design comme référence (unslop, impeccable, taste-skill, ui-ux-pro-max) et Modern Web Guidance (`npx -y modern-web-guidance@latest search|retrieve`). Il lance les specs de captures existantes (`tests/e2e/mf6-*`) **uniquement** si l'appelant fournit `E2E_BASE_URL` et `E2E_DB_DATABASE` d'un clone marqué. Sa revue ne remplace jamais la validation sur l'iPhone du propriétaire.

**leezr-release-guardian** — Gardien de la mise en production. Il lance `scripts/verify/leezr-verify.sh`, la suite complète si le lot touche Core, billing ou RBAC, et `scripts/test-mysql.sh` pour la recette sur moteur réel (base éphémère). Il vérifie la réversibilité des migrations et l'absence d'opération destructive sur les données, la qualité des tests sur le comportement modifié, les défaillances silencieuses et l'état de la CI (`gh run list` / `gh run view --log-failed`). Il rend un verdict **GO / NO-GO** argumenté. Il ne pousse, ne fusionne, ne tague et ne déploie **jamais**. Il n'exécute ni `migrate*`, ni `db:wipe`, ni la mise en cache de la configuration.

**leezr-knowledge-manager** — Gardien de la mémoire écrite. En fin de mission, après un incident ou une correction du propriétaire, il repère les décisions sans ADR et les leçons utiles. Il cherche d'abord les doublons et les contradictions (ADR, mémoire, BMAD), puis **propose** des diffs prêts à appliquer (entrée ADR, révision `ADR-NNN.x`, entrée mémoire, règle, patch `CLAUDE.md`). Il **n'écrit jamais** lui-même `CLAUDE.md`, les ADR, `07-dev-rules.md` ou la mémoire. Ses outils sont `Read, Grep, Glob`, sans Bash. Il ne fait aucun apprentissage automatique.

---

## 2. Hiérarchie des règles

Chaque agent l'applique. Une règle de rang inférieur ne contourne jamais une règle de rang supérieur. En cas de conflit, l'agent applique la règle supérieure et **signale** le conflit dans son rapport : il ne tranche pas en silence.

1. Autorisations et décisions du propriétaire
2. Gouvernance et invariants Leezr (`CLAUDE.md`, `docs/bmad/07-dev-rules.md`, tests `*Invariant*` / `*Architecture*`)
3. ADR et contrats d'architecture (`docs/bmad/04-decisions.md`, `docs/bmad/ADR-*.md`, `docs/bmad/03-architecture.md`, `docs/bmad/06-ui-policy.md`)
4. Documents de mission et BMAD validés (directives et livraisons, par exemple `docs/bmad/M-F/`)
5. Règles de routage des agents Leezr (le présent document)
6. Skills spécialisées (`.claude/skills/`, Modern Web Guidance)
7. Recommandations génériques ECC

---

## 3. Matrice de routage par type de mission

Le fil principal choisit les agents ; les agents ne s'appellent pas entre eux. Au maximum 2 agents tournent en parallèle. Le fil principal garde la décision, l'implémentation et l'envoi à ChatGPT.

| Type de mission | Agents (ordre) | Remarques |
|---|---|---|
| Mission triviale (typo, libellé, commentaire, doc) | **aucun** : le fil principal agit directement | `leezr-verify.sh` si du code est touché |
| Correctif CSS simple | Design | Release seulement si plusieurs écrans sont touchés |
| Refonte UI/UX | Design (écarts et benchmark) → implémentation → Design (contrôle, captures) → Release | Captures avant/après sur clone marqué |
| Nouveau module | Architect (plan BMAD) → implémentation → Tenant + Design → Release → Knowledge | Les 5 agents |
| Fonctionnalité Workforce | Architect → implémentation → Tenant (profil Workforce) + Design → Release | Vérifier d'abord ADR-561 (stabilisation) |
| Correctif billing | Tenant (profil Billing) → Release | Aucun tarif inventé, aucun abonnement existant modifié |
| Changement Core | Architect → Tenant → Release → Knowledge | ADR obligatoire si la structure change |
| Migration de données | Architect (expand/contract) → Tenant (scoping) → Release (réversibilité, MySQL) | Jamais de `migrate` lancé par un agent |
| Préparation PROD | Architect + Tenant → Design (si le lot est visuel) → Release | GO/NO-GO, puis décision du propriétaire (ChatGPT dirige les publications) |
| Capitaliser une erreur ou une décision | Knowledge | Proposition de diff uniquement |

---

## 4. Format de rapport commun

Chaque agent rend un rapport au même format. Les détails propres à chaque agent sont dans son fichier.

```
## <agent> report — <périmètre : commits, fichiers ou mission>
Checks run: <commande exacte> → <résultat, code de sortie>      (seulement ce qui a réellement tourné)
Checks not run: <contrôle> — <raison>

| # | Severity | File:line | Finding | Proof or reproducible scenario | Recommended fix |
|---|----------|-----------|---------|--------------------------------|-----------------|

Limits of this review: <ce qui n'a pas été lu, exécuté ou couvert>
Verdict: GO | NO-GO | N/A — <une ligne>
```

- **Sévérités** :
  - `important` : introduit ou touché par le changement, et cause un bug, une fuite, une violation d'invariant ou d'ADR, ou une régression ; bloque le GO ;
  - `pre_existing` : problème réel que le changement n'a pas introduit ; il est suivi mais ne bloque pas, sauf une fuite inter-tenant, signalée en tête comme urgente ;
  - `nit` : petit point réel, non bloquant.
- **Filtre avant chaque constat** (repris d'ECC `code-reviewer`) : la ligne exacte est-elle citée ? Le déclencheur et l'effet sont-ils nommés ? Les appelants et les tests ont-ils été lus ? La sévérité est-elle défendable ? Sinon, le constat est abandonné ou rétrogradé.
- Un rapport **sans constat est valide**. Pas de constats spéculatifs ni de doublons (les constats similaires sont regroupés), pas de préférences de style.
- **Un contrôle non exécuté n'est jamais présenté comme réussi.** Il figure dans « Checks not run » avec sa raison.

---

## 5. Commande de vérification `scripts/verify/leezr-verify.sh`

Le script détecte les fichiers modifiés par rapport à `origin/dev` : il fait le diff depuis la merge-base jusqu'à l'arbre de travail et ajoute les fichiers non suivis. Il ne lance ensuite que les contrôles pertinents.

| Contrôle | Déclenché si | Commande |
|---|---|---|
| `invariants` | un fichier PHP, `composer.*` ou `phpunit.xml` a changé | `php artisan test --filter 'Invariant\|Architecture\|Boundary'` |
| `phpunit-targeted` | du PHP a changé et des classes de test portent le nom des fichiers modifiés (au mieux, 25 classes maximum, liste affichée) | `php artisan test --filter '(ClasseTest\|…)'` |
| `js-tests` | un fichier `resources/js/**` ou `tests/js/**` a changé | `pnpm -s test:js` |
| `eslint` | un `.js` ou `.vue` de `resources/js` a changé | `pnpm exec eslint --no-eslintrc -c .eslintrc.undef.cjs --max-warnings 0 <fichiers>` (même configuration que la CI, sans `--fix`) |
| `build` | le front a changé (`resources/{js,styles,ui}`, `vite.config.*`, `package.json`, `pnpm-lock.yaml`) | `pnpm -s build`, puis restauration des fichiers générés (`.eslintrc-auto-import.json`, `auto-imports.d.ts`, `components.d.ts`, `typed-router.d.ts`). Une modification locale préexistante de ces fichiers est sauvegardée puis remise en place. |
| `migrations-review` | une migration a changé | **jamais exécuté** : rappel de revue manuelle, avec présence de `down()` et opérations à surveiller dans `up()` |
| `e2e` | `--e2e <spec>` est passé **et** l'appelant fournit `E2E_BASE_URL` et `E2E_DB_DATABASE` (refusé si la cible est `leezr.test`, ADR-831) | `pnpm exec playwright test <spec>` |

Usage :

```
scripts/verify/leezr-verify.sh --dry-run                 # affiche le plan, n'exécute rien
scripts/verify/leezr-verify.sh                           # exécute le plan
scripts/verify/leezr-verify.sh --base origin/main        # autre référence de diff
scripts/verify/leezr-verify.sh --only invariants         # sous-ensemble ; invariants, js-tests et build nommés ici tournent même sans changement correspondant
E2E_BASE_URL=… E2E_DB_DATABASE=… scripts/verify/leezr-verify.sh --e2e tests/e2e/mf6-theme-captures-recipe.spec.js
```

Le script se termine par un tableau `RAN-PASS` / `RAN-FAIL` / `SKIPPED (raison)`. Il sort avec le code 1 si un contrôle exécuté a échoué (code 2 pour un argument invalide). Les journaux complets sont écrits dans un dossier temporaire (`$TMPDIR/leezr-verify.*`), indiqué pour chaque contrôle.

Ce que le script ne fait **jamais** : mise en cache de la configuration Laravel, `migrate*`, `db:wipe`, commandes `git push`, `merge` ou `tag`, déploiement, lecture de `.env`.

À savoir : `pnpm build` réécrit `public/build` (ignoré par git), c'est-à-dire les ressources que Valet sert en local quand Vite ne tourne pas.

---

## 6. Limites connues

- La sélection des tests ciblés repose sur une correspondance de noms. Elle peut rater un test pertinent ou en retenir un sans rapport. Elle ne remplace pas la suite complète sur un lot large (le Release Guardian la lance alors).
- `eslint` utilise la configuration de la CI (`.eslintrc.undef.cjs`, variables non définies). La configuration de style `.eslintrc.cjs` n'est pas lancée, parce que `pnpm lint` applique `--fix` et modifie les sources.
- Les agents sont des définitions Claude Code (`.claude/agents/`). Leur sélection automatique dépend de leur description. Le routage du §3 reste la règle.

---

## 7. Plan de mesure (avant toute généralisation)

**Ligne de base d'abord.** On mesure 2 à 3 missions **sans** agents, puis des missions **équivalentes** (même type de la matrice §3, taille comparable en fichiers et en lignes) **avec** les agents. On ne compare jamais une refonte UI à un correctif billing.

| Indicateur | Comment le relever | Cible pour décider (ES-3) |
|---|---|---|
| Tokens par mission | `/cost` en fin de mission, plus le total des sous-agents | surcoût ≤ 15 % par mission |
| Durée | de « lot prêt » au GO DEV (horodatage du rapport ChatGPT) | stable ou en baisse |
| Constats réels | constats `important` confirmés et corrigés | ≥ 1 constat utile pour 5 invocations, sinon l'agent est retiré |
| Faux positifs | constats rejetés après vérification | précision ≥ 70 % |
| Régressions | bugs rouverts, recettes E2E en échec sur DEV après un GO | en baisse ; 0 fuite inter-tenant |
| Échecs CI | runs `tests.yml` rouges après push (`gh run list --branch dev`) | −50 % par rapport à la ligne de base |
| Interventions humaines | corrections du propriétaire ou de ChatGPT sur un lot déclaré prêt | en baisse |

Relevé : une ligne par mission dans un tableau à ajouter à ce document. Colonnes : mission, type, avec ou sans agents, tokens, durée, constats réels, faux positifs, régressions, échecs CI, interventions. La décision de généraliser, d'ajuster ou de retirer un agent revient au propriétaire et sera prise par ADR (ES-3).

---

## 8. Patch `CLAUDE.md` proposé (NON appliqué)

Proposition à valider. Elle ajoute trois sections courtes à la fin de `CLAUDE.md` (environ 40 lignes, soit environ 500 tokens de contexte permanent). **La section Git est soumise à l'autorisation du propriétaire** : elle restreint la règle actuelle du mode auto-exécution (« push vers dev/main ») et ne peut entrer en vigueur que sur sa décision explicite, consignée par ADR.

```diff
--- a/CLAUDE.md
+++ b/CLAUDE.md
@@ fin du fichier @@
 - Dialogs : prop `isDialogVisible` + emit `update:isDialogVisible`
 - Persistance état : cookies (thème, auth tokens, user data)
+
+## Agents Leezr — routage (ES-1, docs/bmad/ES/ES-1-ENGINEERING-SYSTEM.md)
+
+Agents en lecture seule dans `.claude/agents/` : architect, tenant-guardian (profils billing/workforce),
+design-guardian, release-guardian, knowledge-manager. Le fil principal choisit, implémente et décide ;
+les agents ne s'appellent pas entre eux ; 2 agents en parallèle au maximum.
+
+| Mission | Agents |
+|---|---|
+| Triviale (typo, libellé, doc) | aucun — fil principal |
+| Correctif CSS simple | Design |
+| Refonte UI/UX | Design + Release |
+| Nouveau module | Architect, Tenant, Design, Release, Knowledge |
+| Fonctionnalité Workforce | Architect + Tenant (workforce) + Design + Release |
+| Correctif billing | Tenant (billing) + Release |
+| Changement Core | Architect + Tenant + Release + Knowledge |
+| Migration de données | Architect + Tenant + Release |
+| Préparation PROD | Architect + Tenant + Design (si visuel) + Release |
+
+Vérification : `scripts/verify/leezr-verify.sh` (`--dry-run` pour le plan). Un contrôle non exécuté
+n'est jamais présenté comme réussi.
+
+## Hiérarchie des règles
+
+1. Autorisations et décisions du propriétaire
+2. Gouvernance et invariants Leezr
+3. ADR et contrats d'architecture
+4. Documents de mission et BMAD validés
+5. Règles de routage des agents Leezr
+6. Skills spécialisées
+7. Recommandations génériques ECC
+
+Une règle inférieure ne contourne jamais une règle supérieure ; un conflit est signalé, pas tranché en silence.
+
+## Règles Git — soumis à l'autorisation du propriétaire
+
+- Autorisé : lecture (`status`, `diff`, `log`, `show`), commit local, push vers `dev` après
+  `leezr-verify.sh` vert (et invariants `--filter 'Invariant|Architecture|Boundary'` pour tout PHP).
+- Interdit sans autorisation explicite du propriétaire : push ou merge vers `main`, déploiement PROD,
+  tag de release, force push, réécriture d'historique partagé.
+- Aucun agent de revue ne pousse, ne fusionne, ne tague ni ne déploie.
```

Note : si ce patch est accepté, la ligne « Git (status, diff, add, commit, push vers dev/main) » de la section « Auto-Execution Mode » devra être alignée (« push vers dev ») dans le même ADR, pour ne pas laisser deux règles contradictoires.

## 9. Périmètre autorisé (arbitrage ChatGPT du 2026-12-15)

ES-1 active trois agents : Leezr Architect, Leezr Tenant Guardian, Leezr Release Guardian, avec le routage, la
commande de vérification, les mesures comparatives et la provenance. Design Guardian et Knowledge Manager restent
des brouillons (`docs/bmad/ES/drafts/`), non chargés par Claude Code, jusqu'à un arbitrage ultérieur.

**Rollback** : supprimer `.claude/agents/leezr-*.md` et `scripts/verify/leezr-verify.sh` (aucun hook, aucun réglage,
aucune dépendance installée ; CLAUDE.md inchangé).

## 10. Activation du Design Guardian (arbitrage ChatGPT du 2026-12-16, LEEZR PRODUCT COMPLETION)

Activation autorisée « sur un périmètre de conception et de réception graphique », après qualification du brouillon.
Qualification faite le 2026-12-16 ; le brouillon passe dans `.claude/agents/leezr-design-guardian.md` (une seule
version, le brouillon est supprimé). Points vérifiés :

| Point | Constat sur le brouillon | Correction |
|---|---|---|
| Périmètre et responsabilités | UI, parcours, accessibilité, sombre, responsive, captures sur clone marqué — conforme | — |
| Écriture autonome | outils `Read, Grep, Glob, Bash`, « never edits UI », aucune build laissée non restaurée — conforme | — |
| Dépendances / réseau | `npx -y modern-web-guidance@latest` téléchargeait un paquet à l'exécution (dépendance non autorisée) | retiré : Modern Web Guidance est consulté par le fil principal via le skill installé |
| Hooks | aucun | — |
| Compatibilité MF-DS et directives propriétaire | ordre d'autorité des skills « unslop = direction » contraire à l'arbitrage (chrome engagé d'impeccable, marque #5D50E6 prioritaire, pilote MF-6 rejeté) | ordre et rôle de chaque skill réécrits ; décisions propriétaire, ADR, BMAD et MF-DS priment ; les gates automatiques non installés ne sont jamais déclarés exécutés |
| Critères de réception | absents | contrôle 11 : critères mesurables des missions graphiques |

Knowledge Manager reste un brouillon (`docs/bmad/ES/drafts/`). Release Guardian : chargé depuis ES-1 §9 ; le tableau
de ChatGPT du 2026-12-16 le dit « à qualifier » — écart signalé, il n'a pas été sollicité.
