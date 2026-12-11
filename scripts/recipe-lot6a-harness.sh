#!/usr/bin/env bash
# Billing Lot 6a — reproducible MySQL concurrency harness (docs/bmad/billing-lot6/01-audit-conception.md §16).
# Usage : DB_DATABASE=<marked recipe clone> bash scripts/recipe-lot6a-harness.sh
# Every step prints one JSON line ; each scenario ends with PASS/FAIL. Refused on any non-marked database.
set -u
cd "$(dirname "$0")/.."
H="php scripts/recipe-lot6a-harness.php"
fail=0
check() { if eval "$2"; then echo "PASS $1"; else echo "FAIL $1"; fail=1; fi; }
j() { php -r '$a=json_decode(stream_get_contents(STDIN),true); $v=$a; foreach(explode(".",$argv[1]) as $k){$v=$v[$k]??null;} echo is_bool($v)?($v?"true":"false"):(is_array($v)?json_encode($v):$v);' "$1"; }

echo "== S1 lock lost (connection dropped under the lock) : no financial write"
r=$($H lockloss); echo "$r"
check S1 '[ "$(echo "$r" | j refused)" = SpendLockLost ] && [ "$(echo "$r" | j marker_rows)" = 0 ] && [ "$(echo "$r" | j in_transaction)" = 0 ] && [ "$(echo "$r" | j lock_free)" = 1 ]'

echo "== S2 Platform changes the deferral settings DURING a spend : serialised, deterministic order"
p=$($H prep 0 manual); echo "$p"; m=$(echo "$p" | j marker)
$H checkout 5 > /tmp/lot6a-s2a.$$ & A=$!
sleep 1.5; capr=$($H cap deny 0); wait $A; cat /tmp/lot6a-s2a.$$; echo "$capr"
d=$($H decide 3480); echo "$d"; s=$($H state "$m"); echo "$s"
check S2 'grep -q "\"checkout\":\"active\"" /tmp/lot6a-s2a.$$ && [ "$(echo "$capr" | j waited_s | cut -d. -f1)" -ge 3 ] && [ "$(echo "$d" | j reason)" = override_deny ] && [ "$(echo "$s" | j override)" = deny ]'

echo "== S3 wallet used concurrently (first period settled by the wallet vs a renewal) : no double allocation"
p=$($H prep 5760 manual inherit); echo "$p"; m=$(echo "$p" | j marker)
$H checkout 3 > /tmp/lot6a-s3a.$$ & A=$!
sleep 0.5; $H renewal 2000 0 > /tmp/lot6a-s3b.$$ & B=$!
wait $A $B; cat /tmp/lot6a-s3a.$$ /tmp/lot6a-s3b.$$; s=$($H state "$m"); echo "$s"
check S3 '[ "$(echo "$s" | j wallet)" -ge 0 ] && [ "$(echo "$s" | j wallet_debits_since)" -le 5760 ] && { grep -q "\"checkout\":\"active\"" /tmp/lot6a-s3a.$$ && [ "$(echo "$s" | j first_period_invoices | php -r "echo json_decode(stream_get_contents(STDIN),true)[0][\"amount_due\"]??-1;")" = 0 ] || { grep -q "\"checkout\":\"pending_payment\"" /tmp/lot6a-s3a.$$ && [ "$(echo "$s" | j first_period_invoices)" = "[]" ]; }; }'

echo "== S4 interruption (kill -9) inside the first-period transaction : nothing partial, lock freed, idempotent resume"
p=$($H prep 0 manual); echo "$p"; m=$(echo "$p" | j marker)
$H cap allow 1000000 >/dev/null
$H checkout 8 > /tmp/lot6a-s4a.$$ & A=$!
for i in $(seq 1 40); do grep -q window /tmp/lot6a-s4a.$$ && break; sleep 0.25; done
kill -9 $A; wait $A 2>/dev/null; cat /tmp/lot6a-s4a.$$; echo "(killed -9 inside the transaction)"
s1=$($H state "$m"); echo "$s1"
r1=$($H checkout 0); echo "$r1"; r2=$($H checkout 0); echo "$r2"; s2=$($H state "$m"); echo "$s2"
check S4 '[ "$(echo "$s1" | j lock_free)" = 1 ] && [ "$(echo "$s1" | j first_period_invoices)" = "[]" ] && [ "$(echo "$s1" | j drafts)" = 0 ] && [ "$(echo "$s1" | j plan)" = starter ] && [ "$(echo "$r1" | j checkout)" = active ] && [ "$(echo "$s2" | j first_period_invoices | php -r "echo count(json_decode(stream_get_contents(STDIN),true));")" = 1 ]'

rm -f /tmp/lot6a-s*.$$
[ $fail = 0 ] && echo "ALL PASS" || { echo "SOME FAILED"; exit 1; }
