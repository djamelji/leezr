#!/usr/bin/env bash
# Drop ONE recipe clone, and only a recipe clone (ADR-909 E). Refused unless ALL hold :
#  - the name matches ^leezr_(audit|clone|recipe)_[a-z0-9_]+$ (never `leezr`, a DEV or a PROD base : c1leezr, c1leezrdev…) ;
#  - the base carries the marker table `_recipe_clone_identity` written by make-clone.sh, naming ITSELF ;
#  - the connection is local (socket / localhost / 127.0.0.1).
# A missing base is a no-op. Usage : drop-clone.sh --defaults-file=<cnf> <database>
set -euo pipefail
CNF=""; DB=""
for a in "$@"; do case "$a" in --defaults-file=*) CNF="${a#*=}" ;; *) DB="$a" ;; esac; done
[[ -n "$CNF" && -n "$DB" ]] || { echo "usage: drop-clone.sh --defaults-file=<cnf> <database>" >&2; exit 2; }
[[ "$DB" =~ ^leezr_(audit|clone|recipe)_[a-z0-9_]+$ ]] || { echo "refused : '$DB' is not a recipe clone name" >&2; exit 3; }
case "$DB" in *prod*|*dev*|c1leezr*) echo "refused : '$DB' looks like DEV / PROD" >&2; exit 3 ;; esac
host=$(sed -n 's/^host[[:space:]]*=[[:space:]]*//p' "$CNF" | head -1)
[[ -z "$host" || "$host" == "localhost" || "$host" == "127.0.0.1" ]] || { echo "refused : non-local host '$host'" >&2; exit 3; }
M() { mysql --defaults-extra-file="$CNF" "$@"; }
exists=$(M -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$DB'")
[[ "$exists" == "0" ]] && { echo "absent : $DB (nothing to drop)"; exit 0; }
marker=$(M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='_recipe_clone_identity'")
[[ "$marker" == "1" ]] || { echo "refused : '$DB' has no recipe clone marker" >&2; exit 4; }
self=$(M -N "$DB" -e "SELECT COUNT(*) FROM \`_recipe_clone_identity\` WHERE database_name='$DB'")
[[ "$self" == "1" ]] || { echo "refused : the marker of '$DB' names another base" >&2; exit 4; }
M -e "DROP DATABASE \`$DB\`"
echo "dropped : $DB (marked recipe clone)"
