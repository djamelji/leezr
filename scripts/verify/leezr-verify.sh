#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────────────────
# Leezr — scope-adaptive verification (ES-1, docs/bmad/ES/ES-1-ENGINEERING-SYSTEM.md)
#
# Detects the files changed against a base ref (default origin/dev: merge-base → working tree, plus untracked files)
# and runs only the relevant checks:
#   PHP changed        → invariants (php artisan test --filter 'Invariant|Architecture|Boundary')
#                        + targeted PHPUnit classes whose names match the changed files (best effort, printed)
#   JS/Vue changed     → pnpm -s test:js + eslint (CI config .eslintrc.undef.cjs) on the changed resources/js files
#   front changed      → pnpm -s build, then the generated files are restored
#   migrations changed → reminder + static listing for a manual reversibility review (nothing is ever migrated)
#   --e2e <spec>       → Playwright on that spec, only with E2E_BASE_URL and E2E_DB_DATABASE supplied by the caller
# Prints a final table (RAN-PASS / RAN-FAIL / SKIPPED (reason)) and exits 1 if any check that ran failed.
#
# Safety: this script only reads git state and runs tests, lint and a front build. It never touches the database
# schema, never caches Laravel configuration, never writes to git history or remotes, never deploys, and never reads
# the environment file. Note: `pnpm build` rewrites public/build (git-ignored), which is what Valet serves locally.
#
# Usage:
#   scripts/verify/leezr-verify.sh [--dry-run] [--base <ref>] [--only <checks>] [--e2e <spec>]...
#     --dry-run        print the plan (changed files, chosen checks and commands) and exit 0
#     --base <ref>     base ref for the diff (default: origin/dev)
#     --only <list>    comma-separated subset: invariants,phpunit,js-tests,eslint,build,migrations,e2e
#                      (invariants, js-tests and build named here run even without a matching change)
#     --e2e <spec>     Playwright spec to run (repeatable); needs E2E_BASE_URL and E2E_DB_DATABASE in the environment
# ──────────────────────────────────────────────────────────────────────────────
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT" || exit 2

BASE="origin/dev"
DRY=0
ONLY=""
E2E_SPECS=()
MAX_TARGETED=25
GENERATED=(.eslintrc-auto-import.json auto-imports.d.ts components.d.ts typed-router.d.ts)

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run) DRY=1 ;;
    --base) BASE="${2:?--base needs a ref}"; shift ;;
    --only) ONLY="${2:?--only needs a list}"; shift ;;
    --e2e) E2E_SPECS+=("${2:?--e2e needs a spec path}"); shift ;;
    -h|--help) sed -n '2,27p' "$0"; exit 0 ;;
    *) echo "Unknown argument: $1 (see --help)" >&2; exit 2 ;;
  esac
  shift
done

wanted() { [ -z "$ONLY" ] || [[ ",$ONLY," == *",$1,"* ]]; }
forced() { [ -n "$ONLY" ] && [[ ",$ONLY," == *",$1,"* ]]; }

# ── Changed files ────────────────────────────────────────────────────────────
if git rev-parse --verify -q "$BASE" >/dev/null; then
  MB="$(git merge-base "$BASE" HEAD)"
  BASE_NOTE="$BASE (merge-base ${MB:0:9})"
else
  MB="HEAD"
  BASE_NOTE="HEAD (base ref '$BASE' not found locally: only uncommitted changes are considered)"
fi
CHANGED="$( { git diff --name-only "$MB"; git ls-files --others --exclude-standard; } | sort -u | while read -r f; do [ -e "$f" ] && echo "$f"; done )"
DELETED="$(git diff --name-only --diff-filter=D "$MB" | sort -u)"

pick() { [ -n "$CHANGED" ] && printf '%s\n' "$CHANGED" | grep -E "$1" || true; }
PHP_FILES="$(pick '(\.php$|^composer\.(json|lock)$|^phpunit\.xml$)')"
MIGRATIONS="$(pick '^database/migrations/.*\.php$')"
JS_FILES="$(pick '^(resources/js/.*\.(js|mjs|cjs|ts|vue)|tests/js/.*\.(mjs|js))$')"
LINT_FILES="$(pick '^resources/js/.*\.(js|vue)$')"
FRONT_FILES="$(pick '^(resources/(js|styles|ui|scss|css)/|vite\.config\.|package\.json$|pnpm-lock\.yaml$|themeConfig\.)')"
count() { [ -z "$1" ] && echo 0 || printf '%s\n' "$1" | grep -c .; }

