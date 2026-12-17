#!/usr/bin/env bash
# LEAVE-LOCK-ORDER-01 — leave-rights decision vs scheduled departure / departure correction, same employee, both orderings.
# Run with the recipe environment of a FRESH marked clone exported (DB_DATABASE=leezr_recipe_…, see scripts/recipe/reference-env.sh).
# usage : run.sh <emp_schedule_decide_first> <emp_schedule_depart_first> <emp_correct_decide_first> <emp_correct_depart_first>
set -u
D=$(cd "$(dirname "$0")" && pwd); PAST=${PAST:-2027-01-10}; FUTURE=${FUTURE:-2027-06-30}
pair() { # $1 label, $2 first command, $3 second command
  echo "== $1"; ( eval "$2" & ); sleep 1; eval "$3"; sleep 5
}
php "$D/prep.php" "$1"; pair "schedule — decision first" "php $D/decide.php $1 3" "php $D/departure.php schedule $1 $PAST"
php "$D/prep.php" "$2"; pair "schedule — departure first" "php $D/departure.php schedule $2 $PAST 3" "php $D/decide.php $2"
php "$D/prep.php" "$3" "$FUTURE"; pair "correction — decision first" "php $D/decide.php $3 3" "php $D/departure.php correct $3 $PAST"
php "$D/prep.php" "$4" "$FUTURE"; pair "correction — departure first" "php $D/departure.php correct $4 $PAST 3" "php $D/decide.php $4"
