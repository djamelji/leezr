<?php
// C2.2.1 review — RECIPE (marked clone leezr_audit_c23 only) : the essential referential made INCOMPLETE then restored.
// C23_REF=remove : the FR « rest_weekly_min » versions are saved to C23_BACKUP then removed ; C23_REF=restore : put back.
use Illuminate\Support\Facades\DB;

$file = getenv('C23_BACKUP');
if (getenv('C23_REF') === 'remove') {
    $rows = DB::table('market_rule_sets')->where('market_key', 'FR')->where('rule_key', 'rest_weekly_min')->get();
    file_put_contents($file, json_encode($rows));
    DB::table('market_rule_sets')->where('market_key', 'FR')->where('rule_key', 'rest_weekly_min')->delete();
    echo json_encode(['removed' => $rows->count()]), "\n";
} else {
    $rows = json_decode((string) file_get_contents($file), true) ?: [];
    foreach ($rows as $r) {
        DB::table('market_rule_sets')->insertOrIgnore($r);
    }
    echo json_encode(['restored' => count($rows)]), "\n";
}