# ── Targeted PHPUnit classes (best effort) ───────────────────────────────────
targeted_tests() {
  local f stem core t
  {
    printf '%s\n' "$PHP_FILES" | grep -E '^tests/(Feature|Unit|Isolation)/.*Test\.php$' || true
    printf '%s\n' "$PHP_FILES" | grep -E '^(app|routes|config|bootstrap)/.*\.php$' | while read -r f; do
      [ -z "$f" ] && continue
      stem="$(basename "$f" .php)"
      core="$(printf '%s' "$stem" | sed -E 's/(Controller|Service|Request|Resource|Policy|Job|Event|Listener|ReadModel|Repository|Observer|Middleware|Command|Provider)$//')"
      for t in "$stem" "$core"; do
        [ "${#t}" -ge 5 ] || continue
        find tests/Feature tests/Unit tests/Isolation -name "*${t}*Test.php" 2>/dev/null
      done
    done
  } | grep -vE '(Invariant|Architecture|Boundary)[A-Za-z]*Test\.php$' | sort -u
}
TARGETED=""
if [ -n "$PHP_FILES" ]; then TARGETED="$(targeted_tests)"; fi
TARGETED_COUNT="$(count "$TARGETED")"
TARGETED_FILTER="$( [ -n "$TARGETED" ] && printf '%s\n' "$TARGETED" | head -n "$MAX_TARGETED" | xargs -n1 basename | sed 's/\.php$//' | paste -sd'|' - || true)"

# ── Plan ─────────────────────────────────────────────────────────────────────
NAMES=(); STATUS=(); PLAN=()
add() { NAMES+=("$1"); STATUS+=("$2"); PLAN+=("$3"); }

INV_CMD="php artisan test --filter 'Invariant|Architecture|Boundary'"
if ! wanted invariants; then add invariants "SKIPPED (not in --only)" ""
elif [ -z "$PHP_FILES" ] && ! forced invariants; then add invariants "SKIPPED (no PHP change)" ""
else add invariants "PLANNED" "$INV_CMD"; fi

if ! wanted phpunit; then add phpunit-targeted "SKIPPED (not in --only)" ""
elif [ -z "$PHP_FILES" ]; then add phpunit-targeted "SKIPPED (no PHP change)" ""
elif [ -z "$TARGETED_FILTER" ]; then add phpunit-targeted "SKIPPED (no test class name matches the changed files)" ""
else add phpunit-targeted "PLANNED" "php artisan test --filter '($TARGETED_FILTER)'"; fi

if ! wanted js-tests; then add js-tests "SKIPPED (not in --only)" ""
elif [ -z "$JS_FILES" ] && ! forced js-tests; then add js-tests "SKIPPED (no JS/Vue change)" ""
else add js-tests "PLANNED" "pnpm -s test:js"; fi

if ! wanted eslint; then add eslint "SKIPPED (not in --only)" ""
elif [ -z "$LINT_FILES" ]; then add eslint "SKIPPED (no changed .js/.vue under resources/js)" ""
else add eslint "PLANNED" "pnpm exec eslint --no-eslintrc -c .eslintrc.undef.cjs --max-warnings 0 <$(count "$LINT_FILES") changed files>"; fi

if ! wanted build; then add build "SKIPPED (not in --only)" ""
elif [ -z "$FRONT_FILES" ] && ! forced build; then add build "SKIPPED (no front change)" ""
else add build "PLANNED" "pnpm -s build && restore ${GENERATED[*]}"; fi

if ! wanted migrations; then add migrations-review "SKIPPED (not in --only)" ""
elif [ -z "$MIGRATIONS" ]; then add migrations-review "SKIPPED (no migration changed)" ""
else add migrations-review "SKIPPED (manual review required: reversibility of $(count "$MIGRATIONS") migration(s); never migrated here)" "static listing"; fi

