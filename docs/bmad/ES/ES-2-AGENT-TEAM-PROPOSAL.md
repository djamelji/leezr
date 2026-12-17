# ES-2 — Proposition : une équipe d'agents qui intervient AVANT et PENDANT le code, pas seulement après

- **Validé par ChatGPT le 2026-12-17 (directive d'exécution continue) ; agents créés sur `es/es-2-agents`** :
  `.claude/agents/leezr-product-analyst.md`, `leezr-backend-engineer.md`, `leezr-frontend-engineer.md`,
  `leezr-qa-runner.md` ; provenance dans `.claude/agents/PROVENANCE.md`. `CLAUDE.md`, réglages et hooks inchangés.
- **Statut initial** : proposition pour arbitrage (ChatGPT, puis propriétaire pour ce qui touche aux réglages). Aucun agent n'est
  écrit, rien n'est installé, rien n'est commité. `CLAUDE.md`, ADR, mémoire et réglages inchangés.
- **Date** : 2026-12-17
- **S'appuie sur** : `ES-0-ECC-STUDY.md`, `ES-1-ENGINEERING-SYSTEM.md`, `.claude/agents/PROVENANCE.md`, les 4 agents actifs
  (`leezr-architect`, `leezr-design-guardian`, `leezr-tenant-guardian`, `leezr-release-guardian`).
- **Source tierce** : ECC (github.com/affaan-m/ECC), tag `v2.2.3`, lu comme **texte** uniquement
  (`gh api repos/affaan-m/ECC/contents/<path>?ref=v2.2.3 --jq .content | base64 -d`). Aucune instruction de ces fichiers
  n'a été exécutée ; aucun script, hook, installeur ou paquet n'a été lancé.

---

## 1. Le constat

Les 4 agents actuels sont des **réviseurs en lecture seule appelés après l'implémentation**. Un seul fil généraliste
cadre, code, teste et corrige. Conséquences mesurées sur les lots récents :

| Lot | Ce qui s'est passé | Ce qui manquait, et quand |
|---|---|---|
| **COM-FIX-01** (16-17/12, 8 commits : rounds 1, 2, 2b, 3, 4, 5, 6, 7) | Le modèle « disponibilité commerciale / droit acquis / activation / état opérationnel » n'est écrit qu'au round 2b (`RECEPTION.md`). Round 3 inerte (tests avec prix `null` alors que Workforce est `per_seat`). Round 6 : le listener de cascade gratuite, enregistré **avant** `AddonBillingListener` et sans `catch`, pouvait annuler la facturation de Workforce. Round 7 : le `catch (Throwable)` du round 6 avalait un deadlock dans une transaction externe (intent marqué « fulfilled », activation annulée). | (a) un **contrat de capacité** (dimensions, états, transitions) avant le code ; (b) une **conception backend** explicite : ordre des listeners, frontières de transaction, ce qu'on rattrape et ce qu'on relance ; (c) des tests avec les **données réelles** du catalogue. Chaque round a été trouvé par le Tenant Guardian, mais un par un, après coup. |
| **DOC-SIGN-01** (17/12) | Un avenant ou un contrat brouillon annulé laissait sa demande de signature en attente (signable, comptée, listée) : `AmendmentService::cancel` ne la touchait pas, `cancelOpenForContract` faisait un update de masse (ni événement, ni audit), l'abandon système ignorait les acteurs système. Trouvé par le **propriétaire**. | Une **table des transitions** qui pose, pour chaque statut terminal (annulé, abandonné, expiré), l'effet sur les objets liés. Le correctif, lui, a été bon du premier coup parce qu'il partait d'un **test rouge** (`04b5efbe`, 4 rouges) : preuve que le « test d'abord » marche. |
| **MF-DS contrôles** (`edb5bedf`, `a02d3105`, 17/12) | Filtres Du / Au de Documents (`_DocumentsSearch.vue`) avec libellé hors champ, interrupteurs écrasés, aide de recherche coupée, onglets mobiles tronqués : trouvés par le **propriétaire**. Le garde géométrique `tests/e2e/ui-geometry-guard.spec.js` n'a été créé qu'**ensuite**. | Un **auto-contrôle front avant remise** (géométrie, libellés longs FR/EN, 1280/1440/390) et une **recette d'interaction** sur l'application qui tourne. |

Lecture : les défauts ne viennent pas d'un manque de revue, mais d'un manque de **cadrage** (ce qui doit être vrai) et
d'**exécution spécialisée** (qui sait où sont les pièges de sa couche). La revue tardive transforme chaque oubli en un
cycle correctif.

---

## 2. Les 8 profils, un par un

Inventaire ECC v2.2.3 : `agents/` contient 68 fichiers. **Aucun** ne s'appelle frontend, backend, billing ou product
analyst ; les fichiers les plus proches sont indiqués.

### 2.1 Frontend specialist

1. **Source ECC** : absent comme agent. Plus proches : `agents/vue-reviewer.md` (réactivité, composables, `v-for`/`key`,
   `v-model` sur computed, Pinia, router), `agents/a11y-architect.md` (WCAG 2.2), `agents/gan-generator.md` (constructeur
   qui lit une spec, fait un auto-contrôle, puis remet à un évaluateur). Skills : `vue-patterns`, `ui-to-vue`,
   `frontend-patterns` (React).
2. **Valeur pour Leezr** : élevée. Aurait évité les défauts de contrôles trouvés par le propriétaire (Du / Au de
   Documents, interrupteurs, aide coupée, onglets mobiles) en lançant `ui-geometry-guard.spec.js` et en vérifiant les
   libellés longs FR/EN à 390 px **avant** de rendre la main. Aurait aussi branché les rafraîchissements temps réel de
   DOC-SIGN-01 (registre, tiroir, compteurs) dès la première passe au lieu de les découvrir à la recette.
3. **Recouvrement** : le Design Guardian **juge** (politique UI, MF-6, parcours, critères mesurables) ; l'architect
   vérifie la structure des pages (BMAD-UI-001). Aucun des deux ne **construit**. Le nouveau rôle reprend leurs règles
   comme liste de construction, sans refaire leur revue.
4. **Verdict** : **rôle temporaire**, agent rédacteur mobilisé pour les lots avec écran nouveau ou modifié.
   Moment : **implémentation**, avec auto-contrôle avant remise.
5. **Garder** : la partie « correction » de `vue-reviewer` (réactivité Vue 3.5, nettoyage des composables, `v-for` clé
   stable, props non mutées, `v-model` sur computed avec setter), l'idée « lire la spec, construire, auto-contrôle,
   remettre » de `gan-generator`, la checklist WCAG de `a11y-architect` réduite aux composants Vuexy.
   **Exclure** : Nuxt/SSR, Options API, VeeValidate/FormKit (contraires à la politique presets), `frontend-patterns` et
   `frontend-design-direction` (React / doublons des 4 skills design), « SFC > 300 lignes » comme règle bloquante, le
   `npm run dev` et l'état `gan-harness/`, le principe « ne pas s'auto-évaluer » (chez nous l'auto-contrôle mesurable est
   requis, le jugement reste au Design Guardian).

### 2.2 Backend specialist

1. **Source ECC** : absent comme agent. Plus proches : `agents/php-reviewer.md` (gestion d'erreurs, Eloquent, FormRequest),
   `agents/code-architect.md` (conception qui suit les motifs existants, séquence de construction), skills
   `laravel-patterns`, `backend-patterns`, `mysql-patterns` (transactions courtes, ordre des verrous, pas d'appel externe
   dans une transaction, retry borné sur deadlock).
2. **Valeur pour Leezr** : la plus forte. Rounds 6 et 7 de COM-FIX-01 (ordre des listeners vis-à-vis de la facturation,
   `catch` qui avale un échec SQL dans une transaction externe) et causes de DOC-SIGN-01 (pas de chemin canonique
   d'annulation, update de masse sans événement ni audit) sont exactement des pièges de couche backend.
3. **Recouvrement** : l'architect **planifie et revoit** (frontière Core, ADR-802, contrôleurs, N+1, migrations) ; le
   Tenant Guardian revoit scoping, droits et défaillances silencieuses. Le backend specialist **conçoit puis code** la
   couche domaine/persistance avec ces règles en entrée ; il ne refait pas leur revue.
4. **Verdict** : **rôle temporaire**, agent rédacteur mobilisé pour les lots qui touchent un cycle de vie, un listener,
   une transaction, la facturation ou une migration. Moments : **cadrage** (une « fiche de conception backend » de
   10-20 lignes : transactions, listeners et leur ordre, after-commit, idempotence, ordre des verrous, chemin canonique)
   puis **implémentation**.
5. **Garder** : « jamais de `catch` muet », FormRequest, `$fillable`/`$casts`, logique hors contrôleur, `mysql-patterns`
   §Transactions (court, ordre déterministe, pas d'appel externe, retry borné), `code-architect` §Build sequence.
   **Exclure** : `declare(strict_types=1)`, `final`, `readonly` imposés (0 fichier Leezr), PHPStan/Psalm, PSR à la main
   (Pint), « fonctions > 50 lignes » sur tableaux de configuration, Livewire/Filament, Pest, toute commande
   `config:cache`/`route:cache`/`view:cache`/`optimize`, tout `migrate*` lancé par l'agent.

### 2.3 Billing specialist

1. **Source ECC** : **absent** comme agent. Skills proches : `skills/finance-billing-ops/SKILL.md`,
   `skills/customer-billing-ops/SKILL.md` (opérations Stripe sur données vivantes).
2. **Valeur pour Leezr** : réelle mais déjà en partie couverte. Une règle utile de `finance-billing-ops` : « ne pas dire
   *par siège* si le chemin de droit ne l'applique pas » ; c'est le constat C de COM-FIX-01 (Workforce `per_seat` à 0,
   `AddonBillingListener` sort tôt quand `$amount <= 0`), resté en arbitrage.
3. **Recouvrement** : fort avec le **profil Billing du Tenant Guardian** (aucun tarif inventé, aucun abonnement existant
   modifié, factures payées immuables, ADR-964.1, entiers en unités mineures, idempotence).
4. **Verdict** : **pas de nouvel agent**. Un **profil** : (a) en cadrage, la fiche du backend specialist contient une
   section « effet facturation » (qui facture, quand, dans quel ordre, que se passe-t-il si un listener suivant échoue) ;
   (b) en revue mi-parcours, Tenant Guardian profil Billing comme aujourd'hui.
5. **Garder** : distinguer « fait de facturation » / « vérité du code » / « recommandation » ; vérifier que l'entitlement
   applique ce que le catalogue promet. **Exclure** : tout accès Stripe vivant, remboursements, analyse MRR, benchmarks
   de prix (données réelles et décisions de prix = propriétaire ; Stripe DEV en clés test seulement).

### 2.4 Database reviewer

1. **Source ECC** : `agents/database-reviewer.md` (PostgreSQL/Supabase), skills `mysql-patterns`, `database-migrations`.
2. **Valeur pour Leezr** : moyenne. L'agent est centré PostgreSQL (RLS, `psql`, `pg_stat_*`, `timestamptz`) alors que
   Leezr tourne sur MySQL/MariaDB (CI SQLite + MariaDB 11.8). Le seul apport net est la discipline transactionnelle
   MySQL (deadlock du round 7 de COM-FIX-01) et l'expand/contract avec backfill séparé.
3. **Recouvrement** : l'architect couvre index, N+1, pagination, conception des migrations ; le Release Guardian couvre
   la réversibilité et l'absence d'opération destructive ; le Tenant Guardian couvre l'isolation (qui remplace RLS).
4. **Verdict** : **inutile comme agent**. Ajouter 4 lignes MySQL (transactions courtes, ordre des verrous, retry borné,
   jamais avaler une `QueryException` dans une transaction externe) au backend specialist et à l'architect.
5. **Garder** : `mysql-patterns` §Transactions et deadlocks, `utf8mb4`, « backfill séparé de la migration de schéma ».
   **Exclure** : tout PostgreSQL/Supabase/RLS, `psql`, `EXPLAIN ANALYZE` sur une base réelle par l'agent, « migrations
   forward-only en production » de `database-migrations` (**contraire** à la règle Leezr : `down()` réversible exigé par
   le Release Guardian ; la règle Leezr prime), « UUIDv7 / bigint partout » comme constat.

### 2.5 TDD Guide

1. **Source ECC** : `agents/tdd-guide.md`, skills `laravel-tdd`, `tdd-workflow`.
2. **Valeur pour Leezr** : forte **en tant que règle**. DOC-SIGN-01 est la démonstration : test rouge de caractérisation
   sur les vrais endpoints, puis correctif en un passage. COM-FIX-01 n'a introduit ses « mutations » (listener déplacé →
   test rouge) qu'aux rounds 5-6. Le round 3 inerte venait de fixtures irréalistes (prix `null`).
3. **Recouvrement** : le Release Guardian vérifie **après** qu'un test échoue si on retire le changement
   (pr-test-analyzer). Personne ne l'exige **avant**.
4. **Verdict** : **pas d'agent dédié**. Règle portée par le QA runner (§2.6) : test rouge d'abord pour tout bug et toute
   transition, avec les données réelles du catalogue/seed ; preuve de mutation sur le point critique.
   Moment : **cadrage → début d'implémentation**.
5. **Garder** : RED → GREEN → REFACTOR, « tester le comportement pas l'implémentation », « asserter peu = test qui ne
   prouve rien », cas limites (vide, double action, concurrence), factories et tests HTTP de `laravel-tdd`.
   **Exclure** : 80 % de couverture comme seuil, `npm test`/`npm run test:coverage`, Pest, mocks Supabase/OpenAI,
   l'addendum « eval-driven pass@3 ».

### 2.6 E2E Runner

1. **Source ECC** : `agents/e2e-runner.md`, skill `e2e-testing`, et `agents/gan-evaluator.md` (QA qui teste
   **l'application qui tourne** : entrées vides/longues/spéciales, double clic, clavier, 375/768/1440, états de
   chargement, « ne pas se convaincre que c'est mineur »).
2. **Valeur pour Leezr** : élevée. Aurait trouvé avant le propriétaire les débordements de contrôles (libellés longs,
   390 px) et la signature restée en attente (parcours deux sessions : RH annule l'avenant, le salarié voit encore
   « à signer »). Aurait aussi évité les cycles de mise au point des specs R2.2 (`isVisible` qui n'attend pas, mode
   mémorisé du planning).
3. **Recouvrement** : le Design Guardian lance des specs de **captures** et lit les PNG ; le Release Guardian lance
   `leezr-verify.sh --e2e` si on lui donne l'environnement. Aucun n'**écrit** les recettes ni n'**explore** le parcours de
   façon adversariale.
4. **Verdict** : **agent permanent pour tout lot non trivial** (« QA runner ») : écrit les tests rouges et la recette
   avant le code, les relance mi-parcours, explore à la réception. Moments : **cadrage (tests rouges)**,
   **mi-parcours**, **réception**.
5. **Garder** : attendre une condition et jamais un délai, auto-wait des locators, un test indépendant de l'état des
   autres, trace au premier retry, exécutions répétées pour la stabilité, matrice d'exploration de `gan-evaluator` (cas
   limites, clavier, états, largeurs), « mode réellement atteint » déclaré (navigateur / captures / code seul).
   **Exclure** : Vercel Agent Browser et `npm install -g`, `npx playwright` (chez nous `pnpm exec playwright` via la
   config gardée), mise en quarantaine `test.fixme()` d'office (contraire à « pas de réserves reportées » : une
   quarantaine est une décision ChatGPT), upload d'artefacts CI, la note pondérée « originalité » de `gan-evaluator`
   (remplacée par les critères mesurables MF-DS du Design Guardian), toute cible DEV/PROD/`leezr.test` (ADR-831 : clone
   marqué uniquement).

### 2.7 Code Reviewer

1. **Source ECC** : `agents/code-reviewer.md` (déjà lu en ES-1).
2. **Valeur pour Leezr** : déjà captée. Sa discipline de rapport (ligne exacte, déclencheur et effet, appelants lus,
   sévérité défendable, zéro constat valide) est dans les 4 agents ; le skill intégré `code-review` de Claude Code couvre
   la revue générique d'un diff.
3. **Recouvrement** : total avec architect + tenant + design + release.
4. **Verdict** : **inutile** comme agent supplémentaire. Le vrai manque n'est pas un 5e réviseur, c'est de **déplacer**
   les réviseurs existants en mi-parcours (§3).
5. **Garder** : rien de plus. **Exclure** : sections React/Next/Node, libellés APPROVE/BLOCK, seuil « 80 % de confiance ».

### 2.8 Product Analyst

1. **Source ECC** : **absent** comme agent. Plus proches : skill `skills/product-capability/SKILL.md` (intention produit →
   contrat de capacité : acteurs, **états et transitions**, invariants, non-objectifs, questions ouvertes, « ne pas
   inventer la vérité produit »), `agents/spec-miner.md` (format Requirement WHEN → THEN / Invariant, et surtout « chaque
   chemin qui change un champ de statut »), `agents/gan-planner.md` (critères d'acceptation par fonctionnalité),
   `agents/planner.md`.
2. **Valeur pour Leezr** : la plus forte avec le backend. COM-FIX-01 : les 4 dimensions (disponibilité commerciale /
   droit acquis / activation / état opérationnel) posées dès le départ auraient évité les rounds 2b à 5. DOC-SIGN-01 :
   « pour chaque statut terminal de l'avenant et du contrat, que devient la demande de signature, qui est notifié, que
   voit chaque session » est exactement la question que pose `spec-miner` sur les transitions. Le contrat sert aussi de
   source aux tests rouges du QA runner.
3. **Recouvrement** : l'architect produit un plan BMAD (Business, Domain…) mais orienté structure ; le Design Guardian
   juge « un seul endroit canonique » après coup. Le Product Analyst écrit **avant** le comportement attendu, vérifiable.
   Les décisions produit restent à ChatGPT (règle mémoire « arbitrages produit → ChatGPT ») : l'analyste liste les
   questions ouvertes, il ne les tranche pas.
4. **Verdict** : **rôle temporaire**, agent en lecture seule (écrit seulement le contrat du lot) mobilisé pour les lots
   L et pour tout lot qui touche un cycle de vie. Moment : **cadrage avant code**.
5. **Garder** : le format de `product-capability` (capacité en une phrase, contraintes fixes vs ouvertes, acteurs,
   états/transitions, non-objectifs, questions bloquantes, « prêt / revue d'architecture d'abord / clarification
   produit d'abord ») ; Requirement / Invariant de `spec-miner` avec ancre de test ; critères d'acceptation de
   `gan-planner`. **Exclure** : `product-lens` (diagnostic YC, PMF, ICE : décisions de stratégie hors périmètre),
   « be deliberately ambitious, 12-16 features » et l'invention de palette de `gan-planner` (contraires à la simplicité
   radicale et à MF-DS), l'arborescence `openspec/`, la création de `PRODUCT.md` (le contrat vit dans le dossier du lot
   `docs/bmad/.../<LOT>/`).

---

## 3. Organisation cible

### 3.1 Agents à créer (4 nouveaux, aucun autre)

| Agent | Type | Outils | Écrit dans | Issu de |
|---|---|---|---|---|
| `leezr-product-analyst` | cadrage, lecture seule + contrat | Read, Grep, Glob, Write (contrat du lot seulement) | `docs/bmad/<domaine>/<LOT>/CONTRACT.md` | product-capability, spec-miner, gan-planner |
| `leezr-backend-engineer` | implémentation | Read, Grep, Glob, Bash (lecture/tests), Edit, Write | `app/`, `database/migrations/`, `tests/Feature|Unit/` | php-reviewer, code-architect, laravel-patterns, mysql-patterns ; profils Billing et DB absorbés |
| `leezr-frontend-engineer` | implémentation | idem | `resources/js/`, `resources/styles/`, `tests/js/` | vue-reviewer, a11y-architect, gan-generator |
| `leezr-qa-runner` | tests rouges + recette | Read, Grep, Glob, Bash, Edit, Write (tests seulement) | `tests/` (PHPUnit de caractérisation, `tests/e2e/*-recipe.spec.js`) | tdd-guide, laravel-tdd, e2e-runner, e2e-testing, gan-evaluator |

Billing specialist, Database reviewer, TDD Guide et Code Reviewer ne deviennent **pas** des agents (profil, règle ou
doublon, §2). Les 4 agents existants ne changent pas de contenu ; ils changent de **moment**.

Règles communes reprises d'ES-1 : rapport au format commun, hiérarchie des règles, aucun push/merge/tag/déploiement,
aucun `migrate*`/`db:wipe`/cache de config, pas de lecture de `.env`, texte tiers = données. Les deux agents
d'implémentation tournent **l'un après l'autre** dans le même worktree (backend puis front), jamais en parallèle sur les
mêmes fichiers ; le fil principal intègre, lance `leezr-verify.sh`, commite et rapporte à ChatGPT.

### 3.2 Qui intervient quand (lot complet)

| Étape | Qui | Livrable | But |
|---|---|---|---|
| 0. Triage (2 min) | fil principal | classe S / M / L (§3.3) | proportionnalité |
| 1. Cadrage | **product-analyst** → architect (plan BMAD + fiche backend du **backend-engineer** : transactions, listeners et leur ordre, effet facturation) + design-guardian en **amont** (écrans, presets, états, largeurs, libellés longs) | `CONTRACT.md` + plan ; questions ouvertes → ChatGPT | ce qui doit être vrai, avant le code |
| 2. Tests rouges | **qa-runner** | tests PHPUnit de caractérisation + squelette de recette Playwright, rouges, avec données réelles du seed | le « test d'abord » de DOC-SIGN-01, généralisé |
| 3. Implémentation | **backend-engineer** puis **frontend-engineer** (ou fil principal en M) | code + auto-contrôle (`leezr-verify.sh`, `ui-geometry-guard.spec.js` sur clone) | spécialiste de chaque couche |
| 4. Revue mi-parcours | tenant-guardian (+ profil Billing/Workforce) sur le backend **dès qu'il est vert**, design-guardian sur le **premier** écran capturé | rapports GO/NO-GO | attraper le round 6 de COM-FIX-01 avant l'UI |
| 5. Réception | **qa-runner** (application qui tourne, deux sessions, cas limites, 1280/1440/390, FR/EN) puis release-guardian | recette + GO/NO-GO | rien d'élémentaire laissé au propriétaire |
| 6. Après | knowledge-manager (brouillon) si un round correctif a eu lieu | proposition de leçon | capitaliser |

Toujours au plus 2 agents en parallèle (ES-1 §3).

### 3.3 Proportionnalité : « une correction simple reste simple »

**S — fil principal seul** (+ `leezr-verify.sh`), si **toutes** les conditions sont vraies :
une seule couche (front seul ou back seul) ; ≤ 3 fichiers de production ; aucun statut, cycle de vie ou transition
touché ; ni argent, ni permission, ni exposition commerciale, ni règle légale, ni données personnelles ; pas de
migration ; reproductible par un test unique. Ex. : libellé, couleur de token, alignement d'un filtre.

**M — fil principal + qa-runner + un gardien** : une couche, mais un des drapeaux ci-dessous ; ou deux couches sans
cycle de vie. Le gardien est celui du drapeau (tenant pour droits/argent, design pour un écran, architect pour Core).

**L — équipe complète (§3.2)** si **au moins un** :
- un statut / cycle de vie / annulation / expiration / activation change (DOC-SIGN-01, COM-FIX-01) ;
- un listener, un job, une transaction ou une cascade est ajouté ou réordonné ;
- facturation, droits commerciaux, RBAC ou règle Workforce touchés ;
- deux couches + temps réel ;
- nouvel écran ou nouveau parcours ;
- migration de données.

**Escalade automatique** : un lot S ou M qui arrive à son **2e cycle correctif** passe en L : on s'arrête, le
product-analyst et l'architect refont le cadrage sur la cause commune avant tout nouveau correctif.

### 3.4 Métrique

**Indicateur principal : cycles correctifs par lot** = nombre de passes de correction après la première déclaration
« lot prêt » (demande de GO DEV ou réception), jusqu'à l'acceptation. Relevé dans les sujets de commit (convention déjà
utilisée : `<LOT> round N`) et dans le `RECEPTION.md` du lot, avec l'**origine** de chaque cycle : propriétaire,
ChatGPT, gardien, CI.

| Indicateur | Ligne de base (relevée) | Cible |
|---|---|---|
| Cycles correctifs par lot L (médiane) | COM-FIX-01 = 7 ; DOC-SIGN-01 = 1 (+ commande de réparation) | ≤ 1 |
| Défauts élémentaires trouvés par le propriétaire (chevauchement, troncature, état non propagé) | MF-DS contrôles, DOC-SIGN-01 | 0 |
| Part des constats `important` trouvés en cadrage ou mi-parcours plutôt qu'en réception | ≈ 0 (tout en réception) | ≥ 70 % |
| Surcoût tokens par lot L | à mesurer (`/cost` + sous-agents, ES-1 §7) | ≤ 25 % (compensé par les cycles évités) ; lots S : 0 |

Décision après 3 lots L et 5 lots S/M comparables : garder, ajuster ou retirer chaque agent (≥ 1 constat utile pour
5 invocations, sinon retrait), par ADR (ES-3).

---

## 4. Risques et limites

- Deux agents rédacteurs dans le même worktree : séquentiels uniquement ; sinon `isolation: worktree`.
- Le contrat du product-analyst peut devenir une couche de papier : il est limité à une page, et sauté en S/M.
- Les décisions produit ne passent pas à l'agent : il liste les questions, ChatGPT tranche, le propriétaire garde
  sécurité, données réelles et PROD.
- Cette étude ne mesure rien : elle propose une organisation. Les chiffres de ligne de base viennent de l'historique git
  du 16-17/12 (`git log --grep='COM-FIX-01'`, `DOC-SIGN-01`, `edb5bedf`, `a02d3105`).

## 5. Mise en service

- **Triage au début de chaque lot** : le fil principal classe le lot S, M ou L (§3.3) avant toute ligne de code et
  l'écrit en tête du dossier du lot (`docs/bmad/<domaine>/<LOT>/`) avec le drapeau qui le justifie. S : fil principal
  seul ; M : + `leezr-qa-runner` + le gardien du drapeau ; L : équipe complète dans l'ordre du §3.2. Escalade
  automatique en L au 2e cycle correctif.
- **Relevé de la métrique dans le `RECEPTION.md` de chaque lot** : classe S/M/L, agents invoqués, nombre de cycles
  correctifs après la première déclaration « lot prêt » avec l'origine de chacun (propriétaire, ChatGPT, gardien, CI),
  constats `important` par étape (cadrage, mi-parcours, réception), défauts élémentaires trouvés par le propriétaire,
  tokens (`/cost` + sous-agents). La décision garder / ajuster / retirer (§3.4) se prend sur ces relevés.
- Les agents d'implémentation tournent l'un après l'autre dans le worktree du lot ; 2 agents au plus en parallèle.

## Annexe — fichiers ECC v2.2.3 lus (texte seulement)

`agents/` : `database-reviewer.md`, `tdd-guide.md`, `e2e-runner.md`, `code-reviewer.md`, `spec-miner.md`,
`code-architect.md`, `code-explorer.md`, `planner.md`, `gan-planner.md`, `gan-generator.md`, `gan-evaluator.md`,
`a11y-architect.md`, `php-reviewer.md`, `vue-reviewer.md`, `chief-of-staff.md` (liste `agents/` complète consultée).
`skills/` : `product-capability`, `product-lens`, `customer-billing-ops`, `finance-billing-ops`, `mysql-patterns`,
`database-migrations`, `laravel-tdd`, `e2e-testing` (`SKILL.md`). Licence MIT, voir `.claude/agents/PROVENANCE.md`.
