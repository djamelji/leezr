#!/usr/bin/env bash
# ADR-974.3 — prepares the vendor/ of a git worktree so that a test run proves THE WORKTREE's code.
#
# A symbolic link vendor -> <main checkout>/vendor makes Composer load the main checkout's app/, tests/ and factories
# (Composer derives the project root from its own, resolved, __DIR__) : tests/bootstrap.php now refuses such a run.
# Here third-party packages stay shared (one link per package), while vendor/composer, vendor/autoload.php and vendor/bin are
# the worktree's own copies, and the autoloader is regenerated from the worktree's sources. tests/bootstrap.php also checks
# that the shared packages match the worktree's composer.lock.
#
# Usage : scripts/worktree-vendor.sh [worktree path, default : current directory]
#         FULL_COPY=1 scripts/worktree-vendor.sh …   copies the packages too (needed under open_basedir, ADR-853 tests)
set -euo pipefail
W=$(cd "${1:-.}" && pwd)
MAIN=$(cd "$(git -C "$W" rev-parse --git-common-dir)/.." && pwd)/vendor
[ "$MAIN" != "$W/vendor" ] || { echo "this is the main checkout : nothing to do" >&2; exit 1; }
[ -d "$MAIN" ] || { echo "no vendor in the main checkout ($MAIN) : run composer install there" >&2; exit 1; }
[ -L "$W/vendor" ] && rm "$W/vendor"
mkdir -p "$W/vendor"
for e in "$MAIN"/*; do
  n=$(basename "$e")
  case "$n" in composer|autoload.php|bin) continue ;; esac
  [ -e "$W/vendor/$n" ] && continue
  if [ "${FULL_COPY:-}" = 1 ]; then cp -R "$e" "$W/vendor/$n"; else ln -s "$e" "$W/vendor/$n"; fi
done
rm -rf "$W/vendor/composer" "$W/vendor/bin"
cp -R "$MAIN/composer" "$W/vendor/composer"
cp "$MAIN/autoload.php" "$W/vendor/autoload.php"
cp -R "$MAIN/bin" "$W/vendor/bin"
(cd "$W" && composer dump-autoload -o --no-scripts -q)
mkdir -p "$W/storage/logs"
php -r '$l = require $argv[1]."/vendor/autoload.php"; require $argv[1]."/tests/Support/CheckoutIsolation.php";
  $v = Tests\Support\CheckoutIsolation::check($argv[1], $l); if ($v) { fwrite(STDERR, implode("\n", $v)."\n"); exit(3); }
  echo "isolated : ", realpath((new ReflectionClass(Tests\TestCase::class))->getFileName()), "\n";' "$W"
