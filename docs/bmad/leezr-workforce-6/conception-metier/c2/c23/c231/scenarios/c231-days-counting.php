<?php
// C2.3.1 — RECIPE (marked clone leezr_audit_c231 only) : the Market data `time.days_counting` (FR) removed then restored,
// to show a declared days package whose eligibility is not established. C231_DC=remove|restore, C231_BACKUP=<file>.
use Illuminate\Support\Facades\DB;

$file = getenv('C231_BACKUP');
if (getenv('C231_DC') === 'remove') {
    $rows = DB::table('market_rule_sets')->where('market_key', 'FR')->where('rule_key', 'time.days_counting')->get();
    file_put_contents($file, json_encode($rows));
    echo 'removed ', DB::table('market_rule_sets')->whereIn('id', $rows->pluck('id'))->delete(), "\n";
} else {
    $n = 0;
    foreach (json_decode(file_get_contents($file), true) as $r) {
        $n += DB::table('market_rule_sets')->insertOrIgnore($r);
    }
    echo "restored $n\n";
}