if [ ${#E2E_SPECS[@]} -eq 0 ]; then add e2e "SKIPPED (no --e2e spec given)" ""
elif ! wanted e2e; then add e2e "SKIPPED (not in --only)" ""
elif [ -z "${E2E_BASE_URL:-}" ] || [ -z "${E2E_DB_DATABASE:-}" ]; then add e2e "SKIPPED (E2E_BASE_URL and E2E_DB_DATABASE must be supplied by the caller)" ""
elif [[ "${E2E_BASE_URL}" == *leezr.test* ]]; then add e2e "SKIPPED (refused: E2E_BASE_URL targets the DEV; use a marked clone, ADR-831)" ""
else add e2e "PLANNED" "pnpm exec playwright test ${E2E_SPECS[*]}"; fi

echo "Leezr verify — base: $BASE_NOTE"
echo "Changed files: $(count "$CHANGED") (deleted: $(count "$DELETED")) — PHP $(count "$PHP_FILES"), migrations $(count "$MIGRATIONS"), JS/Vue $(count "$JS_FILES"), front $(count "$FRONT_FILES")"
if [ -n "$TARGETED" ]; then
  echo "Targeted PHPUnit classes chosen ($TARGETED_COUNT found, first $MAX_TARGETED used):"
  printf '%s\n' "$TARGETED" | head -n "$MAX_TARGETED" | sed 's/^/  - /'
  [ "$TARGETED_COUNT" -gt "$MAX_TARGETED" ] && echo "  (more matches than the cap: consider the full suite)"
fi
if [ -n "$MIGRATIONS" ]; then
  echo "Migrations to review by hand (down() present? data-destructive operation inside up()?):"
  printf '%s\n' "$MIGRATIONS" | while read -r m; do
    hasdown="$(grep -c 'function down' "$m" || true)"
    hits="$(awk '/function up/{f=1} /function down/{f=0} f && /drop(Column|IfExists)?\(|Schema::drop|truncate\(|->delete\(\)|DB::(statement|delete|update)/{printf "%d:%s ", NR, $0}' "$m" | tr -s ' ' | cut -c1-200)"
    echo "  - $m  down():$( [ "${hasdown:-0}" -gt 0 ] && echo yes || echo NO )${hits:+  watch: $hits}"
  done
fi
echo
echo "Plan:"
for i in "${!NAMES[@]}"; do
  if [ "${STATUS[$i]}" = "PLANNED" ]; then printf '  %-18s RUN  %s\n' "${NAMES[$i]}" "${PLAN[$i]}"
  else printf '  %-18s %s\n' "${NAMES[$i]}" "${STATUS[$i]}"; fi
done

if [ "$DRY" -eq 1 ]; then echo; echo "Dry run: nothing executed."; exit 0; fi

# ── Execution ────────────────────────────────────────────────────────────────
TMPBASE="${TMPDIR:-/tmp}"; LOGDIR="$(mktemp -d "${TMPBASE%/}/leezr-verify.XXXXXX")"
run_check() { # index, then the command as arguments
  local i="$1"; shift
  local name="${NAMES[$i]}" log="$LOGDIR/${NAMES[$i]}.log" start end
  echo; echo "── ${name}: $*"
  start=$(date +%s)
  if "$@" >"$log" 2>&1; then STATUS[$i]="RAN-PASS"; else STATUS[$i]="RAN-FAIL"; fi
  end=$(date +%s)
  tail -n 15 "$log"
  STATUS[$i]="${STATUS[$i]} ($((end - start))s, log $log)"
}

restore_generated() { # restore build outputs; keep pre-existing local edits via backup
  local f
  for f in "${GENERATED[@]}"; do
    if [ -e "$LOGDIR/gen-backup/$f" ]; then cp "$LOGDIR/gen-backup/$f" "$f"
    else git checkout -q -- "$f"; fi
  done
}
build_and_restore() {
  local f rc
  mkdir -p "$LOGDIR/gen-backup"
  for f in "${GENERATED[@]}"; do git diff --quiet -- "$f" || cp "$f" "$LOGDIR/gen-backup/$f"; done
  pnpm -s build; rc=$?
  restore_generated
  return $rc
}

for i in "${!NAMES[@]}"; do
  [ "${STATUS[$i]}" = "PLANNED" ] || continue
  case "${NAMES[$i]}" in
    invariants) run_check "$i" php artisan test --filter 'Invariant|Architecture|Boundary' ;;
    phpunit-targeted) run_check "$i" php artisan test --filter "($TARGETED_FILTER)" ;;
    js-tests) run_check "$i" pnpm -s test:js ;;
    eslint) # shellcheck disable=SC2086
      run_check "$i" pnpm exec eslint --no-eslintrc -c .eslintrc.undef.cjs --max-warnings 0 $(printf '%s\n' "$LINT_FILES" | tr '\n' ' ') ;;
    build) run_check "$i" build_and_restore ;;
    e2e) run_check "$i" pnpm exec playwright test "${E2E_SPECS[@]}" ;;
  esac
done

# ── Summary ──────────────────────────────────────────────────────────────────
echo; echo "Leezr verify — results"
printf '%-18s | %s\n' "CHECK" "RESULT"
printf '%-18s-+-%s\n' "------------------" "------------------------------------------------------------"
FAILED=0
for i in "${!NAMES[@]}"; do
  printf '%-18s | %s\n' "${NAMES[$i]}" "${STATUS[$i]}"
  [[ "${STATUS[$i]}" == RAN-FAIL* ]] && FAILED=1
done
if [[ "${STATUS[*]}" == *"log $LOGDIR/build.log"* ]] && [ -n "$(git status --short -- "${GENERATED[@]}")" ]; then
  echo "Note: generated files differ from HEAD — these are local edits that existed before the build, restored as they were."
fi
exit $FAILED
